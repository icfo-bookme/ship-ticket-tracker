<?php

namespace App\Services\Sales;

use App\Models\ShipTicketSale;
use App\Models\User;
use App\Services\Reports\SalesReportService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

class SaleSearchService
{
    public function __construct(private readonly SalesReportService $reports) {}

    public function search(User $user, string $mode, string $term): LengthAwarePaginator
    {
        $query = ShipTicketSale::query()->with([
            'ships', 'companies', 'payments', 'categories', 'refunds.customerPayments',
            'refunds.adjustments', 'refunds.companyErrorRefund', 'verifyby.verifiedByUser:id,name',
        ]);
        if (! $user->can('sales.status.all-sold')) {
            $statuses = array_filter(array_keys(config('sales.statuses')), fn (string $status): bool => $user->can('sales.status.'.$status));
            $query->whereIn('status', $statuses);
        }
        if ($mode === 'id') {
            $query->whereKey(ltrim($term, '#'));
        } else {
            $digits = preg_replace('/\D/', '', $term);
            if (strlen($digits) === 15 && str_starts_with($digits, '00880')) {
                $digits = '0'.substr($digits, 5);
            } elseif (strlen($digits) === 13 && str_starts_with($digits, '880')) {
                $digits = '0'.substr($digits, 3);
            }
            $needle = strlen($digits) === 11 && str_starts_with($digits, '01') ? substr($digits, 1) : $digits;
            $query->where(function (Builder $phones) use ($needle): void {
                foreach (['customer_mobile', 'whatsapp'] as $column) {
                    $normalized = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, ' ', ''), '-', ''), '+', ''), '(', ''), ')', ''), '.', '')";
                    $phones->orWhereRaw("{$normalized} LIKE ?", ['%'.$needle.'%']);
                }
            });
        }

        return $query->orderByDesc('id')->paginate(10)->withQueryString()->through(function (ShipTicketSale $sale) use ($user): array {
            $details = $this->reports->saleDetails($sale);
            $details['edit_url'] = $user->can('sales.edit-record', $sale) ? route('ship-ticket-sales.show', $sale) : null;

            return ['id' => $sale->id, 'customer_name' => $sale->customer_name, 'customer_mobile' => $sale->customer_mobile,
                'whatsapp' => $sale->whatsapp, 'ship_name' => $sale->ships?->name, 'journey_date' => $sale->journey_date,
                'return_date' => $sale->return_date, 'status' => $sale->status,
                'status_label' => config('sales.statuses.'.$sale->status, $sale->status), 'details' => $details];
        });
    }
}
