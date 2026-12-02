<?php

use App\Models\Company;
use App\Models\Ship;
use App\Models\ShipTicketSale;
use App\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::findOrCreate('Admin', 'web'));
    $ship = Ship::create(['name' => 'Search Ship', 'status' => 1]);
    $company = Company::create(['name' => 'Search Company', 'status' => 1]);
    $this->sale = ShipTicketSale::create([
        'customer_name' => 'Search Customer', 'customer_mobile' => '01712345678',
        'whatsapp' => '+880 1812-345678', 'ship_id' => $ship->id,
        'company_id' => $company->id, 'sales_source' => 'Direct',
        'status' => 'pending', 'total_payable' => 500, 'journey_date' => '2026-12-10', 'issued_date' => '2026-12-01',
    ]);
    $this->actingAs($this->admin);
});

it('searches exact sale ids and returns reusable details', function () {
    $this->getJson(route('sales.search', ['mode' => 'id', 'q' => '#'.$this->sale->id]))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->sale->id)
        ->assertJsonPath('data.0.details.edit_url', route('ship-ticket-sales.show', $this->sale));
    $this->getJson(route('sales.search', ['mode' => 'id', 'q' => $this->sale->id.'999']))
        ->assertOk()->assertJsonCount(0, 'data');
});

it('normalizes mobile and whatsapp searches', function (string $phone) {
    $this->getJson(route('sales.search', ['mode' => 'phone', 'q' => $phone]))
        ->assertOk()->assertJsonPath('data.0.id', $this->sale->id);
})->with(['01712345678', '+8801712345678', '008801712345678', '(017) 123-45678', '01812345678', '+8801812345678', '345678']);

it('paginates every status and excludes deleted sales', function () {
    foreach (range(1, 11) as $index) {
        $this->sale->replicate()->fill(['status' => $index % 2 ? 'refunded' : 'ticket-printed'])->save();
    }
    $deleted = $this->sale->replicate();
    $deleted->save();
    $deleted->delete();
    $params = ['mode' => 'phone', 'q' => '01712345678'];
    $this->getJson(route('sales.search', $params))->assertOk()->assertJsonPath('total', 12)->assertJsonCount(10, 'data');
    $this->getJson(route('sales.search', [...$params, 'page' => 2]))->assertOk()->assertJsonCount(2, 'data');
    $this->get(route('sales.search', $params))->assertOk()->assertSee('Sale search results')->assertSee('data-search-sale', false);
});

it('enforces search and status permissions and hides unauthorized edit links', function () {
    $user = User::factory()->create();
    $params = ['mode' => 'id', 'q' => $this->sale->id];
    $this->actingAs($user)->getJson(route('sales.search', $params))->assertForbidden();
    $user->givePermissionTo(collect(['sales.view', 'sales.search', 'sales.status.ticket-printed'])->map(fn ($name) => Permission::findOrCreate($name, 'web'))->all());
    $this->getJson(route('sales.search', $params))->assertOk()->assertJsonCount(0, 'data');
    $user->givePermissionTo(Permission::findOrCreate('sales.status.pending', 'web'));
    $this->getJson(route('sales.search', $params))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.details.edit_url', null);
    $this->sale->update(['status' => 'refunded']);
    $this->getJson(route('sales.search', $params))->assertOk()->assertJsonCount(0, 'data');
    $user->givePermissionTo(Permission::findOrCreate('sales.status.all-sold', 'web'));
    $this->getJson(route('sales.search', $params))->assertOk()->assertJsonCount(1, 'data');
});

it('rejects invalid search parameters', function (array $params) {
    $this->getJson(route('sales.search', $params))->assertUnprocessable();
})->with([
    [['mode' => 'id', 'q' => 'abc']], [['mode' => 'phone', 'q' => '12']],
    [['mode' => 'phone', 'q' => '%123']], [['mode' => 'name', 'q' => '123']],
    [['mode' => 'id', 'q' => '']], [['mode' => 'id', 'q' => '123', 'page' => -1]],
]);

it('renders one shared modal and the navbar search', function () {
    $response = $this->get(route('sales.search', ['mode' => 'id', 'q' => $this->sale->id]))->assertOk();
    expect(substr_count($response->getContent(), 'id="saleReportDetailModal"'))->toBe(1);
    $response->assertSee('id="globalSaleSearchInput"', false);
});

it('grants the search permission to existing managers through the migration', function () {
    $manager = Role::findOrCreate('Manager', 'web');
    $migration = require database_path('migrations/2026_12_02_104339_add_sales_search_permission.php');
    $migration->up();
    expect($manager->fresh()->hasPermissionTo('sales.search'))->toBeTrue();
    $migration->up();
    expect(Permission::query()->where('name', 'sales.search')->count())->toBe(1);
});

it('debounces dropdown requests escapes results and handles keyboard and failures', function () {
    $script = <<<'JS'
    import assert from 'node:assert/strict';
    import { initializeGlobalSaleSearch } from './resources/js/components/global-sale-search.js';
    const elements = new Map(), events = {};
    function element() {
        return { value: '', hidden: true, children: [], events: {}, attrs: {}, classList: { toggle() {} },
            addEventListener(name, fn) { this.events[name] = fn; }, setAttribute(k,v) { this.attrs[k]=v; },
            getAttribute(k) { return this.attrs[k]; }, removeAttribute(k) { delete this.attrs[k]; },
            replaceChildren() { this.children=[]; }, append(child) { this.children.push(child); }, focus() {}, contains() { return false; } };
    }
    for (const name of ['','Controls','Input','Mode','Panel','Options','Message','All','Toggle']) elements.set('globalSaleSearch'+name, element());
    for (const id of ['saleReportDetails','saleReportPaymentHistory','saleReportVerificationTimeline','saleDetailsEditLink']) elements.set(id, element());
    let opened=0;
    elements.set('saleReportDetailModal', { querySelector: () => ({}), _openModal() { opened++; } });
    globalThis.document = { getElementById: id => elements.get(id), querySelector: () => null,
        createElement: element, addEventListener: (name, fn) => { events[name]=fn; } };
    globalThis.window = { location: { origin: 'https://example.test' } };
    let scheduled, requests=0, pending=[];
    globalThis.setTimeout = fn => { scheduled=fn; return 1; };
    globalThis.clearTimeout = () => { scheduled=null; };
    globalThis.fetch = async () => { requests++; return new Promise(resolve => pending.push(resolve)); };
    const input=elements.get('globalSaleSearchInput'), mode=elements.get('globalSaleSearchMode');
    const form=elements.get('globalSaleSearchControls'), panel=elements.get('globalSaleSearchPanel');
    const options=elements.get('globalSaleSearchOptions'), all=elements.get('globalSaleSearchAll');
    form.action='https://example.test/sales/search'; mode.value='id';
    initializeGlobalSaleSearch();
    input.value='1'; input.events.input(); input.value='12'; input.events.input();
    assert.equal(requests,0);
    const first=scheduled(); assert.equal(requests,1);
    input.value='123'; input.events.input(); const second=scheduled();
    pending[1]({ok:true,json:async()=>({total:11,data:[{id:123,customer_name:'<script>',status_label:'Pending',details:{id:123,edit_url:'/edit'}}]})});
    await second;
    pending[0]({ok:true,json:async()=>({total:0,data:[]})}); await first;
    assert.equal(options.children.length,1); assert.ok(options.children[0].innerHTML.includes('&lt;script&gt;'));
    assert.equal(all.hidden,false); assert.ok(all.href.includes('q=123'));
    input.events.keydown({key:'ArrowDown',preventDefault(){}});
    form.events.submit({preventDefault(){}}); assert.equal(opened,1); assert.equal(panel.hidden,true);
    assert.equal(elements.get('saleDetailsEditLink').href,'/edit');
    mode.value='phone'; input.value='12'; mode.events.change(); assert.equal(scheduled,null);
    input.value='017'; input.events.input(); const failure=scheduled(); pending[2]({ok:false}); await failure;
    assert.ok(elements.get('globalSaleSearchMessage').textContent.includes('Could not search'));
    input.value=''; input.events.input(); assert.equal(panel.hidden,true);
    JS;
    $process = new Process(['node', '--input-type=module', '-e', $script], base_path());
    $process->mustRun();
    expect($process->isSuccessful())->toBeTrue();
});
