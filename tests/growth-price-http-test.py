"""Actual saved-cart HTTP price revalidation; no sender, worker or provider."""
from pathlib import Path
import http.cookiejar, json, os, shutil, socket, sqlite3, subprocess, tempfile, time
import urllib.request
import urllib.error
from decimal import Decimal

ROOT=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='fas-growth-price-') as fixture:
    BASE=Path(fixture)
    SITE=BASE/'site'
    SITE.mkdir()
    private=BASE/'private'
    private.mkdir(mode=0o700)
    inventory=SITE/'database/flipandstrip.db'
    growth=private/'growth.sqlite'
    for dbpath in [inventory,growth]:
        assert dbpath.resolve().is_relative_to(BASE.resolve()) and not dbpath.resolve().is_relative_to(ROOT.resolve())
    for folder in ['src','includes','api']:
        shutil.copytree(ROOT/folder,SITE/folder,ignore=shutil.ignore_patterns(
            'config.php','config.local.php','config.production.php','*.db','*.log','uploads'))
    config=(ROOT/'src/config/config.example.php').read_text()
    assert config.count("'enabled'   => false")==1 and config.count("'value'     => 0,")==1
    config_path=SITE/'src/config/config.php'
    config_path.write_text(config)
    (SITE/'database').mkdir()
    with sqlite3.connect(inventory) as db:
        db.executescript((ROOT/'tests/fixtures/security-catalog.sql').read_text())
        db.execute('DELETE FROM products')
        db.execute('ALTER TABLE products ADD COLUMN website_override_cents INTEGER')
        for pid in range(1,8):
            db.execute("""INSERT INTO products(id,name,description,sku,price,category,manufacturer,model,
                quantity,is_active,show_on_website,free_shipping,image_url,images,source,created_at,updated_at)
                VALUES(?,?,?,?,100,'motorcycle','Honda','XR',5,1,1,0,?,'[]','manual','2026-11-01','2026-11-01')""",
                (pid,'Synthetic part '+str(pid),'Fixture','TEST-'+str(pid),'/gallery/fixture-'+str(pid)+'.jpg'))
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0))
        port=sock.getsockname()[1]
    origin='http://127.0.0.1:'+str(port)
    env=dict(os.environ,FAS_SECURITY_DB_PATH=str(private/'security.sqlite'),ANALYTICS_IP_GEO_ENABLED='0')
    client=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    checks=0
    def check(value,message):
        global checks
        assert value,message
        checks+=1
    def request(payload=None):
        data=None if payload is None else json.dumps(payload).encode()
        req=urllib.request.Request(origin+'/api/growth.php',data=data,headers={'Content-Type':'application/json','Origin':origin})
        try:
            with client.open(req,timeout=10) as r:return r.status,json.loads(r.read())
        except urllib.error.HTTPError as e:return e.code,json.loads(e.read())
    with (BASE/'server.log').open('w') as log:
        # No worker is copied or invoked; OS network namespace isolates the
        # fixture, and common outbound PHP functions are disabled explicitly.
        server=subprocess.Popen(['php','-d','disable_functions=mail,curl_exec,curl_multi_exec','-S','127.0.0.1:'+str(port),'-t',str(SITE)],
            env=env,stdout=log,stderr=log)
        try:
            for attempt in range(50):
                try:
                    status,body=request()
                    if status==200:break
                except OSError:time.sleep(.1)
            else:raise RuntimeError('Loopback API not ready')
            token_csrf=body['csrf']
            check(status==200 and len(token_csrf)==64,'Valid first-party session required')
            items=[{'id':pid,'quantity':3,'price':1} for pid in range(1,8)]
            save={'action':'save_cart','csrf':token_csrf,'email':'cart@example.invalid','consent':True,'send_now':False,'items':items}
            status,body=request(dict(save,csrf='wrong'))
            check(status==403,'CSRF guard must remain active')
            status,body=request(save)
            check(status==200 and body['success'],'Save cart fixture failed')
            with sqlite3.connect(growth) as db:
                saved=db.execute('SELECT items,links,status FROM growth_carts').fetchall()
                check(len(saved)==1 and saved[0][2]=='open','One owning cart only')
                check(json.loads(saved[0][0])==[{'id':pid,'quantity':3} for pid in range(1,8)],'Only IDs and quantities stored')
                restore=json.loads(saved[0][1])['restore']
                check(len(restore)==64,'Expected generated synthetic restore token')
                queued=db.execute('SELECT kind,status,sent_at FROM growth_messages').fetchall()
                check(queued==[('cart_reminder','queued',None)],'Only delayed reminder queued in disposable DB; nothing sent')
            # New prices apply after save, not stale client values or prior
            # inventory. The final item is hidden, and one has less stock.
            cases={1:(None,12500),2:(75,9500),3:(75,None),4:(None,None),5:(90,None),6:(75,6599)}
            with sqlite3.connect(inventory) as db:
                for pid,(sale,override) in cases.items():
                    db.execute('UPDATE products SET sale_price=?,website_override_cents=? WHERE id=?',(sale,override,pid))
                db.execute('UPDATE products SET quantity=2 WHERE id=6')
                db.execute('UPDATE products SET show_on_website=0 WHERE id=7')
            status,body=request({'action':'restore','csrf':token_csrf,'token':'f'*64})
            check(status==422 and 'items' not in body,'Unknown restore token must remain denied')
            for active in [False,True]:
                config_path.write_text(config if not active else config.replace("'enabled'   => false","'enabled'   => true").replace("'value'     => 0,","'value'     => 20,"))
                status,body=request({'action':'restore','csrf':token_csrf,'token':restore})
                check(status==200 and body['success'],'Actual restore failed')
                restored=body['items']
                check([p['id'] for p in restored]==list(cases),'Available product identity/order changed')
                for p in restored:
                    pid=p['id']
                    sale,override=cases[pid]
                    expected=Decimal(override)/100 if override is not None else min(100,sale or 100,80 if active else 100)
                    check(Decimal(str(p['price']))==expected,f'ID {pid}: restored price {p["price"]} not canonical {expected}')
                    check(p['quantity']==(2 if pid==6 else 3),'Stock quantity clamp changed')
                    check(p['sku']=='TEST-'+str(pid) and p['image']=='/gallery/fixture-'+str(pid)+'.jpg','SKU or image changed')
            # Malformed stored price records should behave like unavailable
            # stock, not discard the valid neighboring items or use a stale price.
            with sqlite3.connect(inventory) as db:
                db.execute("UPDATE products SET website_override_cents='invalid-price-do-not-display' WHERE id=1")
                db.execute("UPDATE products SET website_override_cents=0 WHERE id=4")
            status,body=request({'action':'restore','csrf':token_csrf,'token':restore})
            check(status==200 and body['success'],'Invalid priced row aborted the entire restore')
            check([p['id'] for p in body['items']]==[2,3,5,6],'Invalid-price omission or valid neighbor identity differs')
            for p in body['items']:
                pid=p['id'];sale,override=cases[pid]
                expected=Decimal(override)/100 if override is not None else min(100,sale or 100,80)
                check(Decimal(str(p['price']))==expected and p['quantity']==(2 if pid==6 else 3),
                      'Invalid neighbor changed a valid restored price or stock quantity')
                check(p['sku']=='TEST-'+str(pid) and p['image']=='/gallery/fixture-'+str(pid)+'.jpg','Valid neighbor identity changed')
            check('invalid-price-do-not-display' not in json.dumps(body),'Raw invalid value escaped')
            status,body=request(dict(save,items=[{'id':1,'quantity':1}]))
            check(status==422 and 'items' not in body,'All-invalid cart must reject rather than save stale price')
            cases[1]=(cases[1][0],'invalid-price-do-not-display');cases[4]=(cases[4][0],0)
            with sqlite3.connect(growth) as db:
                check(db.execute('SELECT count(*) FROM growth_carts').fetchone()[0]==1,'Restore created another owning cart')
                check(db.execute('SELECT items FROM growth_carts').fetchone()[0]==saved[0][0],'Failed all-invalid save modified saved cart')
                check(db.execute('SELECT kind,status,sent_at FROM growth_messages').fetchall()==queued,'Restore changed mail queue')
                check(db.execute('SELECT count(*) FROM growth_settings').fetchone()[0]==0,'Mail settings changed')
            with sqlite3.connect(inventory) as db:
                check(db.execute('SELECT count(*) FROM orders').fetchone()[0]==0,'No order or payment may be created')
                check({i:(s,o) for i,s,o in db.execute('SELECT id,sale_price,website_override_cents FROM products WHERE id<=6')}==cases,'Read-side restore changed price policy')
            print(f'PASS {checks} actual saved-cart HTTP pricing assertions; no mail/worker/payment/provider.')
        finally:
            server.terminate();server.wait(timeout=10)
