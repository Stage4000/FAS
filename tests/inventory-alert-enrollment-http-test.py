"""Actual disposable PHP HTTP request/confirm/cancel contract; no route or real transport installed."""
from pathlib import Path
import json,os,sqlite3,socket,subprocess,tempfile,time,urllib.request,urllib.error

ROOT=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='fas-alert-enrollment-') as temp:
    base=Path(temp);db=base/'private.sqlite';adapter_log=base/'mock-adapter.jsonl';reads=base/'mock-catalog.log';mode=base/'mode'
    mode.write_text('accepted')
    env={**os.environ,'FAS_ALERT_FIXTURE_DB':str(db),'FAS_ALERT_FIXTURE_LOG':str(adapter_log),'FAS_ALERT_FIXTURE_READS':str(reads),'FAS_ALERT_FIXTURE_MODE':str(mode),
         'FAS_ALERT_FIXTURE_SOURCE':str(ROOT/'src/marketing/InventoryAlertEnrollment.php')}
    setup="""require getenv('FAS_ALERT_FIXTURE_SOURCE'); $db=new PDO('sqlite:'.getenv('FAS_ALERT_FIXTURE_DB')); FAS\\Marketing\\InventoryAlertRequests::install($db);"""
    subprocess.run(['php','-r',setup],env=env,check=True)
    router=base/'router.php'
    router.write_text(r'''<?php
    require getenv('FAS_ALERT_FIXTURE_SOURCE');
    $db=new PDO('sqlite:'.getenv('FAS_ALERT_FIXTURE_DB'));
    $catalog=static function($scope){
        file_put_contents(getenv('FAS_ALERT_FIXTURE_READS'),"read\n",FILE_APPEND);
        return [['id'=>10,'sku'=>'SYN-10','manufacturer'=>'Fixture Make','model'=>'MPN1234','source'=>'manual','quantity'=>1,'is_active'=>1,'show_on_website'=>1,'price'=>100]];
    };
    // Synthetic-only sink in a 0700 TemporaryDirectory. Never call any mail provider.
    $verification=static function($data){
        file_put_contents(getenv('FAS_ALERT_FIXTURE_LOG'),json_encode($data)."\n",FILE_APPEND);
        $mode=trim(file_get_contents(getenv('FAS_ALERT_FIXTURE_MODE')));
        if($mode==='throw')throw new RuntimeException('mock sensitive failure');
        if($mode==='malformed')return ['status'=>'accepted','receipt'=>"unsafe\nreceipt"];
        return ['status'=>$mode,'receipt'=>'fixture-receipt-'.$data['request_id']];
    };
    $clock=static function(){
        static $calls=0;
        if(trim(file_get_contents(getenv('FAS_ALERT_FIXTURE_MODE')))==='expired'&&$calls++>0)return 1601;
        return 1000;
    };
    $handler=new FAS\Marketing\InventoryAlertEnrollment($db,600,7200,$catalog,$verification,$clock);
    $input=json_decode(file_get_contents('php://input'),true);
    header('Content-Type: application/json');header('Cache-Control: no-store');
    if(!is_array($input))$input=[];
    $result=$handler->handle(ltrim(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH),'/'),$_SERVER['REQUEST_METHOD'],$input);
    http_response_code($result['status']);echo json_encode($result['body']);
    ''')
    with socket.socket() as listener:listener.bind(('127.0.0.1',0));port=listener.getsockname()[1]
    origin=f'http://127.0.0.1:{port}'
    with (base/'server.log').open('w') as server_log:
        server=subprocess.Popen(['php','-d','disable_functions=mail,curl_exec,curl_multi_exec','-S',f'127.0.0.1:{port}',str(router)],env=env,stdout=server_log,stderr=server_log)
        try:
            def request(path,body=None):
                data=None if body is None else json.dumps(body).encode()
                req=urllib.request.Request(origin+'/'+path,data=data,headers={'Content-Type':'application/json'})
                try:r=urllib.request.urlopen(req,timeout=10)
                except urllib.error.HTTPError as e:r=e
                with r:return r.status,json.loads(r.read()),r.headers.get('Cache-Control')
            for _ in range(60):
                try:
                    if request('request')[0]==405:break
                except OSError:time.sleep(.1)
            else:raise RuntimeError('Fixture did not start')
            checks=[]
            def check(ok,reason):
                if not ok:raise AssertionError(reason)
                checks.append(reason)
            def rows(table):
                assert table in ('inventory_alert_requests','inventory_alert_confirmations')
                with sqlite3.connect(db) as conn:
                    conn.row_factory=sqlite3.Row;return [dict(x) for x in conn.execute('SELECT * FROM '+table+' ORDER BY 1')]
            def sent():
                return [json.loads(line) for line in adapter_log.read_text().splitlines()] if adapter_log.exists() else []
            def catalog_reads():return len(reads.read_text().splitlines()) if reads.exists() else 0
            valid={'email':'fixture@example.invalid','manufacturer':'Fixture Make','search':'MPN-1234','consent_version':'inventory-one-time-v1','consent':True}
            unavailable=request('request',valid)
            check(unavailable[0]==503 and not rows('inventory_alert_requests') and not sent(),'Uninitialized verification ledger prevents retaining request data')
            with sqlite3.connect(db) as conn:conn.execute('CREATE TABLE inventory_alert_confirmations(unrelated INTEGER)')
            check(request('request',valid)[0]==503 and not rows('inventory_alert_requests') and not sent(),'Malformed verification schema blocks retaining personal request')
            with sqlite3.connect(db) as conn:conn.execute('DROP TABLE inventory_alert_confirmations')
            subprocess.run(['php','-r',setup+" FAS\\Marketing\\InventoryAlertEnrollment::install($db);"],env=env,check=True)
            check(request('request')[0]==405 and request('confirm')[0]==405 and request('cancel')[0]==405,'GET links/scanners do not mutate')
            for invalid in [dict(valid,consent=False),dict(valid,consent='1'),dict(valid,consent_version='newsletter'),dict(valid,email='bad'),dict(valid,url='https://example.invalid'),dict(valid,manufacturer=None)]:
                check(request('request',invalid)[0]==422,'Malformed or unrelated request rejected')
            check(not rows('inventory_alert_requests') and not sent(),'Invalid input creates no state or mock adapter call')
            first=request('request',valid)
            check(first[0]==202 and first[2]=='no-store' and list(first[1])==['message'],'Generic no-store response without capability or ID')
            duplicate=request('request',dict(valid,email=' FIXTURE@example.invalid ',search='mpn1234'))
            check(duplicate==first and len(sent())==1 and len(rows('inventory_alert_requests'))==1,'Equivalent duplicate returns same response, one verification attempt')
            payload=sent()[0];r=rows('inventory_alert_requests')[0];c=rows('inventory_alert_confirmations')[0]
            check(payload['recipient']=='fixture@example.invalid' and payload['catalog_path']=='/products?manufacturer=fixture%20make&search=mpn1234','Private adapter gets verified canonical scope only')
            check(payload['confirm_token']!=payload['cancel_token'] and r['status']=='pending','Separate capabilities, request still pending')
            serialized=json.dumps(first)+json.dumps(r)+json.dumps(c)
            check(payload['confirm_token'] not in serialized and payload['cancel_token'] not in serialized and payload['recipient'] not in json.dumps(first),'No raw capabilities in HTTP/database; recipient not disclosed in response')
            check(c['state']=='accepted' and c['receipt_hash'] and 'fixture-receipt' not in json.dumps(c),'Durable hashed confirmation receipt')
            token=payload['confirm_token'];cancel=payload['cancel_token']
            check(request('confirm',{'token':token,'intent':False})[0]==422 and catalog_reads()==0,'Explicit confirm intent required')
            wrong=request('confirm',{'token':'a'*64,'intent':True})
            good=request('confirm',{'token':token,'intent':True})
            check(good==wrong and good[0]==202 and catalog_reads()==1 and rows('inventory_alert_requests')[0]['status']=='active','Valid capability confirms exactly once; wrong token generic response')
            check(request('confirm',{'token':token,'intent':True})==good and catalog_reads()==1,'Consumed capability cannot repeat read or activate')
            result=request('cancel',{'token':cancel,'intent':True})
            check(result[0]==202 and request('cancel',{'token':cancel,'intent':True})==result,'Cancellation is generic and cannot repeat')
            closed=rows('inventory_alert_requests')[0]
            check(closed['status']=='cancelled' and closed['email']=='' and closed['scope_json']=='' and closed['baseline_json'] is None,'Cancellation scrubs private recipient and baseline')
            for i,kind in enumerate(['not_submitted','throw','malformed']):
                mode.write_text(kind);email=f'fixture-{i}@example.invalid';v=dict(valid,email=email)
                response=request('request',v)
                check(response==first and len(sent())==i+2,'Adapter outcome does not alter generic public response')
                check(request('request',v)==response and len(sent())==i+2,'No automatic repeat verification after uncertain or rejected attempt')
                ledger=rows('inventory_alert_confirmations')[-1]
                check(ledger['state']==('not_submitted' if kind=='not_submitted' else 'unknown'),'Verification outcome is durably classified')
                data=sent()[-1];before=catalog_reads()
                check(request('confirm',{'token':data['confirm_token'],'intent':True})==good,'Every syntactically valid token receives generic confirmation response')
                check(catalog_reads()==before+(kind!='not_submitted'),'Known non-submission cannot confirm; possession after unknown can')
            mode.write_text('expired');prior_count=len(sent())
            check(request('request',dict(valid,email='expired@example.invalid'))==first,'Pre-invocation expiry returns same generic response')
            check(len(sent())==prior_count and rows('inventory_alert_confirmations')[-1]['state']=='not_submitted','Expired capability does not call the mock verification adapter')
            check('mock sensitive failure' not in json.dumps(rows('inventory_alert_confirmations')),'Raw provider error never persisted')
            print(f'PASS {len(checks)} actual private mock verification HTTP contract assertions; no external provider or production route')
        finally:
            server.terminate();server.wait(timeout=10)
