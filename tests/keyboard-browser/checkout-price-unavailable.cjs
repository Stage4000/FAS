'use strict';
// Actual checkout PHP in the existing loopback-only fixture; all provider/API writes denied.
// Product-check responses are synthetic and scoped to exact GET requests.
const assert=require('node:assert/strict'),fs=require('fs'),crypto=require('crypto'),path=require('path');
const {chromium}=require('playwright');
const [origin,assets,out]=process.argv.slice(2);
const local=new URL(origin);
assert.equal(local.protocol,'http:');assert.equal(local.hostname,'127.0.0.1');assert.equal(local.origin,origin);
const manifest=JSON.parse(fs.readFileSync(path.join(assets,'manifest.json')));
for(const e of Object.values(manifest))assert.equal(crypto.createHash('sha256').update(fs.readFileSync(path.join(assets,e.file))).digest('hex'),e.sha256);
const seeds=[{id:'1',name:'Synthetic part',price:10,quantity:1,stock:5},{id:'2',name:'Other part',price:7,quantity:1,stock:5}];const raw=' '+JSON.stringify(seeds)+'\n';
(async()=>{
const browser=await chromium.launch({headless:true}),rows=[];
try{for(const width of [390,1440])for(const mode of ['valid','unchanged','unknown-price','outage','unavailable']){
const ctx=await browser.newContext({viewport:{width,height:844},serviceWorkers:'block'});
await ctx.addInitScript(raw=>{localStorage.setItem('flipandstrip_cart',raw);window.__fixtureReady=0;document.addEventListener('fas:checkout-ready',()=>window.__fixtureReady++);},raw);
const page=await ctx.newPage(),row={width,mode,reads:[],blocked:[],alerts:[],errors:[]};
page.on('dialog',async d=>{row.alerts.push(d.message());await d.accept()});page.on('pageerror',e=>row.errors.push(e.message));
await ctx.route('**/*',async route=>{
 const req=route.request(),u=new URL(req.url()),t=req.resourceType();
 if(req.method()==='GET'&&u.origin===origin&&t==='fetch'&&u.pathname==='/api/product-check.php'&&/^\?id=[12]$/.test(u.search)){
  row.reads.push(u.search);if(u.search==='?id=2'&&mode==='outage')return route.fulfill({status:503,json:{error:'Synthetic transport unavailable'}});
  const data={exists:true,active:true,unit_price_cents:u.search==='?id=1'?(mode==='unchanged'?1000:1200):700};
  if(u.search==='?id=2'&&mode==='unknown-price')data.unit_price_cents=null;
  if(u.search==='?id=2'&&mode==='unavailable'){data.unit_price_cents=null;data.price_available=false}
  return route.fulfill({status:200,json:data});
 }
 if(req.method()!=='GET'||['fetch','xhr','websocket','eventsource'].includes(t)){row.blocked.push({path:u.pathname,method:req.method(),type:t,local:u.origin===origin});return route.abort('blockedbyclient')}
 const cached=manifest[u.href];if(cached)return route.fulfill({path:path.join(assets,cached.file),contentType:cached.content_type,headers:{'access-control-allow-origin':'*'}});
 if(u.origin===origin&&((t==='document'&&u.pathname==='/checkout'&&!u.search)||/^\/(public|gallery)\//.test(u.pathname))){
   if(t==='script'&&['/public/js/analytics.js','/public/js/address-autofill.js'].includes(u.pathname))return route.fulfill({contentType:'application/javascript',body:''});
   return route.continue();
 }
 row.blocked.push({path:u.pathname,method:req.method(),type:t,local:u.origin===origin});return route.abort('blockedbyclient');
});
try{
 const res=await page.goto(origin+'/checkout',{waitUntil:'networkidle'});assert.equal(res.status(),200);assert.equal(new URL(page.url()).origin,origin); assert.equal(await page.locator('h1').first().innerText(),'Checkout');
 await page.waitForTimeout(200);
 Object.assign(row,await page.evaluate(()=>({ready:window.__fixtureReady,raw:localStorage.getItem('flipandstrip_cart'),items:window.cart?.cart,summary:document.getElementById('checkout-items')?.textContent,notice:document.getElementById('checkout-price-updated')?.hidden,unavailable:document.getElementById('checkout-price-unavailable')?.hidden,unavailableText:document.getElementById('checkout-price-unavailable')?.textContent,role:document.getElementById('checkout-price-unavailable')?.getAttribute('role'),overflow:document.documentElement.scrollWidth>innerWidth})));
 rows.push(row);
 assert.deepEqual(row.reads,['?id=1','?id=2']);assert.equal(row.raw,raw);const ready=['valid','unchanged'].includes(mode);assert.equal(row.ready,ready?1:0);
 assert.equal(row.errors.length,0);assert.equal(row.overflow,false);
 assert.equal(row.items.length,2);assert.deepEqual(row.items.map(i=>i.price),mode==='valid'?[12,7]:[10,7]);
 assert.equal(row.notice,mode!=='valid');
 assert.equal(row.unavailable,mode!=='unavailable','known price unavailable must expose durable inline guidance');
 if(mode==='unavailable'){
  assert.equal(row.role,'alert');assert.deepEqual(row.alerts,[]);
  assert.match(row.unavailableText,/price is currently unavailable/i);assert.match(row.unavailableText,/saved cart has not changed/i);
  const warning=page.locator('#checkout-price-unavailable');assert(await warning.isVisible());
  const link=warning.getByRole('link',{name:'Review your cart'});assert(await link.isVisible());assert.equal(await link.getAttribute('href'),'/cart');
  const r=await warning.boundingBox();assert(r&&r.width>0&&r.height>0&&r.x>=0&&r.x+r.width<=width+1);
 }else if(mode==='unknown-price')assert.deepEqual(row.alerts,['The current item price could not be checked. Reload checkout before paying.']);
 else if(mode==='outage')assert.deepEqual(row.alerts,['Synthetic transport unavailable']);
 else assert.deepEqual(row.alerts,[]);
 assert.equal(row.blocked.some(x=>/process-order|create-order|capture|shipping-rates|shipping-estimate/.test(x.path)),false);
 if(!ready)assert.deepEqual(row.blocked.filter(x=>x.method!=='GET'),[]);
}finally{await ctx.close()}
}}finally{await browser.close();fs.writeFileSync(path.join(out,'checkout-price-unavailable.json'),JSON.stringify(rows,null,2));console.log(JSON.stringify({variants:rows.length,rows:rows.map(({width,mode,reads,alerts,ready,notice,unavailable})=>({width,mode,reads,alerts,ready,notice,unavailable}))}));}
})().catch(e=>{console.error(e);process.exitCode=1});
