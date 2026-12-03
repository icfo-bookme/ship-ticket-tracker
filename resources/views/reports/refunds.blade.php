<x-app-layout>
    @php($allRefunds = $allRefunds ?? false)
    @vite(['resources/js/pages/refund-report.js'])
    <div id="refundReportPage" data-all-refunds="{{ $allRefunds ? 'true' : 'false' }}" class="py-6">
        <div class="mx-auto space-y-6 sm:px-6 lg:px-8">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">{{ $allRefunds ? 'All Refunds' : 'Refunded Report' }}</h2>
                <div class="flex items-center gap-2">
                    <button id="toggleRefundReportFilters" type="button" aria-expanded="false" aria-controls="advancedRefundReportFilters"
                        class="inline-flex items-center gap-2 rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                        <i class="fas fa-sliders-h text-xs" aria-hidden="true"></i>
                        <span>More filters</span>
                    </button>
                    <button id="clearRefundReportFilters" type="button"
                        class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                        Clear Filters
                    </button>
                </div>
            </div>

            <div class="grid grid-cols-1 items-end gap-4 sm:grid-cols-2 xl:grid-cols-4">
                @if ($allRefunds)
                    <div>
                        <label for="refundReportStatus" class="mb-1 block text-sm font-medium text-gray-700">Status</label>
                        <select id="refundReportStatus" class="w-full rounded-md border-gray-300 text-sm">
                            <option value="">All statuses</option>
                            @foreach (\App\Enums\RefundStatus::cases() as $refundStatus)
                                <option value="{{ $refundStatus->value }}">{{ ucwords(str_replace('_', ' ', $refundStatus->value)) }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div>
                    <label for="refundReportShip" class="mb-1 block text-sm font-medium text-gray-700">Ship</label>
                    <select id="refundReportShip" class="w-full rounded-md border-gray-300 text-sm">
                        <option value="">All ships</option>
                        @foreach ($ships as $ship)
                            <option value="{{ $ship->id }}">{{ $ship->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="refundReportCompany" class="mb-1 block text-sm font-medium text-gray-700">Company</label>
                    <select id="refundReportCompany" class="w-full rounded-md border-gray-300 text-sm">
                        <option value="">All companies</option>
                        @foreach ($companies as $company)
                            <option value="{{ $company->id }}">{{ $company->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="refundReportType" class="mb-1 block text-sm font-medium text-gray-700">Refund type</label>
                    <select id="refundReportType" class="w-full rounded-md border-gray-300 text-sm">
                        <option value="all">All types</option>
                        <option value="bulk">Bulk</option>
                        @if ($allRefunds)<option value="full">Full</option>@endif
                        <option value="partial">Partial</option>
                        <option value="extra_payment">Extra payment</option>
                    </select>
                </div>
                <div>
                    <span class="mb-1 block text-sm font-medium text-gray-700">Departure Date</span>
                    <div class="grid grid-cols-2 gap-2">
                        <label class="text-xs text-gray-600">
                            From
                            <input id="refundReportDepartureFrom" type="date" class="mt-1 w-full rounded-md border-gray-300 text-sm">
                        </label>
                        <label class="text-xs text-gray-600">
                            To
                            <input id="refundReportDepartureTo" type="date" class="mt-1 w-full rounded-md border-gray-300 text-sm">
                        </label>
                    </div>
                </div>
            </div>

            <div id="advancedRefundReportFilters" class="hidden grid-cols-1 items-end gap-4 sm:grid-cols-2 xl:grid-cols-3">
                @if ($allRefunds)
                    @foreach (['From', 'To'] as $direction)
                        <div>
                            <label for="refundReportPortal{{ $direction }}" class="mb-1 block text-sm font-medium text-gray-700">Portal Refund Date {{ $direction }}</label>
                            <input id="refundReportPortal{{ $direction }}" type="date" class="w-full rounded-md border-gray-300 text-sm">
                        </div>
                    @endforeach
                @endif
                <div>
                    <label for="refundReportCompanyError" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Company Error</label>
                    <select id="refundReportCompanyError" class="w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                        <option value="">All refunds</option>
                        <option value="1">Company error refunds only</option>
                    </select>
                </div>
                <div>
                    <label for="refundReportRequestedFrom" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Request Date From</label>
                    <input id="refundReportRequestedFrom" type="date" class="w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                </div>
                <div>
                    <label for="refundReportRequestedTo" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Request Date To</label>
                    <input id="refundReportRequestedTo" type="date" class="w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                </div>
                <div>
                    <label for="refundReportPartnerReceivedFrom" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Partner Received Date From</label>
                    <input id="refundReportPartnerReceivedFrom" type="date" class="w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                </div>
                <div>
                    <label for="refundReportPartnerReceivedTo" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Partner Received Date To</label>
                    <input id="refundReportPartnerReceivedTo" type="date" class="w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                </div>
                <div>
                    <label for="refundReportRefundedFrom" class="mb-1 block text-sm font-medium text-gray-700">Refunded Date From</label>
                    <input id="refundReportRefundedFrom" type="date" class="w-full rounded-md border-gray-300 text-sm">
                </div>
                <div>
                    <label for="refundReportRefundedTo" class="mb-1 block text-sm font-medium text-gray-700">Refunded Date To</label>
                    <input id="refundReportRefundedTo" type="date" class="w-full rounded-md border-gray-300 text-sm">
                </div>
                <div>
                    <label for="refundReportReturnFrom" class="mb-1 block text-sm font-medium text-gray-700">Return Date From</label>
                    <input id="refundReportReturnFrom" type="date" class="w-full rounded-md border-gray-300 text-sm">
                </div>
                <div>
                    <label for="refundReportReturnTo" class="mb-1 block text-sm font-medium text-gray-700">Return Date To</label>
                    <input id="refundReportReturnTo" type="date" class="w-full rounded-md border-gray-300 text-sm">
                </div>
            </div>

            <x-data-table id="refundReportTable" :headings="[
                'Refund ID', 'Sale ID', 'Customer',
                ...($allRefunds ? ['Phone', 'Journey Date', 'Return Date', 'Request Date'] : []),
                'Ship', 'Refunded At', 'Portal Refund Date', 'Type', 'Tickets',
                'Gross Refund', 'Discount', 'Customer Charge', 'Partner Share',
                'Company Retained', 'Due Adjusted', 'Final Customer Refund', 'Customer Paid', 'Adjusted to Sales', 'Remaining Balance', 'Status', 'Details',
            ]" url="{{ route($allRefunds ? 'refunds.all.data' : 'refund-reports.data') }}" :ordering="false" :delegateActions="false" :order="[]"
                :lengthMenu="[[10, 25, 50, 100], [10, 25, 50, 100]]" />

            @unless ($allRefunds)
            <div class="mt-6 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <x-report-summary-card id="refundReportCount" label="Refunded Transactions" />
                <x-report-summary-card id="refundReportTotal" label="Total Gross Refund Amount" />
                <x-report-summary-card id="refundReportDiscount" label="Refund Discount" />
                <x-report-summary-card id="refundReportDueAdjusted" label="Due Adjusted (Completed)" />
                <x-report-summary-card id="refundReportCompanyRetained" label="Company Retained" />
                <x-report-summary-card id="refundReportPaid" label="Customer Refund Paid" />
                <x-report-summary-card id="refundReportAdjusted" label="Adjusted to New Sales" />
                <x-report-summary-card id="refundReportRemaining" label="Remaining Refund Balance" />
                <x-report-summary-card id="refundReportExtraPaid" label="Extra Payment Refund Paid" />
                <x-report-summary-card id="refundReportOutflow" label="Refund Outflow (Customer + Partner + Extra Refunds)" />
            </div>
            @endunless
        </div>
    </div>

    <x-entity-modal id="refundReportDetailModal" title="Refund Details" maxWidth="2xl" :hideFooter="true">
        <div id="refundReportDetails" class="space-y-5 p-5"></div>
    </x-entity-modal>
</x-app-layout>
