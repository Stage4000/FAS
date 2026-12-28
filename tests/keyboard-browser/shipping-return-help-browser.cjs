'use strict';
const {chromium}=require('playwright');
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto');
const origin=process.argv[2];assert.equal(new URL(origin).hostname,'127.0.0.1');
const assets=process.env.FAS_VISUAL_ASSETS;assert(assets,'Verified public presentation asset cache required');
const manifest=JSON.parse(fs.readFileSync(path.join(assets,'manifest.json')));
for(const value of Object.values(manifest))assert.equal(crypto.createHash('sha256').update(fs.readFileSync(path.join(assets,value.file))).digest('hex'),value.sha256);
(async()=>{
 const browser=await chromium.launch({headless:true,...(process.env.FAS_FIXTURE_CHROMIUM?{executablePath:process.env.FAS_FIXTURE_CHROMIUM,args:['--no-sandbox','--disable-dev-shm-usage']}: {})});
 const results=[];
 try {
  for(const width of [320,1440])for(const theme of ['light','dark'])for(const js of [false,true]){
   const context=await browser.newContext({viewport:{width,height:900},colorScheme:theme,javaScriptEnabled:js,reducedMotion:'reduce',serviceWorkers:'block'});
   try{
    // Real checkout intentionally redirects an empty cart; seed one disposable public item.
    await context.addInitScript(()=>{if(location.pathname==='/checkout')localStorage.setItem('flipandstrip_cart',JSON.stringify([{id:'1',name:'Synthetic test part',price:100,quantity:1,stock:1}]));});
    const writes=[];
    await context.route('**/*',async route=>{
      const r=route.request(),u=new URL(r.url());
      if(r.method()!=='GET'){writes.push([u.origin,u.pathname]);return route.abort('blockedbyclient');}
      if(manifest[u.href]){const v=manifest[u.href];return route.fulfill({path:path.join(assets,v.file),contentType:v.content_type,headers:{'access-control-allow-origin':'*'}});}
      if(u.origin!==origin)return route.abort('blockedbyclient');
      if(u.pathname==='/api/product-check.php'&&u.search==='?id=1'&&r.resourceType()==='fetch')return route.continue();
      if(/^(\/public\/|\/gallery\/)/.test(u.pathname)||['/product/1/synthetic-test-part','/checkout','/contact'].includes(u.pathname))return route.continue();
      return route.abort('blockedbyclient');
    });
    for(const route of ['/product/1/synthetic-test-part','/checkout']){
      const page=await context.newPage();assert.equal((await page.goto(origin+route,{waitUntil:'networkidle'})).status(),200);
      await page.evaluate(t=>document.documentElement.setAttribute('data-theme',t),theme);
      const help=page.getByRole('link',{name:'Shipping and return help',exact:true});assert.equal(await help.count(),1,JSON.stringify({width,theme,js,route,url:page.url()}));assert(await help.isVisible());
      await help.focus();await page.keyboard.press('Enter');await page.waitForURL(origin+'/contact#shipping-returns');
      await page.evaluate(t=>document.documentElement.setAttribute('data-theme',t),theme);
      const section=page.locator('#shipping-returns');assert(await section.getByRole('heading',{name:'Shipping and return help'}).isVisible());
      const metrics=await section.evaluate(e=>{const b=e.getBoundingClientRect(),n=document.querySelector('.navbar').getBoundingClientRect();return {left:b.left,right:b.right,top:b.top,navBottom:n.bottom,width:innerWidth,height:innerHeight,scroll:document.documentElement.scrollWidth};});
      assert(metrics.left>=0&&metrics.right<=metrics.width+1&&metrics.scroll===metrics.width,'Help content remains inside viewport');
      assert(metrics.top>=Math.max(0,metrics.navBottom)-2&&metrics.top<metrics.height,'Fragment is not obscured by sticky navbar');
      const support=section.locator('#direct-support');const email=support.getByRole('link',{name:'support@flipandstrip.com'});const sms=support.getByRole('link',{name:'407 308 5294'});
      assert(await email.isVisible());assert(await sms.isVisible());await email.focus();await page.keyboard.press('Tab');assert(await sms.evaluate(e=>e===document.activeElement),'Existing direct support links follow native keyboard order');
      await page.close();results.push({width,theme,js,route});
    }
    // Existing analytics code may attempt to POST under JS; route policy blocks
    // it and all other writes. Only explicit native read-only navigation ran.
    assert(!writes.some(([,p])=>/process-order|create-order|capture|shipping-rates|shipping-estimate|contact-form/.test(p)),'No attempted checkout, contact or shipping write');
   }finally{await context.close();}
  }
 }finally{await browser.close();}
 console.log(JSON.stringify({passed:results.length===16,cases:results.length,results,scope:'Actual isolated product, checkout, contact and direct support native GET navigation; no email, payment or provider operations'}));
 assert.equal(results.length,16);
})().catch(e=>{console.error(e);process.exitCode=1;});
