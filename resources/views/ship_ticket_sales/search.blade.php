<x-app-layout>
    <div class="flex flex-col gap-4" data-sale-search-results>
        <h1 class="text-xl font-bold">Sale search results</h1>
        <form action="{{ route('sales.search') }}" method="GET" class="flex flex-wrap gap-2">
            <select name="mode" aria-label="Search by" class="rounded border-gray-300">
                <option value="id" @selected($mode === 'id')>Sale ID</option><option value="phone" @selected($mode === 'phone')>Phone</option>
            </select>
            <input name="q" value="{{ $term }}" maxlength="40" required aria-label="Sale ID or phone number" class="rounded border-gray-300">
            <button class="rounded bg-blue-700 px-4 py-2 text-white">Search</button>
        </form>
        <p class="text-sm text-gray-600">{{ $results->total() }} matching sales</p>
        <div class="flex flex-col gap-2">
            @forelse ($results as $sale)
                <button type="button" data-search-sale data-sale-details="{{ json_encode($sale['details']) }}"
                    class="rounded-lg border border-gray-200 bg-white p-3 text-left hover:bg-blue-50 dark:border-gray-600 dark:bg-gray-800 dark:text-white">
                    <span class="font-bold text-blue-700">#{{ $sale['id'] }} — {{ $sale['customer_name'] }}</span>
                    <span class="ml-2 inline-flex rounded-full bg-blue-100 px-2 py-1 text-xs font-semibold text-blue-800">{{ $sale['status_label'] }}</span>
                    <span class="block text-sm">{{ $sale['customer_mobile'] }} · WhatsApp: {{ $sale['whatsapp'] ?: 'Not specified' }} · {{ $sale['ship_name'] ?: 'Not specified' }}</span>
                    <span class="block text-sm">Departure: {{ $sale['journey_date'] ?: 'Not specified' }} · Return: {{ $sale['return_date'] ?: 'Not specified' }}</span>
                </button>
            @empty
                <p>No matching sales found.</p>
            @endforelse
        </div>
        {{ $results->links() }}
    </div>
</x-app-layout>
