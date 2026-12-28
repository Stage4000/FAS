'use strict';
const {chromium}=require('playwright');
const assert=require('node:assert/strict'),fs=require('node:fs'),os=require('node:os'),path=require('node:path'),net=require('node:net');
const {spawn}=require('node:child_process');
const ROOT=path.resolve(__dirname,'../..');
async function port(){const s=net.createServer();await new Promise((ok,fail)=>s.listen(0,'127.0.0.1',ok).on('error',fail));const p=s.address().port;await new Promise(r=>s.close(r));return p;}
(async()=>{
    const dir=fs.mkdtempSync(path.join(os.tmpdir(),'fas-alert-request-')),p=await port(),origin='http://127.0.0.1:'+p;
    let server,browser;const outcomes=[];
    try{
        const router=path.join(dir,'router.php');fs.writeFileSync(router,`<?php
        $p=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
        if($p==='/fixture'){
            require getenv('FAS_FORM_ROOT').'/src/marketing/InventoryAlertRequestForm.php';
            echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Fixture</title><link rel="stylesheet" href="/public/css/inventory-alert-request.css"><script src="/public/js/inventory-alert-request.js" defer></script></head><body>';
            $scope=['manufacturer'=>'Fixture Make','search'=>'MPN1234'];
            if(isset($_GET['category']))$scope['category_scope']=['selected'=>['1','11','111'],'labels'=>['other','honda','xr'],'paths'=>[['1','11','111'],['2','21','211']]];
            echo FAS\\Marketing\\InventoryAlertRequestForm::render($scope,!isset($_GET['disabled']));echo '</body></html>';return;
        }
        if(in_array($p,['/public/js/inventory-alert-request.js','/public/css/inventory-alert-request.css'],true)){
            header('Content-Type: '.(str_ends_with($p,'.js')?'application/javascript':'text/css'));
            readfile(getenv('FAS_FORM_ROOT').$p);return;
        }
        http_response_code(404);`);
        server=spawn('php',['-d','disable_functions=mail,curl_exec,curl_multi_exec','-S','127.0.0.1:'+p,router],{env:{...process.env,FAS_FORM_ROOT:ROOT},stdio:'ignore'});
        let ready=false;for(let i=0;i<100;i++){try{if((await fetch(origin+'/fixture')).ok){ready=true;break}}catch(_){};await new Promise(r=>setTimeout(r,50))}assert(ready);
        browser=await chromium.launch({headless:true,...(process.env.FAS_FIXTURE_CHROMIUM?{executablePath:process.env.FAS_FIXTURE_CHROMIUM}:{}),args:['--no-sandbox','--disable-dev-shm-usage']});
        for(const width of [320,390,1440])for(const colorScheme of ['light','dark'])for(const category of [false,true]){
            const context=await browser.newContext({viewport:{width,height:1000},colorScheme});
            try{
                const page=await context.newPage(),posts=[];
                await context.route('**/*',r=>{
                    const req=r.request(),url=new URL(req.url());assert.equal(url.origin,origin);
                    if(req.method()==='POST'){
                        assert.equal(url.pathname,'/api/inventory-alert/request');
                        assert.deepEqual(req.postDataJSON(),{email:'fixture@example.invalid',manufacturer:'fixture make',search:'mpn1234',consent_version:'inventory-one-time-v1',consent:true,...(category?{cat1:'1',cat2:'11',cat3:'111'}:{})});
                        posts.push(req.postDataJSON());return r.fulfill({status:202,contentType:'application/json',body:'{"message":"synthetic"}'});
                    }
                    assert.equal(req.method(),'GET');return r.continue();
                });
                await page.goto(origin+'/fixture'+(category?'?category=1':''));
                const email=page.getByRole('textbox',{name:'Email address'}),consent=page.getByRole('checkbox'),button=page.getByRole('button',{name:'Request one-time alert'});
                await page.waitForFunction(()=>!document.querySelector('fieldset').disabled);assert.equal(posts.length,0);
                assert(!(await consent.isChecked()),'No preselected consent');assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
                await email.fill('fixture@example.invalid');await button.click();assert.equal(posts.length,0,'Native required unchecked consent blocks submit');
                await consent.focus();await page.keyboard.press('Space');assert(await consent.isChecked());
                const box=await button.boundingBox();assert(box&&box.height>=44&&box.width>=44&&box.x>=0&&box.x+box.width<=width+1);
                await button.focus();await page.keyboard.press('Enter');
                await page.waitForFunction(()=>document.querySelector('[role=status]').textContent.includes('check your email'));
                assert.equal(posts.length,1);assert(await button.isDisabled());assert.equal(await email.inputValue(),'');assert(!(await consent.isChecked()));
                assert(await page.getByRole('status').evaluate(e=>e===document.activeElement));assert(!page.url().includes('fixture@example.invalid'));
                outcomes.push({width,colorScheme,category,posts:posts.length});
            }finally{await context.close()}
        }
        const nojs=await browser.newContext({javaScriptEnabled:false});try{
            const page=await nojs.newPage();await page.goto(origin+'/fixture');assert(await page.getByRole('button').isDisabled());
            assert.match(await page.locator('body').innerText(),/Enable JavaScript/);
        }finally{await nojs.close()}
        const denied=await browser.newContext();try{const page=await denied.newPage();await page.goto(origin+'/fixture?disabled=1');
            assert.equal(await page.getByRole('button').count(),0);
            let attempts=0;await denied.route('**/*',r=>r.request().method()==='POST'?r.fulfill({status:++attempts===1?503:202,body:'{}'}):r.continue());
            await page.goto(origin+'/fixture');await page.getByRole('textbox',{name:'Email address'}).fill('fixture@example.invalid');
            await page.getByRole('checkbox').check();const button=page.getByRole('button');await button.click();
            await page.waitForFunction(()=>document.querySelector('[role=status]').textContent.includes('try again'));
            assert.equal(attempts,1);assert(await button.evaluate(e=>e===document.activeElement));await button.click();
            await page.waitForFunction(()=>document.querySelector('[role=status]').textContent.includes('check your email'));assert.equal(attempts,2);
        }finally{await denied.close()}
        console.log(JSON.stringify({passed:true,cases:outcomes.length+3,viewports:outcomes,scope:'actual loopback Chromium dormant form, no real recipient/provider'},null,2));
    }finally{if(browser)await browser.close();if(server){server.kill();await new Promise(r=>server.on('close',r))}fs.rmSync(dir,{recursive:true,force:true})}
})().catch(e=>{console.error(e);process.exitCode=1});
