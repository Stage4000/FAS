'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const {pathToFileURL} = require('node:url');
const {chromium} = require('playwright');

(async () => {
    const [first, second, reviewRoot] = process.argv.slice(2);
    const browser = await chromium.launch(process.env.FAS_REVIEW_CHROME
        ? {executablePath: process.env.FAS_REVIEW_CHROME} : {});
    const errors = [], outside = [];
    let checks = 0;
    const check = (value, label) => { assert.ok(value, label); checks++; };
    try {
        const context = await browser.newContext({acceptDownloads:true, viewport:{width:1180,height:900}});
        const page = await context.newPage();
        page.on('pageerror', error => errors.push(error.message));
        page.on('request', request => {
            if (/^https?:/.test(request.url())) outside.push('outbound');
        });
        await page.route(/^https?:\/\//, route => route.abort());
        async function open(packagePath) {
            await page.goto(pathToFileURL(path.join(packagePath,'review.html')).href);
            await page.locator('#image-state').filter({hasText:'Raster loaded.'}).waitFor();
            check(await page.locator('#page-image').evaluate(el => el.naturalWidth===420 && el.naturalHeight===560),
                'actual exact page renders through private file interface');
            check(await page.locator('#download').isDisabled(),'no default approval/export');
        }
        async function exportDecisions() {
            await page.locator('#reviewer').fill('Synthetic independent reviewer / ticket 42');
            check(await page.locator('#download').isDisabled(),'global independent attestation required');
            await page.locator('#attested').check();
            check(await page.locator('#download').isEnabled(),'explicitly reviewed page is exportable');
            const [download] = await Promise.all([page.waitForEvent('download'),page.locator('#download').click()]);
            const name=download.suggestedFilename();
            check(/^review-\d+-[a-f0-9]{64}\.decision\.json$/.test(name),'safe decision filename');
            await download.saveAs(path.join(reviewRoot,name));
        }
        await open(first);
        check(await page.locator('#text').evaluate(el => el.readOnly),'active approved text cannot be edited');
        check(await page.locator('#preserved').isVisible(),'existing approval shown as preserved');
        await page.locator('#page-select').selectOption('2');
        check(await page.locator('#text').evaluate(el => el.readOnly && el.value===''),'approved blank preserved');
        await page.locator('#page-select').selectOption('3');
        await page.locator('#image-state').filter({hasText:'Raster loaded.'}).waitFor();
        check((await page.locator('#text').inputValue()).includes('</script>'),'candidate remains literal text');
        check(await page.evaluate(()=>window.injected===undefined),'candidate cannot execute script');
        await page.locator('#text').fill('SYNTHETIC corrected text');
        await page.locator('input[value=approve_text]').check();
        check(await page.locator('#download').isDisabled(),'selecting approve alone is not review');
        await page.locator('#reviewed').check();
        await page.locator('#text').fill('SYNTHETIC corrected text!');
        check(!(await page.locator('#reviewed').isChecked()),'text edit invalidates prior page confirmation');
        await page.locator('#text').fill('SYNTHETIC corrected text');
        await page.locator('#reviewed').check();
        await page.locator('#prev').click();
        await page.locator('#next').click();
        await page.locator('#image-state').filter({hasText:'Raster loaded.'}).waitFor();
        check(await page.locator('#reviewed').isChecked(),'explicit reviewed decision retained across page navigation');
        await page.setViewportSize({width:390,height:844});
        check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'mobile review controls stay in view');
        await page.locator('#zoom').click();
        check(await page.locator('#zoom').getAttribute('aria-pressed')==='true','original-raster zoom available');
        await page.locator('#zoom').click();
        await exportDecisions();
        await open(second);
        check((await page.locator('#candidate-status').textContent()).includes('does not establish'),'OCR empty does not imply blank approval');
        await page.locator('input[value=approve_blank]').check();
        check(await page.locator('#download').isDisabled(),'blank approval needs independent confirmation');
        await page.locator('#reviewed').check();
        await page.locator('#next').click();
        check(await page.locator('input[value=defer]').isChecked(),'unreviewed next page stays deferred');
        await exportDecisions();
        assert.deepEqual(errors,[]);
        assert.deepEqual(outside,[]);
        console.log('PASS private file-only browser review: '+checks+' checks');
        await context.close();
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
