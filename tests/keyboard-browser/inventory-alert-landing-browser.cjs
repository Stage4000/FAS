'use strict';
const {chromium}=require('playwright');
const assert=require('node:assert/strict');
const fs=require('node:fs'),os=require('node:os'),path=require('node:path'),net=require('node:net');
const {spawn}=require('node:child_process');
const ROOT=path.resolve(__dirname,'../..');
const token='a'.repeat(64);
const outcomes=[];
async function port(){
    const s=net.createServer();await new Promise((ok,fail)=>s.listen(0,'127.0.0.1',ok).on('error',fail));
    const p=s.address().port;await new Promise(r=>s.close(r));return p;
}
(async()=>{
    const dir=fs.mkdtempSync(path.join(os.tmpdir(),'fas-alert-landing-')),p=await port(),origin='http://127.0.0.1:'+p;
    let server,browser;
    try{
        const router=path.join(dir,'router.php');
        fs.writeFileSync(router,`<?php
        $p=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
        if(preg_match('~^/inventory-alert/(confirm|cancel)$~',$p,$m)){
            require getenv('FAS_LANDING_ROOT').'/src/marketing/InventoryAlertLanding.php';
            $r=FAS\\Marketing\\InventoryAlertLanding::response($m[1]);http_response_code($r['status']);
            foreach($r['headers'] as $k=>$v)header($k.': '.$v);echo $r['body'];return;
        }
        if(in_array($p,['/public/js/inventory-alert-landing.js','/public/css/inventory-alert-landing.css'],true)){
            header('Content-Type: '.(str_ends_with($p,'.js')?'application/javascript':'text/css'));
            readfile(getenv('FAS_LANDING_ROOT').$p);return;
        }
        http_response_code(404);`);
        server=spawn('php',['-d','disable_functions=mail,curl_exec,curl_multi_exec','-S','127.0.0.1:'+p,router],
            {env:{...process.env,FAS_LANDING_ROOT:ROOT},stdio:'ignore'});
        let ready=false;
        for(let i=0;i<100;i++){try{if((await fetch(origin+'/inventory-alert/confirm')).ok){ready=true;break}}catch(_){};await new Promise(r=>setTimeout(r,50));}
        assert(ready,'Synthetic landing fixture available');
        browser=await chromium.launch({headless:true,...(process.env.FAS_FIXTURE_CHROMIUM?{executablePath:process.env.FAS_FIXTURE_CHROMIUM}:{}),args:['--no-sandbox','--disable-dev-shm-usage']});
        for(const width of [320,390,1440])for(const colorScheme of ['light','dark'])for(const operation of ['confirm','cancel']){
            const context=await browser.newContext({viewport:{width,height:900},colorScheme});
            try{
                const page=await context.newPage(),posts=[];
                await context.route('**/*',async route=>{
                    const req=route.request(),url=new URL(req.url());
                    assert.equal(url.origin,origin,'No external traffic');
                    if(req.method()==='POST'){
                        assert.equal(url.pathname,'/api/inventory-alert/'+operation);assert.deepEqual(req.postDataJSON(),{token,intent:true});
                        posts.push(req.postDataJSON());return route.fulfill({status:202,contentType:'application/json',body:'{"message":"synthetic"}'});
                    }
                    assert.equal(req.method(),'GET');assert(!url.href.includes(token));return route.continue();
                });
                const response=await page.goto(origin+'/inventory-alert/'+operation+'#'+token);
                assert.equal(response.headers()['cache-control'],'private, no-store');assert.equal(response.headers()['referrer-policy'],'no-referrer');
                const button=page.getByRole('button',{name:operation==='confirm'?'Confirm one-time alert':'Cancel one-time alert'});
                await button.waitFor();await page.waitForFunction(()=>!document.getElementById('alert-submit').disabled);
                assert.equal(posts.length,0,'GET and JS initialization do not submit');
                assert.equal(page.url(),origin+'/inventory-alert/'+operation,'Fragment removed from history');
                assert(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1),'No horizontal overflow');
                const box=await button.boundingBox();assert(box&&box.width>=44&&box.height>=44&&box.x>=0&&box.x+box.width<=width+1,'Visible touch and keyboard target');
                await button.focus();await page.keyboard.press(operation==='confirm'?'Enter':'Space');
                await page.waitForFunction(()=>document.getElementById('alert-status').textContent.includes('If your link was valid'));
                assert.equal(posts.length,1);assert(await button.isDisabled());assert(await page.getByRole('status').evaluate(e=>e===document.activeElement));
                assert(!(await page.content()).includes(token),'Raw capability not in DOM');
                await page.reload();assert(await button.isDisabled());assert.equal(posts.length,1,'Reload after fragment removal never submits');
                outcomes.push({width,colorScheme,operation,posts:posts.length});
            }finally{await context.close()}
        }
        for(const fragment of ['', '#bad', '#'+token+'x']){
            const context=await browser.newContext();let posts=0;
            try{
                await context.route('**/*',r=>{if(r.request().method()==='POST'){posts++;return r.abort()}return r.continue()});
                const page=await context.newPage();await page.goto(origin+'/inventory-alert/confirm'+fragment);
                await page.waitForFunction(()=>document.querySelector('#alert-status').textContent.includes('missing or invalid'));
                assert(await page.getByRole('button').isDisabled());assert.equal(posts,0);
            }finally{await context.close()}
        }
        const context=await browser.newContext({javaScriptEnabled:false});
        try{const page=await context.newPage();await page.goto(origin+'/inventory-alert/cancel#'+token);
            assert(await page.getByRole('button').isDisabled());assert.match(await page.locator('body').innerText(),/Enable JavaScript/);}
        finally{await context.close()}
        const errorContext=await browser.newContext();
        try{
            let posts=0;await errorContext.route('**/*',r=>{
                if(r.request().method()==='POST'){posts++;return r.fulfill({status:posts===1?503:202,body:'{}'})}return r.continue();
            });
            const page=await errorContext.newPage();await page.goto(origin+'/inventory-alert/confirm#'+token);
            const button=page.getByRole('button');await button.click();await page.waitForFunction(()=>document.querySelector('#alert-status').textContent.includes('Try again'));
            assert.equal(posts,1);assert(await button.evaluate(e=>e===document.activeElement));await button.click();
            await page.waitForFunction(()=>document.querySelector('#alert-status').textContent.includes('If your link was valid'));assert.equal(posts,2);
        }finally{await errorContext.close()}
        console.log(JSON.stringify({passed:true,cases:outcomes.length+5,viewports:outcomes,scope:'actual local Chromium, loopback synthetic fixture, no provider or real route'},null,2));
    }finally{
        if(browser)await browser.close();if(server){server.kill();await new Promise(r=>server.on('close',r))}
        fs.rmSync(dir,{recursive:true,force:true});
    }
})().catch(e=>{console.error(e);process.exitCode=1});
