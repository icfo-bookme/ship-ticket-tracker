<?php

use App\Models\Company;
use App\Models\Ship;
use App\Models\ShipPackage;
use App\Models\ShipTicketSale;
use App\Models\User;
use App\Services\Finance\ExtraPaymentService;
use App\Services\Refunds\RefundService;
use App\Services\Sales\SaleBalanceService;
use App\Services\Sales\SaleDetailService;
use App\Services\Sales\SaleFinancialService;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('Admin', 'web'));
    $this->actingAs($user);
    $ship = Ship::create(['name' => 'Extra Refund Ship']);
    $company = Company::create(['name' => 'Extra Company']);
    $this->package = ShipPackage::create(['ship_id' => $ship->id, 'name' => 'Deck', 'price' => 200]);
    $this->sale = ShipTicketSale::create(['customer_name' => 'Extra Customer', 'customer_mobile' => '01712345678',
        'ship_id' => $ship->id, 'company_id' => $company->id, 'status' => 'pending', 'issued_date' => '2026-12-03', 'total_payable' => 400]);
    $this->sale->categories()->create(['package_id' => $this->package->id, 'quantity' => 2, 'unit_price' => 200, 'type' => 'departure']);
    $this->sale->payments()->create(['payment_method' => 'Cash', 'received_amount' => 700, 'is_bftn' => false, 'settlement_status' => 'received']);
});

it('makes the added ticket due after returning the extra payment while retaining report calculations', function () {
    $this->sale->update(['total_payable' => 200]);
    $this->sale->categories()->update(['quantity' => 1]);
    $refund = app(ExtraPaymentService::class)->requestRefund($this->sale->id)['refund'];
    app(RefundService::class)->refundCustomer($refund, ['payment_method' => 'Cash']);
    $payload = ['customer_name' => 'Extra Customer', 'customer_mobile' => '01712345678', 'whatsapp' => '01712345678',
        'email' => null, 'nid' => null, 'date_of_birth' => null, 'collect_from_office' => 0,
        'address' => 'Dhaka', 'ship_id' => $this->sale->ship_id, 'company_id' => $this->sale->company_id,
        'journey_date' => null, 'return_date' => null, 'other_fee' => 0, 'discount_amount' => 0, 'sales_source' => 'Direct',
        'issued_date' => '2026-12-03', 'status' => 'pending', 'remark1' => null, 'remark2' => null,
        'departure_quantity' => [$this->package->id => 2], 'return_quantity' => [],
        'payments' => [['payment_id' => $this->sale->payments()->sole()->id, 'payment_method' => 'Cash', 'received_amount' => 700]]];
    $this->put('/ship-ticket-sales/'.$this->sale->id, $payload)->assertSessionHasNoErrors()->assertSessionHas('success');
    $sale = $this->sale->fresh();
    expect((float) $sale->total_payable)->toBe(400.0)
        ->and(app(SaleBalanceService::class)->dueAmount($sale))->toBe(200.0)
        ->and(app(SaleFinancialService::class)->currentSummary($sale)['due_amount'])->toBe(0.0)
        ->and((float) $sale->payments->sum('received_amount'))->toBe(700.0);
    $this->getJson(route('sales.data', ['status' => 'all-sold']))->assertOk()->assertJsonPath('data.0.due_amount', '200.00');
    $this->get('/ship-ticket-sales/'.$sale->id)->assertOk()->assertSee('data-extra-refunded-amount="500"', false);
    app(SaleDetailService::class)->editContext($sale);
    expect((float) $sale->extra_received_amount)->toBe(0.0)
        ->and((float) $sale->extra_remaining_amount)->toBe(0.0)
        ->and((float) $sale->received_amount)->toBe(700.0);
});

it('counts only extra money actually paid or transferred with SQL matching displayed due', function (string $status, string $type, float $paid, float $transfer, bool $legacy, float $due) {
    $refund = $this->sale->refunds()->create(['status' => $status, 'refund_type' => $type,
        'refunded_number_of_tickets' => 0, 'refunded_amount' => 500, 'gross_refund_amount' => 500,
        'customer_refund_amount' => 500, 'adjustment_started_at' => $transfer ? now() : null]);
    if ($paid) {
        $refund->customerPayments()->create(['amount' => $paid, 'status' => 'paid']);
    }
    if (! $legacy) {
        $refund->customerPayments()->create(['amount' => 100, 'status' => 'pending']);
    }
    if ($transfer) {
        $target = $this->sale->replicate();
        $target->save();
        $refund->adjustments()->create(['sales_id' => $target->id, 'payment_method' => 'Refund Adjusted', 'received_amount' => $transfer]);
    }
    expect(app(SaleBalanceService::class)->dueAmount($this->sale->fresh()))->toBe($due);
    $sqlSale = ShipTicketSale::query()->whereKey($this->sale->id)->select('id')->selectRaw('('.SaleBalanceService::dueAmountSql().') as calculated_due')->firstOrFail();
    expect((float) $sqlSale->calculated_due)->toBe($due);
})->with([
    ['requested', 'extra_payment', 0, 0, false, 0],
    ['partner_approved', 'extra_payment', 0, 0, false, 0],
    ['completed', 'extra_payment', 500, 0, false, 200],
    ['partner_approved', 'extra_payment', 200, 300, false, 200],
    ['partner_approved', 'extra_payment', 100, 0, false, 0],
    ['cancelled', 'extra_payment', 500, 0, false, 0],
    ['completed', 'partial', 500, 0, false, 0],
    ['completed', 'extra_payment', 0, 0, true, 200],
]);

it('calculates the live edit due using the recorded extra refund without changing gross receipts', function () {
    $script = <<<'JS'
    const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
    const source=fs.readFileSync('resources/js/pages/edit-sale.js','utf8');
    const calculation=source.slice(source.indexOf('        const dueAmount = Math.max('),source.indexOf('        // Update payment count'));
    const field={};
    const calculate=(totalPayable,totalReceived,pendingBftnAmount,extraRefundedAmount)=>{vm.runInNewContext(calculation,{totalPayable,totalReceived,pendingBftnAmount,config:{extraRefundedAmount},document:{getElementById:()=>field}});return field.value;};
    assert.equal(calculate(400,700,0,500),'200.00');
    assert.equal(calculate(400,700,0,0),'0.00');
    assert.equal(calculate(400,900,0,500),'0.00');
    assert.equal(calculate(400,700,200,500),'0.00');
    JS;
    $process = new Process(['node', '-e', $script], base_path());
    $process->mustRun();
    expect($process->isSuccessful())->toBeTrue();
});

it('updates extra received and available from net money without subtracting refunded amounts twice', function () {
    $script = <<<'JS'
    import assert from 'node:assert/strict';
    import { editExtraBalance } from './resources/js/utils/edit-extra-balance.js';
    assert.deepEqual(editExtraBalance(700,400,500,0),{extraReceived:0,extraAvailable:0});
    assert.deepEqual(editExtraBalance(700,200,500,0),{extraReceived:0,extraAvailable:0});
    assert.deepEqual(editExtraBalance(700,200,200,300),{extraReceived:300,extraAvailable:0});
    assert.deepEqual(editExtraBalance(900,400,500,0),{extraReceived:0,extraAvailable:0});
    assert.deepEqual(editExtraBalance(1000,400,500,0),{extraReceived:100,extraAvailable:100});
    assert.deepEqual(editExtraBalance(700,200,0,500),{extraReceived:500,extraAvailable:0});
    assert.deepEqual(editExtraBalance(700,200,0,0),{extraReceived:500,extraAvailable:500});
    JS;
    $process = new Process(['node', '--input-type=module', '-e', $script], base_path());
    $process->mustRun();
    expect($process->isSuccessful())->toBeTrue();
});
