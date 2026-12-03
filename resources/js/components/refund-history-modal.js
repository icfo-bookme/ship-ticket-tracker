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
            ['Portal Refund Date', refund.portal_refund_date || '—'],
            ['Tickets', refund.refunded_number_of_tickets],
            ['Refund Amount', money(refund.refunded_amount)],
            ['Due Adjusted Amount', money(refund.due_adjusted_amount)],
            ['Customer Refund Amount', money(refund.customer_refund_amount)],
            ['Completion Date', refund.customer_refunded_at || 'Not completed'],
        ];
        const tickets = (refund.tickets || []).map(ticket => `<li>${escapeHtml(ticket.category_name)} — ${escapeHtml(ticket.category_type === 'departure' ? 'Departure' : ticket.category_type === 'return' ? 'Return' : ticket.category_type)}: ${Number(ticket.refunded_quantity)} ticket(s)</li>`).join('');
        const settlement = refund.settlement;
        const references = new Map();
        for (const reference of settlement?.adjustment_references || []) {
            const saleId = Number(reference.sale_id);
            references.set(saleId, (references.get(saleId) || 0) + Number(reference.amount || 0));
        }
        const summary = settlement ? `<section class="mt-4 rounded-lg border border-blue-100 bg-blue-50 p-4 dark:border-blue-800 dark:bg-gray-800">
            <div class="flex flex-wrap items-center justify-between gap-2"><h5 class="text-sm font-semibold">Settlement Summary</h5><span class="rounded-full bg-blue-100 px-2.5 py-1 text-xs font-semibold text-blue-800 dark:bg-blue-900 dark:text-blue-200">${escapeHtml(settlement.settlement_label)}</span></div>
            <dl class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-3">${[
                ['Adjusted to Sales', settlement.refund_adjusted_amount],
                ['Paid to Customer', settlement.customer_refund_paid],
                ['Remaining Refund', settlement.remaining_refund_amount],
            ].map(([label, amount]) => `<div><dt class="text-xs text-gray-600 dark:text-gray-300">${label}</dt><dd class="mt-1 text-base font-semibold tabular-nums">৳${money(amount)}</dd></div>`).join('')}</dl>
            ${references.size ? `<div class="mt-4 border-t border-blue-100 pt-3 dark:border-gray-600"><h6 class="text-xs font-semibold uppercase text-gray-600 dark:text-gray-300">Adjusted To</h6><ul class="mt-2 flex flex-col gap-2">${Array.from(references, ([saleId, amount]) => `<li class="flex items-center justify-between gap-3 text-sm"><span class="font-medium">Sale #${saleId}</span><span class="font-semibold tabular-nums">৳${money(amount)}</span></li>`).join('')}</ul></div>` : ''}
        </section>` : '';
        return `<article class="rounded border border-gray-200 p-4 dark:border-gray-600">
            <div class="flex flex-wrap items-center gap-2"><h4 class="font-semibold">Refund #${Number(refund.id)}</h4><span class="rounded-full px-2 py-1 text-xs font-semibold ${color}">${escapeHtml(statuses[refund.status] || refund.status)}</span></div>
            <dl class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">${fields.map(([label, value]) => `<div><dt class="text-xs text-gray-500 dark:text-gray-300">${label}</dt><dd class="text-sm font-medium">${escapeHtml(value)}</dd></div>`).join('')}</dl>
            ${summary}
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
