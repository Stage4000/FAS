'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),crypto=require('node:crypto'),path=require('node:path');
const {chromium}=require('playwright');
const [origin,assets,out]=process.argv.slice(2);
const u=new URL(origin);assert.equal(u.protocol,'http:');assert.equal(u.hostname,'127.0.0.1');assert.equal(u.origin,origin);
const manifest=JSON.parse(fs.readFileSync(path.join(assets,'manifest.json')));
for(const resource of Object.values(manifest))assert.equal(crypto.createHash('sha256').update(fs.readFileSync(path.join(assets,resource.file))).digest('hex'),resource.sha256);
async function setup(browser,width,javaScriptEnabled,short=false){
 const context=await browser.newContext({viewport:{width,height:900},javaScriptEnabled,serviceWorkers:'block'});
 const requests=[],denied=[];
 await context.route('**/*',async route=>{
  const req=route.request(),url=new URL(req.url()),type=req.resourceType();
  if(req.method()!=='GET'){denied.push({path:url.pathname,method:req.method()});return route.abort('blockedbyclient')}
  if(url.origin===origin&&url.pathname==='/api/products.php'&&type==='fetch'){
   const params=url.searchParams;const keys=[...params.keys()];
   if(keys.length===2&&params.get('model')==='P-23-001'&&params.get('include_sidebar')==='1'){
    requests.push(url.search);return route.continue();
   }
   denied.push({path:url.pathname,method:req.method()});return route.abort('blockedbyclient');
  }
  if(['fetch','xhr','websocket','eventsource'].includes(type)){denied.push({path:url.pathname,method:req.method()});return route.abort('blockedbyclient')}
  const cached=manifest[url.href];if(cached)return route.fulfill({path:path.join(assets,cached.file),contentType:cached.content_type,headers:{'access-control-allow-origin':'*'}});
  if(url.origin===origin&&((type==='document'&&url.pathname==='/products'&&(!url.search||(short&&url.searchParams.size===1&&url.searchParams.get('manufacturer')==='Short Maker')))||/^\/(public|gallery)\//.test(url.pathname))){
   if(type==='script'&&['/public/js/analytics.js','/public/js/address-autofill.js'].includes(url.pathname))return route.fulfill({body:'',contentType:'application/javascript'});
   return route.continue();
  }
  return route.abort('blockedbyclient');
 });
 return {context,page:await context.newPage(),requests,denied};
}
async function options(page){return page.locator('#modelFilter').evaluate(select=>Array.from(select.options,o=>({label:o.textContent.trim(),value:o.value})));}
(async()=>{
 const browser=await chromium.launch({headless:true}),rows=[];
 try{
 for(const width of [390,1440])for(const javascript of [false,true]){
  const {context,page,requests,denied}=await setup(browser,width,javascript);
  const row={width,javascript,requests,denied,errors:[]};rows.push(row);page.on('pageerror',error=>row.errors.push(error.message));
  try{
   const response=await page.goto(origin+'/products',{waitUntil:'networkidle'});assert.equal(response.status(),200);assert.equal(new URL(page.url()).origin,origin);
   const before=await options(page);row.originalOptions=before.length;
   assert(before.length>=40,'actual long model list');
   const select=page.locator('#modelFilter');assert(await select.isVisible());
   const finder=page.getByRole('searchbox',{name:'Find a model or part number'});
   if(!javascript){assert.equal(await finder.count(),0);assert.equal(before.length,row.originalOptions);continue;}
   assert(await finder.isVisible(),'actual long list has accessible searchable companion');
   assert.equal(await finder.getAttribute('aria-controls'),'modelFilter');
   const status=page.locator('#modelFilterFinderStatus');
   assert.equal(await status.getAttribute('role'),'status');
   assert.equal(await status.innerText(),`Showing ${before.length-1} of ${before.length-1} options.`);
   await finder.fill('p23001');assert.deepEqual((await options(page)).map(o=>o.value),['','P 23 001','P-23-001']);
   assert.match(await status.innerText(),/Showing 2 of/);
   await finder.fill('P/23/001');assert.deepEqual((await options(page)).map(o=>o.value),['','P/23/001']);
   await finder.fill('p23001');
   assert.equal(await select.inputValue(),'');assert.equal(requests.length,0);assert.equal(new URL(page.url()).search,'');
   await finder.fill('no such synthetic option');assert.deepEqual((await options(page)).map(o=>o.value),['']);assert.equal(await select.inputValue(),'');
   assert.match(await status.innerText(),/Showing 0 of/);
   await finder.fill('');assert.deepEqual(await options(page),before);assert.equal(requests.length,0);
   await finder.fill('P23001');await finder.press('Tab'); // status is not a focus trap, or a selection.
   assert.equal(await select.evaluate(el=>document.activeElement===el),true);
   await Promise.all([page.waitForResponse(r=>r.url().includes('/api/products.php?')&&r.status()===200),select.press('End')]);
   await page.waitForFunction(()=>document.getElementById('modelFilter')?.value==='P-23-001'&&document.getElementById('modelFilterFinder')?.value==='');
   assert.equal(new URL(page.url()).searchParams.get('model'),'P-23-001');assert.equal(requests.length,1);
   assert.equal(await finder.count(),1,'exact one finder reattached after AJAX replacement');
   assert(await finder.isVisible());assert.equal(await select.inputValue(),'P-23-001');
   await finder.fill('no such synthetic option');assert.deepEqual((await options(page)).map(o=>o.value),['','P-23-001']);assert.equal(await select.inputValue(),'P-23-001');
   assert.equal(requests.length,1);assert.equal(new URL(page.url()).searchParams.get('model'),'P-23-001');
   assert.match(await status.innerText(),/Your selected option remains visible/);
   assert.match(await page.locator('#productsContent').innerText(),/1 products found/);
   await finder.fill('');assert.equal((await options(page)).length,before.length);assert.equal(await select.inputValue(),'P-23-001');
   assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false);
   assert.deepEqual(row.errors,[]);assert.deepEqual(denied,[]);
  }finally{await context.close()}
 }
 // A short list keeps the ordinary native dropdown and adds no extra control.
 const short=await setup(browser,390,true,true);
 try{
  const response=await short.page.goto(origin+'/products?manufacturer=Short+Maker',{waitUntil:'networkidle'});assert.equal(response.status(),200);
  assert.equal((await options(short.page)).length,2);
  assert.equal(await short.page.getByRole('searchbox',{name:'Find a model or part number'}).count(),0);
  assert(await short.page.locator('#modelFilter').isVisible());
  assert.deepEqual(short.requests,[]);assert.deepEqual(short.denied,[]);rows.push({short:true,normalNativeOptions:2});
 }finally{await short.context.close()}
 }finally{await browser.close();fs.writeFileSync(path.join(out,'model-finder.json'),JSON.stringify(rows,null,2));console.log(JSON.stringify(rows));}
})().catch(e=>{console.error(e);process.exitCode=1});
