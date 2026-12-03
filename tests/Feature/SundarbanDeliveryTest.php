<?php

use App\Models\Company;
use App\Models\PrintedTicket;
use App\Models\SalesSource;
use App\Models\Ship;
use App\Models\ShipPackage;
use App\Models\ShipTicketSale;
use App\Models\User;
use App\Services\Sales\SaleGroupingService;
use App\Services\Sales\SalesDataTableService;
use App\Services\Sales\SaleStatusWorkflowService;
use App\Services\SteadfastService;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('Admin', 'web'));
    $this->actingAs($user);
    $ship = Ship::create(['name' => 'Courier Ship', 'status' => 1]);
    $company = Company::create(['name' => 'Courier Company', 'status' => 1]);
    $source = SalesSource::create(['name' => 'Direct', 'is_active' => true]);
    $package = ShipPackage::create(['ship_id' => $ship->id, 'name' => 'Deck', 'price' => 500]);
    $this->payload = ['customer_name' => 'Courier Customer', 'customer_mobile' => '01712345678', 'whatsapp' => '01712345678',
        'email' => null, 'nid' => null, 'date_of_birth' => null, 'return_date' => null, 'remark1' => null, 'remark2' => null,
        'ship_id' => $ship->id, 'company_id' => $company->id, 'sales_source_id' => $source->id, 'sales_source' => 'Direct',
        'collect_from_office' => 0, 'collect_from_coxsbazar' => 0, 'address' => 'Dhaka', 'issued_date' => '2026-12-03',
        'journey_date' => '2026-12-10', 'status' => 'pending', 'sold_by' => (string) $user->id, 'total_payable' => 500, 'other_fee' => 0, 'discount_amount' => 0,
        'ticket_categories' => ['departure' => [['package_id' => $package->id, 'quantity' => 1]]],
        'payment_methods' => [['method' => 'Cash', 'amount' => 500]]];
    $this->sale = ShipTicketSale::create([...$this->payload, 'status' => 'ticket-printed', 'delivery_by_sundarban' => true]);
    $this->sale->categories()->create(['package_id' => $package->id, 'quantity' => 1, 'unit_price' => 500, 'type' => 'departure']);
    PrintedTicket::create(['sales_id' => $this->sale->id, 'group_by_id' => $this->sale->id, 'filename' => 'courier.pdf']);
});

it('creates Sundarban parcels without Steadfast and ships only after parcel creation', function () {
    $api = Mockery::mock(SteadfastService::class);
    $api->shouldNotReceive('createOrder');
    $workflow = new SaleStatusWorkflowService($api, app(SaleGroupingService::class));
    expect($workflow->verify($this->sale->id, 'shipped')['success'])->toBeFalse();
    expect($workflow->verify($this->sale->id, 'shipment_id_entered')['success'])->toBeTrue()
        ->and($this->sale->fresh()->shipment)->not->toBeNull()
        ->and($this->sale->fresh()->shipment->shipment_id)->toBeNull();
    expect($workflow->verify($this->sale->id, 'shipment_id_entered')['success'])->toBeTrue();
    expect($workflow->markShippedBulk([$this->sale->id])['success'])->toBeTrue()
        ->and($this->sale->fresh()->status)->toBe('shipped');
});

it('selects Sundarban parcels for bulk shipping and prints courier labels', function () {
    $this->sale->update(['status' => 'shipment_id_entered']);
    expect(app(SalesDataTableService::class)->eligibleShippedSaleIds(new Request)['sale_ids'])->toBe([]);
    $this->sale->shipment()->create(['shipment_id' => null]);
    expect(app(SalesDataTableService::class)->eligibleShippedSaleIds(new Request)['sale_ids'])->toBe([$this->sale->id]);
    $this->post(route('sales.bulk-shipment-labels'), ['sale_ids' => [$this->sale->id]])->assertOk()->assertSee('Delivery by Sundarban');
});

it('keeps Steadfast booking and consignment ids for unchecked sales', function () {
    $this->sale->update(['delivery_by_sundarban' => false]);
    $api = Mockery::mock(SteadfastService::class);
    $api->shouldReceive('createOrder')->once()->andReturn(['status' => 200, 'consignment' => ['consignment_id' => 'STEAD-123']]);
    $workflow = new SaleStatusWorkflowService($api, app(SaleGroupingService::class));
    expect($workflow->verify($this->sale->id, 'shipment_id_entered')['success'])->toBeTrue()
        ->and($this->sale->fresh()->shipment->shipment_id)->toBe('STEAD-123');
});

it('rejects mixed courier groups and parcel creation for office collection', function () {
    $other = ShipTicketSale::create([...$this->payload, 'status' => 'ticket-printed']);
    $grouping = app(SaleGroupingService::class);
    expect($grouping->canJoinGroup($other, $this->sale->id))->toBeFalse()
        ->and($grouping->courierParcelGroupFailureMessage(collect([$this->sale, $other->fresh()])))->not->toBeNull();
    $this->sale->update(['collect_from_coxsbazar' => true]);
    $workflow = new SaleStatusWorkflowService(Mockery::mock(SteadfastService::class), $grouping);
    expect($workflow->verify($this->sale->id, 'shipment_id_entered')['success'])->toBeFalse();
});

it('stores checkbox defaults and validates offices and addresses', function () {
    $this->post('/ship-ticket-sales', [...$this->payload, 'delivery_by_sundarban' => 1])->assertSessionHasNoErrors();
    expect(ShipTicketSale::query()->latest('id')->first()->delivery_by_sundarban)->toBeTrue();
    $this->post('/ship-ticket-sales', $this->payload)->assertSessionHasNoErrors();
    expect(ShipTicketSale::query()->latest('id')->first()->delivery_by_sundarban)->toBeFalse();
    $this->post('/ship-ticket-sales', [...$this->payload, 'delivery_by_sundarban' => 1, 'collect_from_office' => 1])->assertSessionHasErrors('delivery_by_sundarban');
    $this->post('/ship-ticket-sales', [...$this->payload, 'delivery_by_sundarban' => 1, 'address' => ''])->assertSessionHasErrors('address');
});

it('locks courier changes after creating parcels on the backend', function () {
    $this->sale->shipment()->create(['shipment_id' => null]);
    $this->put('/ship-ticket-sales/'.$this->sale->id, [...$this->payload, 'status' => 'ticket-printed', 'delivery_by_sundarban' => 0])->assertSessionHasErrors('delivery_by_sundarban');
    expect($this->sale->fresh()->delivery_by_sundarban)->toBeTrue();
});

it('allows courier changes before parcels and shows the saved checkbox and delivery details', function () {
    $this->put('/ship-ticket-sales/'.$this->sale->id, [...$this->payload, 'status' => 'ticket-printed', 'delivery_by_sundarban' => 0])->assertSessionHasNoErrors()->assertSessionHas('success');
    expect($this->sale->fresh()->delivery_by_sundarban)->toBeFalse();
    $this->put('/ship-ticket-sales/'.$this->sale->id, [...$this->payload, 'status' => 'ticket-printed', 'delivery_by_sundarban' => 1])->assertSessionHasNoErrors();
    expect($this->sale->fresh()->delivery_by_sundarban)->toBeTrue();
    $this->get('/ship-ticket-sales/'.$this->sale->id)->assertOk()->assertSee('Delivery by Sundarban Courier');
    $this->getJson(route('sales.search', ['mode' => 'id', 'q' => $this->sale->id]))->assertOk()
        ->assertJsonPath('data.0.details.delivery_method', 'Delivery by Sundarban');
});

it('ships all members of a Sundarban group and rejects mixed couriers even for legacy groups', function () {
    $other = ShipTicketSale::create([...$this->payload, 'status' => 'ticket-printed', 'delivery_by_sundarban' => true]);
    PrintedTicket::create(['sales_id' => $other->id, 'group_by_id' => $this->sale->id, 'filename' => 'second.pdf']);
    $api = Mockery::mock(SteadfastService::class);
    $api->shouldNotReceive('createOrder');
    $workflow = new SaleStatusWorkflowService($api, app(SaleGroupingService::class));
    $other->update(['delivery_by_sundarban' => false]);
    expect($workflow->verify($this->sale->id, 'shipment_id_entered')['success'])->toBeFalse();
    $other->update(['delivery_by_sundarban' => true]);
    expect($workflow->verify($this->sale->id, 'shipment_id_entered')['success'])->toBeTrue()
        ->and($other->fresh()->shipment)->not->toBeNull();
    expect($workflow->verify($this->sale->id, 'shipped')['success'])->toBeTrue()->and($other->fresh()->status)->toBe('shipped');
});

it('renders Sundarban shipment labels and only selects parcel created sales in the browser', function () {
    $script = <<<'JS'
    const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
    const source=fs.readFileSync('resources/js/pages/sale-status.js','utf8');
    const customerSource=source.slice(source.indexOf('function renderCustomerName('),source.indexOf('function showCopiedMessage('));
    const customer=vm.runInNewContext(customerSource+'; renderCustomerName;',{copyCell:value=>String(value),escapeHtml:value=>String(value)});
    assert.ok(customer('Customer','display',{delivery_by_sundarban:true}).includes('Delivery by Sundarban Courier'));
    assert.ok(customer('Customer','display',{delivery_by_sundarban:true}).includes('bg-red-600 text-white'));
    assert.ok(customer('Customer','display',{collect_from_office:true}).includes('bg-amber-100'));
    assert.ok(customer('Customer','display',{collect_from_office:true}).includes('Collect from Office'));
    assert.ok(customer('Customer','display',{collect_from_coxsbazar:true}).includes('Bazar office'));
    assert.equal(customer('Customer','display',{}),'Customer');
    assert.equal(customer('Customer','export',{delivery_by_sundarban:true}),'Customer');
    const config={status:'shipment_id_entered',shipmentIdEnteredStatus:'shipment_id_entered',shippedStatus:'shipped',statusLabels:{},allSoldView:false};
    const helpers={config,escapeHtml:value=>String(value).replaceAll('<','&lt;'),copyCell(){},renderCustomerName(){},renderJourney(){},renderCreatedAt(){}};
    const definition=source.slice(source.indexOf('const columns = ['),source.indexOf('const createdRow ='));
    const columns=vm.runInNewContext(definition+'; columns;',helpers);
    const renderer=columns.find(column=>column.data==='shipment.shipment_id').render;
    assert.ok(renderer(null,'display',{delivery_by_sundarban:true}).includes('Delivery by Sundarban'));
    assert.equal(renderer(null,'export',{delivery_by_sundarban:true}),'Delivery by Sundarban');
    assert.ok(renderer('123','display',{}).includes('123'));
    const eligibility=source.slice(source.indexOf('function isEligibleForBulkShipping('),source.indexOf('function updateBulkShippedSelection('));
    const eligible=vm.runInNewContext(eligibility+'; isEligibleForBulkShipping;',{config});
    const sale={status:'shipment_id_entered',printed_tickets:[{}],delivery_by_sundarban:true};
    assert.equal(eligible(sale),false);assert.equal(eligible({...sale,shipment:{shipment_id:null}}),true);
    assert.equal(eligible({...sale,delivery_by_sundarban:false,shipment:{shipment_id:null}}),false);
    JS;
    $process = new Process(['node', '-e', $script], base_path());
    $process->mustRun();
    expect($process->isSuccessful())->toBeTrue();
});
