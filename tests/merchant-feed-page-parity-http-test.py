"""Actual local PHP feed and product-page evidence for the offline parity checker."""
from pathlib import Path
import copy,importlib.util,json,os,re,shutil,socket,sqlite3,subprocess,sys,tempfile,time,urllib.error,urllib.request,urllib.parse,xml.etree.ElementTree as ET
ROOT=Path(__file__).resolve().parents[1];SCRIPT=ROOT/'scripts/check-merchant-feed.py';sys.dont_write_bytecode=True
spec=importlib.util.spec_from_file_location('checker',SCRIPT);checker=importlib.util.module_from_spec(spec);spec.loader.exec_module(checker)
G=checker.GOOGLE
with tempfile.TemporaryDirectory(prefix='fas-merchant-page-parity-') as state:
    base=Path(state);site=base/'site';site.mkdir();snap=base/'snapshots';snap.mkdir()
    for name in ['src','includes','public']:
        shutil.copytree(ROOT/name,site/name,ignore=shutil.ignore_patterns('config.php','config.local.php','config.production.php','uploads','*.log','*.db','*.sqlite'))
    for name in ['product.php','google-merchant-feed.php','404.php']:shutil.copy2(ROOT/name,site/name)
    (site/'src/config/config.php').write_text("<?php return ['database'=>['path'=>__DIR__.'/../../database/flipandstrip.db'],'site'=>['url'=>'https://flipandstrip.com','timezone'=>'UTC'],'ebay'=>['store_name'=>''],'google_analytics'=>['enabled'=>false],'tawk'=>['enabled'=>false],'turnstile'=>['enabled'=>false]];")
    (site/'gallery').mkdir();(site/'database').mkdir();dbfile=site/'database/flipandstrip.db'
    for name in ['default.jpg','fas-leading.jpg']:
        subprocess.run(['php','-r','$im=imagecreatetruecolor(16,16);imagejpeg($im,$argv[1]);imagedestroy($im);',str(site/'gallery'/name)],check=True)
    with sqlite3.connect(dbfile) as db:
        db.executescript((ROOT/'tests/fixtures/security-catalog.sql').read_text());db.execute('DELETE FROM products');db.execute('ALTER TABLE products ADD COLUMN website_override_cents INTEGER')
        cases=[(6331,'10196 FAS',75,None,'Used',2,1,'https://example.invalid/hero.jpg',['https://example.invalid/side.jpg','https://example.invalid/hero.jpg']),
            (6333,'10196 FAS',75,6599,'New',1,1,'/gallery/fas-leading.jpg',[]),
            (11,'SOLD-11',None,None,'Refurbished',0,1,'https://example.invalid/sold.jpg',[]),
            (12,'NO-PHOTO',None,None,'Used',1,1,None,[]),
            (13,'DAMAGED',None,None,'For parts or not working',1,1,'https://example.invalid/damaged.jpg',[]),
            (14,'HIDDEN',None,None,'Used',1,0,'https://example.invalid/hidden.jpg',[]),
            (16,'PRICE-UNAVAILABLE',None,'invalid-override', 'Used',1,1,'https://example.invalid/unavailable.jpg',[])]
        db.executemany("""INSERT INTO products(id,name,sku,description,price,sale_price,website_override_cents,condition_name,quantity,is_active,show_on_website,category,manufacturer,model,image_url,images,source,created_at) VALUES(?,?,?,'Fixture only',100,?,?,?,?,1,?,'motorcycle','Honda','XR',?,?,'manual','2026-01-01')""",[(i,'Fixture '+str(i),sku,sale,override,condition,qty,visible,img,json.dumps(gallery)) for i,sku,sale,override,condition,qty,visible,img,gallery in cases])
        before=db.execute('SELECT * FROM products ORDER BY id').fetchall()
    env={k:v for k,v in os.environ.items() if not k.startswith('FAS_')};env.update(FAS_SECURITY_DB_PATH=str(base/'private/security.sqlite'),FAS_GROWTH_DB_PATH=str(base/'private/growth.sqlite'),ANALYTICS_IP_GEO_ENABLED='0')
    router=base/'router.php';router.write_text(r'''<?php
    $_SERVER['SERVER_NAME']='flipandstrip.com';$p=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
    if(preg_match('~^/product/([0-9]+)/[^/]+$~',$p,$m)){$_GET['id']=$m[1];require $_SERVER['DOCUMENT_ROOT'].'/product.php';return true;}
    return false;''')
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    origin=f'http://127.0.0.1:{port}'
    class NoRedirect(urllib.request.HTTPRedirectHandler):
        def redirect_request(self,*args):return None
    client=urllib.request.build_opener(NoRedirect)
    def request(path):
        assert path.startswith('/') and not path.startswith('//')
        try:r=client.open(origin+path,timeout=8)
        except urllib.error.HTTPError as e:r=e
        with r:return r.status,r.read()
    with (base/'server.log').open('w') as log:
        server=subprocess.Popen(['php','-d','disable_functions=mail,curl_exec,curl_multi_exec','-S',f'127.0.0.1:{port}','-t',str(site),str(router)],env=env,stdout=log,stderr=log)
        try:
            for _ in range(50):
                try:status,feed=request('/google-merchant-feed.php');break
                except OSError:time.sleep(.1)
            else:raise RuntimeError('Loopback fixture not ready')
            assert status==200
            items=ET.fromstring(feed).findall('./channel/item');by_id={x.findtext(G+'id'):x for x in items}
            assert set(by_id)=={'FAS-P6331','FAS-P6333','SOLD-11','NO-PHOTO','DAMAGED'},(set(by_id),feed)
            manifest=[];originals={}
            for index,(identity,item) in enumerate(by_id.items()):
                url=item.findtext('link');assert url.startswith('https://flipandstrip.com/product/')
                status,body=request(urllib.parse.urlsplit(url).path);assert status==200,(identity,status)
                filename=f'page-{index}.html';(snap/filename).write_bytes(body);originals[identity]=body
                manifest.append({'id':identity,'url':url,'status':status,'html_file':filename})
            def report(rows=manifest,xml=feed):return checker.inspect_page_parity(xml,rows,snap)
            def row(identity,value=None):
                value=value or report();return next(x for x in value['items'] if x['id']==identity)
            checks=0
            def check(ok,why):
                global checks
                if not ok:raise AssertionError(why+'\n'+json.dumps(report(),indent=2))
                checks+=1
            r=report()
            check(r['matched']==3 and r['mismatched']==1 and r['not_checked']==1 and r['status']=='incomplete','Actual page/feed matches mapped unique IDs, sold and explicit distinctions')
            for identity in ['FAS-P6331','FAS-P6333','SOLD-11']:
                check(row(identity,r)['status']=='match' and set(row(identity,r)['fields'].values())=={'match'},'Actual schema, stable offer, exact effective price and hero '+identity)
            check(row('NO-PHOTO',r)['fields']['lead_image']=='not_checked' and row('NO-PHOTO',r)['status']=='not_checked','Placeholder is not actual source photo evidence')
            check(row('DAMAGED',r)['fields']['condition']=='mismatch','Actual DamagedCondition vs Merchant used disclosed, no automatic change')
            check(by_id['FAS-P6331'].findtext(G+'sale_price')=='75.00 USD' and by_id['FAS-P6333'].findtext(G+'sale_price') is None and by_id['FAS-P6333'].findtext(G+'price')=='65.99 USD','Actual sale vs override semantics exercised')
            check(by_id['SOLD-11'].findtext(G+'availability')=='out_of_stock','Sold visible item retained, not treated as hidden')
            selected=next(x for x in manifest if x['id']=='FAS-P6331');file=snap/selected['html_file'];raw=originals['FAS-P6331'].decode()
            baseline=row('FAS-P6331',r)
            def mutate_schema(body,operation):
                pattern=r'<script type="application/ld\+json">(.*?)</script>'
                def replace(m):
                    val=json.loads(m.group(1));nodes=val if isinstance(val,list) else [val]
                    for item in nodes:
                        if item.get('@type')=='Product':operation(item)
                    return '<script type="application/ld+json">'+json.dumps(val)+'</script>'
                return re.sub(pattern,replace,body,flags=re.S)
            primary='<span class="product-price display-4 fw-bold text-danger">$75.00</span>'
            check(raw.count(primary)==1,'Actual source has one exact current primary price markup')
            for identity in ['FAS-P6331','FAS-P6333','SOLD-11']:
                check(row(identity,r)['fields']['primary_price_text']=='match' and row(identity,r)['primary_price_evidence']=='verified','Actual primary price text matches sale/override/regular sold RSS '+identity)
            file.write_text(raw.replace(primary,primary.replace('$75.00','$83.00')))
            changed=row('FAS-P6331');original_fields={k:v for k,v in changed['fields'].items() if k!='primary_price_text'}
            check(changed['status']=='mismatch' and changed['fields']['primary_price_text']=='mismatch' and set(original_fields.values())=={'match'},'Only actual primary displayed amount differs while all original five fields match')
            check('$83.00' not in json.dumps(changed),'Raw primary price text is not emitted in parity evidence')
            # Existing strike-through price and unrelated card text are never
            # interpreted as the primary price.
            crossed='<small class="text-muted text-decoration-line-through ms-2 fs-5">$100.00</small>'
            check(raw.count(crossed)==1,'Actual sale renders separate original struck-through price')
            file.write_text(raw.replace(crossed,crossed.replace('$100.00','$94.00'))+'<div>'+primary.replace('$75.00','$7.00')+'</div>')
            check(row('FAS-P6331')['fields']['primary_price_text']=='match','Crossed-out and related prices cannot override exact overview')
            file.write_text(raw.replace(primary,''))
            changed=row('FAS-P6331');check(changed['status']=='not_checked' and changed['primary_price_evidence']=='missing' and changed['fields']['primary_price_text']=='not_checked','Missing primary text distinct from a real mismatch even with crossed-out price')
            file.write_text(raw.replace(primary,primary+primary))
            changed=row('FAS-P6331');check(changed['status']=='not_checked' and changed['primary_price_evidence']=='ambiguous','Duplicate primary spans are ambiguous')
            file.write_text(raw.replace('</body>','<section class="product-overview" aria-label="Product overview">'+primary+'</section></body>'))
            check(row('FAS-P6331')['primary_price_evidence']=='ambiguous','Duplicate overview never selects an arbitrary winner')
            for replacement in [primary.replace('<span ','<span hidden '),'<div hidden>'+primary+'</div>',
                    '<template>'+primary+'</template>',primary.replace('<span ','<span class="product-price" '),
                    '<s>'+primary+'</s>','<del>'+primary+'</del>','<strike>'+primary+'</strike>',
                    '<div class="line-through">'+primary+'</div>',
                    '<div style="text-decoration:line-through">'+primary+'</div>',
                    '<div style="text-decoration-line:underline line-through !important">'+primary+'</div>',
                    '<div style="display:none" style="display:block">'+primary+'</div>',
                    '<div aria-hidden="true" aria-hidden="false">'+primary+'</div>',
                    '<div class="d-none" class="plain">'+primary+'</div>',
                    primary.replace('$75.00','<b>$75.00</b>'),primary.replace('$75.00','$7,5.00'),
                    primary.replace('$75.00','$75.001'),primary.replace('$75.00','$0.00'),
                    primary.replace('fw-bold','fw-bold visually-hidden'),primary.replace('span','small')]:
                file.write_text(raw.replace(primary,replacement))
                changed=row('FAS-P6331');check(changed['status']=='not_checked' and changed['fields']['primary_price_text']=='not_checked' and changed['primary_price_evidence']=='invalid','Malformed, explicitly hidden, struck-through or ambiguous ancestry is not comparable')
                check({k:v for k,v in changed['fields'].items() if k!='primary_price_text'}=={k:v for k,v in baseline['fields'].items() if k!='primary_price_text'},'Primary-only adverse markup preserves other evidence fields')
            file.write_text(raw.replace(primary,'<span class="product-price h2 fw-bold">Price unavailable</span>'))
            check(row('FAS-P6331')['primary_price_evidence']=='unavailable' and row('FAS-P6331')['fields']['primary_price_text']=='not_checked','Explicit unavailable primary price not guessed')
            changed_xml=ET.fromstring(feed);changed_offer=next(x for x in changed_xml.findall('./channel/item') if x.findtext(G+'id')==selected['id'])
            for key in ('price','sale_price'):changed_offer.find(G+key).text=changed_offer.findtext(G+key).replace('USD','EUR')
            file.write_text(mutate_schema(raw,lambda p:p['offers'].__setitem__('priceCurrency','EUR')))
            changed=row('FAS-P6331',report(xml=ET.tostring(changed_xml)))
            check(changed['fields']['currency']=='match' and changed['fields']['primary_price_text']=='not_checked' and changed['primary_price_evidence']=='currency_not_comparable','Dollar primary text compared only to known USD feed, separate structured currency unchanged')
            check(checker.primary_amount('$1,234.56')==checker.Decimal('1234.56') and checker.primary_amount('$12,34.56') is None and checker.primary_amount('$1234.56') is None,'Strict exact formatted grouped dollars, no rounding or locale guessing')
            file.write_bytes(originals['FAS-P6331'])
            for key,value,field in [('price','100.00','effective_price'),('priceCurrency','EUR','currency'),('availability','https://schema.org/OutOfStock','availability'),('itemCondition','https://schema.org/NewCondition','condition')]:
                file.write_text(mutate_schema(raw,lambda p:p['offers'].__setitem__(key,value)))
                check(row('FAS-P6331')['fields'][field]=='mismatch','Actual saved page negative '+field)
            file.write_text(raw.replace('https://example.invalid/hero.jpg','https://example.invalid/different.jpg')+'<p>PRIVATE-SNAPSHOT-CONTENT</p>')
            modified=report();check(row('FAS-P6331',modified)['fields']['lead_image']=='mismatch','Exact actual hero mismatch not silently normalized')
            serialized=json.dumps(modified);check('PRIVATE-SNAPSHOT-CONTENT' not in serialized and 'different.jpg' not in serialized and str(snap) not in serialized,'No raw page, file path or image URI exposed')
            file.write_text(raw.replace('id="product-image-original" href="https://example.invalid/hero.jpg"','id="product-image-original" href="https://example.invalid/not-corroborated.jpg"'))
            check(row('FAS-P6331')['fields']['lead_image']=='not_checked','Internally conflicting hero not accepted as evidence')
            file.write_text(raw.replace('</head>','<link rel="canonical" href="'+selected['url']+'"></head>'))
            check(row('FAS-P6331')['status']=='ambiguous','Duplicate canonical cannot select arbitrary product')
            file.write_text(mutate_schema(raw,lambda p:p['offers'].__setitem__('price','75.001')))
            check(row('FAS-P6331')['fields']['effective_price']=='not_checked','No decimal rounding or invalid price match')
            file.write_bytes(originals['FAS-P6331'])
            duplicates=copy.deepcopy(manifest)+[dict(selected)];check(row('FAS-P6331',report(duplicates))['status']=='ambiguous','Duplicate manifest identity detected')
            changed=[dict(x,url='https://flipandstrip.com/product/123/other') if x['id']==selected['id'] else x for x in manifest]
            check(row('FAS-P6331',report(changed))['status']=='ambiguous','Manifest cannot reassign stable ID to another canonical')
            changed=[dict(x,status=404,html_file=None) if x['id']==selected['id'] else x for x in manifest]
            check(row('FAS-P6331',report(changed))['reason']=='page_http_404','Unavailable page not a mismatch or automatic replacement')
            changed=[x for x in manifest if x['id']!=selected['id']];check(row('FAS-P6331',report(changed))['reason']=='snapshot_missing','Missing evidence explicit')
            changed=[dict(x,html_file='missing.html') if x['id']==selected['id'] else x for x in manifest];check(row('FAS-P6331',report(changed))['reason']=='snapshot_unavailable_or_invalid','Missing local file cannot be fetched')
            (snap/'linked.html').symlink_to(file);changed=[dict(x,html_file='linked.html') if x['id']==selected['id'] else x for x in manifest];check(row('FAS-P6331',report(changed))['reason']=='snapshot_unavailable_or_invalid','Linked snapshot refused')
            changed=ET.fromstring(feed);chan=changed.find('channel');chan.append(copy.deepcopy(by_id[selected['id']]))
            check(sum(x['status']=='ambiguous' for x in report(xml=ET.tostring(changed))['items'] if x['id']==selected['id'])==2,'Feed collision reported for both; no winner inferred')
            changed=ET.fromstring(feed);elem=next(x for x in changed.findall('./channel/item') if x.findtext(G+'id')==selected['id']);elem.find(G+'sale_price').text=''
            check(row('FAS-P6331',report(xml=ET.tostring(changed)))['fields']['effective_price']=='not_checked','Malformed explicit sale never falls back to regular')
            for extra,id in [(14,'HIDDEN'),(16,'PRICE-UNAVAILABLE')]:
                url='https://flipandstrip.com/product/'+str(extra)+'/fixture-'+str(extra);status,body=request(urllib.parse.urlsplit(url).path)
                check(status==(404 if extra==14 else 200),'Actual hidden vs unavailable-price landing distinction')
                name='extra-'+str(extra)+'.html' if status==200 else None
                if name:(snap/name).write_bytes(body)
                extra_row={'id':id,'url':url,'status':status,'html_file':name}
                check(report(manifest+[extra_row])['unmatched_snapshot_count']==1,'Non-feed snapshot does not invent offer mapping')
            xmlfile=snap/'feed.xml';xmlfile.write_bytes(feed);mf=snap/'manifest.json'
            def cli(rows,xml=feed):
                xmlfile.write_bytes(xml);mf.write_text(json.dumps({'version':1,'snapshots':rows}));before_files=(xmlfile.read_bytes(),mf.read_bytes())
                proc=subprocess.run([sys.executable,str(SCRIPT),str(xmlfile),'--page-snapshots',str(mf)],capture_output=True,text=True)
                check(before_files==(xmlfile.read_bytes(),mf.read_bytes()),'Offline CLI preserves saved inputs')
                return proc
            check(cli(manifest).returncode==1,'Known condition mismatch returns 1')
            good=ET.fromstring(feed);chan=good.find('channel');remove={'DAMAGED','NO-PHOTO'}
            for item in list(chan.findall('item')):
                if item.findtext(G+'id') in remove:chan.remove(item)
            goodxml=ET.tostring(good);goodrows=[x for x in manifest if x['id'] not in remove]
            check(cli(goodrows,goodxml).returncode==0,'All explicit comparable fields match returns 0')
            check(cli(goodrows[:-1],goodxml).returncode==3,'Incomplete parity without mismatches returns 3')
            bad=[dict(x,html_file='../escape.html') if x['id']==selected['id'] else x for x in manifest];check(cli(bad).returncode==2,'Traversal manifest fails before file read')
            with sqlite3.connect(dbfile) as db:check(db.execute('SELECT * FROM products ORDER BY id').fetchall()==before,'Actual feed/product checks preserve inventory')
            check(not (base/'private/growth.sqlite').exists(),'No newsletter or recipient access')
            print(f'PASS {checks} actual rendered feed/page parity, explicit identity and offline report checks; no Google/provider, product write or deployment.')
        finally:server.terminate();server.wait(timeout=5)
