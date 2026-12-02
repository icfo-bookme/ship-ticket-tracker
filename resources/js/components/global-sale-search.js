import { escapeHtml } from '../utils/escape-html.js';
import { openSaleDetails } from './sale-details-modal.js';

export function initializeGlobalSaleSearch() {
    document.querySelector('[data-sale-search-results]')?.addEventListener('click', event => {
        const button = event.target.closest('[data-search-sale]');
        if (button) openSaleDetails(JSON.parse(button.dataset.saleDetails));
    });
    const root = document.getElementById('globalSaleSearch');
    if (!root) return;
    const form = document.getElementById('globalSaleSearchControls');
    const input = document.getElementById('globalSaleSearchInput');
    const mode = document.getElementById('globalSaleSearchMode');
    const panel = document.getElementById('globalSaleSearchPanel');
    const options = document.getElementById('globalSaleSearchOptions');
    const message = document.getElementById('globalSaleSearchMessage');
    const all = document.getElementById('globalSaleSearchAll');
    const toggle = document.getElementById('globalSaleSearchToggle');
    let timer, controller, revision = 0, selected = -1, sales = [];

    const visible = value => { panel.hidden = !value; input.setAttribute('aria-expanded', String(value)); };
    const close = () => {
        clearTimeout(timer); controller?.abort(); revision++; visible(false);
        selected = -1; input.removeAttribute('aria-activedescendant');
    };
    const url = () => {
        const target = new URL(form.action, window.location.origin);
        target.searchParams.set('mode', mode.value);
        target.searchParams.set('q', input.value.trim());
        return target;
    };
    const open = sale => { close(); openSaleDetails(sale.details); };
    const schedule = () => {
        clearTimeout(timer); controller?.abort();
        const current = ++revision;
        selected = -1; sales = []; options.replaceChildren(); all.hidden = true;
        input.removeAttribute('aria-activedescendant');
        const term = input.value.trim();
        if (!term) { visible(false); return; }
        const valid = mode.value === 'id' ? /^#?\d{1,18}$/.test(term)
            : /^[\d+().\s-]+$/.test(term) && term.replace(/\D/g, '').length >= 3;
        visible(true);
        if (!valid) { message.textContent = mode.value === 'id' ? 'Enter a valid Sale ID.' : 'Enter at least 3 phone digits.'; return; }
        message.textContent = 'Searching…';
        timer = setTimeout(async () => {
            const request = new AbortController(); controller = request;
            try {
                const response = await fetch(url(), { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: request.signal });
                if (!response.ok || response.redirected) throw new Error('Search failed');
                const result = await response.json();
                if (current !== revision) return;
                if (!Array.isArray(result.data)) throw new Error('Invalid results');
                sales = result.data;
                message.textContent = sales.length ? `${result.total} matching sales` : 'No matching sales found.';
                sales.forEach((sale, index) => {
                    const button = document.createElement('button');
                    button.type = 'button'; button.id = `global-sale-option-${index}`;
                    button.setAttribute('role', 'option'); button.setAttribute('aria-selected', 'false');
                    button.className = 'w-full rounded border border-gray-200 p-2 text-left hover:bg-blue-50 dark:border-gray-600 dark:hover:bg-gray-700';
                    button.innerHTML = `<div class="flex flex-wrap items-center gap-2"><strong>#${Number(sale.id)} ${escapeHtml(sale.customer_name)}</strong><span class="rounded-full bg-blue-100 px-2 py-0.5 text-xs font-semibold text-blue-800">${escapeHtml(sale.status_label)}</span></div><p class="text-xs">${escapeHtml(sale.customer_mobile)} · WhatsApp: ${escapeHtml(sale.whatsapp || 'Not specified')}</p><p class="text-xs">${escapeHtml(sale.ship_name || 'Not specified')} · Departure: ${escapeHtml(sale.journey_date || 'Not specified')} · Return: ${escapeHtml(sale.return_date || 'Not specified')}</p>`;
                    button.addEventListener('click', () => open(sale)); options.append(button);
                });
                all.href = url().toString(); all.hidden = result.total <= sales.length;
            } catch (error) {
                if (current !== revision || request.signal.aborted) return;
                message.textContent = 'Could not search sales. Please try again.';
            }
        }, 300);
    };
    input.addEventListener('input', schedule); mode.addEventListener('change', schedule);
    input.addEventListener('keydown', event => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            if (!sales.length) return;
            event.preventDefault(); visible(true);
            selected = (selected + (event.key === 'ArrowDown' ? 1 : -1) + sales.length) % sales.length;
            Array.from(options.children).forEach((button, index) => {
                button.setAttribute('aria-selected', String(index === selected));
                button.classList.toggle('bg-blue-50', index === selected);
            });
            input.setAttribute('aria-activedescendant', `global-sale-option-${selected}`);
        }
    });
    form.addEventListener('submit', event => {
        if (!panel.hidden && selected >= 0 && sales[selected]) { event.preventDefault(); open(sales[selected]); }
    });
    toggle.addEventListener('click', () => {
        const expanded = toggle.getAttribute('aria-expanded') !== 'true';
        toggle.setAttribute('aria-expanded', String(expanded));
        form.classList.toggle('hidden', !expanded); form.classList.toggle('flex', expanded);
        if (expanded) input.focus(); else close();
    });
    document.addEventListener('click', event => { if (!root.contains(event.target)) close(); });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            close(); document.getElementById('saleReportDetailModal')?._closeModal?.();
        }
    });
}
