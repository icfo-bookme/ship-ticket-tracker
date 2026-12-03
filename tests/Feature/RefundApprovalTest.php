<?php

use App\Models\AuditLog;
use App\Models\Ship;
use App\Models\ShipTicketSale;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('Admin', 'web'));
    $this->actingAs($user);
    $ship = Ship::create(['name' => 'Approval Ship']);
    $sale = ShipTicketSale::create(['customer_name' => 'Customer', 'customer_mobile' => '01712345678',
        'ship_id' => $ship->id, 'sales_source' => 'Direct', 'total_payable' => 500,
        'issued_date' => '2026-12-01', 'status' => 'ticket-printed']);
    $this->refund = $sale->refunds()->create(['status' => 'requested', 'refunded_number_of_tickets' => 1, 'refunded_amount' => 500]);
});

it('saves the selected portal date independently of approval time and audits it', function () {
    $this->travelTo(now()->setDate(2026, 12, 3)->setTime(14, 30));
    expect($this->refund->portal_refund_date)->toBeNull();
    $this->postJson(route('refunds.approve', $this->refund), ['portal_refund_date' => '2026-11-28'])->assertOk();
    $refund = $this->refund->fresh();
    expect($refund->status)->toBe('partner_approved')
        ->and($refund->portal_refund_date->toDateString())->toBe('2026-11-28')
        ->and($refund->partner_received_at->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and(AuditLog::query()->sole()->new_values['portal_refund_date'])->toBe('2026-11-28');
    $this->postJson(route('refunds.approve', $refund), ['portal_refund_date' => '2026-12-01'])->assertUnprocessable();
    expect($refund->fresh()->portal_refund_date->toDateString())->toBe('2026-11-28')
        ->and(AuditLog::query()->count())->toBe(1);
});

it('requires a real portal refund date without modifying the request', function ($value) {
    $this->postJson(route('refunds.approve', $this->refund), ['portal_refund_date' => $value])
        ->assertUnprocessable()->assertJsonValidationErrors('portal_refund_date');
    expect($this->refund->fresh()->status)->toBe('requested')->and(AuditLog::query()->count())->toBe(0);
})->with([null, '', 'invalid', '2026-02-30', '03/12/2026']);

it('requires approval permission and renders the reusable modal with todays date', function () {
    $this->get(route('refunds.requested'))->assertOk()->assertSee('id="refundApprovalModal"', false)
        ->assertSee('value="'.now()->toDateString().'"', false)->assertSee('Portal Refund Date');
    $this->actingAs(User::factory()->create())->postJson(route('refunds.approve', $this->refund), ['portal_refund_date' => '2026-12-03'])->assertForbidden();
    expect($this->refund->fresh()->portal_refund_date)->toBeNull();
});

it('exposes the portal date on approved payment details and completed lists', function (string $status) {
    $this->refund->update(['status' => $status, 'requested_at' => now(), 'portal_refund_date' => '2026-11-28']);
    $this->getJson(route('refunds.requests.data', ['status' => $status]))->assertOk()
        ->assertJsonPath('data.0.portal_refund_date', '2026-11-28');
    $this->get(route('refunds.requested'))->assertOk()->assertSee('Portal Refund Date');
    if ($status === 'completed') {
        $this->get(route('refunds.details', $this->refund->sales_id))->assertOk()->assertSee('Portal Refund Date')->assertSee('2026-11-28');
        $this->getJson(route('refund-reports.data'))->assertOk()->assertJsonPath('data.0.portal_refund_date', '2026-11-28');
        $this->get(route('refund-reports.index'))->assertOk()->assertSee('Portal Refund Date');
        $this->getJson(route('sales.data', ['status' => 'all-sold']))->assertOk()
            ->assertJsonPath('data.0.refund_history.0.portal_refund_date', '2026-11-28');
    }
    $this->refund->update(['portal_refund_date' => null]);
    $this->getJson(route('refunds.requests.data', ['status' => $status]))->assertOk()->assertJsonPath('data.0.portal_refund_date', null);
})->with(['partner_approved', 'payment_details_added', 'completed']);

it('resets the modal date handles errors and prevents duplicate approval submissions', function () {
    $script = <<<'JS'
    import assert from 'node:assert/strict';
    import { renderPortalRefundDate } from './resources/js/utils/refund-date.js';
    import { renderRefundHistory } from './resources/js/components/refund-history-modal.js';
    assert.equal(renderPortalRefundDate('2026-11-28','display'),'2026-11-28');
    assert.equal(renderPortalRefundDate('2026-11-28T00:00:00.000Z','display'),'2026-11-28');
    assert.equal(renderPortalRefundDate(null,'display'),'—');
    assert.equal(renderPortalRefundDate(null,'export'),'');
    assert.ok(!renderPortalRefundDate('<script>','display').includes('<script>'));
    assert.ok(renderRefundHistory([{id:1,portal_refund_date:'2026-11-28'}]).includes('2026-11-28'));
    import { approvalDateToday, initializeRefundApprovalModal } from './resources/js/components/refund-approval-modal.js';
    assert.equal(approvalDateToday('Asia/Dhaka',new Date('2026-12-02T20:00:00Z')),'2026-12-03');
    const elements=new Map(), events={}, formEvents={}; let opened=0, closed=0, refreshed=0, requests=[];
    const label={}, submit={querySelector:()=>label}, date={}, error={};
    const modal={querySelector:()=>submit,_openModal(){opened++;},_closeModal(){closed++;}};
    const form={dataset:{timezone:'Asia/Dhaka',approveUrl:'/refunds/__ID__/approve'},addEventListener:(name,fn)=>formEvents[name]=fn,reportValidity:()=>true};
    for(const [id,value] of Object.entries({refundApprovalModal:modal,refundApprovalForm:form,portalRefundDate:date,refundApprovalError:error,refundApprovalReference:{}})) elements.set(id,value);
    globalThis.document={getElementById:id=>elements.get(id),querySelector:()=>({content:'csrf'}),addEventListener:(name,fn)=>events[name]=fn};
    let resolveRequest;
    globalThis.fetch=(url,options)=>{requests.push({url,options});return new Promise(resolve=>resolveRequest=resolve);};
    initializeRefundApprovalModal({onApproved:()=>refreshed++});
    const click=id=>events.click({target:{closest:()=>({dataset:{id}})}});
    click('7'); assert.equal(opened,1); assert.equal(date.value,approvalDateToday('Asia/Dhaka')); assert.equal(requests.length,0);
    date.value='2026-11-28';
    const event={preventDefault(){}};
    const first=formEvents.submit(event); assert.equal(submit.disabled,true);
    await formEvents.submit(event); click('8'); assert.equal(requests.length,1); assert.equal(opened,1);
    assert.equal(requests[0].url,'/refunds/7/approve');
    assert.equal(JSON.parse(requests[0].options.body).portal_refund_date,'2026-11-28');
    resolveRequest({ok:false,json:async()=>({errors:{portal_refund_date:['Choose a valid date.']}})}); await first;
    assert.equal(closed,0); assert.equal(error.textContent,'Choose a valid date.'); assert.equal(submit.disabled,false);
    click('8'); assert.equal(date.value,approvalDateToday('Asia/Dhaka')); assert.equal(error.hidden,true);
    date.value='2026-12-01'; const success=formEvents.submit(event);
    resolveRequest({ok:true,json:async()=>({success:true})}); await success;
    assert.equal(closed,1); assert.equal(refreshed,1); assert.equal(label.textContent,'Approve');
    globalThis.fetch=async()=>{throw new Error('Network unavailable');};
    click('9'); await formEvents.submit(event); assert.equal(error.textContent,'Network unavailable'); assert.equal(submit.disabled,false);
    events.keydown({key:'Escape'}); assert.equal(closed,2);
    JS;
    $process = new Process(['node', '--input-type=module', '-e', $script], base_path());
    $process->mustRun();
    expect($process->isSuccessful())->toBeTrue();
});
