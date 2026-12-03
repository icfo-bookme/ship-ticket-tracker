<?php

namespace App\Services\Sales;

use App\Enums\RefundStatus;
use App\Models\ShipTicketSale;
use App\Services\Finance\ExtraPaymentService;

class SaleBalanceService
{
    public function __construct(private readonly ExtraPaymentService $extraPayments) {}

    public function dueAmount(ShipTicketSale $sale): float
    {
        $sale->loadMissing(['payments', 'refunds.customerPayments', 'refunds.adjustments']);
        $payments = (float) $sale->payments->reject(fn ($payment): bool => $payment->is_bftn && $payment->settlement_status !== 'received')->sum('received_amount');
        $pending = (float) $sale->payments->where('is_bftn', true)->where('settlement_status', 'pending')->sum('received_amount');
        $dueAdjusted = (float) $sale->refunds->filter(fn ($refund): bool => $refund->status === RefundStatus::Completed->value
            || $refund->customer_refunded_at !== null || $refund->adjustment_started_at !== null)->sum('due_adjusted_amount');

        return round(max((float) $sale->total_payable - $payments - $pending - $dueAdjusted
            + $this->extraPayments->summary($sale)['extra_refunded_amount'], 0), 2);
    }

    public static function dueAmountSql(): string
    {
        $paid = '(SELECT COALESCE(SUM(amount), 0) FROM refund_customer_payments WHERE refund_customer_payments.refund_id = refunds.id AND refund_customer_payments.status = "paid")';
        $transferred = '(SELECT COALESCE(SUM(received_amount), 0) FROM payments WHERE payments.refund_id = refunds.id)';
        $outflow = "(SELECT COALESCE(SUM(CASE WHEN ({$paid} + {$transferred}) = 0 AND (refunds.status = \"completed\" OR refunds.customer_refunded_at IS NOT NULL) AND refunds.adjustment_started_at IS NULL THEN refunds.customer_refund_amount ELSE {$paid} + {$transferred} END), 0) FROM refunds WHERE refunds.sales_id = ship_ticket_sales.id AND refunds.refund_type = \"extra_payment\" AND refunds.status != \"cancelled\")";
        $received = '(SELECT COALESCE(SUM(CASE WHEN payments.is_bftn = 0 OR payments.settlement_status = "received" THEN payments.received_amount ELSE 0 END), 0) FROM payments WHERE payments.sales_id = ship_ticket_sales.id)';
        $pending = '(SELECT COALESCE(SUM(received_amount), 0) FROM payments WHERE payments.sales_id = ship_ticket_sales.id AND payments.is_bftn = 1 AND payments.settlement_status = "pending")';
        $adjusted = '(SELECT COALESCE(SUM(due_adjusted_amount), 0) FROM refunds WHERE refunds.sales_id = ship_ticket_sales.id AND (refunds.status = "completed" OR refunds.customer_refunded_at IS NOT NULL OR refunds.adjustment_started_at IS NOT NULL))';
        $due = "COALESCE(ship_ticket_sales.total_payable, 0) - {$received} - {$pending} - {$adjusted} + {$outflow}";

        return "CASE WHEN {$due} > 0 THEN {$due} ELSE 0 END";
    }
}
