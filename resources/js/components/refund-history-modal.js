import { escapeHtml } from '../utils/escape-html.js';

export function renderRefundHistory(refunds) {
    if (!refunds?.length) return '<p class="text-sm text-gray-500">No refund requests found.</p>';
    const money = value => Number(value || 0).toFixed(2);
    const statuses = { requested: 'Requested', partner_approved: 'Partner Approved', payment_details_added: 'Payment Details Added', completed: 'Completed', cancelled: 'Cancelled' };
    return refunds.map(refund => {
        const color = refund.status === 'completed' ? 'bg-green-100 text-green-800'
            : refund.status === 'cancelled' ? 'bg-gray-100 text-gray-800' : 'bg-amber-100 text-amber-800';
        const fields = [
            ['Type', refund.refund_type || 'Not specified'],
            ['Request Date', refund.requested_at || 'Not specified'],
            ['Tickets', refund.refunded_number_of_tickets],
            ['Refund Amount', money(refund.refunded_amount)],
            ['Due Adjusted Amount', money(refund.due_adjusted_amount)],
            ['Customer Refund Amount', money(refund.customer_refund_amount)],
            ['Completion Date', refund.customer_refunded_at || 'Not completed'],
        ];
        const tickets = (refund.tickets || []).map(ticket => `<li>${escapeHtml(ticket.category_name)} — ${escapeHtml(ticket.category_type === 'departure' ? 'Departure' : ticket.category_type === 'return' ? 'Return' : ticket.category_type)}: ${Number(ticket.refunded_quantity)} ticket(s)</li>`).join('');
        return `<article class="rounded border border-gray-200 p-4 dark:border-gray-600">
            <div class="flex flex-wrap items-center gap-2"><h4 class="font-semibold">Refund #${Number(refund.id)}</h4><span class="rounded-full px-2 py-1 text-xs font-semibold ${color}">${escapeHtml(statuses[refund.status] || refund.status)}</span></div>
            <dl class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">${fields.map(([label, value]) => `<div><dt class="text-xs text-gray-500 dark:text-gray-300">${label}</dt><dd class="text-sm font-medium">${escapeHtml(value)}</dd></div>`).join('')}</dl>
            <ul class="mt-3 flex flex-col gap-1 text-sm">${tickets || '<li>No ticket category details recorded.</li>'}</ul>
        </article>`;
    }).join('');
}

export function initializeRefundHistoryModal(table) {
    const modal = document.getElementById('saleRefundHistoryModal');
    const content = document.getElementById('saleRefundHistoryContent');
    if (!table || !modal || !content) return;
    table.addEventListener('click', event => {
        const trigger = event.target.closest('.refund-history-trigger');
        if (!trigger || !window.jQuery?.fn.DataTable.isDataTable(table)) return;
        const sale = window.jQuery(table).DataTable().row(trigger.closest('tr')).data();
        if (!sale) return;
        modal.querySelector('h3').textContent = `Sale #${sale.id} Refund History`;
        content.innerHTML = renderRefundHistory(sale.refund_history);
        modal._openModal?.();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') modal._closeModal?.();
    });
}
