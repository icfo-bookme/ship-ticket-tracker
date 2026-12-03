<?php

use App\Models\Ship;
use App\Models\ShipTicketSale;
use App\Models\User;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('refunds.view', 'web'));
    $this->actingAs($user);
    $ship = Ship::create(['name' => 'All Refunds Ship']);
    $this->sale = ShipTicketSale::create(['customer_name' => 'All Refund Customer', 'customer_mobile' => '01712345678',
        'ship_id' => $ship->id, 'status' => 'ticket-printed', 'issued_date' => '2026-12-01',
        'journey_date' => '2026-12-10', 'return_date' => '2026-12-12', 'total_payable' => 1000]);
    $this->refunds = collect(['requested', 'partner_approved', 'payment_details_added', 'completed', 'cancelled'])->map(
        fn ($status, $index) => $this->sale->refunds()->create(['status' => $status,
            'refund_type' => $status === 'cancelled' ? 'extra_payment' : 'partial',
            'refunded_number_of_tickets' => 1, 'refunded_amount' => 100, 'customer_refund_amount' => 100,
            'requested_at' => '2026-12-0'.($index + 1).' 10:00:00', 'portal_refund_date' => $index ? '2026-12-02' : null,
            'customer_refunded_at' => $status === 'completed' ? '2026-12-03 12:00:00' : null])
    );
});

it('lists every request newest first with separate sale rows actual statuses and date fields', function () {
    $response = $this->getJson(route('refunds.all.data'))->assertOk()->assertJsonPath('recordsTotal', 5)->assertJsonCount(5, 'data');
    expect(array_column($response->json('data'), 'status'))->toBe(['cancelled', 'completed', 'payment_details_added', 'partner_approved', 'requested'])
        ->and(array_unique(array_column($response->json('data'), 'sales_id')))->toBe([$this->sale->id]);
    $response->assertJsonPath('data.0.settlement_label', 'Cancelled')->assertJsonPath('data.0.remaining_refund_amount', '0.00')
        ->assertJsonPath('data.4.refunded_at', null)->assertJsonPath('data.4.portal_refund_date', null)
        ->assertJsonPath('data.1.portal_refund_date', '2026-12-02')->assertJsonPath('data.1.return_date', '2026-12-12');
    $this->get(route('refunds.all'))->assertOk()->assertSee('All Refunds')->assertSee('refundReportDetailModal')
        ->assertSee('Portal Refund Date')->assertSee('refundReportStatus')->assertSee(route('refunds.all.data'), false);
});

it('filters status type request and portal dates and searches customer contacts', function () {
    $this->getJson(route('refunds.all.data', ['status' => 'partner_approved']))->assertOk()->assertJsonPath('recordsFiltered', 1)->assertJsonPath('data.0.status', 'partner_approved');
    $this->getJson(route('refunds.all.data', ['refund_type' => 'extra_payment']))->assertOk()->assertJsonPath('recordsFiltered', 1);
    $this->getJson(route('refunds.all.data', ['portal_from' => '2026-12-02', 'portal_to' => '2026-12-02']))->assertOk()->assertJsonPath('recordsFiltered', 4);
    $this->getJson(route('refunds.all.data', ['requested_from' => '2026-12-03', 'requested_to' => '2026-12-04']))->assertOk()->assertJsonPath('recordsFiltered', 2);
    foreach (['01712345678', 'All Refund Customer'] as $search) {
        $this->getJson(route('refunds.all.data', ['search' => ['value' => $search]]))->assertOk()->assertJsonPath('recordsFiltered', 5);
    }
    $this->getJson(route('refunds.all.data', ['search' => ['value' => 'No matching customer']]))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson(route('refunds.all.data', ['portal_to' => '2026-12-02', 'length' => 1, 'start' => 1]))->assertOk()->assertJsonCount(1, 'data');
});

it('requires refund view rather than report access and rejects invalid filters', function () {
    $this->getJson(route('refunds.all.data', ['status' => 'wrong']))->assertUnprocessable();
    $this->getJson(route('refunds.all.data', ['portal_from' => '2026-12-03', 'portal_to' => '2026-12-02']))->assertUnprocessable();
    $this->getJson(route('refunds.all.data', ['length' => 9999]))->assertUnprocessable();
    $this->actingAs(User::factory()->create())->get(route('refunds.all'))->assertForbidden();
    $this->getJson(route('refunds.all.data'))->assertForbidden();
});

it('reuses the report table filters status badges and refund details modal', function () {
    $script = <<<'JS'
    import assert from 'node:assert/strict';
    import fs from 'node:fs';
    import vm from 'node:vm';
    import { escapeHtml } from './resources/js/utils/escape-html.js';
    import { renderPortalRefundDate } from './resources/js/utils/refund-date.js';
    import { renderRefundStatusBadge } from './resources/js/utils/refund-status.js';
    for (const all of [true,false]) {
        const elements=new Map(); let options, opened=0, refreshed=0;
        const element=()=>({value:'',dataset:{},events:{},classList:{toggle(){},add(){},remove(){}},addEventListener(name,fn){this.events[name]=fn;},getAttribute(){return 'false';},setAttribute(){}});
        const table=element(), content={}, title={};
        const modal={querySelector:()=>title,_openModal(){opened++;}};
        const document={getElementById(id){if(id==='refundReportTable')return table;if(id==='refundReportPage')return {dataset:{allRefunds:String(all)}};if(id==='refundReportDetailModal')return modal;if(id==='refundReportDetails')return content;if(!elements.has(id))elements.set(id,element());return elements.get(id);}};
        const row={id:9,customer_name:'<Customer>',status:'requested',return_date:'2026-12-12',adjustments:[{sale_id:454,amount:50}]};
        const jq=()=>({DataTable:()=>({row:()=>({data:()=>row})})});jq.fn={DataTable:{isDataTable:()=>true}};
        const source=fs.readFileSync('resources/js/pages/refund-report.js','utf8').replace(/^import .*;\r?\n/gm,'');
        vm.runInNewContext(source,{document,window:{jQuery:jq},$:jq,escapeHtml,renderPortalRefundDate,renderRefundStatusBadge,initializeDataTable(value){options=value;},refreshDataTable(){refreshed++;}});
        assert.equal(options.columns.length,all?24:20);
        if(all){elements.get('refundReportStatus').value='requested';elements.get('refundReportPortalFrom').value='2026-12-01';assert.equal(options.filters().status,'requested');assert.equal(options.filters().portal_from,'2026-12-01');}
        const status=options.columns.find(column=>column.data==='status');assert.equal(status.render('requested','export',row),'requested');
        if(all)assert.ok(status.render('requested','display',row).includes('bg-amber-100'));
        table.events.click({target:{closest:()=>({closest:()=>({})})}});
        assert.equal(opened,1);assert.equal(title.textContent,'Refund Request #9');assert.ok(content.innerHTML.includes('&lt;Customer&gt;'));assert.ok(content.innerHTML.includes('Sale #454'));
        elements.get('clearRefundReportFilters').events.click();assert.equal(refreshed,1);
    }
    JS;
    $process = new Process(['node', '--input-type=module', '-e', $script], base_path());
    $process->mustRun();
    expect($process->isSuccessful())->toBeTrue();
});
