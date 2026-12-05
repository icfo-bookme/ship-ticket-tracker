<?php

namespace App\Services\Sales;

use App\Models\Category;
use App\Models\RefundTicket;
use App\Models\ShipTicketSale;
use App\Services\Refunds\RefundAvailabilityService;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class TicketIssueQuantityService
{
    public function __construct(private readonly RefundAvailabilityService $availability) {}

    /** @return Collection<int, array<string, int|string>> */
    public function quantities(ShipTicketSale $sale): Collection
    {
        $refunds = $this->availability->ticketRefunds($sale);
        $completed = $refunds->where('status', 'completed')->flatMap->tickets;
        $pending = $refunds->where('status', '!=', 'completed')->flatMap->tickets;

        return $sale->categories->mapWithKeys(function (Category $category) use ($completed, $pending): array {
            $refunded = (int) $completed->where('category_id', $category->id)->where('category_type', $category->type)->sum('refunded_quantity');
            $reserved = (int) $pending->where('category_id', $category->id)->where('category_type', $category->type)->sum('refunded_quantity');
            $remaining = max((int) $category->quantity - $refunded, 0);

            return [$category->id => ['package_id' => (int) $category->package_id, 'type' => $category->type,
                'purchased' => (int) $category->quantity, 'refunded' => $refunded, 'pending' => $reserved,
                'remaining' => $remaining, 'issuable' => max($remaining - $reserved, 0)]];
        });
    }

    public function reliable(ShipTicketSale $sale): bool
    {
        if (! $this->availability->hasReliableBreakdown($sale)) {
            return false;
        }

        return $this->availability->ticketRefunds($sale)->flatMap->tickets->every(function (RefundTicket $ticket) use ($sale): bool {
            $category = $sale->categories->firstWhere('id', $ticket->category_id);

            return $category && $category->type === $ticket->category_type;
        });
    }

    public function validateIssue(ShipTicketSale $sale, array $data): void
    {
        if (! $this->reliable($sale)) {
            throw ValidationException::withMessages(['ticket_quantities' => 'Refund category references need review before issuing tickets.']);
        }

        $quantities = $this->quantities($sale);
        if ($this->availability->ticketRefunds($sale)->isNotEmpty() && $quantities->sum('issuable') === 0) {
            throw ValidationException::withMessages(['ticket_quantities' => 'No tickets remain available to issue.']);
        }

        $submitted = 0;
        foreach (['departure', 'return'] as $type) {
            $available = $quantities->where('type', $type)->groupBy('package_id')->map(fn (Collection $rows): int => (int) $rows->sum('issuable'));
            foreach ($data[$type.'_quantity'] ?? [] as $packageId => $quantity) {
                if (! $available->has($packageId) || ! is_numeric($quantity) || (int) $quantity != $quantity || $quantity < 0 || $quantity > $available->get($packageId)) {
                    throw ValidationException::withMessages([$type.'_quantity.'.$packageId => 'Issue quantity cannot exceed the tickets available after completed and pending refunds.']);
                }
                $submitted += (int) $quantity;
            }
        }
        if ((array_key_exists('departure_quantity', $data) || array_key_exists('return_quantity', $data)) && $submitted === 0) {
            throw ValidationException::withMessages(['ticket_quantities' => 'Select at least one available ticket to issue.']);
        }
        if ($quantities->sum('pending') > 0 && ! array_key_exists('departure_quantity', $data) && ! array_key_exists('return_quantity', $data)) {
            throw ValidationException::withMessages(['ticket_quantities' => 'Confirm the available ticket quantities while a refund is pending.']);
        }
    }
}
