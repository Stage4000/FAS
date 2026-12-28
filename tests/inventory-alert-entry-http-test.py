"""Actual shipped entry controller through loopback PHP fixture; no production binding or real transport."""
from pathlib import Path
import json,os,re,socket,sqlite3,subprocess,tempfile,time,urllib.error,urllib.request
ROOT=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='fas-alert-http-boundary-') as name:
    base=Path(name);db=base/'private.sqlite';outer=base/'outer.sqlite';log=base/'mock.jsonl';mode=base/'mode';mode.write_text('disabled');boot=base/'bootstrap.php';linked=base/'link.php'
    env={**os.environ,'FAS_ALERT_HTTP_SOURCE':str(ROOT/'src/marketing/InventoryAlertHttp.php'),
         'FAS_ALERT_HTTP_DB':str(db),'FAS_ALERT_HTTP_OUTER':str(outer),'FAS_ALERT_HTTP_LOG':str(log),'FAS_ALERT_HTTP_MODE':str(mode),'FAS_ALERT_HTTP_ENTRY':str(ROOT/'inventory-alert.php'),'FAS_ALERT_HTTP_BOOT':str(boot),'FAS_ALERT_HTTP_LINK':str(linked)}
    env.pop('FAS_TRUSTED_PROXY_CIDRS',None)
    setup=r'''require_once getenv('FAS_ALERT_HTTP_SOURCE');
        $db=new PDO('sqlite:'.getenv('FAS_ALERT_HTTP_DB'));$outer=new PDO('sqlite:'.getenv('FAS_ALERT_HTTP_OUTER'));
        FAS\Marketing\InventoryAlertRequests::install($db);FAS\Marketing\InventoryAlertEnrollment::install($db);
        (new FAS\Marketing\InventoryAlertAdmission($db,str_repeat('i',32),10,3,20,600,static fn()=>1000))->install();
        (new FAS\Marketing\InventoryAlertAdmission($outer,str_repeat('o',32),12,12,12,600,static fn()=>1000))->install();'''
    subprocess.run(['php','-r',setup],env=env,check=True)
    boot.write_text(r'''<?php
    $mode=trim(file_get_contents(getenv('FAS_ALERT_HTTP_MODE')));
    if($mode==='bad'){echo 'private marker';return null;}
    if($mode==='wrong-type')return new stdClass();
    if($mode==='null')return null;
    header('Set-Cookie: leaked=private');header('X-Leaked: private');
    require_once getenv('FAS_ALERT_HTTP_SOURCE');
    $db=new PDO('sqlite:'.getenv('FAS_ALERT_HTTP_DB'));$outerDb=new PDO('sqlite:'.getenv('FAS_ALERT_HTTP_OUTER'));
    $origin='https://fixture.example.invalid';$clock=static fn()=>1000;
    $inner=new FAS\Marketing\InventoryAlertAdmission($db,str_repeat('i',32),10,3,20,600,$clock);
    $outer=new FAS\Marketing\InventoryAlertAdmission($outerDb,str_repeat('o',32),12,12,12,600,$clock);
    $catalog=static fn()=>[['id'=>10,'sku'=>'SYN-10','manufacturer'=>'Fixture Make','model'=>'MPN1234','source'=>'manual','quantity'=>1,'is_active'=>1,'show_on_website'=>1,'price'=>100]];
    $verification=static function(array $data){file_put_contents(getenv('FAS_ALERT_HTTP_LOG'),json_encode($data)."\n",FILE_APPEND);return ['status'=>'accepted','receipt'=>'fixture-receipt'];};
    $handler=new FAS\Marketing\InventoryAlertEnrollment($db,600,7200,$catalog,$verification,$clock,[$inner,'admit'],null,new FAS\Marketing\InventoryAlertMessage($origin));
    $mode=trim(file_get_contents(getenv('FAS_ALERT_HTTP_MODE')));
    $app=new FAS\Marketing\InventoryAlertHttp($origin,$mode==='disabled'?null:$handler,$mode==='no-outer'?null:$outer);
    return $app;''')
    linked.symlink_to(boot)
    router=base/'router.php';router.write_text(r'''<?php
    // Fixed test operator switch, not any requester-controlled header or body.
    $mode=trim(file_get_contents(getenv('FAS_ALERT_HTTP_MODE')));
    if($mode!=='insecure')$_SERVER['HTTPS']='on';
    if($mode==='disabled')putenv('FAS_INVENTORY_ALERT_BOOTSTRAP');
    elseif($mode==='linked')putenv('FAS_INVENTORY_ALERT_BOOTSTRAP='.getenv('FAS_ALERT_HTTP_LINK'));
    elseif($mode==='public')putenv('FAS_INVENTORY_ALERT_BOOTSTRAP='.getenv('FAS_ALERT_HTTP_ENTRY'));
    else putenv('FAS_INVENTORY_ALERT_BOOTSTRAP='.getenv('FAS_ALERT_HTTP_BOOT'));
    require getenv('FAS_ALERT_HTTP_ENTRY');''')
    with socket.socket() as listen:listen.bind(('127.0.0.1',0));port=listen.getsockname()[1]
    origin=f'http://127.0.0.1:{port}';approved='https://fixture.example.invalid'
    with (base/'server.log').open('w') as server_log:
        server=subprocess.Popen(['php','-d','disable_functions=mail,curl_exec,curl_multi_exec','-S',f'127.0.0.1:{port}',str(router)],env=env,stdout=server_log,stderr=server_log)
        try:
            def request(path,body=None,headers=None):
                data=None if body is None else body if isinstance(body,bytes) else json.dumps(body).encode()
                defaults={'Content-Type':'application/json','Origin':approved,'Sec-Fetch-Site':'same-origin'}
                for key,value in (headers or {}).items():
                    if value is None:defaults.pop(key,None)
                    else:defaults[key]=value
                req=urllib.request.Request(origin+path,data=data,headers=defaults)
                try:r=urllib.request.urlopen(req,timeout=10)
                except urllib.error.HTTPError as e:r=e
                with r:return r.status,r.headers,r.read().decode()
            for _ in range(60):
                try:
                    if request('/inventory-alert/confirm')[0]==404:break
                except OSError:time.sleep(.1)
            else:raise RuntimeError('Fixture did not start')
            count=0
            def check(ok,reason):
                global count
                if not ok:raise AssertionError(reason)
                count+=1
            def states():
                with sqlite3.connect(db) as conn:return conn.execute('SELECT status FROM inventory_alert_requests ORDER BY id').fetchall()
            def sent():return [json.loads(line) for line in log.read_text().splitlines()] if log.exists() else []
            def usage(file):
                with sqlite3.connect(file) as conn:return conn.execute('SELECT used FROM inventory_alert_quota_state').fetchone()[0]
            body={'email':'fixture@example.invalid','manufacturer':'Fixture Make','search':'MPN1234','consent_version':'inventory-one-time-v1','consent':True}
            path='/api/inventory-alert/request'
            check(request(path,body)[0]==404 and not states() and not sent() and usage(outer)==0,'Missing runtime handler defaults to unavailable with no private state')
            for state,expected in [('insecure',403),('linked',503),('public',503),('bad',503),('wrong-type',503),('null',404)]:
                mode.write_text(state);s,h,b=request(path,body)
                check(s==expected and 'private marker' not in b and 'Set-Cookie' not in h and 'X-Leaked' not in h and not states() and usage(outer)==0 and not sent(),'Invalid or absent trusted runtime fails safely: '+state)
            mode.write_text('enabled')
            for alias in ['/inventory-alert.php','/inventory-alert/confirm/','/api/inventory-alert/request/','/api/inventory-alert/%72equest','/inventory-alert/CONFIRM']:
                check(request(alias,body)[0]==404 and not states() and usage(outer)==0,'No path aliases: '+alias)
            mode.write_text('no-outer')
            check(request(path,body)[0]==404 and usage(outer)==0,'Missing separate outer gate defaults unavailable')
            mode.write_text('enabled')
            for route in ['/inventory-alert/confirm','/inventory-alert/cancel']:
                status,headers,page=request(route)
                check(status==200 and headers['Cache-Control']=='private, no-store' and headers['Referrer-Policy']=='no-referrer'
                      and 'disabled>' in page and 'Set-Cookie' not in headers and 'X-Leaked' not in headers and 'frame-ancestors' in headers['Content-Security-Policy'] and not states() and usage(outer)==0,'GET landing harmless, private and initially disabled')
            check(request('/inventory-alert/confirm?token=bad')[0]==404 and usage(outer)==0,'Query capability cannot open landing')
            check(request('/inventory-alert/confirm',body)[0]==405 and usage(outer)==0,'Landing never accepts POST mutation')
            check(request(path)[0]==405 and request('/api/inventory-alert/anything',body)[0]==404,'Exact method/path required')
            for headers in [{'Origin':None},{'Origin':'https://hostile.invalid'},{'Sec-Fetch-Site':'same-site'},{'Origin':approved+'/'}]:
                check(request(path,body,headers)[0]==403 and usage(outer)==0 and not states() and not sent(),'Missing/invalid cross-origin rejected before admission')
            check(request(path+'?token=bad',body)[0]==403 and usage(outer)==0,'API query capability rejected')
            for payload,headers,status in [(b'not-json',{},422),(b'[]',{},422),(dict(body),{'Content-Type':'text/plain'},415),(b'x'*4097,{},413)]:
                check(request(path,payload,headers)[0]==status and not states() and not sent(),'Malformed or large same-origin body rejected before private request')
            check(usage(outer)==4 and usage(db)==0,'Outer attempt quota charges malformed requests without inner recipient data')
            r=request(path,body,{'CF-Connecting-IP':'1.2.3.4'})
            check(r[0]==202 and r[1]['Cache-Control']=='private, no-store' and 'fixture@example.invalid' not in r[2] and len(sent())==1 and states()==[('pending',)],'Actual approved-origin explicit request reaches private mock exactly once')
            data=sent()[0]
            for action,key in [('confirm','confirm_token'),('cancel','cancel_token')]:
                check(request('/api/inventory-alert/'+action)[0]==405,'GET scanner cannot mutate')
                check(request('/api/inventory-alert/'+action,{'token':data[key],'intent':False})[0]==422,'Explicit intent required')
                check(request('/api/inventory-alert/'+action,{'token':data[key],'intent':True})[0]==202,'Authorized same-origin explicit action')
            check(states()==[('cancelled',)] and len(sent())==1,'Only actual typed POST confirmed/cancelled; no extra mock sends')
            while usage(outer)<12:
                check(request(path,b'bad',{'CF-Connecting-IP':'8.8.8.8'})[0]==422,'Repeated malformed same-origin attempt charged')
            check(request(path,dict(body,email='never@example.invalid'),{'CF-Connecting-IP':'9.9.9.9'})[0]==429,
                  'Rotating forged forwarding header cannot bypass trusted actor/outer quota')
            check(states()==[('cancelled',)] and len(sent())==1 and usage(db)==1,'Outer exhaustion creates no private recipient/verification attempt')
            with sqlite3.connect(outer) as conn:
                hashes=conn.execute('SELECT kind,token,used FROM inventory_alert_quota').fetchall()
                check(len(hashes)==2 and all(re.fullmatch('[a-f0-9]{64}',row[1]) for row in hashes),
                      'Single trusted actor, fixed internal subject; only purpose-separated HMAC and counts')
            print(f'PASS {count} actual shipped controller loopback checks; external rewrite and actual deployment/provider not tested.')
        finally:
            server.terminate();server.wait(timeout=10)
