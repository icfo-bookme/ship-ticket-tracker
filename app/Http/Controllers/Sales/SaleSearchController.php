<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\SearchSalesRequest;
use App\Services\Sales\SaleSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

class SaleSearchController extends Controller
{
    public function __invoke(SearchSalesRequest $request, SaleSearchService $search): JsonResponse|View
    {
        $results = $search->search($request->user(), $request->validated('mode'), $request->validated('q'));
        if ($request->expectsJson()) {
            return response()->json($results)->header('Cache-Control', 'private, no-store');
        }

        return view('ship_ticket_sales.search', ['results' => $results, 'mode' => $request->validated('mode'), 'term' => $request->validated('q')]);
    }
}
