<?php

use App\Enums\SaleStatus;
use App\Models\Company;
use App\Models\PrintedTicket;
use App\Models\Ship;
use App\Models\ShipPackage;
use App\Models\ShipTicketSale;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::findOrCreate('Admin', 'web'));
    $this->ship = Ship::create(['name' => 'All Sold Ship', 'status' => 1]);
    $this->company = Company::create(['name' => 'All Sold Company', 'status' => 1]);
    $this->package = ShipPackage::create(['ship_id' => $this->ship->id, 'name' => 'Deck', 'price' => 500]);
    $this->actingAs($this->admin);
});

function allSoldSale(ShipPackage $package, Company $company, string $status = 'pending', array $attributes = []): ShipTicketSale
{
    $sale = ShipTicketSale::create(array_merge([
        'customer_name' => 'All Sold Customer', 'customer_mobile' => '01712345678',
        'ship_id' => $package->ship_id, 'company_id' => $company->id, 'sales_source' => 'Direct',
        'status' => $status, 'total_payable' => 500, 'issued_date' => '2026-12-01', 'journey_date' => '2026-12-10',
    ], $attributes));
    $sale->categories()->create(['package_id' => $package->id, 'quantity' => 1, 'unit_price' => 500, 'type' => 'departure']);

    return $sale;
}

it('shows a single all sold tab and matching overview columns without adding a workflow status', function () {
    $response = $this->get(route('sales.index', 'all-sold'))->assertOk()->assertSee('Ship Ticket Sales (All Sold )')
        ->assertSee('data-all-sold-view="true"', false);
    $html = $response->getContent();
    expect(substr_count($html, route('sales.index', 'all-sold')))->toBe(1)
        ->and(array_last(config('sales.tabs')))->toBe('all-sold')
        ->and(strpos($html, route('sales.index', 'all-sold')))->toBeGreaterThan(strpos($html, route('sales.index', SaleStatus::CollectFromOffice->value)))
        ->and(config('sales.statuses'))->not->toHaveKey('all-sold')
        ->and(array_column(SaleStatus::cases(), 'value'))->not->toContain('all-sold');
    $response->assertSee('Ticket Count')->assertSee('Due Amount')->assertSee('Status');
});

it('includes every status including pending full refunds active refunds and categoryless sales', function () {
    $ids = collect(SaleStatus::cases())->map(fn (SaleStatus $status): int => allSoldSale($this->package, $this->company, $status->value)->id)->all();
    $fullyRefunded = ShipTicketSale::findOrFail(end($ids));
    $fullyRefunded->refunds()->create(['status' => 'completed', 'refunded_number_of_tickets' => 1, 'refunded_amount' => 500]);
    $pending = ShipTicketSale::findOrFail($ids[0]);
    $pending->refunds()->create(['status' => 'requested', 'refunded_number_of_tickets' => 1, 'refunded_amount' => 500]);
    $empty = allSoldSale($this->package, $this->company);
    $empty->categories()->delete();
    $ids[] = $empty->id;
    $deleted = allSoldSale($this->package, $this->company);
    $deleted->delete();

    $response = $this->getJson(route('sales.data', ['status' => 'all-sold', 'length' => 100]))->assertOk()
        ->assertJsonPath('recordsTotal', count($ids))->assertJsonPath('recordsFiltered', count($ids));
    expect(collect($response->json('data'))->pluck('id')->all())->toEqualCanonicalizing($ids);
    expect(collect($response->json('data'))->firstWhere('id', $empty->id)['ticket_count'])->toBe(0);
    $this->getJson(route('sales.data', ['status' => 'refunded']))->assertOk()->assertJsonPath('recordsFiltered', 0);
});

it('lists each grouped sale once regardless of different member statuses', function () {
    $first = allSoldSale($this->package, $this->company, 'ticket-printed');
    $second = allSoldSale($this->package, $this->company, 'ticket-issued');
    foreach ([$first, $second] as $sale) {
        PrintedTicket::create(['sales_id' => $sale->id, 'filename' => $sale->id.'.pdf', 'group_by_id' => $first->id]);
    }
    $this->getJson(route('sales.data', ['status' => 'all-sold']))->assertOk()
        ->assertJsonPath('recordsTotal', 2)->assertJsonCount(2, 'data');
});

it('retains filters search sorting and bounded pagination on all sold', function () {
    $old = allSoldSale($this->package, $this->company, 'pending', ['customer_name' => 'Match Customer']);
    $old->forceFill(['created_at' => '2026-12-01 08:00:00', 'updated_at' => '2026-12-03 08:00:00'])->save();
    $new = allSoldSale($this->package, $this->company, 'refunded', ['customer_name' => 'Match Customer']);
    $new->forceFill(['created_at' => '2026-12-02 08:00:00', 'updated_at' => '2026-12-02 08:00:00'])->save();
    $otherPackage = ShipPackage::create(['ship_id' => $this->ship->id, 'name' => 'Cabin', 'price' => 700]);
    allSoldSale($otherPackage, $this->company);
    allSoldSale($this->package, $this->company, 'ticket-issued', ['journey_date' => '2026-12-11']);
    $filters = ['status' => 'all-sold', 'ship_id' => $this->ship->id, 'company_id' => $this->company->id,
        'package_id' => $this->package->id, 'journey_date_from' => '2026-12-10', 'journey_date_to' => '2026-12-10',
        'search' => ['value' => 'Match Customer'], 'length' => 1];
    $this->getJson(route('sales.data', $filters))->assertOk()->assertJsonPath('recordsTotal', 4)
        ->assertJsonPath('recordsFiltered', 2)->assertJsonPath('data.0.id', $new->id)->assertJsonCount(1, 'data');
    $this->getJson(route('sales.data', array_merge($filters, ['start' => 1])))->assertOk()->assertJsonPath('data.0.id', $old->id);
    $this->getJson(route('sales.data', array_merge($filters, ['sort' => 'oldest'])))->assertOk()->assertJsonPath('data.0.id', $old->id);
});

it('requires both sales view and the explicit all sold permission', function () {
    $user = User::factory()->create();
    $user->givePermissionTo([
        Permission::findOrCreate('sales.view', 'web'), Permission::findOrCreate('sales.status.pending', 'web'),
    ]);
    $this->actingAs($user)->get(route('sales.index', 'all-sold'))->assertForbidden();
    $this->getJson(route('sales.data', 'all-sold'))->assertForbidden();
    $this->get(route('sales.index', 'pending'))->assertOk()->assertDontSee(route('sales.index', 'all-sold'), false);
    $user->givePermissionTo(Permission::findOrCreate('sales.status.all-sold', 'web'));
    $this->get(route('sales.index', 'all-sold'))->assertOk()->assertSee('All Sold');
    $this->getJson(route('sales.data', 'all-sold'))->assertOk();
    $user->revokePermissionTo('sales.view');
    $this->getJson(route('sales.data', 'all-sold'))->assertForbidden();
    $this->actingAs($this->admin)->get('/sales/status/not-a-status')->assertNotFound();
});

it('grants all sold access to existing default privileged roles and newly seeded managers', function () {
    $manager = Role::findOrCreate('Manager', 'web');
    $restricted = Role::findOrCreate('Restricted', 'web');
    $migration = require database_path('migrations/2026_12_02_100343_add_all_sold_sales_permission.php');
    $migration->up();
    $migration->up();
    expect($manager->fresh()->hasPermissionTo('sales.status.all-sold'))->toBeTrue()
        ->and($restricted->fresh()->hasPermissionTo('sales.status.all-sold'))->toBeFalse();
    $migration->down();
    expect(Permission::query()->where('name', 'sales.status.all-sold')->exists())->toBeFalse();
    $manager->delete();
    $this->seed(RolePermissionSeeder::class);
    expect(Role::findByName('Manager', 'web')->hasPermissionTo('sales.status.all-sold'))->toBeTrue();
});

it('returns all refund requests newest first with ticket snapshots and unchanged amounts', function () {
    $sale = allSoldSale($this->package, $this->company, 'ticket-printed');
    $other = allSoldSale($this->package, $this->company);
    $other->refunds()->create(['status' => 'completed', 'refunded_number_of_tickets' => 1, 'refunded_amount' => 999]);
    $ids = [];
    foreach (['cancelled', 'completed', 'requested'] as $status) {
        $refund = $sale->refunds()->create([
            'status' => $status, 'refund_type' => $status === 'requested' ? 'extra_payment' : 'partial',
            'refunded_number_of_tickets' => $status === 'requested' ? 0 : 1, 'refunded_amount' => 500,
            'due_adjusted_amount' => 100, 'customer_refund_amount' => 400,
            'requested_at' => '2026-12-01 10:00:00',
            'customer_refunded_at' => $status === 'completed' ? '2026-12-02 10:00:00' : null,
        ]);
        if ($status !== 'requested') {
            $refund->tickets()->create(['category_id' => $sale->categories->first()->id, 'category_name' => 'Deck',
                'category_type' => 'return', 'purchased_quantity' => 2, 'refunded_quantity' => 1,
                'unit_amount' => 500, 'gross_amount' => 500]);
        }
        $ids[] = $refund->id;
    }
    $data = $this->getJson(route('sales.data', ['status' => 'all-sold', 'search' => ['value' => $sale->id]]))
        ->assertOk()->json('data');
    $history = collect($data)->firstWhere('id', $sale->id)['refund_history'];
    expect(array_column($history, 'id'))->toBe(array_reverse($ids))
        ->and(array_column($history, 'status'))->toBe(['requested', 'completed', 'cancelled'])
        ->and($history[0]['due_adjusted_amount'])->toBe('100.00')
        ->and($history[0]['customer_refund_amount'])->toBe('400.00')
        ->and($history[0]['refund_type'])->toBe('extra_payment')
        ->and($history[0]['tickets'])->toBe([])
        ->and($history[1]['refund_type'])->toBe('partial')
        ->and($history[1]['tickets'][0]['category_type'])->toBe('return')
        ->and($history[1]['customer_refunded_at'])->toBe('2026-12-02 10:00:00');
    $this->get(route('sales.index', 'all-sold'))->assertOk()->assertSee('id="saleRefundHistoryModal"', false);
    $user = User::factory()->create();
    $user->givePermissionTo(collect(['sales.view', 'sales.status.all-sold'])->map(fn ($name) => Permission::findOrCreate($name, 'web'))->all());
    $this->actingAs($user)->getJson(route('sales.data', ['status' => 'all-sold']))->assertOk()->assertJsonMissingPath('data.0.refund_history');
    $this->get(route('sales.index', 'all-sold'))->assertOk()->assertDontSee('id="saleRefundHistoryModal"', false);
});

it('opens refund history for the selected row and clears old content with escaped values', function () {
    $script = <<<'JS'
    import assert from 'node:assert/strict';
    import { renderRefundHistory, initializeRefundHistoryModal } from './resources/js/components/refund-history-modal.js';
    const refunds = [{id: 7, status: 'completed', requested_at: '2026-12-01 10:00:00', customer_refunded_at: '2026-12-02 10:00:00', refunded_number_of_tickets: 1, refunded_amount: 500, due_adjusted_amount: 100, customer_refund_amount: 400, tickets: [{category_name:'<Deck>',category_type:'return',refunded_quantity:1}]}];
    const html = renderRefundHistory(refunds);
    for (const text of ['Completed','500.00','100.00','400.00','Return','&lt;Deck&gt;','2026-12-02']) assert.ok(html.includes(text));
    assert.ok(!html.includes('<Deck>'));
    const settled = renderRefundHistory([{id:7,status:'completed',settlement:{settlement_label:'Partly Refunded & Adjusted',refund_adjusted_amount:300,customer_refund_paid:50,remaining_refund_amount:50,adjustment_references:[{sale_id:454,amount:100},{sale_id:454,amount:50},{sale_id:455,amount:150}]}}]);
    for (const text of ['Settlement Summary','Partly Refunded &amp; Adjusted','Adjusted to Sales','Paid to Customer','Remaining Refund','Sale #454','Sale #455','300.00','150.00','50.00']) assert.ok(settled.includes(text));
    assert.equal((settled.match(/Sale #454/g)||[]).length,1);
    assert.ok(!renderRefundHistory([{id:8,settlement:{settlement_label:'Pending',adjustment_references:[]}}]).includes('Adjusted To'));
    const extra = renderRefundHistory([{id:8,status:'completed',refund_type:'extra_payment',refunded_number_of_tickets:0,tickets:[]}]);
    assert.ok(extra.includes('extra_payment')); assert.ok(extra.includes('Completed')); assert.ok(extra.includes('Type'));
    assert.ok(renderRefundHistory([{id:9,refund_type:'<type>'}]).includes('&lt;type&gt;'));
    assert.ok(renderRefundHistory([{id:8,status:'<unknown>',tickets:[]}]).includes('&lt;unknown&gt;'));
    assert.ok(renderRefundHistory([{id:8,status:'partner_approved'}]).includes('Partner Approved'));
    assert.ok(renderRefundHistory([{id:8,status:'cancelled'}]).includes('Cancelled'));
    let opened=0, closed=0, row={id:42,refund_history:refunds};
    const title={}, content={}, events={}, tableEvents={};
    const modal={querySelector:()=>title,_openModal(){opened++;},_closeModal(){closed++;}};
    globalThis.document={getElementById:id=>id==='saleRefundHistoryModal'?modal:content,addEventListener:(name,fn)=>events[name]=fn};
    const jq=()=>({DataTable:()=>({row:()=>({data:()=>row})})}); jq.fn={DataTable:{isDataTable:()=>true}};
    globalThis.window={jQuery:jq};
    initializeRefundHistoryModal({addEventListener:(name,fn)=>tableEvents[name]=fn});
    const event={target:{closest:()=>({closest:()=>({})})}};
    tableEvents.click(event); assert.equal(title.textContent,'Sale #42 Refund History'); assert.ok(content.innerHTML.includes('Refund #7'));
    row={id:43,refund_history:[]}; tableEvents.click(event);
    assert.equal(title.textContent,'Sale #43 Refund History'); assert.ok(!content.innerHTML.includes('Refund #7')); assert.ok(content.innerHTML.includes('No refund requests'));
    events.keydown({key:'Escape'}); assert.equal(opened,2); assert.equal(closed,1);
    JS;
    $process = new Process(['node', '--input-type=module', '-e', $script], base_path());
    $process->mustRun();
    expect($process->isSuccessful())->toBeTrue();
});

it('includes adjustment destinations paid customer amounts and remaining balance in refund history', function () {
    $sale = allSoldSale($this->package, $this->company, 'partial-refunded');
    $target = allSoldSale($this->package, $this->company);
    $secondTarget = allSoldSale($this->package, $this->company);
    $refund = $sale->refunds()->create(['status' => 'completed', 'refunded_number_of_tickets' => 1,
        'refunded_amount' => 500, 'customer_refund_amount' => 400, 'due_adjusted_amount' => 100]);
    foreach ([[$target, 100], [$target, 50], [$secondTarget, 100]] as [$destination, $amount]) {
        $refund->adjustments()->create(['sales_id' => $destination->id, 'payment_method' => 'Refund Adjusted',
            'received_amount' => $amount, 'paid_date' => '2026-12-02', 'settlement_status' => 'received']);
    }
    $refund->customerPayments()->create(['amount' => 50, 'payment_method' => 'Cash', 'status' => 'paid']);
    $refund->customerPayments()->create(['amount' => 90, 'payment_method' => 'Cash', 'status' => 'pending']);
    $response = $this->getJson(route('sales.data', ['status' => 'all-sold']))->assertOk();
    $history = collect($response->json('data'))->firstWhere('id', $sale->id)['refund_history'][0];
    expect($history['settlement']['settlement_label'])->toBe('Partly Refunded & Adjusted')
        ->and((float) $history['settlement']['refund_adjusted_amount'])->toBe(250.0)
        ->and((float) $history['settlement']['customer_refund_paid'])->toBe(50.0)
        ->and((float) $history['settlement']['remaining_refund_amount'])->toBe(100.0)
        ->and(array_column($history['settlement']['adjustment_references'], 'sale_id'))->toBe([$target->id, $target->id, $secondTarget->id]);
});

it('renders all sold status and financial columns with escaped labels', function () {
    $script = <<<'JS'
        const fs = require('node:fs'), vm = require('node:vm'), assert = require('node:assert/strict');
        const source = fs.readFileSync('resources/js/pages/sale-status.js', 'utf8');
        const definition = source.slice(source.indexOf('const columns = ['), source.indexOf('const createdRow ='));
        const badgeRenderer = source.slice(source.indexOf('function renderSaleStatusBadge('), source.indexOf('function renderJourney('));
        const context = {
            config: { status: 'all-sold', allSoldView: true, statusLabels: { pending: 'Pending', refunded: 'Refunded' }, shipmentIdEnteredStatus: 'shipment_id_entered', ticketPrintedStatus: 'ticket-printed', paymentVerifiedStatus: 'payment-verified', pendingStatus: 'pending' },
            escapeHtml: value => String(value).replaceAll('<', '&lt;').replaceAll('>', '&gt;'),
            copyCell() {}, renderCustomerName() {}, renderJourney() {}, renderCreatedAt() {},
        };
        const columns = vm.runInNewContext(badgeRenderer + definition + '; columns;', context);
        assert.equal(columns.length, 13);
        const status = columns.find(column => column.data === 'status');
        assert.equal(status.render('pending'), 'Pending');
        assert.equal(status.render('refunded'), 'Refunded');
        assert.match(status.render('pending', 'display'), /rounded-full.*bg-amber-100/);
        assert.match(status.render('refunded', 'display'), /bg-red-100.*>Refunded<\/span>/);
        assert.match(status.render('partial-refunded', 'display'), /bg-red-100/);
        assert.ok(status.render('<unknown>', 'display').includes('&lt;unknown&gt;'));
        assert.ok(!status.render('<unknown>', 'display').includes('<unknown>'));
        assert.equal(status.render('pending', 'export'), 'Pending');
        assert.ok(!status.render('pending', 'export').includes('<span'));
        assert.ok(status.render(null, 'display').includes('Not available'));
        assert.equal(columns.find(column => column.data === 'total_payable').render(500), '500.00');
        assert.equal(columns.find(column => column.data === 'due_amount').render(null), '0.00');
        const actionsSource = source.slice(source.indexOf('function createActionButtons('), source.indexOf('function createStatusButton('));
        let permissions = new Set(['sales.edit']);
        context.can = permission => permissions.has(permission);
        context.config.canCollectDue = true;
        context.createStatusButton = () => { throw new Error('All Sold must not render workflow actions'); };
        const actions = vm.runInNewContext(actionsSource + '; createActionButtons;', context);
        const sale = { id: 3, status: 'pending', due_amount: 100, payments: [{id: 1, is_bftn: true, settlement_status: 'pending'}], refunds: [{status: 'requested'}] };
        const html = actions(sale);
        assert.match(html, /href="\/ship-ticket-sales\/3"/);
        assert.match(html, /editBtn/);
        assert.ok(!/dueBtn|deleteBtn|verifyBtn|BFTN Received|Edit refund|Sale #/.test(html));
        permissions = new Set();
        assert.ok(!actions(sale).includes('editBtn'));
        permissions = new Set(['sales.pending.edit']);
        assert.ok(actions(sale).includes('editBtn'));
        assert.ok(!actions({...sale, status: 'ticket-issued'}).includes('editBtn'));
        permissions = new Set(['sales.edit', 'refunds.view']);
        assert.ok(!actions({...sale, refund_history: [{id: 1}]}).includes('refund-history-trigger'));
        assert.ok(status.render('refunded', 'display', {...sale, refund_history: [{id: 1}]}).includes('refund-history-trigger'));
        assert.ok(status.render('partial-refunded', 'display', {...sale, refund_history: [{id: 1}]}).includes('refund-history-trigger'));
        assert.ok(!status.render('refunded', 'export', {...sale, refund_history: [{id: 1}]}).includes('refund-history-trigger'));
        assert.ok(!status.render('pending', 'display', sale).includes('refund-history-trigger'));
        assert.ok(!actions(sale).includes('refund-history-trigger'));
        permissions = new Set(['sales.edit']);
        assert.ok(!actions({...sale, refund_history: [{id: 1}]}).includes('refund-history-trigger'));
        assert.ok(!status.render('refunded', 'display', {...sale, refund_history: [{id: 1}]}).includes('refund-history-trigger'));
        JS;
    $process = new Process(['node', '-e', $script], base_path());
    $process->mustRun();
    expect($process->isSuccessful())->toBeTrue();
});
