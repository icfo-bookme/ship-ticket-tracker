<div id="globalSaleSearch" class="relative flex min-w-0 items-center">
    <button type="button" id="globalSaleSearchToggle" aria-label="Open sale search" aria-expanded="false" aria-controls="globalSaleSearchControls"
        class="rounded p-2 text-white hover:bg-blue-800 lg:hidden"><i class="fas fa-search" aria-hidden="true"></i></button>
    <form id="globalSaleSearchControls" action="{{ route('sales.search') }}" method="GET"
        class="absolute right-0 top-full z-50 mt-2 hidden w-[calc(100vw-1rem)] items-center gap-2 rounded-md bg-white p-2 shadow-lg lg:static lg:mt-0 lg:flex lg:w-80 lg:p-1">
        <label class="sr-only" for="globalSaleSearchMode">Search by</label>
        <select id="globalSaleSearchMode" name="mode" class="w-24 rounded border-gray-300 py-1 text-sm text-gray-900">
            <option value="id">Sale ID</option><option value="phone">Phone</option>
        </select>
        <label class="sr-only" for="globalSaleSearchInput">Sale ID or phone number</label>
        <input id="globalSaleSearchInput" name="q" type="search" maxlength="40" autocomplete="off" placeholder="Sale ID or Phone"
            role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="globalSaleSearchOptions"
            class="min-w-0 flex-1 rounded border-gray-300 py-1 text-sm text-gray-900">
        <button type="submit" aria-label="Search sales" class="rounded bg-blue-700 px-2 py-1 text-white"><i class="fas fa-search" aria-hidden="true"></i></button>
    </form>
    <div id="globalSaleSearchPanel" hidden class="absolute right-0 top-full z-50 mt-16 max-h-[70vh] w-[min(36rem,calc(100vw-1rem))] overflow-y-auto rounded-md border border-gray-200 bg-white p-2 text-gray-900 shadow-xl lg:mt-2 dark:border-gray-600 dark:bg-gray-800 dark:text-white">
        <p id="globalSaleSearchMessage" role="status" aria-live="polite" class="p-2 text-sm"></p>
        <div id="globalSaleSearchOptions" role="listbox" aria-label="Matching sales" class="flex flex-col gap-1"></div>
        <a id="globalSaleSearchAll" hidden class="mt-2 rounded bg-blue-50 p-2 text-center text-sm font-semibold text-blue-700">View all results</a>
    </div>
</div>
