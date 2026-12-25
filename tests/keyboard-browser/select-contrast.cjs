'use strict';
// Actual synthetic storefront forms; Checkout JS is disabled to avoid any SDK action.
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright');

const [origin, assetsArg, outputArg] = process.argv.slice(2);
assert(origin && assetsArg && outputArg, 'Expected ORIGIN ASSETS OUTPUT');
assert.equal(new URL(origin).hostname, '127.0.0.1');
const assets = path.resolve(assetsArg);
const output = path.resolve(outputArg);
const manifest = JSON.parse(fs.readFileSync(path.join(assets, 'manifest.json')));
for (const resource of Object.values(manifest)) {
    assert.equal(crypto.createHash('sha256').update(fs.readFileSync(path.join(assets, resource.file))).digest('hex'),
        resource.sha256);
}

const surfaces = [
    {name: 'catalog', route: '/products', selector: '#manufacturerFilter'},
    {name: 'product', route: '/product/1/synthetic-test-part', selector: '#product-estimate-state'},
    {name: 'cart', route: '/cart', selector: '#cart-estimate-state'},
    {name: 'checkout', route: '/checkout', selector: '#checkout-state'},
];

function luminance(color) {
    const rgb = color.match(/\d+/g).slice(0, 3).map(Number).map(value => {
        const s = value / 255;
        return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * rgb[0] + 0.7152 * rgb[1] + 0.0722 * rgb[2];
}

function contrast(first, second) {
    const [low, high] = [luminance(first), luminance(second)].sort((a, b) => a - b);
    return (high + 0.05) / (low + 0.05);
}

async function measure(browser, surface, width, theme, forcedColors) {
    const context = await browser.newContext({
        viewport: {width, height: 900},
        forcedColors,
        javaScriptEnabled: surface.name !== 'checkout',
        reducedMotion: 'reduce',
        serviceWorkers: 'block',
    });
    try {
        // Serve only the allowlisted, hash-verified presentation cache. No API,
        // remote call, form submission or other document may leave this fixture.
        await context.route('**/*', async route => {
            const request = route.request();
            const url = new URL(request.url());
            if (request.method() !== 'GET') return route.abort('blockedbyclient');
            const cached = manifest[url.href];
            if (cached) return route.fulfill({
                path: path.join(assets, cached.file),
                contentType: cached.content_type,
                headers: {'access-control-allow-origin': '*'},
            });
            const localDocument = request.resourceType() === 'document' &&
                url.pathname === surface.route && url.search === '';
            if (url.origin === origin && (localDocument || /^\/(public|gallery)\//.test(url.pathname)))
                return route.continue();
            return route.abort('blockedbyclient');
        });
        const page = await context.newPage();
        const response = await page.goto(origin + surface.route, {waitUntil: 'networkidle'});
        assert.equal(response.status(), 200, 'actual synthetic PHP surface');
        assert.equal(new URL(page.url()).origin, origin);
        await page.evaluate(value => document.documentElement.setAttribute('data-theme', value), theme);
        const select = page.locator(surface.selector);
        assert.equal(await select.count(), 1);
        assert(await select.isVisible());
        await select.scrollIntoViewIfNeeded();
        await page.waitForTimeout(450); // Observe after the existing CSS transition.
        const before = await select.evaluate(el => {
            const style = getComputedStyle(el);
            return {
                tag: el.tagName, background: style.backgroundColor, border: style.borderColor,
                arrow: style.backgroundImage, scheme: style.colorScheme, appearance: style.appearance,
                disabled: el.disabled, value: el.value, options: el.options.length, required: el.required,
                missingValue: el.validity.valueMissing,
                viewport: innerWidth, scroll: document.documentElement.scrollWidth,
            };
        });
        // Tab away and back instead of considering pointer focus a keyboard pass.
        await select.focus();
        await page.keyboard.press('Tab');
        await page.keyboard.press('Shift+Tab');
        await page.waitForTimeout(450);
        const focus = await select.evaluate(el => {
            const style = getComputedStyle(el);
            return {
                active: document.activeElement === el, visible: el.matches(':focus-visible'),
                outline: style.outlineColor, style: style.outlineStyle, width: style.outlineWidth,
                border: style.borderColor,
            };
        });
        const row = {surface: surface.name, width, theme, forcedColors, before, focus};
        if (surface.name !== 'catalog' && focus.active) {
            await page.keyboard.press('ArrowDown');
            row.changedValue = await select.inputValue();
            row.valid = await select.evaluate(el => !el.validity.valueMissing);
        }

        assert.equal(before.tag, 'SELECT', 'native selection preserved');
        assert.equal(before.disabled, false);
        assert.equal(before.scroll, before.viewport, 'no page overflow');
        assert.equal(focus.active, true, 'keyboard focus stays on intended control');
        assert.equal(focus.visible, true);
        assert.equal(focus.style, 'solid');
        assert(parseFloat(focus.width) >= 2, 'visible keyboard focus stroke');
        if (forcedColors === 'active') {
            assert.equal(before.appearance, 'auto', 'system-native chevron restored');
            assert.equal(before.arrow, 'none', 'custom arrow does not obscure native one');
        } else {
            assert(contrast(before.border, before.background) >= 3, 'boundary contrast');
            const stroke = decodeURIComponent(before.arrow).match(/stroke='#([0-9a-f]{6})'/i);
            assert(stroke, 'visible chevron stroke');
            const channels = stroke[1].match(/../g).map(value => parseInt(value, 16));
            assert(contrast(channels.join(','), before.background) >= 3, 'chevron contrast');
            assert.equal(before.scheme, theme, 'native option palette follows active theme');
            assert(contrast(focus.outline, before.background) >= 3, 'focus stroke contrast');
        }
        if (surface.name !== 'catalog') {
            assert.equal(before.required, true, 'state remains required');
            assert.equal(before.missingValue, true, 'placeholder remains invalid');
            assert.equal(row.changedValue, 'AL', 'actual first state via native ArrowDown');
            assert.equal(row.valid, true, 'native required field becomes valid');
        }
        return row;
    } finally {
        await context.close();
    }
}

(async () => {
    const browser = await chromium.launch({headless: true});
    const rows = [], failures = [];
    try {
        for (const width of [320, 1440]) {
            for (const theme of ['light', 'dark']) {
                for (const forcedColors of ['none', 'active']) {
                    for (const surface of surfaces) {
                        try {
                            rows.push(await measure(browser, surface, width, theme, forcedColors));
                        } catch (error) {
                            failures.push({surface: surface.name, width, theme, forcedColors, error: error.message});
                        }
                    }
                }
            }
        }
    } finally {
        await browser.close();
    }
    const passed = failures.length === 0 && rows.length === 32;
    fs.writeFileSync(path.join(output, 'select-contrast.json'), JSON.stringify({
        passed, scope: 'Actual synthetic storefront; checkout JavaScript disabled; no provider requests or form submissions',
        rows, failures,
    }, null, 2) + '\n');
    console.log(JSON.stringify({passed, variants: rows.length, failures}));
    if (!passed) process.exitCode = 1;
})().catch(error => { console.error(error); process.exitCode = 1; });
