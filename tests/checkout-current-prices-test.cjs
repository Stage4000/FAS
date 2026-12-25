const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');

const template = fs.readFileSync(path.join(__dirname, '../checkout.php'), 'utf8');
const start = template.indexOf('async function validateCartItems() {');
const end = template.indexOf("document.addEventListener('DOMContentLoaded'", start);
assert.ok(start >= 0 && end > start);

function scenario(replies, initial) {
    const items = initial.map((price, i) => ({ id: String(6504 + i), name: 'Sample part', quantity: 1, price }));
    const notice = { hidden: true };
    const unavailable = { hidden: true };
    const alerts = [];
    let count = 0;
    const context = vm.createContext({
        getCheckoutItems: () => items,
        document: { getElementById: id => id === 'checkout-price-updated' ? notice : id === 'checkout-price-unavailable' ? unavailable : null },
        fetch: async url => {
            assert.match(url, /^\/api\/product-check\.php\?id=\d+$/);
            const reply = replies[count++];
            return { ok: true, json: async () => reply };
        },
        alert: msg => alerts.push(msg),
        console
    });
    vm.runInContext(template.slice(start, end), context);
    return { items, notice, unavailable, alerts, run: () => context.validateCartItems() };
}

test('an older sale price is refreshed and the buyer sees a notice before paying', async () => {
    const s = scenario([{ exists: true, active: true, purchasable: true, unit_price_cents: 32296 }], [330.56]);
    assert.equal(await s.run(), true);
    assert.equal(s.items[0].price, 322.96);
    assert.equal(s.notice.hidden, false);
    assert.deepEqual(s.alerts, []);
});

test('an unchanged price does not show a price-change notice', async () => {
    const s = scenario([{ exists: true, active: true, purchasable: true, unit_price_cents: 32296 }], [322.96]);
    assert.equal(await s.run(), true);
    assert.equal(s.notice.hidden, true);
});

test('missing or invalid prices block checkout without removing or partially repricing items', async () => {
    for (const invalid of [undefined, null, -1, NaN, 1.2]) {
        const s = scenario([
            { exists: true, active: true, purchasable: true, unit_price_cents: 32296 },
            { exists: true, active: true, purchasable: true, unit_price_cents: invalid }
        ], [330.56, 50]);
        assert.equal(await s.run(), false);
        assert.deepEqual(s.items.map(p => p.price), [330.56, 50]);
        assert.equal(s.notice.hidden, true);
        assert.match(s.alerts[0], /could not be checked/);
    }
});

test('known unavailable price shows durable separate guidance without repricing or modifying items', async () => {
    const s = scenario([
        { exists: true, active: true, unit_price_cents: 32296 },
        { exists: true, active: true, unit_price_cents: null, price_available: false }
    ], [330.56, 50]);
    assert.equal(await s.run(), false);
    assert.deepEqual(s.items.map(p => p.price), [330.56, 50]);
    assert.equal(s.notice.hidden, true);
    assert.equal(s.unavailable.hidden, false);
    assert.deepEqual(s.alerts, []);
});
