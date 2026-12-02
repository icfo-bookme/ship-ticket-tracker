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
    $old->forceFill(['updated_at' => '2026-12-01 08:00:00'])->save();
    $new = allSoldSale($this->package, $this->company, 'refunded', ['customer_name' => 'Match Customer']);
    $new->forceFill(['updated_at' => '2026-12-02 08:00:00'])->save();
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
        JS;
    $process = new Process(['node', '-e', $script], base_path());
    $process->mustRun();
    expect($process->isSuccessful())->toBeTrue();
});
