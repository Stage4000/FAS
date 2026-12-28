'use strict';
const {chromium}=require('playwright');
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto');
const origin=process.argv[2];const assets=process.env.FAS_VISUAL_ASSETS||'';
const manifest=assets?JSON.parse(fs.readFileSync(path.join(assets,'manifest.json'))):{};
for(const item of Object.values(manifest))assert.equal(crypto.createHash('sha256').update(fs.readFileSync(path.join(assets,item.file))).digest('hex'),item.sha256);
(async()=>{
 const browser=await chromium.launch({headless:true,...(process.env.FAS_FIXTURE_CHROMIUM?{executablePath:process.env.FAS_FIXTURE_CHROMIUM}:{}),args:['--no-sandbox','--disable-dev-shm-usage']});
 const outcomes=[];
 try {
  for(const width of [390,1440])for(const dark of [false,true]){
   const context=await browser.newContext({viewport:{width,height:1000},colorScheme:dark?'dark':'light'});
   try{
    const posts=[];let releaseOld;
    let holdOld=false;
    await context.route('**/*',async route=>{
      const req=route.request(),url=new URL(req.url());
      if(req.method()==='POST'){
       if(url.origin===origin&&url.pathname==='/api/inventory-alert/request'){
        const data=req.postDataJSON();posts.push(data);
        if(holdOld){holdOld=false;await new Promise(r=>releaseOld=r)}
        return route.fulfill({status:202,contentType:'application/json',body:'{"message":"synthetic"}'});
       }
       return route.abort('blockedbyclient'); // No analytics, newsletter, mail or other writes.
      }
      if(req.method()!=='GET')return route.abort('blockedbyclient');
      if(url.origin===origin)return route.continue();
      const asset=manifest[req.url()];if(asset)return route.fulfill({status:200,contentType:asset.content_type,body:fs.readFileSync(path.join(assets,asset.file))});
      if(req.url()==='https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css'&&process.env.FAS_BOOTSTRAP_CSS)return route.fulfill({status:200,contentType:'text/css',body:fs.readFileSync(process.env.FAS_BOOTSTRAP_CSS)});
      return route.abort('blockedbyclient');
    });
    const page=await context.newPage();await page.goto(origin+'/products?manufacturer=Fixture+Make&search=EXISTS123');
    assert.equal(await page.locator('[data-inventory-alert-form]').count(),0);
    const search=()=>page.locator('#product-search');
    const submit=async value=>{await search().fill(value);await search().press('Enter');await page.waitForFunction(value=>document.querySelector('#product-search')?.value===value&&!document.querySelector('#productsContent .spinner-border'),value);};
    await submit('MISSING-123');
    const root=page.locator('[data-inventory-alert-form]');const button=root.getByRole('button',{name:'Request one-time alert'}),checkbox=root.getByRole('checkbox'),email=root.getByRole('textbox',{name:'Email address'});
    await button.waitFor();assert.equal(await root.count(),1);assert.equal(await page.locator('[data-saved-search-notify]').count(),0);
    await page.waitForFunction(()=>!document.querySelector('[data-inventory-alert-form] fieldset').disabled);
    assert.equal(posts.length,0);assert(!(await checkbox.isChecked()));
    await email.fill('fixture@example.invalid');await button.click();assert.equal(posts.length,0);
    await checkbox.focus();await page.keyboard.press('Space');assert(await checkbox.isChecked());
    assert(await root.evaluate(e=>e.scrollWidth<=e.clientWidth+1));const box=await button.boundingBox();assert(box&&box.height>=44&&box.x>=0&&box.x+box.width<=width+1);
    await button.focus();holdOld=true;await page.keyboard.press('Enter');
    for(let i=0;i<80&&!releaseOld;i++)await new Promise(r=>setTimeout(r,25));assert(releaseOld);
    assert.deepEqual(posts,[{email:'fixture@example.invalid',manufacturer:'fixture make',search:'missing123',consent_version:'inventory-one-time-v1',consent:true}]);
    await submit('EXISTS123');await page.waitForFunction(()=>!document.querySelector('[data-inventory-alert-form]'));
    await submit('MISSING-456');await button.waitFor();await page.waitForFunction(()=>!document.querySelector('[data-inventory-alert-form] fieldset').disabled);
    await email.focus();const pendingSearch=await root.locator('form').getAttribute('data-search');assert.equal(pendingSearch,'missing456');const oldResponse=page.waitForResponse(r=>r.url()===origin+'/api/inventory-alert/request');releaseOld();await oldResponse;
    await page.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))));assert.equal(posts.length,1);assert(await email.evaluate(e=>e===document.activeElement),'Detached response cannot steal focus from current form');
    assert.equal(await email.inputValue(),'');assert(!(await checkbox.isChecked()));
    await email.fill('next@example.invalid');await checkbox.check();await button.click();
    await page.waitForFunction(()=>document.querySelector('[data-inventory-alert-form] [role=status]').textContent.includes('check your email'));
    assert.deepEqual(posts[1],{email:'next@example.invalid',manufacturer:'fixture make',search:'missing456',consent_version:'inventory-one-time-v1',consent:true});
    assert.equal(posts.length,2);assert(await button.isDisabled());assert.equal(await email.inputValue(),'');
    outcomes.push({width,dark,requests:posts.length});
   }finally{await context.close()}
  }
  const nojs=await browser.newContext({javaScriptEnabled:false});try{await nojs.route('**/*',r=>new URL(r.request().url()).origin===origin?r.continue():r.abort());const page=await nojs.newPage();await page.goto(origin+'/products?manufacturer=Fixture+Make&search=MISSING-123');assert(await page.locator('[data-inventory-alert-form] button').isDisabled());assert.match(await page.locator('[data-inventory-alert-form]').innerText(),/Enable JavaScript/);}finally{await nojs.close()}
  console.log(JSON.stringify({passed:true,cases:outcomes.length+1,outcomes,scope:'Real FAS catalog and native AJAX forms; all unrelated writes blocked, mock endpoint only'}));
 }finally{await browser.close()}
})().catch(e=>{console.error(e);process.exitCode=1});
