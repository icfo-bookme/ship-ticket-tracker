<?php

namespace App\Services\Refunds;

use App\Enums\RefundStatus;
use App\Enums\SaleStatus;
use App\Models\Refund;
use App\Models\ShipTicketSale;
use App\Services\AuditLogService;
use App\Services\Sales\SaleFinancialService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RefundService
{
    public function __construct(
        private readonly SaleFinancialService $saleFinancials,
        private readonly AuditLogService $auditLogs,
        private readonly RefundAvailabilityService $availability,
    ) {}

    public function create(array $data): Refund
    {
        return DB::transaction(function () use ($data): Refund {
            $refund = Refund::create(array_merge([
                'status' => RefundStatus::Requested->value,
                'refund_type' => 'partial',
            ], $data));
            $this->auditLogs->record($refund, 'created', newValues: $this->auditLogs->snapshot($refund));

            return $refund;
        });
    }

    public function fullRefund(array $saleIds): void
    {
        DB::transaction(function () use ($saleIds): void {
            foreach (array_unique($saleIds) as $id) {
                $sale = ShipTicketSale::query()
                    ->with('categories.package')
                    ->lockForUpdate()
                    ->find($id);

                if ($sale && $this->availability->ticketRefunds($sale)->isNotEmpty()) {
                    throw ValidationException::withMessages(['ids' => 'Sales with an existing ticket refund must use Partial Refund for remaining tickets.']);
                }

                if ($sale && ! in_array($sale->status, [SaleStatus::Pending->value, SaleStatus::Refunded->value], true)) {
                    $ticketSelections = $sale->categories->map(function ($category): array {
                        $unitAmount = (float) $category->unit_price;
                        $quantity = (int) $category->quantity;

                        return [
                            'category' => $category,
                            'quantity' => $quantity,
                            'unitAmount' => $unitAmount,
                            'categoryAmount' => round($unitAmount * $quantity, 2),
                        ];
                    })->all();
                    $ticketCount = array_sum(array_column($ticketSelections, 'quantity'));

                    if ($ticketCount === 0) {
                        throw ValidationException::withMessages([
                            'sale' => "Sale {$sale->id} has no ticket categories to refund.",
                        ]);
                    }

                    $grossAmount = round((float) $sale->ticket_value, 2);
                    $this->ensureRefundableAmount($sale, $ticketCount, $grossAmount);
                    $refundDiscountAmount = min(max((float) $sale->discount_amount, 0), $grossAmount);
                    $customerRefundAmount = $this->customerRefundAmount(
                        $grossAmount,
                        0,
                        $refundDiscountAmount,
                    );

                    $refund = Refund::create([
                        'sales_id' => $sale->id,
                        'refund_type' => 'bulk',
                        'status' => RefundStatus::Requested->value,
                        'refunded_number_of_tickets' => $ticketCount,
                        'refunded_amount' => $grossAmount,
                        'gross_refund_amount' => $grossAmount,
                        'refund_discount_amount' => $refundDiscountAmount,
                        'other_fee_deduction' => 0,
                        'customer_charge_percent' => 0,
                        'customer_charge_amount' => 0,
                        'partner_share_percent' => 0,
                        'partner_share_amount' => 0,
                        'company_retained_amount' => 0,
                        'customer_refund_amount' => $customerRefundAmount,
                        'requested_at' => now(),
                    ]);

                    $refund->tickets()->createMany(array_map(fn (array $selected): array => [
                        'category_id' => $selected['category']->id,
                        'category_name' => $selected['category']->package?->name,
                        'category_type' => $selected['category']->type,
                        'purchased_quantity' => $selected['quantity'],
                        'refunded_quantity' => $selected['quantity'],
                        'unit_amount' => $selected['unitAmount'],
                        'gross_amount' => $selected['categoryAmount'],
                    ], $ticketSelections));
                    $this->auditLogs->record($refund, 'created', newValues: $this->auditLogs->snapshot($refund));
                }
            }
        });
    }

    public function partialRefund(ShipTicketSale $sale, array $data): void
    {
        DB::transaction(function () use ($sale, $data): void {
            $sale = ShipTicketSale::query()->lockForUpdate()->findOrFail($sale->id);
            if (! $this->availability->canCreate($sale)) {
                throw ValidationException::withMessages(['ticket_selections' => 'No tickets are available for a new refund. Edit the open request, or check the previous refund breakdown.']);
            }
            $categories = $sale->categories()->with('package')->get()->keyBy('id');
            $grossAmount = 0;
            $ticketCount = 0;
            $selectedTickets = [];

            foreach ($data['ticket_selections'] as $selection) {
                $category = $categories->get((int) $selection['category_id']);

                if (! $category || (int) $selection['refunded_quantity'] > (int) $category->quantity) {
                    throw ValidationException::withMessages([
                        'ticket_selections' => 'Refund quantity cannot exceed the purchased quantity for that category.',
                    ]);
                }

                $quantity = (int) $selection['refunded_quantity'];
                if ($quantity < 1 || collect($selectedTickets)->contains(fn (array $selected): bool => $selected['category']->id === $category->id)) {
                    throw ValidationException::withMessages(['ticket_selections' => 'Select each category once with a positive quantity.']);
                }
                $unitAmount = (float) $category->unit_price;
                $categoryAmount = round($unitAmount * $quantity, 2);
                $grossAmount += $categoryAmount;
                $ticketCount += $quantity;
                $selectedTickets[] = compact('category', 'quantity', 'unitAmount', 'categoryAmount');
            }

            $refundDiscountAmount = $this->proportionalDiscount($sale, $grossAmount);
            $this->ensureRefundableCategories($sale, $selectedTickets, $grossAmount);

            $customerChargePercent = (float) $data['customer_charge_percent'];
            $partnerSharePercent = (float) $data['partner_share_percent'];

            if ($partnerSharePercent > $customerChargePercent && ! ($data['is_company_error'] ?? false)) {
                throw ValidationException::withMessages([
                    'partner_share_percent' => 'Partner share cannot exceed customer charge.',
                ]);
            }
            $customerChargeAmount = round($grossAmount * $customerChargePercent / 100, 2);
            $partnerShareAmount = round($grossAmount * $partnerSharePercent / 100, 2);
            $customerRefundAmount = $this->customerRefundAmount(
                $grossAmount,
                $customerChargeAmount,
                $refundDiscountAmount,
            );

            $refund = Refund::create([
                'sales_id' => $sale->id,
                'refund_type' => 'partial',
                'status' => RefundStatus::Requested->value,
                'refunded_number_of_tickets' => $ticketCount,
                'refunded_amount' => $grossAmount,
                'gross_refund_amount' => $grossAmount,
                'customer_charge_percent' => $customerChargePercent,
                'customer_charge_amount' => $customerChargeAmount,
                'partner_share_percent' => $partnerSharePercent,
                'partner_share_amount' => $partnerShareAmount,
                'refund_discount_amount' => $refundDiscountAmount,
                'other_fee_deduction' => 0,
                'customer_refund_amount' => $customerRefundAmount,
                'company_retained_amount' => round(max($customerChargeAmount - $partnerShareAmount, 0), 2),
                'requested_at' => now(),
                'remark' => $data['remark'] ?? null,
            ]);
            $refund->tickets()->createMany(array_map(fn (array $selected): array => [
                'category_id' => $selected['category']->id,
                'category_name' => $selected['category']->package?->name,
                'category_type' => $selected['category']->type,
                'purchased_quantity' => $selected['category']->quantity,
                'refunded_quantity' => $selected['quantity'],
                'unit_amount' => $selected['unitAmount'],
                'gross_amount' => $selected['categoryAmount'],
            ], $selectedTickets));
            $this->saveCompanyError($refund, $data);
            $this->auditLogs->record($refund, 'created', newValues: $this->auditLogs->snapshot($refund));
        });
    }

    public function refundCustomer(Refund $refund, array $data): void
    {
        $this->auditLogs->capture($refund, function (Refund $locked) use ($data): void {
            $this->performRefundCustomer($locked, $data);
        });
    }

    private function performRefundCustomer(Refund $refund, array $data): void
    {
        if (in_array($refund->status, [RefundStatus::Completed->value, RefundStatus::Cancelled->value], true)) {
            throw ValidationException::withMessages(['status' => 'This refund has already been completed or cancelled.']);
        }

        DB::transaction(function () use ($refund, $data): void {
            $refund = Refund::query()->lockForUpdate()->findOrFail($refund->id);

            if (in_array($refund->status, [RefundStatus::Completed->value, RefundStatus::Cancelled->value], true)) {
                throw ValidationException::withMessages(['status' => 'This refund has already been completed or cancelled.']);
            }

            $sale = ShipTicketSale::query()->lockForUpdate()->findOrFail($refund->sales_id);
            $currentSummary = $this->saleFinancials->currentSummary($sale);
            $customerRefundAmount = (float) $refund->customer_refund_amount;
            if ($customerRefundAmount < 0) {
                throw ValidationException::withMessages([
                    'customer_refund_amount' => 'This refund has a negative calculated amount and must be corrected before completion.',
                ]);
            }

            $dueAmount = $currentSummary['due_amount'];
            $dueAdjustment = $refund->adjustment_started_at ? 0 : min($dueAmount, max($customerRefundAmount, 0));
            $adjustedAmount = (float) $refund->adjustments()->sum('received_amount');
            $alreadyPaid = (float) $refund->customerPayments()->where('status', 'paid')->sum('amount');
            $payableRefundAmount = round(max($customerRefundAmount - $dueAdjustment - $adjustedAmount - $alreadyPaid, 0), 2);

            if ($dueAdjustment > 0) {
                $refund->update([
                    'customer_refund_amount' => $payableRefundAmount,
                    'due_adjusted_amount' => $dueAdjustment,
                ]);
            } elseif (! $refund->adjustment_started_at) {
                $refund->update(['due_adjusted_amount' => 0]);
            }

            if ($payableRefundAmount > 0) {
                $refund->customerPayments()->create([
                    'amount' => $payableRefundAmount,
                    'payment_method' => $data['payment_method'] ?? null,
                    'transaction_id' => $data['transaction_id'] ?? null,
                    'payment_proof' => $data['payment_proof'] ?? null,
                    'paid_at' => now(),
                    'status' => 'paid',
                    'remark' => $data['remark'] ?? null,
                ]);
            }
            $refund->update(['status' => RefundStatus::Completed->value, 'customer_refunded_at' => now()]);
        });
    }

    private function proportionalDiscount(ShipTicketSale $sale, float $grossAmount, ?int $ignoredRefundId = null): float
    {
        $TicketValue = (float) $sale->ticket_value;
        $discount = min(max((float) $sale->discount_amount, 0), $TicketValue);

        $balances = $this->availability->balances($sale, $ignoredRefundId);
        $proportional = $TicketValue > 0 ? round($discount * ($grossAmount / $TicketValue), 2) : 0;

        return min($grossAmount, $balances['refund_discount_available'],
            $grossAmount >= $balances['refund_gross_remaining'] ? $balances['refund_discount_available'] : $proportional);
    }

    private function customerRefundAmount(
        float $grossAmount,
        float $customerChargeAmount,
        float $refundDiscountAmount,
    ): float {
        $customerRefundAmount = round(
            $grossAmount - $customerChargeAmount - $refundDiscountAmount,
            2,
        );

        if ($customerRefundAmount < 0) {
            throw ValidationException::withMessages([
                'customer_charge_percent' => 'Refund deductions cannot exceed the gross refund amount.',
            ]);
        }

        return $customerRefundAmount;
    }

    public function approve(Refund $refund, string $portalRefundDate): void
    {
        $this->auditLogs->capture($refund, function (Refund $locked) use ($portalRefundDate): void {
            $this->performApprove($locked, $portalRefundDate);
        }, 'status_changed');
    }

    private function performApprove(Refund $refund, string $portalRefundDate): void
    {
        if ($refund->status !== RefundStatus::Requested->value) {
            throw ValidationException::withMessages([
                'status' => 'Only requested refunds can be approved.',
            ]);
        }

        $refund->update([
            'status' => RefundStatus::PartnerApproved->value,
            'partner_received_at' => now(),
            'portal_refund_date' => $portalRefundDate,
        ]);
    }

    public function addPaymentDetails(Refund $refund, string $details): void
    {
        $this->auditLogs->capture($refund, function (Refund $locked) use ($details): void {
            $this->performAddPaymentDetails($locked, $details);
        });
    }

    private function performAddPaymentDetails(Refund $refund, string $details): void
    {
        if (! in_array($refund->status, [RefundStatus::PartnerApproved->value, RefundStatus::PaymentDetailsAdded->value], true)
            || $refund->customer_refunded_at !== null) {
            throw ValidationException::withMessages([
                'status' => 'Payment details can only be changed before the customer refund is completed.',
            ]);
        }

        $refund->update([
            'refund_payment_details' => $details,
            'status' => RefundStatus::PaymentDetailsAdded->value,
        ]);
    }

    public function update(Refund $refund, ShipTicketSale $sale, array $data): void
    {
        $this->auditLogs->capture($refund, function (Refund $locked) use ($sale, $data): void {
            $this->performUpdate($locked, $sale, $data);
        });
    }

    private function performUpdate(Refund $refund, ShipTicketSale $sale, array $data): void
    {
        $this->ensureNotAdjusted($refund);
        if (in_array($refund->status, [RefundStatus::Completed->value, RefundStatus::Cancelled->value], true)) {
            throw ValidationException::withMessages(['status' => 'This refund request can no longer be edited.']);
        }

        DB::transaction(function () use ($refund, $sale, $data): void {
            $sale = ShipTicketSale::query()->lockForUpdate()->findOrFail($sale->id);
            $categories = $sale->categories()->with('package')->get()->keyBy('id');
            $grossAmount = 0;
            $ticketCount = 0;
            $selectedTickets = [];

            foreach ($data['ticket_selections'] as $selection) {
                $category = $categories->get((int) $selection['category_id']);
                $quantity = (int) $selection['refunded_quantity'];

                if (! $category || $quantity < 1 || $quantity > (int) $category->quantity
                    || collect($selectedTickets)->contains(fn (array $selected): bool => $selected['category']->id === $category->id)) {
                    throw ValidationException::withMessages([
                        'ticket_selections' => 'Refund quantity cannot exceed the purchased quantity for that category.',
                    ]);
                }

                $unitAmount = (float) $category->unit_price;
                $categoryAmount = round($unitAmount * $quantity, 2);
                $grossAmount += $categoryAmount;
                $ticketCount += $quantity;
                $selectedTickets[] = compact('category', 'quantity', 'unitAmount', 'categoryAmount');
            }

            $refundDiscountAmount = $this->proportionalDiscount($sale, $grossAmount, $refund->id);
            $this->ensureRefundableCategories($sale, $selectedTickets, $grossAmount, $refund->id);
            $customerChargePercent = (float) $data['customer_charge_percent'];
            $partnerSharePercent = (float) $data['partner_share_percent'];

            if ($partnerSharePercent > $customerChargePercent && ! ($data['is_company_error'] ?? false)) {
                throw ValidationException::withMessages([
                    'partner_share_percent' => 'Partner share cannot exceed customer charge.',
                ]);
            }
            $customerChargeAmount = round($grossAmount * $customerChargePercent / 100, 2);
            $partnerShareAmount = round($grossAmount * $partnerSharePercent / 100, 2);
            $customerRefundAmount = $this->customerRefundAmount(
                $grossAmount,
                $customerChargeAmount,
                $refundDiscountAmount,
            );

            $refund->update([
                'refunded_number_of_tickets' => $ticketCount,
                'refunded_amount' => $grossAmount,
                'gross_refund_amount' => $grossAmount,
                'customer_charge_percent' => $customerChargePercent,
                'customer_charge_amount' => $customerChargeAmount,
                'partner_share_percent' => $partnerSharePercent,
                'partner_share_amount' => $partnerShareAmount,
                'refund_discount_amount' => $refundDiscountAmount,
                'other_fee_deduction' => 0,
                'customer_refund_amount' => $customerRefundAmount,
                'company_retained_amount' => round(max($customerChargeAmount - $partnerShareAmount, 0), 2),
                'remark' => $data['remark'] ?? null,
            ]);
            $refund->tickets()->delete();
            $refund->tickets()->createMany(array_map(fn (array $selected): array => [
                'category_id' => $selected['category']->id,
                'category_name' => $selected['category']->package?->name,
                'category_type' => $selected['category']->type,
                'purchased_quantity' => $selected['category']->quantity,
                'refunded_quantity' => $selected['quantity'],
                'unit_amount' => $selected['unitAmount'],
                'gross_amount' => $selected['categoryAmount'],
            ], $selectedTickets));
            $this->saveCompanyError($refund, $data);
        });
    }

    public function cancel(Refund $refund): void
    {
        $this->auditLogs->capture($refund, function (Refund $locked): void {
            $this->performCancel($locked);
        }, 'status_changed');
    }

    private function performCancel(Refund $refund): void
    {
        $this->ensureNotAdjusted($refund);
        if (in_array($refund->status, [RefundStatus::Completed->value, RefundStatus::Cancelled->value], true)) {
            throw ValidationException::withMessages(['status' => 'This refund request cannot be cancelled.']);
        }

        $refund->companyErrorRefund()->delete();
        $refund->update(['status' => RefundStatus::Cancelled->value]);
    }

    public function delete(Refund $refund): void
    {
        $this->auditLogs->capture($refund, function (Refund $locked): ?bool {
            $this->ensureNotAdjusted($locked);

            $locked->companyErrorRefund()->delete();

            return $locked->delete();
        }, 'deleted');
    }

    /** @param array<string, mixed> $data */
    private function saveCompanyError(Refund $refund, array $data): void
    {
        if (! ($data['is_company_error'] ?? false)) {
            $refund->companyErrorRefund()->delete();

            return;
        }

        $lossType = $data['company_loss_type'];
        $lossPercent = $lossType === 'partner_share'
            ? (float) $refund->partner_share_percent
            : (float) $data['company_loss_percent'];
        $lossAmount = $lossType === 'partner_share'
            ? (float) $refund->partner_share_amount
            : round((float) $refund->gross_refund_amount * $lossPercent / 100, 2);
        $uncoveredPartnerShare = round(max((float) $refund->partner_share_amount - (float) $refund->customer_charge_amount, 0), 2);

        if ($lossAmount < $uncoveredPartnerShare) {
            throw ValidationException::withMessages([
                'company_loss_percent' => 'Company loss must cover the partner share not covered by the customer charge.',
            ]);
        }

        $existing = $refund->companyErrorRefund()->first();
        $refund->companyErrorRefund()->updateOrCreate([], [
            'loss_type' => $lossType,
            'loss_percent' => $lossPercent,
            'loss_amount' => $lossAmount,
            'reason' => $data['company_error_reason'],
            'created_by' => $existing ? $existing->created_by : auth()->id(),
        ]);
    }

    private function ensureNotAdjusted(Refund $refund): void
    {
        if ($refund->adjustment_started_at || $refund->adjustments()->exists()) {
            throw ValidationException::withMessages(['refund' => 'This refund is linked to a new sale and cannot be edited, cancelled or deleted.']);
        }
    }

    private function ensureRefundableAmount(
        ShipTicketSale $sale,
        int $tickets,
        float $amount,
        ?int $ignoredRefundId = null,
    ): void {
        $refunds = $sale->refunds()
            ->whereNotIn('status', [RefundStatus::Cancelled->value])
            ->where('refund_type', '!=', 'extra_payment')
            ->when($ignoredRefundId, fn ($query) => $query->where('id', '!=', $ignoredRefundId))
            ->get();
        $refundedTickets = (int) $refunds->sum('refunded_number_of_tickets');
        $refundedAmount = (float) $refunds->sum('gross_refund_amount');

        if ($refundedTickets + $tickets > (int) $sale->ticket_count) {
            throw ValidationException::withMessages([
                'refunded_number_of_tickets' => 'Refunded tickets cannot exceed the sale ticket count.',
            ]);
        }

        if ($refundedAmount + $amount > (float) $sale->ticket_value) {
            throw ValidationException::withMessages([
                'refunded_amount' => 'Refunded amount cannot exceed the total ticket price.',
            ]);
        }

    }

    private function ensureRefundableCategories(ShipTicketSale $sale, array $selectedTickets, float $amount, ?int $ignoredRefundId = null): void
    {
        if (! $this->availability->hasReliableBreakdown($sale, $ignoredRefundId)) {
            throw ValidationException::withMessages(['ticket_selections' => 'Previous ticket refund breakdown is incomplete. Correct it before requesting more tickets.']);
        }
        $refunds = $sale->refunds()
            ->whereNotIn('status', [RefundStatus::Cancelled->value])
            ->where('refund_type', '!=', 'extra_payment')
            ->when($ignoredRefundId, fn ($query) => $query->where('id', '!=', $ignoredRefundId))
            ->with('tickets')
            ->get();
        $refundedAmount = (float) $refunds->sum('gross_refund_amount');

        if ((int) $refunds->sum('refunded_number_of_tickets') + array_sum(array_column($selectedTickets, 'quantity')) > (int) $sale->ticket_count) {
            throw ValidationException::withMessages(['ticket_selections' => 'Refunded tickets cannot exceed the sale ticket count.']);
        }

        foreach ($selectedTickets as $selected) {
            $alreadyRefunded = (int) $refunds
                ->flatMap->tickets
                ->where('category_id', $selected['category']->id)
                ->sum('refunded_quantity');

            if ($alreadyRefunded + $selected['quantity'] > (int) $selected['category']->quantity) {
                throw ValidationException::withMessages([
                    'ticket_selections' => 'A category refund cannot exceed its remaining ticket quantity.',
                ]);
            }
        }

        if ($refundedAmount + $amount > (float) $sale->ticket_value) {
            throw ValidationException::withMessages([
                'refunded_amount' => 'Refunded amount cannot exceed the total ticket price.',
            ]);
        }
    }
}
