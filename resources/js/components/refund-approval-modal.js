export function approvalDateToday(timeZone, date = new Date()) {
    const parts = new Intl.DateTimeFormat('en-US', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(date);
    const value = name => parts.find(part => part.type === name).value;
    return `${value('year')}-${value('month')}-${value('day')}`;
}

export function initializeRefundApprovalModal({ onApproved = () => {} } = {}) {
    const modal = document.getElementById('refundApprovalModal');
    const form = document.getElementById('refundApprovalForm');
    if (!modal || !form) return;
    const date = document.getElementById('portalRefundDate');
    const error = document.getElementById('refundApprovalError');
    const submit = modal.querySelector('[data-submit-btn]');
    const label = submit.querySelector('[data-submit-label]');
    let refundId, busy = false;
    const showError = message => { error.textContent = message; error.hidden = !message; };
    document.addEventListener('click', event => {
        const button = event.target.closest('.approveRefundBtn');
        if (!button || busy) return;
        refundId = button.dataset.id;
        date.value = approvalDateToday(form.dataset.timezone);
        showError('');
        document.getElementById('refundApprovalReference').textContent = `Refund #${refundId}`;
        modal._openModal?.();
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || !refundId || !form.reportValidity()) return;
        busy = true; submit.disabled = true; date.disabled = true; label.textContent = 'Approving...'; showError('');
        try {
            const response = await fetch(form.dataset.approveUrl.replace('__ID__', encodeURIComponent(refundId)), {
                method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                body: JSON.stringify({ portal_refund_date: date.value }),
            });
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.errors?.portal_refund_date?.[0] || result.errors?.status?.[0] || result.message || 'Refund approval failed.');
            modal._closeModal?.();
            onApproved(result);
        } catch (failure) {
            showError(failure.message || 'Could not approve refund. Please try again.');
        } finally {
            busy = false; submit.disabled = false; date.disabled = false; label.textContent = 'Approve';
        }
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !busy) modal._closeModal?.();
    });
}
