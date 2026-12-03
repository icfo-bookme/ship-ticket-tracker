<?php

namespace App\Http\Controllers;

use App\Http\Requests\Refunds\FilterAllRefundsRequest;
use App\Models\Company;
use App\Models\Ship;
use App\Services\Reports\RefundReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

class AllRefundsController extends Controller
{
    public function index(): View
    {
        return view('reports.refunds', [
            'allRefunds' => true,
            'ships' => Ship::query()->orderBy('name')->get(['id', 'name']),
            'companies' => Company::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function data(FilterAllRefundsRequest $request, RefundReportService $refunds): JsonResponse
    {
        return response()->json($refunds->dataTable($request, allRefunds: true));
    }
}
