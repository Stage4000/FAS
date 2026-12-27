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
    {name: 'catalog-manufacturer', kind: 'filter', route: '/products', selector: '#manufacturerFilter'},
    {name: 'catalog-model', kind: 'filter', route: '/products', selector: '#modelFilter'},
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

async function measure(browser, surface, width, theme, forcedColors, reducedMotion = 'reduce') {
    const context = await browser.newContext({
        viewport: {width, height: 900},
        forcedColors,
        javaScriptEnabled: surface.name !== 'checkout',
        reducedMotion,
        serviceWorkers: 'block',
    });
    try {
        let approvedModel = null;
        const modelRequests = [];
        // Serve only the allowlisted, hash-verified presentation cache. No API,
        // remote call, form submission or other document may leave this fixture.
        await context.route('**/*', async route => {
            const request = route.request();
            const url = new URL(request.url());
            if (request.method() !== 'GET') return route.abort('blockedbyclient');
            if(surface.name==='catalog-model' && approvedModel!==null && url.origin===origin && url.pathname==='/api/products.php' &&
                url.searchParams.size===2 && url.searchParams.get('model')===approvedModel && url.searchParams.get('include_sidebar')==='1'){
                modelRequests.push(url.search);return route.continue();
            }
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
                geometry: {left: el.getBoundingClientRect().left, right: el.getBoundingClientRect().right,
                    width: el.getBoundingClientRect().width, height: el.getBoundingClientRect().height},
                label: Array.from(el.labels || [], item => item.textContent.trim()).join(' '),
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
                outline: style.outlineColor, style: style.outlineStyle, width: style.outlineWidth, transition: style.transitionProperty,
                border: style.borderColor,
            };
        });
        const row = {surface: surface.name, width, theme, forcedColors, reducedMotion, before, focus};
        if (surface.kind !== 'filter' && focus.active) {
            await page.keyboard.press('ArrowDown');
            row.changedValue = await select.inputValue();
            row.valid = await select.evaluate(el => !el.validity.valueMissing);
        }

        assert.equal(before.tag, 'SELECT', 'native selection preserved');
        assert.equal(before.disabled, false);
        assert.equal(before.scroll, before.viewport, 'no page overflow');
        assert(before.geometry.left >= 0 && before.geometry.right <= before.viewport + 1, 'native select fits actual viewport');
        assert(before.geometry.width >= 24 && before.geometry.height >= 24, 'native hit area remains usable');
        assert(before.label.length > 0, 'native label preserved');
        if (surface.kind === 'filter') {
            assert(before.options >= 2, 'actual native catalog choices available');
            assert.equal(before.required, false, 'catalog filter remains optional');
        }
        assert.equal(focus.active, true, 'keyboard focus stays on intended control');
        assert.equal(focus.visible, true);
        assert.equal(focus.style, 'solid');
        assert(parseFloat(focus.width) >= 2, 'visible keyboard focus stroke');
        assert(focus.transition.split(',').every(property => !/^(all|outline(?:-|$))/.test(property.trim())), 'outline must not be transitioned');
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
        if(surface.name==='catalog-model'){
            approvedModel=await select.evaluate(el=>el.options[1].value);assert(approvedModel);
            await Promise.all([page.waitForResponse(r=>r.url().includes('/api/products.php?')&&r.status()===200),page.keyboard.press('ArrowDown')]);
            await page.waitForFunction(value=>document.getElementById('modelFilter')?.value===value&&document.activeElement===document.getElementById('modelFilter'),approvedModel);
            const after=await select.evaluate(el=>{const style=getComputedStyle(el),b=el.getBoundingClientRect();return {value:el.value,tag:el.tagName,arrow:style.backgroundImage,appearance:style.appearance,scheme:style.colorScheme,focusVisible:el.matches(':focus-visible'),outline:style.outlineColor,outlineWidth:style.outlineWidth,transition:style.transitionProperty,viewport:innerWidth,scroll:document.documentElement.scrollWidth,geometry:{left:b.left,right:b.right,height:b.height}};});
            assert.equal(modelRequests.length,1,'one actual read-only AJAX selection');
            assert.equal(after.tag,'SELECT');assert.equal(after.value,approvedModel);assert.equal(after.arrow,before.arrow);
            assert.equal(after.appearance,before.appearance);assert.equal(after.scheme,before.scheme);assert.equal(after.focusVisible,true);
            assert(parseFloat(after.outlineWidth)>=2, 'immediately visible restored keyboard outline');assert(after.transition.split(',').every(property=>!/^(all|outline(?:-|$))/.test(property.trim())));if(forcedColors==='none')assert(contrast(after.outline,before.background)>=3,'immediate restored outline contrast');assert.equal(after.scroll,after.viewport);assert(after.geometry.left>=0&&after.geometry.right<=after.viewport+1&&after.geometry.height>=24);
            row.ajaxSelection=after;row.modelRequests=modelRequests;
        }
        if (surface.kind !== 'filter') {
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
    const browser = await chromium.launch({headless: true,...(process.env.FAS_FIXTURE_CHROMIUM ? {executablePath:process.env.FAS_FIXTURE_CHROMIUM,args:['--no-sandbox','--disable-dev-shm-usage']} : {})});
    const rows = [], failures = [];
    try {
        for (const width of [320, 1440]) {
            for (const theme of ['light', 'dark']) {
                for (const forcedColors of ['none', 'active']) {
                    for (const surface of surfaces) {
                        for (const reducedMotion of surface.name === 'catalog-model' ? ['reduce', 'no-preference'] : ['reduce']) {
                            try {
                                rows.push(await measure(browser, surface, width, theme, forcedColors, reducedMotion));
                            } catch (error) {
                                failures.push({surface: surface.name, width, theme, forcedColors, reducedMotion, error: error.message});
                            }
                        }
                    }
                }
            }
        }
    } finally {
        await browser.close();
    }
    const passed = failures.length === 0 && rows.length === 48;
    fs.writeFileSync(path.join(output, 'select-contrast.json'), JSON.stringify({
        passed, scope: 'Actual synthetic storefront; checkout JavaScript disabled; no provider requests or form submissions',
        rows, failures,
    }, null, 2) + '\n');
    console.log(JSON.stringify({passed, variants: rows.length, failures}));
    if (!passed) process.exitCode = 1;
})().catch(error => { console.error(error); process.exitCode = 1; });
