/* Dormant scoped opt-in form; no tracking, no automatic submission. */
(() => {
    'use strict';
    const initialized = new WeakSet();
    const init = root => {
        if (initialized.has(root)) return;
        const form = root.querySelector('form'), fieldset = form && form.querySelector('fieldset');
        const email = form && form.querySelector('[name=email]'), consent = form && form.querySelector('[name=consent]');
        const button = form && form.querySelector('button'), status = root.querySelector('[role=status]');
        if (!form || !fieldset || !email || !consent || !button || !status) return;
        initialized.add(root);
        let busy = false, complete = false;
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (busy || complete || !form.reportValidity() || !consent.checked) return;
            const data = {email: email.value, manufacturer: form.dataset.manufacturer, search: form.dataset.search,
                consent_version: form.dataset.consentVersion, consent: true};
            for (const key of ['cat1', 'cat2', 'cat3']) if (form.dataset[key]) data[key] = form.dataset[key];
            busy = true; fieldset.disabled = true;
            status.textContent = 'Requesting your verification email…';
            try {
                const response = await fetch('/api/inventory-alert/request', {method:'POST', mode:'same-origin', credentials:'omit',
                    cache:'no-store', redirect:'error', referrerPolicy:'no-referrer', headers:{'Content-Type':'application/json'},
                    body:JSON.stringify(data)});
                if (response.status !== 202) throw new Error('Unavailable');
                complete = true; email.value = ''; consent.checked = false;
                status.textContent = 'If your request can be processed, check your email for a verification message.';
                if (root.isConnected) status.focus();
            } catch (_) {
                busy = false; fieldset.disabled = false;
                status.textContent = 'We could not submit your request. Check your details and try again using the button.';
                if (root.isConnected) button.focus();
            }
        });
        status.textContent = 'No request has been made.';
        fieldset.disabled = false;
    };
    const discover = root => {
        if (root.matches?.('[data-inventory-alert-form]')) init(root);
        for (const item of root.querySelectorAll?.('[data-inventory-alert-form]') || []) init(item);
    };
    discover(document);
    const catalog = document.getElementById('productsContent');
    if (catalog) {
        new MutationObserver(records => {
            for (const record of records) for (const node of record.addedNodes) discover(node);
        }).observe(catalog,{childList:true,subtree:true});
    }
})();
