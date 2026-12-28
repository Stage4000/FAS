"""Actual shipped HTTP entry and worker CLI, one shared approved mock runtime; no external provider."""
from pathlib import Path
import json, os, re, socket, sqlite3, subprocess, tempfile, time, urllib.error, urllib.request

ROOT = Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='fas-alert-runtime-') as directory:
    root = Path(directory)
    private, inner, outer, catalog = [root/(x+'.sqlite') for x in ('private','inner','outer','catalog')]
    mailbox = root/'mock-mailbox.jsonl'; mode = root/'mode'; mode.write_text('off')
    env = {**os.environ, 'FAS_ALERT_RUNTIME_SOURCE': str(ROOT/'src/marketing/InventoryAlertRuntime.php'),
           'FAS_ALERT_RUNTIME_PRIVATE': str(private), 'FAS_ALERT_RUNTIME_INNER': str(inner),
           'FAS_ALERT_RUNTIME_OUTER': str(outer), 'FAS_ALERT_RUNTIME_CATALOG': str(catalog),
           'FAS_ALERT_RUNTIME_MAILBOX': str(mailbox), 'FAS_ALERT_RUNTIME_MODE': str(mode),
           'FAS_ALERT_RUNTIME_ENTRY': str(ROOT/'inventory-alert.php')}
    for key in ('FAS_TRUSTED_PROXY_CIDRS','FAS_INVENTORY_ALERT_BOOTSTRAP','FAS_INVENTORY_ALERT_WORKER_BOOTSTRAP'):
        env.pop(key, None)
    with sqlite3.connect(catalog) as db:
        db.executescript((ROOT/'database/schema.sqlite.sql').read_text())
        if 'website_override_cents' not in [r[1] for r in db.execute('PRAGMA table_info(products)')]:
            db.execute('ALTER TABLE products ADD COLUMN website_override_cents INTEGER')
        def add(db,id,**kwargs):
            values={'id':id,'sku':f'SYN-{id}','name':'Synthetic part','manufacturer':'Fixture Make','model':'MPN1234','price':100,'quantity':1,'is_active':1,'show_on_website':1,'source':'manual','ebay_store_cat1_id':1,'ebay_store_cat2_id':11,'ebay_store_cat3_id':111}|kwargs
            db.execute('INSERT INTO products('+','.join(values)+') VALUES ('+','.join('?' for _ in values)+')',list(values.values()))
        add(db,10)
    helpers=root/'helpers.php';helpers.write_text(r'''<?php
    require_once getenv('FAS_ALERT_RUNTIME_SOURCE');
    function connection($name){return new PDO('sqlite:'.getenv('FAS_ALERT_RUNTIME_'.strtoupper($name)),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);}
    function policy($s){return ['secret'=>str_repeat($s,32),'actor_limit'=>20,'recipient_limit'=>20,'global_limit'=>30,'window_seconds'=>600];}
    function fixtureClock(){return 1000;}
    function fixtureRuntime(){
        $p=connection('private');$i=connection('inner');$o=connection('outer');$cat=connection('catalog');$switch=trim(file_get_contents(getenv('FAS_ALERT_RUNTIME_MODE')));
        if($switch!=='writable-catalog')$cat->exec('PRAGMA query_only=ON');
        if($switch==='missing-private')$p=new PDO('sqlite:'.dirname(getenv('FAS_ALERT_RUNTIME_PRIVATE')).'/empty.sqlite');
        if($switch==='bad-keys')$p=new PDO('sqlite:'.dirname(getenv('FAS_ALERT_RUNTIME_PRIVATE')).'/bad-keys.sqlite');
        if($switch==='same-store')$o=connection('inner');
        if($switch==='hardlink-store')$o=new PDO('sqlite:'.dirname(getenv('FAS_ALERT_RUNTIME_INNER')).'/alias.sqlite');
        $tree=static fn()=>[['id'=>1,'name'=>'Other','children'=>[['id'=>11,'name'=>'Honda','children'=>[['id'=>111,'name'=>'XR','children'=>[]]]]]],['id'=>3,'name'=>'Motorcycle','children'=>[['id'=>31,'name'=>'Honda','children'=>[['id'=>311,'name'=>'XR','children'=>[]]]]]]];
        $verify=static function(array $envelope){if(array_keys($envelope)!==['request_id','submission_key','recipient','message'])throw new RuntimeException('Fixture transport envelope widened');file_put_contents(getenv('FAS_ALERT_RUNTIME_MAILBOX'),json_encode(['kind'=>'verify','recipient'=>$envelope['recipient'],'message'=>$envelope['message']])."\n",FILE_APPEND);return ['status'=>'accepted','receipt'=>'synthetic-verification'];};
        $deliver=static function(array $envelope){file_put_contents(getenv('FAS_ALERT_RUNTIME_MAILBOX'),json_encode(['kind'=>'inventory','recipient'=>$envelope['recipient'],'message'=>$envelope['message'],'item'=>$envelope['candidate_id']])."\n",FILE_APPEND);return ['status'=>'accepted','receipt'=>'synthetic-inventory'];};
        return new FAS\Marketing\InventoryAlertRuntime($p,$i,$o,$cat,'https://fixture.example.invalid',600,7200,3600,60,policy('i'),policy($switch==='same-secret'?'i':'o'),$verify,$deliver,'fixtureClock',$tree);
    }
    ''')
    bootstrap=root/'bootstrap.php';bootstrap.write_text(f'<?php require_once {json.dumps(str(helpers))};return fixtureRuntime()->http();')
    worker=root/'worker.php';worker.write_text(f'<?php require_once {json.dumps(str(helpers))};return fixtureRuntime()->worker();')
    setup = r'''require $argv[1];$p=connection('private');FAS\Marketing\InventoryAlertRequests::install($p);FAS\Marketing\InventoryAlertDelivery::install($p);FAS\Marketing\InventoryAlertEnrollment::install($p);
        foreach(['inner'=>'i','outer'=>'o'] as $name=>$key){$a=new FAS\Marketing\InventoryAlertAdmission(connection($name),str_repeat($key,32),20,20,30,600,'fixtureClock');$a->install();}'''
    subprocess.run(['php','-r',setup,str(helpers)],env=env,check=True)
    os.link(inner,root/'alias.sqlite')
    with sqlite3.connect(private) as src, sqlite3.connect(root/'bad-keys.sqlite') as dst: src.backup(dst)
    with sqlite3.connect(root/'bad-keys.sqlite') as bad: bad.execute('DROP INDEX inventory_alert_open_scope')
    with sqlite3.connect(root/'empty.sqlite'): pass
    env['FAS_ALERT_RUNTIME_BOOT']=str(bootstrap)
    router=root/'router.php';router.write_text(r'''<?php
        $_SERVER['HTTPS']='on';$mode=trim(file_get_contents(getenv('FAS_ALERT_RUNTIME_MODE')));
        if($mode==='off')putenv('FAS_INVENTORY_ALERT_BOOTSTRAP');else putenv('FAS_INVENTORY_ALERT_BOOTSTRAP='.getenv('FAS_ALERT_RUNTIME_BOOT'));
        require getenv('FAS_ALERT_RUNTIME_ENTRY');''')
    with socket.socket() as listener:listener.bind(('127.0.0.1',0));port=listener.getsockname()[1]
    origin=f'http://127.0.0.1:{port}'; checks=0
    def check(ok,reason):
        global checks
        assert ok,reason
        checks+=1
    def request(path,data=None):
        payload=None if data is None else json.dumps(data).encode()
        req=urllib.request.Request(origin+path,data=payload,headers={'Origin':'https://fixture.example.invalid','Sec-Fetch-Site':'same-origin','Content-Type':'application/json'})
        try:r=urllib.request.urlopen(req,timeout=10)
        except urllib.error.HTTPError as e:r=e
        with r:return r.status,r.read().decode(),r.headers
    def records(path,sql):
        with sqlite3.connect(path) as conn:return conn.execute(sql).fetchall()
    def mails():return [json.loads(s) for s in mailbox.read_text().splitlines()] if mailbox.exists() else []
    def states():return records(private,'SELECT status FROM inventory_alert_requests ORDER BY id')
    def work(action='dispatch',n=100):
        e={**env,'FAS_INVENTORY_ALERT_WORKER_BOOTSTRAP':str(worker)}
        args=[action,'--after=0','--limit='+str(n)] if action=='dispatch' else [action,'--limit='+str(n)]
        p=subprocess.run(['php','-d','disable_functions=mail,curl_exec,curl_multi_exec',str(ROOT/'scripts/inventory-alert-worker.php'),*args],env=e,capture_output=True,text=True)
        check('fixture@example.invalid' not in p.stdout and 'synthetic-inventory' not in p.stdout and not p.stderr,'Redacted private CLI result')
        return p.returncode,json.loads(p.stdout)
    before=records(catalog,'SELECT * FROM products ORDER BY id')
    with (root/'server.log').open('w') as log:
        server=subprocess.Popen(['php','-d','disable_functions=mail,curl_exec,curl_multi_exec','-S',f'127.0.0.1:{port}',str(router)],env=env,stdout=log,stderr=log)
        try:
            for _ in range(60):
                try:
                    if request('/inventory-alert/confirm')[0]==404:break
                except OSError:time.sleep(.1)
            else:raise RuntimeError('Actual controller did not become ready')
            body={'email':'fixture@example.invalid','manufacturer':'Fixture Make','search':'MPN1234','consent_version':'inventory-one-time-v1','consent':True,'cat3':111}
            path='/api/inventory-alert/request'
            check(request(path,body)[0]==404 and not states() and not mails(),'Default disabled actual entry')
            for bad in ['same-store','same-secret','hardlink-store','writable-catalog','missing-private','bad-keys']:
                mode.write_text(bad)
                check(request(path,body)[0]==503 and work()[0]==1 and not states() and not mails(),'Actual private wiring rejected: '+bad)
            check(not records(root/'empty.sqlite',"SELECT name FROM sqlite_master WHERE type='table'"),'Missing schema never implicitly installed')
            check(not records(root/'bad-keys.sqlite',"SELECT name FROM sqlite_master WHERE name='inventory_alert_open_scope'"),'Missing unique guard never implicitly repaired')
            mode.write_text('on')
            response=request(path,body)
            check(response[0]==202 and response[2]['Cache-Control']=='private, no-store' and states()==[('pending',)] and len(mails())==1,'Exact actual HTTP request reached private mock once')
            check(request(path,body)[0]==202 and len(mails())==1,'Duplicate request generic no second verification')
            msg=mails()[0]
            check(msg['kind']=='verify' and msg['recipient']==body['email'],'Purpose-bound mock verification recipient')
            urls=dict(re.findall(r'https://fixture\.example\.invalid/inventory-alert/(confirm|cancel)#([a-f0-9]{64})',msg['message']['text']))
            check(set(urls)=={'confirm','cancel'} and urls['confirm']!=urls['cancel'],'Independent direct fragment capabilities in mock text')
            check('cat1=1&cat2=11&cat3=111' in msg['message']['text'],'Canonical server-owned category in verification message')
            check(all(v not in response[1] for v in urls.values()) and body['email'] not in response[1],'Public response redacted')
            check(request('/inventory-alert/confirm')[0]==200 and states()==[('pending',)],'GET email-scanner request harmless')
            check(request('/api/inventory-alert/confirm',{'token':urls['confirm'],'intent':True})[0]==202 and states()==[('active',)],'Actual explicit confirm against read-only real catalog')
            code, out=work();check(code==0 and out['counts']=={'no_match':1} and len(mails())==1,'Existing stock is baseline, not an alert')
            with sqlite3.connect(catalog) as db:
                add(db,11,show_on_website=0);add(db,12,ebay_store_cat1_id=3,ebay_store_cat2_id=31,ebay_store_cat3_id=311);add(db,13)
            code,out=work();check(code==0 and out['counts']=={'accepted':1} and states()==[('completed',)] and len(mails())==2,'Actual shipped CLI delivered one synthetic newly available exact match')
            notice=mails()[1]
            check(notice['kind']=='inventory' and notice['item']==13 and notice['recipient']==body['email'] and '#'+urls['confirm'] not in notice['message']['text'],'Exact item, purpose and recipient; no verification capability in one-time notice')
            check('cat1=1&cat2=11&cat3=111' in notice['message']['text'],'Exact category narrowing retained in completed inventory message')
            check(work()[1]['processed']==0 and len(mails())==2,'No repeat after accepted receipt')
            scrub=records(private,'SELECT email,scope_json,baseline_json,confirm_hash,cancel_hash,verified_recipient_hash,pending_recipient_hash FROM inventory_alert_requests')
            check(scrub==[('','',None,None,None,None,None)],'Accepted completion scrubs private capability and scope')
            receipt=records(private,'SELECT status,receipt_hash FROM inventory_alert_deliveries');check(len(receipt)==1 and receipt[0][0]=='accepted' and re.fullmatch('[a-f0-9]{64}',receipt[0][1]),'Only hashed durable receipt evidence')
            other=dict(body,email='cancel@example.invalid');check(request(path,other)[0]==202,'Second independent verified-generation fixture begins')
            cancel=re.search(r'/inventory-alert/cancel#([a-f0-9]{64})',mails()[-1]['message']['text']).group(1)
            check(request('/api/inventory-alert/cancel',{'token':cancel,'intent':True})[0]==202 and states()==[('completed',),('cancelled',)],'Explicit cancel actual second request')
            check(work()[1]['processed']==0 and len(mails())==3,'Cancelled and completed are excluded, no new message')
            check(work('maintain')[0]==0,'Explicit retention CLI separate from dispatch')
            i=records(inner,'SELECT used FROM inventory_alert_quota_state')[0][0];o=records(outer,'SELECT used FROM inventory_alert_quota_state')[0][0]
            check(i==3 and o==5,'Independent actual inner request and outer attempt charge ledgers')
            source=records(catalog,'SELECT * FROM products ORDER BY id');check(source[:1]==before and len(source)==4,'Original catalog row immutable; only disposable changed fixture inventory')
            logs=(root/'server.log').read_text();check(all(x not in logs for x in [*urls.values(),cancel,body['email']]),'Fixture server diagnostics retain no raw capability or recipient')
            print(f'PASS {checks} actual composed controller-to-worker runtime cases; isolated synthetic mailbox and catalog only')
        finally:
            server.terminate();server.wait(timeout=10)
