<?php

namespace App\Http\Controllers;

use App\Enums\SaleStatus;
use App\Http\Requests\Sales\BulkMarkShippedRequest;
use App\Http\Requests\Sales\BulkPrintShipmentLabelsRequest;
use App\Http\Requests\Sales\CheckDuplicateTicketRequest;
use App\Http\Requests\Sales\FilterShipTicketSalesRequest;
use App\Http\Requests\Sales\MarkBftnReceivedRequest;
use App\Http\Requests\Sales\SearchRefundAdjustmentsRequest;
use App\Http\Requests\Sales\SelectShippedSalesRequest;
use App\Http\Requests\Sales\StorePublicShipTicketSaleRequest;
use App\Http\Requests\Sales\StoreShipTicketSaleRequest;
use App\Http\Requests\Sales\UpdateShipTicketSaleRequest;
use App\Http\Requests\UpdateTicketIssueRequest;
use App\Models\Company;
use App\Models\SalesSource;
use App\Models\Ship;
use App\Models\ShipTicketSale;
use App\Services\Refunds\RefundAdjustmentService;
use App\Services\Sales\GoogleDriveTicketService;
use App\Services\Sales\SaleDetailService;
use App\Services\Sales\SalesDataTableService;
use App\Services\Sales\SaleStatusWorkflowService;
use App\Services\Sales\ShipTicketSaleService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ShipTicketSaleController extends Controller
{
    public function __construct(
        private readonly ShipTicketSaleService $shipTicketSales,
        private readonly SalesDataTableService $salesDataTable,
        private readonly SaleStatusWorkflowService $statusWorkflow,
        private readonly SaleDetailService $saleDetails,
        private readonly GoogleDriveTicketService $googleDriveTickets,
    ) {}

    public function index()
    {
        $ships = Ship::all();
        $companies = Company::all();

        return view('ship_ticket_sales.index', compact('ships', 'companies'))
            ->with('status', SaleStatus::Pending->value);
    }

    public function pendingCS(FilterShipTicketSalesRequest $request, $status)
    {
        return $this->salesDataTable->response($request, $status);
    }

    public function deletedIndex(): View
    {
        return view('ship_ticket_sales.deleted');
    }

    public function deletedData(Request $request): JsonResponse
    {
        return $this->salesDataTable->deletedResponse($request);
    }

    public function showPendingSales($status)
    {
        $ships = Ship::all();
        $companies = Company::all();

        return view('ship_ticket_sales.index', compact('status', 'ships', 'companies'));
    }

    public function create()
    {
        $ships = Ship::all();
        $companies = Company::all();
        $salesSources = SalesSource::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('ship_ticket_sales.create', compact('ships', 'companies', 'salesSources'));
    }

    public function refundableAdjustments(SearchRefundAdjustmentsRequest $request, RefundAdjustmentService $adjustments): JsonResponse
    {
        return response()->json(['data' => $adjustments->search($request->validated())]);
    }

    public function bookingForm(Request $request)
    {
        $form = $request->query('form');

        $ships = Ship::all();
        $companies = Company::all();

        return view('welcome', compact('ships', 'companies', 'form'));
    }

    public function store(StoreShipTicketSaleRequest $request)
    {
        $this->shipTicketSales->create($request->validated(), $request->all());

        return redirect()->route('ship-ticket-sales.create')
            ->with('success', 'Journey ticket saved!.');
    }

    public function publicStore(StorePublicShipTicketSaleRequest $request)
    {
        $this->shipTicketSales->createPublic($request->validated(), $request->all());

        return redirect()
            ->route('publicForm.success')
            ->with('success', 'Journey ticket saved successfully! Your booking is confirmed.');
    }

    public function success()
    {
        $hotels = DB::connection('bookme')
            ->table('hotels')
            ->leftJoin('rooms', 'rooms.hotel_id', '=', 'hotels.id')
            ->select(
                'hotels.id',
                'hotels.name',
                'hotels.star_rating',
                'hotels.street_address',
                'hotels.city',
                'hotels.main_photo',
                DB::raw('MIN(rooms.price) as price')
            )
            ->where('hotels.is_active', 1)
            ->where('hotels.destination_id', 702)
            ->groupBy(
                'hotels.id',
                'hotels.name',
                'hotels.star_rating',
                'hotels.street_address',
                'hotels.city',
                'hotels.main_photo',
            )
            ->orderBy('price', 'asc')
            ->get();

        return view('success', compact('hotels'));
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        $sale = ShipTicketSale::with([
            'ships.packages',
            'categories.package',
            'companies',
            'seller:id,name',
            'coPassengers',
            'payments',
            'shipment',
            'printedTickets',
            'refunds.tickets',
            'verifyby.verifiedByUser:id,name',
        ])->findOrFail($id);
        $context = $this->saleDetails->editContext($sale);

        return view('ship_ticket_sales.edit', [
            'sale' => $sale,
            'ships' => Ship::all(),
            'companies' => Company::all(),
            ...$context,
        ]);
    }

    public function ticketsIssueShow($id)
    {
        $sale = ShipTicketSale::with([
            'ships.packages',
            'categories.package',
            'companies',
            'seller:id,name',
            'coPassengers',
            'payments',
            'shipment',
            'printedTickets',
            'refunds.tickets',
            'verifyby.verifiedByUser:id,name',
        ])->findOrFail($id);

        $context = $this->saleDetails->ticketIssueContext($sale, (int) auth()->id());

        return view('ship_ticket_sales.ticket_issue', [
            'sale' => $sale,
            'ships' => Ship::all(),
            'companies' => Company::all(),
            ...$context,
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateShipTicketSaleRequest $request, $id)
    {
        try {
            $this->shipTicketSales->update(
                ShipTicketSale::findOrFail($id),
                $request->validated(),
                $request->all()
            );

            return redirect()->back()
                ->with('success', 'Ship ticket sale updated successfully!');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to update ship ticket sale: '.$e->getMessage())
                ->withInput();
        }
    }

    public function updateIssue(UpdateTicketIssueRequest $request, $id)
    {
        try {
            $sale = ShipTicketSale::findOrFail($id);
            $nextSale = $this->saleDetails->nextSaleFor($sale);
            $this->shipTicketSales->updateIssue($sale, $request->validated());

            return redirect()
                ->route('ship-ticket-issue.show', $nextSale?->id ?? $sale->id)
                ->with('success', $nextSale
                    ? 'Ticket PDF saved. Ready for the next sale.'
                    : 'Ticket PDF details saved successfully.');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return back()->with('error', 'Failed to update ship ticket sale: '.$e->getMessage())
                ->withInput();
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, $id)
    {
        try {
            $this->shipTicketSales->delete((int) $id);

            // Return success response
            return response()->json(['success' => true, 'message' => 'Sale deleted successfully']);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            // Handle the error if any, e.g., sale not found
            return response()->json(['success' => false, 'message' => 'Sale not found'], 404);
        }
    }

    public function restore(int $id)
    {
        $sale = $this->shipTicketSales->restore($id);

        return response()->json([
            'success' => true,
            'message' => 'Sale restored successfully.',
            'data' => ['id' => $sale->id],
        ]);
    }

    public function checkDuplicate(CheckDuplicateTicketRequest $request)
    {
        return response()->json($this->shipTicketSales->duplicateMessage(
            $request->customer_mobile,
            $request->journey_date
        ));
    }

    public function verify(Request $request, $id, $status)
    {
        $result = $this->statusWorkflow->verify((int) $id, $status);

        return response()->json(
            ['success' => $result['success'], 'message' => $result['message']],
            $result['status'] ?? 200
        );
    }

    public function bulkMarkShipped(BulkMarkShippedRequest $request): JsonResponse
    {
        $result = $this->statusWorkflow->markShippedBulk($request->validated('sale_ids'));

        return response()->json($result, $result['status'] ?? 200);
    }

    public function bulkPrintShipmentLabels(BulkPrintShipmentLabelsRequest $request): View
    {
        $saleIds = $request->validated('sale_ids');
        $sales = ShipTicketSale::query()
            ->with('shipment')
            ->whereIn('id', $saleIds)
            ->where('status', SaleStatus::ShipmentIdEntered->value)
            ->whereHas('printedTickets')
            ->whereHas('shipment', fn (Builder $shipment): Builder => $shipment->whereNotNull('shipment_id')
                ->orWhere('ship_ticket_sales.delivery_by_sundarban', true))
            ->orderBy('id')
            ->get();

        abort_unless($sales->count() === count($saleIds), 422, 'One or more selected sales are no longer eligible for printing.');

        return view('ship_ticket_sales.bulk-shipment-labels', compact('sales'));
    }

    public function selectShippedSales(SelectShippedSalesRequest $request): JsonResponse
    {
        $selection = $this->salesDataTable->eligibleShippedSaleIds($request);

        if ($selection['exceeds_limit']) {
            return response()->json([
                'success' => false,
                'message' => 'More than 500 eligible sales match. Narrow the filters before selecting them.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'sale_ids' => $selection['sale_ids'],
            'count' => count($selection['sale_ids']),
        ]);
    }

    public function markPaymentBftnReceived(MarkBftnReceivedRequest $request, int $id)
    {
        $this->statusWorkflow->markPaymentBftnReceived($id, $request->validated('received_at'));

        return response()->json([
            'success' => true,
            'message' => 'BFTN payment marked as received.',
        ]);
    }

    public function pdfDownload($id)
    {
        return $this->googleDriveTickets->streamPdf($id.'.pdf');
    }

    public function openTicket($saleId, $filename)
    {
        $this->statusWorkflow->recordTicketPrint((int) $saleId);

        return $this->googleDriveTickets->redirectToPrintView($filename);
    }
}
