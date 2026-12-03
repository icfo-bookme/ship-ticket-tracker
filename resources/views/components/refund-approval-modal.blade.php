@once
<x-entity-modal id="refundApprovalModal" title="Approve Refund" formId="refundApprovalForm" submitText="Approve">
    <form id="refundApprovalForm" data-approve-url="{{ route('refunds.approve', ['id' => '__ID__']) }}"
        data-timezone="{{ config('app.timezone') }}" class="flex flex-col gap-3 p-5">
        <p id="refundApprovalReference" class="text-sm text-gray-600 dark:text-gray-300"></p>
        <label for="portalRefundDate" class="text-sm font-medium text-gray-700 dark:text-gray-200">Portal Refund Date</label>
        <input id="portalRefundDate" name="portal_refund_date" type="date" required value="{{ now()->toDateString() }}"
            class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
            aria-describedby="refundApprovalError">
        <p id="refundApprovalError" role="alert" class="text-sm text-red-600 dark:text-red-400" hidden></p>
    </form>
</x-entity-modal>
@endonce
