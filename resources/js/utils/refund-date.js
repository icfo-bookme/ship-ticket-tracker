import { escapeHtml } from './escape-html.js';

export function renderPortalRefundDate(value, type) {
    const date = value ? String(value).slice(0, 10) : '';
    return type === 'display' ? escapeHtml(date || '—') : date;
}
