/* Test-only approved synthetic color pages; real template, viewer and native canvas. */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const {execFileSync}=require('node:child_process');

const root=path.resolve(__dirname,'../../..');
const palette=['#ddd','#ccc','#aaa','#db9c20','#db2626','#2548db','#25d948'];
const readerVersion='?v=20261228-branded-cover1';
const adapterVersion='?v=20261129-reviewed-text1';
const sourcePaths=new Map([
  ['/public/css/manuals.css','text/css'],
  ['/public/js/manual-reader-loader.mjs'+readerVersion,'application/javascript'],
  ['/public/js/manual-reader.mjs'+readerVersion,'application/javascript'],
  ['/public/js/manual-view-source.mjs'+adapterVersion,'application/javascript']
]);

async function curlOpacityCase(page,base,php,fault=false){
  assert.match(base,/^http:\/\/127\.0\.0\.1:\d+$/);
  // Build opaque, independent synthetic images without loading a real manual.
  const images=await page.evaluate(colors=>colors.map(color=>{
    const canvas=document.createElement('canvas');canvas.width=306;canvas.height=396;
    const context=canvas.getContext('2d');context.fillStyle=color;context.fillRect(0,0,306,396);
    const uri=canvas.toDataURL('image/webp',1);
    if(!uri.startsWith('data:image/webp;base64,'))throw Error('Synthetic WebP encoder unavailable');
    return uri.split(',')[1];
  }),palette);
  const template="function manualsH($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');} $manualViewId=1;$manualPreview=false;$manualTextReady=false;$manualOutlineReady=false;$manualBackUrl='/manuals/';$manualMetadata=['manufacturer'=>'Synthetic','years'=>'2026','title'=>'Opacity fixture','model'=>'','language'=>'']; include 'includes/manual-reader.php';";
  const html='<!doctype html><html><head><link rel="stylesheet" href="/public/css/manuals.css"></head><body>'+execFileSync(php,['-r',template],{cwd:root,encoding:'utf8'})+'</body></html>';
  const requested=[],rejected=[];
  // Only this test page uses the intercepted loopback fixture. No network
  // fallback, no backend/customer data and no PDF/third-party renderer stub.
  await page.route('**/*',async route=>{
    const req=route.request(),u=new URL(req.url()),key=u.pathname+u.search;
    if(req.method()!=='GET'||u.origin!==base){rejected.push({method:req.method(),origin:u.origin});return route.abort();}
    requested.push(key);
    if(key==='/manuals/view.php?id=1')return route.fulfill({contentType:'text/html',body:html});
    if(key==='/manuals/view-manifest.php?id=1')return route.fulfill({json:{complete:true,pages:palette.map(()=>({width:306,height:396})),text_available:false,outline_available:false}});
    const match=key.match(/^\/manuals\/page\.php\?id=1&page=([1-7])&size=1800$/);
    if(match)return route.fulfill({contentType:'image/webp',body:Buffer.from(images[Number(match[1])-1],'base64')});
    if(sourcePaths.has(key))return route.fulfill({contentType:sourcePaths.get(key),body:fs.readFileSync(path.join(root,u.pathname))});
    if(key==='/favicon.ico')return route.fulfill({status:204});
    rejected.push({path:key});return route.abort();
  });

  await page.addInitScript(fault=>{
    const native=Element.prototype.animate,draw=CanvasRenderingContext2D.prototype.drawImage;
    window.__curlOpacity={armed:false,entries:[],faulted:0};
    Element.prototype.animate=function(frames,options){
      const animation=Reflect.apply(native,this,[frames,options]);
      if(window.__curlOpacity.armed&&this.matches('[data-paper]')&&[190,210].includes(animation.effect.getTiming().duration)){
        animation.pause();animation.currentTime=0;window.__curlOpacity.entries.push(animation);
      }
      return animation;
    };
    CanvasRenderingContext2D.prototype.drawImage=function(image,...args){
      // Negative control: omit the blue reverse texture in the synthetic
      // compositor only. Leave actual source page rendering unchanged.
      if(fault&&this.canvas.dataset.cornerCurl&&image instanceof HTMLCanvasElement){
        const rgb=image.getContext('2d').getImageData(Math.floor(image.width/2),Math.floor(image.height/2),1,1).data;
        if(rgb[2]>rgb[0]+40&&rgb[2]>rgb[1]+40){window.__curlOpacity.faulted++;return;}
      }
      return Reflect.apply(draw,this,[image,...args]);
    };
  },fault);
  const ready=async expected=>page.waitForFunction(pages=>{
    const text='Pages '+pages.join('–')+' of 7';
    return document.querySelector('[data-status]')?.textContent===text&&
      !document.querySelector('[data-stage]').hasAttribute('aria-busy')&&
      [...document.querySelectorAll('[data-paper]:not([hidden]) [data-page-label]')].map(e=>e.textContent).join(',')===pages.join(',')&&
      !document.querySelector('[data-corner-curl]');
  },expected);
  const response=await page.goto(base+'/manuals/view.php?id=1#page=4');
  assert.equal(response.status(),200);await ready([4,5]);
  const geometry=await page.evaluate(()=>{
    const stage=document.querySelector('[data-stage]'),box=stage.getBoundingClientRect(),rects=[...document.querySelectorAll('[data-paper]:not([hidden]) canvas')].map(c=>c.getBoundingClientRect());
    const [left,right]=rects,style=getComputedStyle(stage);
    return {equalSizes:Math.abs(left.width-right.width)<.1&&Math.abs(left.height-right.height)<.1,w:right.width,h:right.height,
      spine:right.left-box.left-stage.clientLeft,top:right.top-box.top-stage.clientTop,stageW:stage.clientWidth,stageH:stage.clientHeight,
      padL:parseFloat(style.paddingLeft),padR:parseFloat(style.paddingRight)};
  });
  assert(geometry.equalSizes&&geometry.w>100&&geometry.h>100,'Wide equal-size fixture spread required for sampling');
  await page.evaluate(()=>{window.__curlOpacity.armed=true;document.querySelector('[data-stage]').focus();});
  await page.keyboard.press('ArrowRight');
  const observations=[];
  for(const [index,fraction,minSamples] of [[0,.95,5],[1,.4,20]]){
    await page.waitForFunction(index=>window.__curlOpacity.entries.length===index+1&&!!document.querySelector('[data-corner-curl]'),index);
    await page.evaluate(({index,fraction})=>{
      const a=window.__curlOpacity.entries[index];a.currentTime=a.effect.getTiming().duration*fraction;
    },{index,fraction});
    await page.waitForFunction(index=>{
      const a=window.__curlOpacity.entries[index],surface=document.querySelector('[data-corner-curl]');
      return a&&!a.pending&&a.playState==='paused'&&surface&&Math.abs(Number(surface.dataset.progress)-(index/2+a.effect.getComputedTiming().progress/2))<.001;
    },index);
    const value=await page.evaluate(async g=>{
      const {cornerFold}=await import('/public/js/manual-reader.mjs?v=20261228-branded-cover1');
      const c=document.querySelector('[data-corner-curl]'),progress=Number(c.dataset.progress),ctx=c.getContext('2d');
      const endSpine=g.padL+Math.max(0,(g.stageW-g.padL-g.padR-2*g.w)/2)+g.w;
      const spine=g.spine+(endSpine-g.spine)*progress;
      let samples=0,correct=0;const mismatches=[];
      // Grid points strictly inside the source paper, on the flat reverse
      // face beyond the cylindrical/boundary band. Never count transparent
      // stage pixels outside the polygon, or anti-aliased fold edges.
      for(let ix=1;ix<=9;ix++)for(let iy=1;iy<=9;iy++){
        const q=cornerFold(ix*g.w/10,iy*g.h/10,progress,g.w,g.h);
        if(!q.back||q.shade>.121)continue;
        const x=spine+q.x,y=g.top+q.y;
        if(x<8||x>g.stageW-8||y<8||y>g.stageH-8)continue;
        const rgba=[...ctx.getImageData(Math.round(x*c.width/g.stageW),Math.round(y*c.height/g.stageH),1,1).data];
        samples++;
        if(rgba[3]>=250&&rgba[2]>rgba[0]+40&&rgba[2]>rgba[1]+40)correct++;
        else if(mismatches.length<6)mismatches.push({ix,iy,rgba});
      }
      return {progress,samples,correct,mismatches};
    },geometry);
    assert(value.progress>.3&&value.progress<.95&&value.samples>=minSamples,'Meaningful held reverse-face interior geometry required');
    observations.push(value);
    await page.evaluate(index=>window.__curlOpacity.entries[index].finish(),index);
  }
  await ready([6,7]);
  const faulted=await page.evaluate(()=>window.__curlOpacity.faulted);
  assert.deepEqual(rejected,[],'Synthetic viewer must stay inside exact local fixture routes');
  assert(requested.some(key=>key==='/manuals/page.php?id=1&page=6&size=1800'),'Blue source page must be requested');
  if(fault){
    assert(faulted>0,'Negative draw omission must actually execute');
    assert(observations.every(value=>value.correct===0),'Omitted reverse texture must fail the opacity/color observation in both phases');
  }else{
    assert.equal(faulted,0);
    assert(observations.every(value=>value.correct===value.samples),'Every selected reverse-face interior sample must display opaque blue, not underlying page color');
  }
  return {fault,geometry,observations,faulted,requested};
}
module.exports={curlOpacityCase};
