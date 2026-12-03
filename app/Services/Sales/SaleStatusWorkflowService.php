<?php

namespace App\Services\Sales;

use App\Enums\SaleStatus;
use App\Models\Payment;
use App\Models\PrintedTicket;
use App\Models\PrintStatus;
use App\Models\Shipment;
use App\Models\ShipTicketSale;
use App\Models\VerifyTracker;
use App\Services\AuditLogService;
use App\Services\SteadfastService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SaleStatusWorkflowService
{
    public function markPaymentBftnReceived(int $paymentId, string $receivedAt): void
    {
        app(AuditLogService::class)->capture(Payment::findOrFail($paymentId), function (Payment $payment) use ($receivedAt): void {
            $this->performMarkPaymentBftnReceived($payment->id, $receivedAt);
        });
    }

    private function performMarkPaymentBftnReceived(int $paymentId, string $receivedAt): void
    {
        $payment = Payment::with('sale')->findOrFail($paymentId);

        if (! $payment->is_bftn) {
            abort(422, 'This payment is not marked as BFTN.');
        }

        $payment->update([
            'settlement_status' => 'received',
            'received_at' => $receivedAt,
        ]);

        $payment->sale->unsetRelation('payments');
    }

    public function recordTicketPrint(int $saleId): void
    {
        $printStatus = PrintStatus::firstOrNew(['sales_id' => $saleId]);
        $printStatus->total_printed_number = (int) $printStatus->total_printed_number + 1;
        $printStatus->save();
    }

    private const FULFILLMENT_STATUS_RANKS = [
        'pending' => 0,
        'payment-verified' => 10,
        'ticket-issued' => 20,
        'ticket-printed' => 30,
        'shipment_id_entered' => 40,
        'shipped' => 50,
    ];

    public function __construct(
        private readonly SteadfastService $steadfast,
        private readonly SaleGroupingService $saleGrouping,
    ) {}

    /**
     * @return array{success: bool, message: string, status?: int}
     */
    public function verify(int $id, string $status): array
    {
        if ($status === SaleStatus::TicketPrinted->value) {
            $dueSale = $this->groupedSales($id)
                ->first(fn (ShipTicketSale $sale): bool => (float) $sale->due_amount > 0);

            if ($dueSale !== null) {
                return [
                    'success' => false,
                    'message' => "Sale ID {$dueSale->id} has a due amount. Please clear it before printing the ticket.",
                    'status' => 422,
                ];
            }

            $this->markGroupedTickets($id, SaleStatus::TicketPrinted->value);

            return [
                'success' => true,
                'message' => 'Sales updated to ticket-printed successfully',
            ];
        }

        $sale = ShipTicketSale::findOrFail($id);

        if ($status === SaleStatus::CollectFromOffice->value) {
            if (! $sale->isOfficeCollection() || $sale->status !== SaleStatus::TicketPrinted->value) {
                return [
                    'success' => false,
                    'message' => 'This sale is not ready for office collection.',
                    'status' => 422,
                ];
            }

            return $this->markOfficeCollectionGroup($sale);
        }

        if ($status === SaleStatus::ShipmentIdEntered->value) {
            return $this->createShipmentAndMarkGroupedTickets($sale, $id);
        }

        if ($status === SaleStatus::Shipped->value) {
            $groupReadinessError = $this->groupReadinessError(
                $id,
                [SaleStatus::ShipmentIdEntered->value, SaleStatus::Shipped->value],
                'shipped'
            );

            if ($groupReadinessError !== null) {
                return [
                    'success' => false,
                    'message' => $groupReadinessError,
                    'status' => 422,
                ];
            }

            $this->markGroupedTickets($id, SaleStatus::Shipped->value);

            return [
                'success' => true,
                'message' => 'Sales updated to shipped successfully',
            ];
        }

        DB::transaction(function () use ($sale, $status, $id): void {
            $this->changeStatus($sale, $status);
            $this->track($status, $id);
        });

        return [
            'success' => true,
            'message' => 'Sale status updated successfully',
        ];
    }

    /**
     * @param  array<int, int>  $saleIds
     * @return array{success: bool, message: string, status?: int, updated_count?: int}
     */
    public function markShippedBulk(array $saleIds): array
    {
        return DB::transaction(function () use ($saleIds): array {
            $sales = ShipTicketSale::query()
                ->with(['printedTickets:id,sales_id,filename,group_by_id', 'shipment:id,ticket_id,shipment_id'])
                ->whereIn('id', $saleIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($sales->count() !== count($saleIds)) {
                return [
                    'success' => false,
                    'message' => 'One or more selected sales are no longer available.',
                    'status' => 422,
                ];
            }

            $ineligibleSales = $sales->filter(fn (ShipTicketSale $sale): bool => $sale->status !== SaleStatus::ShipmentIdEntered->value
                || $sale->printedTickets->isEmpty()
                || ! $sale->shipment
                || (! $sale->delivery_by_sundarban && blank($sale->shipment->shipment_id))
            );

            if ($ineligibleSales->isNotEmpty()) {
                return [
                    'success' => false,
                    'message' => 'Only parcel-created sales with a printed ticket and shipment ID can be marked as shipped. Ineligible sale IDs: '.$ineligibleSales->pluck('id')->implode(', '),
                    'status' => 422,
                ];
            }

            foreach ($sales as $sale) {
                $groupReadinessError = $this->groupReadinessError(
                    $sale->id,
                    [SaleStatus::ShipmentIdEntered->value, SaleStatus::Shipped->value],
                    'shipped'
                );

                if ($groupReadinessError !== null) {
                    return [
                        'success' => false,
                        'message' => $groupReadinessError,
                        'status' => 422,
                    ];
                }
            }

            foreach ($sales as $sale) {
                $this->markGroupedTickets($sale->id, SaleStatus::Shipped->value);
            }

            return [
                'success' => true,
                'message' => $sales->count().' selected sale(s) marked as shipped.',
                'updated_count' => $sales->count(),
            ];
        });
    }

    private function markGroupedTickets(int $groupId, string $status): void
    {
        $tickets = $this->groupedTickets($groupId);

        DB::transaction(function () use ($tickets, $status): void {
            $sales = ShipTicketSale::query()
                ->whereIn('id', $tickets->pluck('sales_id')->unique())
                ->lockForUpdate()
                ->get();
            $highestStatus = $status;
            $highestRank = self::FULFILLMENT_STATUS_RANKS[$status] ?? 0;

            foreach ($sales as $sale) {
                $saleRank = self::FULFILLMENT_STATUS_RANKS[$sale->status] ?? null;

                if ($saleRank === null) {
                    continue;
                }

                if ($saleRank > $highestRank) {
                    $highestRank = $saleRank;
                    $highestStatus = $sale->status;
                }
            }

            $sales->each(function (ShipTicketSale $sale) use ($highestStatus): void {
                if (! array_key_exists($sale->status, self::FULFILLMENT_STATUS_RANKS) || $sale->status === $highestStatus) {
                    return;
                }

                $this->changeStatus($sale, $highestStatus);
                $this->track($highestStatus, $sale->id);
            });

            if ($highestStatus === SaleStatus::ShipmentIdEntered->value) {
                $this->attachGroupToExistingShipment($sales->pluck('id')->all());
            }
        });
    }

    /**
     * @return array{success: bool, message: string, status?: int}
     */
    private function createShipmentAndMarkGroupedTickets(ShipTicketSale $sale, int $groupId): array
    {

        $tickets = $this->groupedTickets($groupId);
        $saleIds = $tickets->pluck('sales_id')->push($groupId)->unique();
        if ($tickets->isEmpty()) {
            return ['success' => false, 'message' => 'A printed ticket is required before creating a parcel.', 'status' => 422];
        }
        $groupSales = ShipTicketSale::query()
            ->whereIn('id', $saleIds)
            ->get(['id', 'status', 'collect_from_office', 'collect_from_coxsbazar', 'delivery_by_sundarban', 'whatsapp', 'whatsapp_username', 'address']);
        $groupReadinessError = $this->groupReadinessError(
            $groupId,
            [SaleStatus::TicketPrinted->value, SaleStatus::ShipmentIdEntered->value],
            'parcel'
        );

        if ($groupReadinessError !== null) {
            return [
                'success' => false,
                'message' => $groupReadinessError,
                'status' => 422,
            ];
        }

        $parcelGroupError = $this->saleGrouping->courierParcelGroupFailureMessage($groupSales);

        if ($parcelGroupError !== null) {
            return [
                'success' => false,
                'message' => $parcelGroupError,
                'status' => 422,
            ];
        }

        $saleIds = $saleIds->all();
        $consignmentId = Shipment::query()
            ->whereIn('ticket_id', $saleIds)
            ->whereNotNull('shipment_id')
            ->value('shipment_id');

        if (! $sale->delivery_by_sundarban) {
            $consignmentId ??= $this->createConsignment($sale);
        }

        if (! $consignmentId && ! $sale->delivery_by_sundarban) {
            return [
                'success' => false,
                'message' => 'Failed to create shipment',
                'status' => 500,
            ];
        }

        DB::transaction(function () use ($tickets, $consignmentId): void {
            $tickets->each(function (PrintedTicket $ticket) use ($consignmentId): void {
                $sale = ShipTicketSale::find($ticket->sales_id);

                if (! $sale) {
                    return;
                }

                Shipment::updateOrCreate(
                    ['ticket_id' => $sale->id],
                    ['shipment_id' => $consignmentId],
                );

                $this->changeStatus($sale, SaleStatus::ShipmentIdEntered->value);
                $this->track(SaleStatus::ShipmentIdEntered->value, $sale->id);
            });
        });

        return [
            'success' => true,
            'message' => 'Sales updated to shipment_id_entered successfully',
        ];
    }

    /**
     * @return array{success: bool, message: string, status?: int}
     */
    private function markOfficeCollectionGroup(ShipTicketSale $sale): array
    {
        $tickets = $this->groupedTickets($sale->id);
        $saleIds = $tickets->pluck('sales_id')->push($sale->id)->unique();
        $blockedSales = DB::transaction(function () use ($saleIds, $sale): ?array {
            $sales = ShipTicketSale::query()
                ->whereIn('id', $saleIds)
                ->lockForUpdate()
                ->get();

            $blockedSales = $sales->filter(fn (ShipTicketSale $groupSale): bool => ! $groupSale->isOfficeCollection()
                || (bool) $groupSale->collect_from_coxsbazar !== (bool) $sale->collect_from_coxsbazar
                || ! in_array($groupSale->status, [
                    SaleStatus::TicketPrinted->value,
                    SaleStatus::CollectFromOffice->value,
                ], true))->map(function (ShipTicketSale $groupSale): array {
                    return [
                        'id' => $groupSale->id,
                        'status' => SaleStatus::tryFrom((string) $groupSale->status)?->label() ?? (string) $groupSale->status,
                        'office_collection' => $groupSale->isOfficeCollection() ? 'Yes' : 'No',
                    ];
                })->values()->all();

            if ($blockedSales !== []) {
                return $blockedSales;
            }

            $sales->each(function (ShipTicketSale $groupSale): void {
                if ($groupSale->status === SaleStatus::CollectFromOffice->value) {
                    return;
                }

                $this->changeStatus($groupSale, SaleStatus::CollectFromOffice->value);
                $this->track(SaleStatus::CollectFromOffice->value, $groupSale->id);
            });

            return null;
        });

        if ($blockedSales !== null) {
            $details = collect($blockedSales)
                ->map(fn (array $blockedSale): string => "Sale ID {$blockedSale['id']} (Status: {$blockedSale['status']}, Collect from Office: {$blockedSale['office_collection']})")
                ->implode('; ');

            return [
                'success' => false,
                'message' => "The following sale(s) are not ready for office collection: {$details}.",
                'status' => 422,
            ];
        }

        return [
            'success' => true,
            'message' => 'Grouped sales marked as collected from office.',
        ];
    }

    private function createConsignment(ShipTicketSale $sale): ?string
    {

        $invoice = 'TICKET-1111'.$sale->id;

        try {
            $steadfastResult = $this->steadfast->createOrder([
                'invoice' => $invoice,
                'recipient_name' => $sale->customer_name,
                'recipient_phone' => $sale->customer_mobile,
                'recipient_address' => $sale->address ?? 'N/A',
                'cod_amount' => ($sale->due_amount ?? 0) + 100,
                'note' => 'Journey ticket booking ID: '.$sale->id,
                'delivery_type' => 0,
            ]);
        } catch (\Throwable $exception) {
            Log::error('Steadfast parcel creation failed', [
                'invoice' => $invoice,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        $resultItem = $steadfastResult['consignment'] ?? $steadfastResult['data'] ?? $steadfastResult;
        $itemStatus = strtolower((string) ($steadfastResult['status'] ?? ''));
        $consignmentId = is_array($resultItem) ? ($resultItem['consignment_id'] ?? null) : null;

        if ($itemStatus !== '' && ! in_array($itemStatus, ['success', '200'], true)) {
            Log::error('Steadfast rejected the parcel item', [
                'invoice' => $invoice,
                'item_status' => $itemStatus,
            ]);

            return null;
        }

        if (! $consignmentId) {
            Log::error('Failed to get consignment_id from Steadfast response', [
                'invoice' => $invoice,
                'response' => $steadfastResult,
            ]);
        }

        return $consignmentId;
    }

    private function groupedTickets(int $groupId)
    {
        return PrintedTicket::where('group_by_id', $groupId)
            ->latest()
            ->get()
            ->unique('sales_id')
            ->values();
    }

    private function groupedSales(int $groupId)
    {
        $saleIds = $this->groupedTickets($groupId)
            ->pluck('sales_id')
            ->push($groupId)
            ->unique();

        return ShipTicketSale::query()
            ->whereIn('id', $saleIds)
            ->get();
    }

    private function groupReadinessError(int $groupId, array $allowedStatuses, string $nextAction): ?string
    {
        $saleIds = $this->groupedTickets($groupId)
            ->pluck('sales_id')
            ->push($groupId)
            ->unique();
        $sales = ShipTicketSale::query()->with('shipment')
            ->whereIn('id', $saleIds)
            ->get(['id', 'status', 'collect_from_office', 'collect_from_coxsbazar', 'delivery_by_sundarban']);

        if ($sales->pluck('delivery_by_sundarban')->unique()->count() !== 1) {
            return 'Sales using different couriers cannot be shipped together.';
        }

        foreach ($sales as $sale) {
            if ($nextAction === 'shipped' && (! $sale->shipment || (! $sale->delivery_by_sundarban && blank($sale->shipment->shipment_id)))) {
                return "Sale ID {$sale->id} must have a parcel created before shipping.";
            }
            if ($sale->isOfficeCollection()) {
                return "Sale ID {$sale->id} is marked as Collect from Office. Please separate it before creating the parcel.";
            }

            if (in_array($sale->status, $allowedStatuses, true)) {
                continue;
            }

            $statusLabel = SaleStatus::tryFrom((string) $sale->status)?->label() ?? (string) $sale->status;
            $actionLabel = $nextAction === 'parcel' ? 'creating the parcel' : 'shipping the parcel';

            return "Sale ID {$sale->id} is currently {$statusLabel}. Please complete this sale before {$actionLabel}.";
        }

        return null;
    }

    private function attachGroupToExistingShipment(array $saleIds): void
    {
        if (ShipTicketSale::query()->whereIn('id', $saleIds)->where('delivery_by_sundarban', true)->exists()) {
            foreach ($saleIds as $saleId) {
                Shipment::firstOrCreate(['ticket_id' => $saleId], ['shipment_id' => null]);
            }

            return;
        }
        $shipmentId = Shipment::query()
            ->whereIn('ticket_id', $saleIds)
            ->value('shipment_id');

        if (! $shipmentId) {
            return;
        }

        foreach ($saleIds as $saleId) {
            Shipment::firstOrCreate([
                'ticket_id' => $saleId,
                'shipment_id' => $shipmentId,
            ]);
        }
    }

    private function changeStatus(ShipTicketSale $sale, string $status): void
    {
        $sale = $sale->newQuery()->lockForUpdate()->findOrFail($sale->id);
        $before = ['status' => $sale->status];
        $sale->update(['status' => $status]);
        app(AuditLogService::class)->record($sale, 'status_changed', $before, ['status' => $sale->status]);
    }

    private function track(string $status, int $saleId): void
    {
        VerifyTracker::create([
            'name' => $status,
            'ticket_id' => $saleId,
            'verified_by' => auth()->id(),
        ]);
    }
}
