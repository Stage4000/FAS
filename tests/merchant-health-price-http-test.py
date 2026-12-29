"""Actual authenticated Merchant Feed Health vs local synthetic XML feed."""
from pathlib import Path
import http.cookiejar, json, os, re, shutil, socket, sqlite3, subprocess, tempfile, time
import urllib.request, urllib.error, urllib.parse
import xml.etree.ElementTree as ET
from decimal import Decimal

ROOT=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='fas-merchant-health-') as fixture:
    BASE=Path(fixture)
    SITE=BASE/'site'
    SITE.mkdir()
    for name in ['src','includes','admin','public']:
        shutil.copytree(ROOT/name,SITE/name,ignore=shutil.ignore_patterns(
            'config.php','config.local.php','config.production.php','applepay.php','shipping.php',
            'config.json','settings.json','uploads','backups','exports','*.db','*.sqlite','*.log'))
    shutil.copy2(ROOT/'google-merchant-feed.php',SITE/'google-merchant-feed.php')
    (SITE/'scripts').mkdir()
    shutil.copy2(ROOT/'scripts/security-maintenance.php',SITE/'scripts/security-maintenance.php')
    config=(ROOT/'src/config/config.example.php').read_text()
    assert config.count("'enabled'   => false")==1 and config.count("'value'     => 0,")==1
    config_path=SITE/'src/config/config.php'
    config_path.write_text(config)
    (SITE/'database').mkdir()
    (BASE/'sessions').mkdir(mode=0o700)
    DB=SITE/'database/flipandstrip.db'
    assert DB.resolve().is_relative_to(BASE.resolve()) and not DB.resolve().is_relative_to(ROOT.resolve())
    password='Synthetic-merchant-Admin123'
    hashed=subprocess.check_output(['php','-r','echo password_hash($argv[1], PASSWORD_DEFAULT);',password],text=True)
    cases={6331:(None,12500,'10196 FAS','FAS-P6331'),6333:(75,9500,'10196 FAS','FAS-P6333'),
           11:(75,None,'TEST-11','TEST-11'),12:(None,None,'TEST-12','TEST-12'),
           13:(90,None,'TEST-13','TEST-13'),14:(75,6599,'TEST-14','TEST-14')}
    with sqlite3.connect(DB) as db:
        db.executescript((ROOT/'database/schema.sqlite.sql').read_text())
        db.execute("INSERT INTO admin_users(id,username,email,full_name,password_hash) VALUES(1,'fixture-admin','fixture@example.invalid','Fixture Admin',?)",(hashed,))
        db.execute('ALTER TABLE products ADD COLUMN website_override_cents INTEGER')
        for pid,(sale,override,sku,_) in cases.items():
            db.execute("""INSERT INTO products(id,name,description,sku,price,sale_price,website_override_cents,
                category,manufacturer,model,quantity,is_active,show_on_website,free_shipping,image_url,images,source)
                VALUES(?,?,?,?,100,?,?,'motorcycle','Honda','XR',2,1,1,0,?,?,'manual')""",
                (pid,'Fixture '+str(pid),'Synthetic',sku,sale,override,'https://example.invalid/front-'+str(pid)+'.jpg',
                 json.dumps(['https://example.invalid/side-'+str(pid)+'.jpg'])))
        db.execute("INSERT INTO products(id,name,price,is_active,show_on_website) VALUES(15,'Hidden fixture',100,1,0)")
    env=dict(os.environ,FAS_SECURITY_DB_PATH=str(BASE/'private/security.sqlite'),ANALYTICS_IP_GEO_ENABLED='0')
    env.pop('FAS_TRUSTED_PROXY_CIDRS',None)
    for args in [('init',),('activate','--verified')]:
        subprocess.check_output(['php',str(SITE/'scripts/security-maintenance.php'),*args],env=env,text=True)
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    origin='http://127.0.0.1:'+str(port)
    class NoRedirect(urllib.request.HTTPRedirectHandler):
        def redirect_request(self,*args):return None
    def client():return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),NoRedirect)
    owner=client()
    checks=0
    def check(condition,message):
        global checks
        assert condition,message
        checks+=1
    def request(path,data=None,who=owner):
        assert path.startswith('/') and not path.startswith('//')
        if data is not None:data=urllib.parse.urlencode(data).encode()
        try:r=who.open(urllib.request.Request(origin+path,data=data),timeout=15)
        except urllib.error.HTTPError as exc:r=exc
        with r:return r.status,r.read().decode()
    ns={'g':'http://base.google.com/ns/1.0'}
    with (BASE/'server.log').open('w') as log:
        server=subprocess.Popen(['php','-d','opcache.enable_cli=0','-d','disable_functions=mail,curl_exec,curl_multi_exec','-d','session.save_path='+str(BASE/'sessions'),
            '-S','127.0.0.1:'+str(port),'-t',str(SITE)],env=env,stdout=log,stderr=log)
        try:
            for attempt in range(50):
                try:
                    status,login=request('/admin/login.php')
                    if status==200:break
                except OSError:time.sleep(.1)
            else:raise RuntimeError('Loopback admin not ready')
            path='/admin/merchant-feed-health.php'
            check(request(path,who=client())[0]==302,'Anonymous report access must remain denied')
            csrf=re.search(r'name="csrf_token" value="([^"]+)"',login)[1]
            check(request('/admin/login.php',{'csrf_token':csrf,'username':'fixture-admin','password':password})[0]==302,'Actual administrator login failed')
            for active in [False,True]:
                config_path.write_text(config if not active else config.replace("'enabled'   => false","'enabled'   => true").replace("'value'     => 0,","'value'     => 20,"))
                if active:
                    server.terminate();server.wait(timeout=10)
                    server=subprocess.Popen(['php','-d','opcache.enable_cli=0','-d','disable_functions=mail,curl_exec,curl_multi_exec','-d','session.save_path='+str(BASE/'sessions'),
                        '-S','127.0.0.1:'+str(port),'-t',str(SITE)],env=env,stdout=log,stderr=log)
                    for attempt in range(50):
                        try:
                            if request(path)[0]==200:break
                        except OSError:time.sleep(.1)
                    else:raise RuntimeError('Renewed local fixture server not ready')
                status,body=request(path)
                check(status==200,'Authorized report unavailable')
                check('Hidden fixture' not in body,'Hidden product exposed')
                status,xml=request('/google-merchant-feed.php',who=client())
                check(status==200,'Local synthetic feed unavailable')
                items=ET.fromstring(xml).findall('./channel/item')
                by_id={item.findtext('g:id',namespaces=ns):item for item in items}
                check(len(items)==len(by_id)==6 and set(by_id)=={v[3] for v in cases.values()},'Feed IDs/collision or visibility changed')
                expected_count=sum(1 for sale,override,*_ in cases.values() if override is None and (active or sale is not None))
                count=re.search(r'Sale / Free Shipping</div><div class="h3 fw-bold mb-0">(\d+) / (\d+)</div>',body)
                check(count is not None,'Sale summary unavailable')
                check(int(count[1])==expected_count,f'Admin sale count {count[1]} expected {expected_count} active={active}; actual feed sales {sum(bool(x.findtext("g:sale_price",namespaces=ns)) for x in items)}')
                check(int(count[2])==sum(item.findtext('g:custom_label_0',namespaces=ns)=='free_shipping' for item in items),'Free shipping summary changed')
                for pid,(sale,override,sku,feed_id) in cases.items():
                    item=by_id[feed_id]
                    effective=Decimal(override)/100 if override is not None else min(100,sale or 100,80 if active else 100)
                    sale_expected=override is None and effective<100
                    feed_regular=item.findtext('g:price',namespaces=ns)
                    feed_sale=item.findtext('g:sale_price',namespaces=ns)
                    check(Decimal((feed_sale or feed_regular).split()[0])==effective and bool(feed_sale)==sale_expected,'Synthetic feed price not canonical')
                    check(item.findtext('g:image_link',namespaces=ns)==f'https://example.invalid/front-{pid}.jpg'
                          and [x.text for x in item.findall('g:additional_image_link',ns)]==[f'https://example.invalid/side-{pid}.jpg'],'Feed ordered image URLs changed')
                    rows=[row for row in re.findall(r'<tr[^>]*>(.*?)</tr>',body,re.S) if f'products.php?action=edit&id={pid}"' in row]
                    check(len(rows)==1,'Expected one audited product row and original ID')
                    row=rows[0]
                    shown=re.search(r'<span class="fw-semibold(?: text-danger)?">\s*\$([\d,.]+)</span>',row)
                    check(shown is not None and Decimal(shown[1].replace(',',''))==effective,f'ID {pid}: audit price not canonical')
                    check(('text-decoration-line-through' in row)==sale_expected,'Admin audit sale styling disagrees with feed')
                    check('Thin Description' in row and 'No Weight' in row and ('SKU: '+sku) in row,'Existing report issues or identifier changed')
            # Invalid explicit stored overrides are skipped by the actual
            # local XML builder; the authenticated report must remain usable
            # and explain unavailable price, without exposing raw input.
            with sqlite3.connect(DB) as db:
                for pid,value in [(16,'invalid-price-do-not-display'),(17,0)]:
                    db.execute("INSERT INTO products(id,name,description,sku,price,sale_price,website_override_cents,quantity,is_active,show_on_website,category,image_url) VALUES(?,?, 'Synthetic',?,100,75,?,1,1,1,'motorcycle',?)",
                               (pid,'Invalid fixture '+str(pid),'TEST-'+str(pid),value,'https://example.invalid/invalid-'+str(pid)+'.jpg'))
            status,body=request(path)
            check(status==200 and 'invalid-price-do-not-display' not in body,'Invalid row aborted report or exposed raw data')
            count=re.search(r'Sale / Free Shipping</div><div class="h3 fw-bold mb-0">(\d+) / (\d+)</div>',body)
            check(count is not None and int(count[1])==expected_count,'Invalid row changed sale count')
            for pid in [16,17]:
                rows=[row for row in re.findall(r'<tr[^>]*>(.*?)</tr>',body,re.S) if f'products.php?action=edit&id={pid}"' in row]
                check(len(rows)==1 and 'Price unavailable' in rows[0] and 'Skipped' in rows[0] and
                      'text-decoration-line-through' not in rows[0],'Invalid report row must indicate unavailable/skipped, never a stale sale')
            status,xml=request('/google-merchant-feed.php',who=client())
            check(status==200,'Invalid price aborted the local feed')
            by_id={item.findtext('g:id',namespaces=ns):item for item in ET.fromstring(xml).findall('./channel/item')}
            check(set(by_id)=={v[3] for v in cases.values()},'Invalid rows not omitted or valid feed IDs changed')
            for pid,(_,_,_,feed_id) in cases.items():
                check(by_id[feed_id].findtext('g:image_link',namespaces=ns)==f'https://example.invalid/front-{pid}.jpg','Invalid neighbor changed valid image')
            with sqlite3.connect(DB) as db:
                check(db.execute('SELECT website_override_cents FROM products WHERE id IN (16,17) ORDER BY id').fetchall()==[('invalid-price-do-not-display',),(0,)],'Report changed invalid source rows')
                check({i:(s,o,sku) for i,s,o,sku in db.execute('SELECT id,sale_price,website_override_cents,sku FROM products WHERE id NOT IN (15,16,17)')}
                    =={i:v[:3] for i,v in cases.items()},'Report/feed modified inventory')
            # Unknown duplicate offers block the public feed as a whole instead
            # of publishing ambiguity or losing one item. Admin remains usable.
            with sqlite3.connect(DB) as db:
                for pid,sku,price in [(99001,'UNREVIEWED-COLLISION',29.95),(99002,' UNREVIEWED-COLLISION ',309.95)]:
                    db.execute("INSERT INTO products(id,name,description,sku,price,quantity,is_active,show_on_website,category,image_url) VALUES(?,?, 'Synthetic',?,?,1,1,1,'motorcycle',?)",
                               (pid,'Duplicate fixture '+str(pid),sku,price,'https://example.invalid/duplicate-'+str(pid)+'.jpg'))
                source_before=db.execute('SELECT * FROM products ORDER BY id').fetchall()
            status,body=request(path)
            check(status==200 and 'Merchant feed blocked by duplicate offer IDs' in body and 'UNREVIEWED-COLLISION' in body,
                  'Authenticated health page identifies whole-feed collision block')
            check('Product #99001' in body and 'Product #99002' in body and body.count('Duplicate Feed ID')==2,
                  'Both affected product records are visible, with row alerts, no guessed owner')
            check('Rows passing local checks' in body,'Admin does not report feed ready when publication is blocked')
            status,body=request('/google-merchant-feed.php',who=client())
            check(status==503 and body=='Failed to generate Google Merchant feed.' and 'UNREVIEWED' not in body,
                  'Unknown duplicate refuses partial/ambiguous XML without leaking detail')
            with sqlite3.connect(DB) as db:
                check(db.execute('SELECT * FROM products ORDER BY id').fetchall()==source_before,'Duplicate diagnostics did not change any source rows')
                db.execute("UPDATE products SET sku='REVIEWED-UNIQUE-FIXTURE' WHERE id=99002")
            status,xml=request('/google-merchant-feed.php',who=client())
            check(status==200,'Explicit fixture correction allows complete XML to resume')
            by_id={item.findtext('g:id',namespaces=ns):item for item in ET.fromstring(xml).findall('./channel/item')}
            check(set(by_id)=={v[3] for v in cases.values()}|{'UNREVIEWED-COLLISION','REVIEWED-UNIQUE-FIXTURE'},'All established and both repaired offers reappear without identity churn')
            # Specific held mapping proposal: both distinct offers must be emitted,
            # with exact canonical internal IDs and manufacturer part numbers.
            with sqlite3.connect(DB) as db:
                for pid,title,brand,mpn,price,sale in [
                    (6564,'Kawasaki KX250/KX450 Acerbis green front fender','Acerbis','2449500006',29.95,26.06),
                    (6563,'Suzuki GSX-R750 right cowling','Suzuki','94490-02H20-YBA',309.95,269.66)]:
                    db.execute("INSERT INTO products(id,name,description,sku,manufacturer,model,price,sale_price,quantity,is_active,show_on_website,category,image_url) VALUES(?,?, 'Synthetic','10412 FAS',?,?,?,?,1,1,1,'motorcycle',?)",
                               (pid,title,brand,mpn,price,sale,'https://example.invalid/new-'+str(pid)+'.jpg'))
                mapped_before=db.execute('SELECT * FROM products ORDER BY id').fetchall()
            status,xml=request('/google-merchant-feed.php',who=client())
            check(status==200,'Reviewed mapping publishes both newly observed offer records without a collision')
            rows=ET.fromstring(xml).findall('./channel/item')
            by_id={item.findtext('g:id',namespaces=ns):item for item in rows}
            check(len(rows)==len(by_id) and set(by_id)=={v[3] for v in cases.values()}|{'UNREVIEWED-COLLISION','REVIEWED-UNIQUE-FIXTURE','FAS-P6563','FAS-P6564'},
                  'Every prior valid ID preserved, both new offers present exactly once')
            for pid,mpn in [(6563,'94490-02H20-YBA'),(6564,'2449500006')]:
                item=by_id['FAS-P'+str(pid)]
                check('/product/'+str(pid)+'/' in item.findtext('link') and item.findtext('g:mpn',namespaces=ns)==mpn
                      and item.findtext('g:availability',namespaces=ns)=='in_stock','New offer URL/MPN/availability remains from original source record')
            with sqlite3.connect(DB) as db:
                check(db.execute('SELECT * FROM products ORDER BY id').fetchall()==mapped_before,'Mapped XML generation leaves source catalog and duplicate SKU untouched')
            print(f'PASS {checks} authenticated Merchant report / local XML assertions; no external provider, mail or data.')
        finally:
            server.terminate();server.wait(timeout=10)
