import { escapeHtml } from './escape-html.js';

export function renderRefundStatusBadge(value) {
    const colors = { requested: 'bg-amber-100 text-amber-800', partner_approved: 'bg-blue-100 text-blue-800',
        payment_details_added: 'bg-indigo-100 text-indigo-800', completed: 'bg-green-100 text-green-800', cancelled: 'bg-gray-100 text-gray-800' };
    const label = String(value || 'N/A').replaceAll('_', ' ');
    return `<span class="inline-flex rounded-full px-2 py-1 text-xs font-semibold capitalize ${colors[value] || colors.cancelled}">${escapeHtml(label)}</span>`;
}
