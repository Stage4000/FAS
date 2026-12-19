const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const checkout = fs.readFileSync(path.join(__dirname, '../checkout.php'), 'utf8');
const section = checkout.slice(checkout.indexOf('const checkoutTrace ='), checkout.indexOf('// Function to check if form'));
const recorded = [];
let simulatedFailure = false;
const context = {
    window: { location: { origin: 'https://flipandstrip.com', pathname: '/checkout', search: '?email=private@example.invalid' } },
    selectedShippingRate: { cost: 0 },
    applePayShippingQuoteId: 'private-shipping-quote',
    fetch(url, init) {
        assert.equal(url, '/api/log-client-error.php');
        if (simulatedFailure) throw new Error('network');
        recorded.push(JSON.parse(init.body));
        return Promise.reject(new Error('network'));
    }
};
vm.createContext(context);
vm.runInContext(section, context);
const run = code => vm.runInContext(code, context);
run("selectCheckoutMethod('card'); checkoutDiagnostic('store_order_created', 'card', { status: 200, order: 12 });");
run("checkoutDiagnostic('provider_order_failed', 'card', { issue: checkoutProviderIssue({ details: [{ issue: 'INSTRUMENT_DECLINED' }], message: 'private@example.invalid' }), order: '12' });");
run("selectCheckoutMethod('apple_pay'); checkoutDiagnostic('wallet_request_failed', 'apple_pay', { status: 503, issue: 'rate_limited', action: 'capture' });");
run("checkoutDiagnostic('provider_button_failed', 'private@example.invalid', { status: 'private', issue: 'secret-token', action: 'address', order: 'PAYER-SECRET', payload: { email: 'private@example.invalid' } });");
assert.equal(recorded.length, 6);
assert.equal(new Set(recorded.map(e => e.context.trace_id)).size, 1);
assert.deepEqual(recorded.map(e => e.context.sequence), [1, 2, 3, 4, 5, 6]);
assert.deepEqual(recorded.map(e => e.context.attempt), [1, 1, 1, 2, 2, 2]);
assert.equal(recorded[1].context.http_status, 200);
assert.equal(recorded[1].order_id, '12');
assert.equal(recorded[2].context.issue, 'INSTRUMENT_DECLINED');
assert.equal(recorded[4].context.method, 'apple_pay');
assert.equal(recorded[4].context.action, 'capture');
assert.equal(recorded[5].context.method, 'unknown');
assert.ok(!/private|secret|PAYER-SECRET|\bstack\b|paypal_order_id/.test(JSON.stringify(recorded)));
assert.equal(recorded[0].url, 'https://flipandstrip.com/checkout');
run("for (let i = 0; i < 50; i++) checkoutDiagnostic('shipping_started', 'unknown');");
const progress = recorded.length;
assert.ok(progress <= 24);
run("checkoutDiagnostic('finalization_failed', 'card');");
assert.equal(recorded.length, progress + 1, 'progress events leave room for failures');
simulatedFailure = true;
assert.doesNotThrow(() => run("checkoutDiagnostic('finalization_failed', 'card');"));
run("for (let i = 0; i < 50; i++) checkoutDiagnostic('not_a_stage', 'unknown');");
assert.equal(recorded.length, progress + 1, 'unknown stages are ignored');
console.log('Checkout diagnostic payload, privacy, correlation and failure isolation passed');
