<?php

namespace App\Services\Reports;

use App\Enums\RefundStatus;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\RefundCustomerPayment;
use App\Services\Sales\SaleFinancialService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class RefundReportService
{
    public function __construct(private readonly SaleFinancialService $saleFinancials) {}

    /** @return array<string, mixed> */
    public function dataTable(Request $request, bool $allRefunds = false): array
    {
        $query = $this->filteredQuery($request, $allRefunds);
        $recordsTotal = (clone $query)->count();

        $this->applySearch($query, (string) $request->input('search.value', ''));
        $recordsFiltered = (clone $query)->count();
        $totals = $allRefunds ? [] : $this->totals(clone $query);

        $refunds = $query->with([
            'sale.ships',
            'sale.companies',
            'sale.payments',
            'sale.categories',
            'sale.refunds',
            'tickets',
            'customerPayments',
            'adjustments',
            'companyErrorRefund',
        ])
            ->orderByDesc('requested_at')
            ->orderByDesc('id')
            ->skip(max((int) $request->input('start', 0), 0))
            ->take(min(max((int) $request->input('length', 10), 1), 100))
            ->get();

        return [
            'draw' => $request->input('draw', 1),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $refunds->map(function (Refund $refund) use ($allRefunds): array {
                $row = $this->formatRefund($refund);
                if ($allRefunds) {
                    $row['status'] = $refund->status;
                    $row['return_date'] = $refund->sale?->return_date;
                    $row['refunded_at'] = $refund->customer_refunded_at?->toDateTimeString();
                    if ($refund->status === RefundStatus::Cancelled->value) {
                        $row['settlement_label'] = 'Cancelled';
                        $row['remaining_refund_amount'] = '0.00';
                    }
                }

                return $row;
            }),
            'totals' => $totals,
        ];
    }

    private function filteredQuery(Request $request, bool $allRefunds = false): Builder
    {
        return Refund::query()
            ->when($request->boolean('company_error_only'), fn (Builder $query): Builder => $query->whereHas('companyErrorRefund'))
            ->when(! $allRefunds, function (Builder $query): void {
                $query->whereNotNull('requested_at')->where('status', '!=', RefundStatus::Cancelled->value)
                    ->where(function (Builder $settled): void {
                        $settled->where('status', RefundStatus::Completed->value)
                            ->orWhereNotNull('customer_refunded_at')->orWhereNotNull('adjustment_started_at');
                    });
            })
            ->when($allRefunds && $request->filled('status'), fn (Builder $query) => $query->where('status', $request->input('status')))
            ->when($allRefunds && $request->filled('portal_from'), fn (Builder $query) => $query->whereDate('portal_refund_date', '>=', $request->input('portal_from')))
            ->when($allRefunds && $request->filled('portal_to'), fn (Builder $query) => $query->whereDate('portal_refund_date', '<=', $request->input('portal_to')))
            ->when($request->filled('refund_type') && $request->input('refund_type') !== 'all', fn (Builder $query) => $query
                ->where('refund_type', $request->input('refund_type')))
            ->when($request->filled('ship_id'), fn (Builder $query) => $query->whereHas('sale', fn (Builder $sale) => $sale
                ->where('ship_id', $request->input('ship_id'))))
            ->when($request->filled('company_id'), fn (Builder $query) => $query->whereHas('sale', fn (Builder $sale) => $sale
                ->where('company_id', $request->input('company_id'))))
            ->when($request->filled('requested_from'), fn (Builder $query) => $query
                ->whereDate('refunds.requested_at', '>=', $request->input('requested_from')))
            ->when($request->filled('requested_to'), fn (Builder $query) => $query
                ->whereDate('refunds.requested_at', '<=', $request->input('requested_to')))
            ->when($request->filled('partner_received_from'), fn (Builder $query) => $query
                ->whereDate('refunds.partner_received_at', '>=', $request->input('partner_received_from')))
            ->when($request->filled('partner_received_to'), fn (Builder $query) => $query
                ->whereDate('refunds.partner_received_at', '<=', $request->input('partner_received_to')))
            ->when($request->filled('refunded_from'), fn (Builder $query) => $query
                ->whereRaw('DATE(COALESCE(refunds.customer_refunded_at, refunds.updated_at)) >= ?', [$request->input('refunded_from')]))
            ->when($request->filled('refunded_to'), fn (Builder $query) => $query
                ->whereRaw('DATE(COALESCE(refunds.customer_refunded_at, refunds.updated_at)) <= ?', [$request->input('refunded_to')]))
            ->when($request->filled('departure_from'), fn (Builder $query) => $query->whereHas('sale', fn (Builder $sale) => $sale
                ->whereDate('journey_date', '>=', $request->input('departure_from'))))
            ->when($request->filled('departure_to'), fn (Builder $query) => $query->whereHas('sale', fn (Builder $sale) => $sale
                ->whereDate('journey_date', '<=', $request->input('departure_to'))))
            ->when($request->filled('return_from'), fn (Builder $query) => $query->whereHas('sale', fn (Builder $sale) => $sale
                ->whereDate('return_date', '>=', $request->input('return_from'))))
            ->when($request->filled('return_to'), fn (Builder $query) => $query->whereHas('sale', fn (Builder $sale) => $sale
                ->whereDate('return_date', '<=', $request->input('return_to'))));
    }

    private function applySearch(Builder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $query->where(function (Builder $query) use ($search): void {
            $query->where('refunds.id', 'like', "%{$search}%")
                ->orWhere('sales_id', 'like', "%{$search}%")
                ->orWhere('refund_type', 'like', "%{$search}%")
                ->orWhere('status', 'like', "%{$search}%")
                ->orWhere('refund_payment_details', 'like', "%{$search}%")
                ->orWhereHas('sale', fn (Builder $sale) => $sale
                    ->where('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_mobile', 'like', "%{$search}%"))
                ->orWhereHas('tickets', fn (Builder $tickets) => $tickets
                    ->where('category_name', 'like', "%{$search}%"));
        });
    }

    /** @return array<string, string|int> */
    private function totals(Builder $query): array
    {
        $settledQuery = clone $query;
        $partnerOutflow = Refund::partnerOutflowSql();
        $summary = (clone $settledQuery)->selectRaw("
            COALESCE(SUM(CASE WHEN refund_type != 'extra_payment' THEN {$partnerOutflow} ELSE 0 END), 0) AS partner_outflow_amount,
            COUNT(*) AS refunded_count,
            COALESCE(SUM(gross_refund_amount), 0) AS refund_amount,
            COALESCE(SUM(CASE WHEN refund_type != ? THEN refund_discount_amount ELSE 0 END), 0) AS discount_amount,
            COALESCE(SUM(due_adjusted_amount), 0) AS due_adjusted_amount,
            COALESCE(SUM(CASE WHEN refund_type != ? THEN partner_share_amount ELSE 0 END), 0) AS partner_share_amount,
            COALESCE(SUM(CASE WHEN refund_type != ? THEN company_retained_amount ELSE 0 END), 0) AS company_retained_amount
        ", [
            'extra_payment',
            'extra_payment',
            'extra_payment',
        ])->first();

        $paidCustomerRefund = RefundCustomerPayment::query()
            ->where('status', 'paid')
            ->whereIn('refund_id', (clone $settledQuery)->select('refunds.id'))
            ->whereHas('refund', fn (Builder $refund): Builder => $refund->where('refund_type', '!=', 'extra_payment'))
            ->sum('amount');
        $extraPaymentRefundPaid = $this->extraPaymentRefundPaid(clone $settledQuery);
        $refundAdjusted = (float) Payment::query()->whereIn('refund_id', (clone $settledQuery)->select('refunds.id'))->sum('received_amount');
        $customerBalance = (float) (clone $settledQuery)->sum('customer_refund_amount');
        $allCustomerPaid = (float) RefundCustomerPayment::query()->where('status', 'paid')
            ->whereIn('refund_id', (clone $settledQuery)->select('refunds.id'))->sum('amount');

        return [
            'refunded_count' => (int) $summary->refunded_count,
            'refund_adjusted_amount' => number_format($refundAdjusted, 2, '.', ''),
            'remaining_refund_amount' => number_format(max($customerBalance - $refundAdjusted - $allCustomerPaid, 0), 2, '.', ''),
            'refund_amount' => number_format((float) $summary->refund_amount, 2, '.', ''),
            'discount_amount' => number_format((float) $summary->discount_amount, 2, '.', ''),
            'due_adjusted_amount' => number_format((float) $summary->due_adjusted_amount, 2, '.', ''),
            'partner_share_amount' => number_format((float) $summary->partner_share_amount, 2, '.', ''),
            'company_retained_amount' => number_format((float) $summary->company_retained_amount, 2, '.', ''),
            'customer_refund_paid' => number_format((float) $paidCustomerRefund, 2, '.', ''),
            'extra_payment_refund_paid' => number_format($extraPaymentRefundPaid, 2, '.', ''),
            'refund_outflow_amount' => number_format(
                (float) $paidCustomerRefund
                    + (float) $summary->partner_outflow_amount
                    + $extraPaymentRefundPaid,
                2,
                '.',
                ''
            ),
        ];
    }

    private function extraPaymentRefundPaid(Builder $activeQuery): float
    {
        $extraRefunds = (clone $activeQuery)->where('refund_type', 'extra_payment');
        $paidPayments = RefundCustomerPayment::query()
            ->where('status', 'paid')
            ->whereIn('refund_id', (clone $extraRefunds)->select('refunds.id'));

        return (float) (clone $paidPayments)->sum('amount');
    }

    /** @return array<string, mixed> */
    private function formatRefund(Refund $refund): array
    {
        $sale = $refund->sale;
        $isCompleted = $refund->status === RefundStatus::Completed->value || $refund->customer_refunded_at !== null || $refund->adjustment_started_at !== null;
        $isCancelled = $refund->status === RefundStatus::Cancelled->value;
        $customerRefundAmount = (float) $refund->customer_refund_amount
            + ($isCompleted ? (float) $refund->due_adjusted_amount : 0);
        $currentDue = $sale ? $this->saleFinancials->currentSummary($sale)['due_amount'] : 0;
        $dueAdjustedAmount = $isCompleted
            ? (float) $refund->due_adjusted_amount
            : ($isCancelled ? 0 : min(max($currentDue, 0), max($customerRefundAmount, 0)));
        $finalCustomerRefund = $isCompleted
            ? (float) $refund->customer_refund_amount
            : ($isCancelled ? 0 : max($customerRefundAmount - $dueAdjustedAmount, 0));

        $customerRefundPaid = (float) $refund->customerPayments
            ->where('status', 'paid')
            ->sum('amount');

        return [
            'company_error' => $refund->companyErrorRefund?->only(['loss_type', 'loss_percent', 'loss_amount', 'reason']),
            'id' => $refund->id,
            'sales_id' => $refund->sales_id,
            'customer_name' => $sale?->customer_name ?? 'N/A',
            'customer_mobile' => $sale?->customer_mobile ?? 'N/A',
            'ship_name' => $sale?->ships?->name ?? 'N/A',
            'company_name' => $sale?->companies?->name ?? 'N/A',
            'journey_date' => $sale?->journey_date,
            'requested_at' => $refund->requested_at?->toDateTimeString(),
            'portal_refund_date' => $refund->portal_refund_date?->toDateString(),
            'refunded_at' => ($refund->customer_refunded_at ?? $refund->updated_at)?->toDateTimeString(),
            'refund_type' => $refund->refund_type,
            'status' => $refund->customer_refunded_at !== null ? RefundStatus::Completed->value : $refund->status,
            'settlement_label' => $refund->settlementSummary()['settlement_label'],
            'refunded_number_of_tickets' => (int) $refund->refunded_number_of_tickets,
            'gross_refund_amount' => number_format((float) $refund->gross_refund_amount, 2, '.', ''),
            'refund_discount_amount' => number_format((float) $refund->refund_discount_amount, 2, '.', ''),
            'customer_charge_amount' => number_format((float) $refund->customer_charge_amount, 2, '.', ''),
            'partner_share_amount' => number_format((float) $refund->partner_share_amount, 2, '.', ''),
            'company_retained_amount' => number_format((float) $refund->company_retained_amount, 2, '.', ''),
            'due_adjusted_amount' => number_format($dueAdjustedAmount, 2, '.', ''),
            'customer_refund_amount' => number_format($customerRefundAmount, 2, '.', ''),
            'final_customer_refund' => number_format($finalCustomerRefund, 2, '.', ''),
            'customer_refund_paid' => number_format($customerRefundPaid, 2, '.', ''),
            'refund_adjusted_amount' => number_format((float) $refund->adjustments->sum('received_amount'), 2, '.', ''),
            'remaining_refund_amount' => number_format(max($finalCustomerRefund - $customerRefundPaid - (float) $refund->adjustments->sum('received_amount'), 0), 2, '.', ''),
            'adjustments' => $refund->adjustments->map(fn (Payment $payment): array => [
                'sale_id' => $payment->sales_id,
                'amount' => $payment->received_amount,
                'adjusted_at' => $payment->created_at?->toDateTimeString(),
            ])->values(),
            'refund_payment_details' => $refund->refund_payment_details,
            'remark' => $refund->remark,
            'tickets' => $refund->tickets->map(fn ($ticket): array => [
                'category_name' => $ticket->category_name,
                'category_type' => $ticket->category_type,
                'purchased_quantity' => $ticket->purchased_quantity,
                'refunded_quantity' => $ticket->refunded_quantity,
                'unit_amount' => number_format((float) $ticket->unit_amount, 2, '.', ''),
                'gross_amount' => number_format((float) $ticket->gross_amount, 2, '.', ''),
            ])->values(),
            'customer_payments' => $refund->customerPayments->map(fn ($payment): array => [
                'amount' => number_format((float) $payment->amount, 2, '.', ''),
                'payment_method' => $payment->payment_method,
                'transaction_id' => $payment->transaction_id,
                'paid_at' => $payment->paid_at?->toDateTimeString(),
                'status' => $payment->status,
            ])->values(),
        ];
    }
}
