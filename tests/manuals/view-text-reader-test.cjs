/* Deterministic actual-reader focus/cancellation regression; no browser launch. */
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const sourcePath=process.env.MANUAL_READER_SOURCE||__dirname+'/../../public/js/manual-reader.mjs';
const watchdog=setTimeout(()=>{throw new Error('Public reader test did not settle');},5000);
let checks=0;const check=(v,m)=>{assert.ok(v,m);checks++;};
async function fixture(){
 const nodes=new Map(),events=new Map(),requests=[];let destroys=0;
 const element=(tag='DIV')=>({tagName:tag,style:{setProperty(k,v){this[k]=v;}},dataset:{},children:[],attributes:{},listeners:{},clientWidth:600,hidden:false,disabled:true,value:'',textContent:'',
  addEventListener(t,f){this.listeners[t]=f;},setAttribute(k,v){this.attributes[k]=v;},removeAttribute(k){delete this.attributes[k];},append(...v){this.children.push(...v);},replaceChildren(...v){this.children=v;},replaceWith(){},focus(){context.document.activeElement=this;this.focusCalls=(this.focusCalls||0)+1;},getContext(){return{};},querySelector(s){this.nodes??=new Map();if(!this.nodes.has(s))this.nodes.set(s,element());return this.nodes.get(s);}});
 const root=element();root.dataset.viewManualId='1';root.querySelector=s=>{if(!nodes.has(s))nodes.set(s,element());return nodes.get(s);};
 const papers=[element(),element()];root.querySelectorAll=s=>s==='[data-paper]'?papers:[];
 const textPanel={open:false,addEventListener(){}};root.querySelector('[data-page-text]').closest=()=>textPanel;
 const pdf={numPages:2,async getPage(n){return{getViewport:({scale})=>({width:300*scale,height:400*scale}),render:()=>({promise:Promise.resolve(),cancel(){}}),async getTextContent(){return{items:[{str:'Synthetic visible text'}]};}};},
 async getOutline(){return[];},findText(term,{signal}){return new Promise((resolve,reject)=>requests.push({term,signal,resolve,reject}));},destroy(){destroys++;}};
 let reloads=0,engineImports=0;
 const context={console,URL,URLSearchParams,AbortController,setTimeout,clearTimeout,fetch:async()=>({ok:true,headers:{get:key=>key==='Content-Type'?'application/json':null},text:async()=>JSON.stringify({complete:true,pages:[{},{}],text_available:true})}),mockViewImport:async()=>({viewDocument:()=>pdf}),history:{replaceState(){}},location:{href:'https://example.test/manuals/view.php?id=1',origin:'https://example.test',hash:'',reload(){reloads++;}},getComputedStyle:()=>({paddingLeft:'0',paddingRight:'0'}),ResizeObserver:class{observe(){}disconnect(){}},document:{querySelector:()=>root,createElement:tag=>element(tag.toUpperCase()),createDocumentFragment:()=>element(),addEventListener(){}},window:{matchMedia:()=>({matches:true,addEventListener(){}}),addEventListener(t,f){events.set(t,f);},devicePixelRatio:1},pdfjs:{GlobalWorkerOptions:{},AnnotationMode:{DISABLE:0},getDocument:()=>({promise:Promise.resolve(pdf),destroy(){destroys++;return Promise.resolve();}})}};
 context.mockPdfImport=()=>{engineImports++;throw Error("Public must never import PDF.js");};vm.createContext(context);const source=fs.readFileSync(sourcePath,'utf8').replace(/^import .*;\n/,'').replace("const vendor = new URL('../vendor/pdfjs-6.5.438/', import.meta.url).href;","const vendor = 'https://example.test/vendor/';").replaceAll('export ','').replace('if (root) initialize(root);','if (root) globalThis.initialized=initialize(root);');vm.runInContext(source.replace("import('../vendor/pdfjs-6.5.438/pdf.mjs')", 'globalThis.mockPdfImport()').replace(/import\('\.\/manual-view-source\.mjs\?[^']+'\)/, 'globalThis.mockViewImport()'),context);await context.initialized;assert.equal(root.querySelector('[data-status]').textContent,'Page 1 of 2');
 const get=s=>root.querySelector(s),flush=async()=>{for(let i=0;i<12;i++)await Promise.resolve();};
 return{nodes,root,papers,requests,context,get,flush,get reloads(){return reloads;},get engineImports(){return engineImports;},show(persisted){events.get('pageshow')({persisted});},submit(term='needle'){get('[data-search-input]').value=term;return get('[data-search-form]').listeners.submit({preventDefault(){}});},stop(){get('[data-search-cancel]').listeners.click();},hide(persisted){events.get('pagehide')({persisted});},get destroys(){return destroys;}};
}
(async()=>{
 const result={matches:[{page:2,excerpt:'Synthetic phrase'}],truncated:false};
 let t=await fixture();check(t.engineImports===0,'public initialization does not load PDF.js');
 let pending=t.submit('phrase');check(t.requests.length===1,'one server search owns one request');t.stop();
 check(t.requests[0].signal.aborted,'Stop aborts active public search');
 t.requests[0].resolve(result);await pending;
 check(t.get('[data-search-results]').children.length===0,'late stopped search cannot append results');
 check(t.get('[data-search-status]').textContent.startsWith('Search stopped'),'late search preserves Stop explanation');
 const old=t.submit('old'),newer=t.submit('new');check(t.requests[1].signal.aborted,'replacement aborts older search');
 t.requests[2].resolve(result);await newer;t.requests[1].resolve({matches:[],truncated:false});await old;
 check(t.get('[data-search-results]').children.length===1,'older completion cannot erase newer results');
 check(t.get('[data-search-status]').textContent==='1 matching page.','newer search owns final count');
 for(const persisted of [false,true]){
  t=await fixture();pending=t.submit();
  t.get('[data-page-text]').append({textContent:'retained text'});
  t.get('[data-search-results]').append({textContent:'retained result'});
  t.get('[data-outline-list]').append({textContent:'retained section'});
  t.hide(persisted);
  check(t.requests[0].signal.aborted&&t.destroys===1,'departure aborts request and destroys public source: '+persisted);
  for(const selector of ['[data-page-text]','[data-search-results]','[data-outline-list]'])check(t.get(selector).children.length===0,'departure clears public text DOM: '+selector+' '+persisted);
  check(t.papers.every(p=>p.querySelector('canvas').width===0),'departure clears canvas backing stores: '+persisted);
  if(persisted)check(t.root.style.display==='none','persisted departure hides whole public reader including text');
  t.requests[0].resolve(result);await pending;check(t.get('[data-search-results]').children.length===0,'late departed search cannot restore text: '+persisted);
  t.show(false);check(t.reloads===0,'ordinary pageshow does not reload');
  t.show(true);check(t.reloads===1,'persisted restore requires fresh authorization');
 }
 clearTimeout(watchdog);console.log(checks+' public reader ownership/history checks passed; deterministic stubs, not native history restoration.');
})().catch(e=>{clearTimeout(watchdog);console.error(e);process.exitCode=1;});
