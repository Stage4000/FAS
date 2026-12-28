/* Dormant fragment-only confirmation/cancellation UI; no automatic submission. */
(() => {
    'use strict';
    const operation = document.body.dataset.inventoryAlertOperation;
    const button = document.getElementById('alert-submit');
    const status = document.getElementById('alert-status');
    if (!button || !status || !['confirm', 'cancel'].includes(operation)) return;
    let token = window.location.hash.slice(1);
    try {
        // Never keep a capability or user-supplied query in the visible/history URL.
        window.history.replaceState(null, '', window.location.pathname);
    } catch (_) {
        status.textContent = 'The secure link could not be prepared. No action has been taken.';
        return;
    }
    if (!/^[a-f0-9]{64}$/.test(token) || token.length !== 64) {
        token = '';
        status.textContent = 'This link is missing or invalid. No action has been taken.';
        return;
    }
    button.disabled = false;
    status.textContent = 'Ready. Use the button to complete your choice.';
    let submitting = false;
    button.addEventListener('click', async () => {
        if (!token || submitting) return;
        submitting = true;
        button.disabled = true;
        status.textContent = operation === 'confirm' ? 'Confirming…' : 'Cancelling…';
        try {
            const response = await fetch('/api/inventory-alert/' + operation, {
                method: 'POST',
                mode: 'same-origin',
                credentials: 'omit',
                cache: 'no-store',
                redirect: 'error',
                referrerPolicy: 'no-referrer',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({token, intent: true})
            });
            if (response.status !== 202) throw new Error('Request unavailable');
            token = '';
            status.textContent = operation === 'confirm'
                ? 'If your link was valid and unexpired, your one-time request is confirmed.'
                : 'If your link was valid, your one-time request is cancelled.';
            status.focus();
        } catch (_) {
            submitting = false;
            button.disabled = false;
            status.textContent = 'We could not complete this request. Try again using the button.';
            button.focus();
        }
    });
})();
