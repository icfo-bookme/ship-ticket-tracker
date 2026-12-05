<?php

use App\Models\Category;
use App\Models\Refund;
use App\Models\Ship;
use App\Models\ShipPackage;
use App\Models\ShipTicketSale;
use App\Models\User;
use App\Services\Sales\ShipTicketSaleService;
use App\Services\Sales\TicketIssueQuantityService;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('Admin', 'web'));
    $this->actingAs($user);
    $ship = Ship::create(['name' => 'Issue Refund Ship']);
    $this->package = ShipPackage::create(['ship_id' => $ship->id, 'name' => 'Deck', 'price' => 200, 'round_trip_price' => 350]);
    $this->sale = ShipTicketSale::create(['customer_name' => 'Refunded Customer', 'customer_mobile' => '01712345678',
        'whatsapp' => '01712345678', 'ship_id' => $ship->id, 'status' => 'payment-verified',
        'issued_date' => '2026-12-01', 'total_payable' => 2400]);
    $this->departure = $this->sale->categories()->create(['package_id' => $this->package->id, 'type' => 'departure', 'quantity' => 10, 'unit_price' => 200]);
    $this->returning = $this->sale->categories()->create(['package_id' => $this->package->id, 'type' => 'return', 'quantity' => 2, 'unit_price' => 200]);
});

function issueRefund(ShipTicketSale $sale, Category $category, int $quantity, string $status = 'completed', string $type = 'partial'): Refund
{
    $refund = $sale->refunds()->create(['status' => $status, 'refund_type' => $type,
        'refunded_number_of_tickets' => $quantity, 'refunded_amount' => $quantity * 200]);
    $refund->tickets()->create(['category_id' => $category->id, 'category_name' => 'Deck', 'category_type' => $category->type,
        'purchased_quantity' => $category->quantity, 'refunded_quantity' => $quantity, 'unit_amount' => 200, 'gross_amount' => $quantity * 200]);

    return $refund;
}

it('subtracts cumulative completed refunds from only the matching direction without changing purchased data', function () {
    issueRefund($this->sale, $this->departure, 2);
    issueRefund($this->sale, $this->departure, 4);
    issueRefund($this->sale, $this->departure, 2, 'cancelled');
    issueRefund($this->sale, $this->departure, 1, 'completed', 'extra_payment');
    $response = $this->get(route('ship-ticket-issue.show', $this->sale))->assertOk();
    $response->assertSee('id="departure_quantity_'.$this->package->id.'" value="10" readonly', false)
        ->assertSee('id="return_quantity_'.$this->package->id.'" value="2" readonly', false)
        ->assertSee('name="departure_quantity['.$this->package->id.']" value="4"', false)
        ->assertSee('Purchased: 10')->assertSee('Refunded: 6')->assertSee('Remaining: 4');
    $this->put(route('ship-ticket-issue.update', $this->sale), ['departure_quantity' => [$this->package->id => 4],
        'return_quantity' => [$this->package->id => 2], 'additional_pdf' => ['remaining.pdf']])->assertSessionHasNoErrors();
    expect($this->departure->fresh()->quantity)->toBe(10)->and($this->returning->fresh()->quantity)->toBe(2)
        ->and((float) $this->sale->fresh()->total_payable)->toBe(2400.0)
        ->and($this->sale->printedTickets()->count())->toBe(1);
});

it('disables fully refunded packages and does not allow reissuing all refunded tickets', function () {
    issueRefund($this->sale, $this->departure, 10);
    issueRefund($this->sale, $this->returning, 2);
    $this->get(route('ship-ticket-issue.show', $this->sale))->assertOk()->assertSee('Fully Refunded')
        ->assertSee('name="departure_quantity['.$this->package->id.']" value="0" disabled', false);
    $this->put(route('ship-ticket-issue.update', $this->sale), ['additional_pdf' => ['invalid.pdf']])->assertSessionHasErrors('ticket_quantities');
    expect($this->sale->printedTickets()->count())->toBe(0);
});

it('validates pending reservations and rejects tampered quantities in HTTP and direct service calls', function () {
    issueRefund($this->sale, $this->departure, 6);
    issueRefund($this->sale, $this->departure, 2, 'requested');
    $summary = app(TicketIssueQuantityService::class)->quantities($this->sale->fresh());
    expect($summary[$this->departure->id]['remaining'])->toBe(4)->and($summary[$this->departure->id]['issuable'])->toBe(2);
    $this->get(route('ship-ticket-issue.show', $this->sale))->assertOk()->assertSee('Pending: 2')
        ->assertSee('Available to issue:')->assertSee('tabular-nums">2</span>', false);
    $this->put(route('ship-ticket-issue.update', $this->sale), ['departure_quantity' => [$this->package->id => 4]])->assertSessionHasErrors('departure_quantity.'.$this->package->id);
    $this->put(route('ship-ticket-issue.update', $this->sale), ['additional_pdf' => ['invalid.pdf']])->assertSessionHasErrors('ticket_quantities');
    expect(fn () => app(ShipTicketSaleService::class)->updateIssue($this->sale, ['return_quantity' => [$this->package->id => 3]]))->toThrow(ValidationException::class);
    $this->put(route('ship-ticket-issue.update', $this->sale), ['departure_quantity' => [$this->package->id => -1]])->assertSessionHasErrors('departure_quantity.'.$this->package->id);
    $this->put(route('ship-ticket-issue.update', $this->sale), ['departure_quantity' => [999999 => 1]])->assertSessionHasErrors('departure_quantity.999999');
    expect($this->sale->printedTickets()->count())->toBe(0);
});

it('blocks broken historical references rather than guessing category matches', function () {
    $refund = issueRefund($this->sale, $this->departure, 6);
    $refund->tickets()->update(['category_id' => null]);
    $this->get(route('ship-ticket-issue.show', $this->sale))->assertOk()->assertSee('Refund category references need review');
    $this->put(route('ship-ticket-issue.update', $this->sale), ['additional_pdf' => ['invalid.pdf']])->assertSessionHasErrors('ticket_quantities');
    expect($this->departure->fresh()->quantity)->toBe(10);
});

it('reserves tickets from request until settlement or cancellation', function (string $status, int $pending, int $refunded, int $issuable) {
    issueRefund($this->sale, $this->departure, 6, $status);

    $response = $this->get(route('ship-ticket-issue.show', $this->sale))->assertOk();
    $summary = $response->viewData('refundSummary')->firstWhere('type', 'Departure');
    expect($summary['pending'])->toBe($pending)
        ->and($summary['refunded'])->toBe($refunded)
        ->and($summary['remaining'])->toBe($issuable);
    $response->assertSee('id="departure_quantity_'.$this->package->id.'" value="10" readonly', false)
        ->assertSee('name="departure_quantity['.$this->package->id.']" value="'.$issuable.'"', false);
})->with([
    ['requested', 6, 0, 4],
    ['partner_approved', 6, 0, 4],
    ['payment_details_added', 6, 0, 4],
    ['completed', 0, 6, 4],
    ['cancelled', 0, 0, 10],
]);
