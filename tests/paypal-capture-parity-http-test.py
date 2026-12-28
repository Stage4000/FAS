"""Exercise both real payment notification/confirmation endpoints with mocked PayPal
and disposable SQLite. No capture, email, carrier, or provider traffic."""
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import json
import os
import shutil
import signal
import socket
import sqlite3
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
ADDRESS = {'address1':'200 Synthetic Street','address2':'','city':'Test City',
           'state':'CA','zip':'90210','country':'US'}
CHECKS = 0
NOTICE_MODE = next((v for v in sys.argv[1:] if v.startswith("--notice-")),None)
assert NOTICE_MODE in (None,"--notice-enabled","--notice-disabled","--notice-missing")

def check(ok, label):
    global CHECKS
    if not ok:
        raise AssertionError(label)
    CHECKS += 1

with tempfile.TemporaryDirectory(prefix='fas-capture-parity-http-') as folder:
    base = Path(folder)
    site = base / 'site'
    site.mkdir()
    for directory in ('src','includes','api'):
        shutil.copytree(ROOT / directory, site / directory, ignore=shutil.ignore_patterns(
            'config.php','config.local.php','config.production.php','shipping.php','applepay.php',
            '*.db','*.sqlite','*.log'))
    (site / 'src/config/config.php').write_text("<?php return require __DIR__.'/config.example.php';")
    # Replace the provider client in this disposable copy. Incoming signature
    # checks still execute the real endpoint's verification gate.
    (site / 'src/integrations/PayPalAPI.php').write_text("""<?php
namespace FAS\\Integrations;
class PayPalAPI {
    public function verifyWebhookSignature($headers, $body) {
        return ($headers['paypal-transmission-sig'] ?? '') === 'fixture-signed';
    }
    public function getOrderDetails($id) {
        $path=__DIR__.'/../../../provider-'.$id.'.json';
        if (!is_file($path)) return ['success'=>false];
        return json_decode(file_get_contents($path), true);
    }
}
""")
    (site / 'database').mkdir()
    dbfile = site / 'database/flipandstrip.db'
    with sqlite3.connect(dbfile) as db:
        db.executescript((ROOT / 'tests/fixtures/security-catalog.sql').read_text())
        db.execute('CREATE TABLE coupons(code TEXT PRIMARY KEY,times_used INTEGER NOT NULL)')
        db.execute("INSERT INTO coupons VALUES('FIXTURE',0)")
        for i in range(2,40):
            db.execute("INSERT INTO products(id,name,quantity,is_active,show_on_website) VALUES(?,?,?,1,1)", (i,f'Synthetic {i}',10))
    env = {k:v for k,v in os.environ.items() if not k.startswith('FAS_')}
    if NOTICE_MODE in ('--notice-enabled','--notice-disabled'):
        subprocess.run(['php','-r',r"""require $argv[1].'/src/payments/PaidOrderNoticeQueue.php';require $argv[1].'/src/payments/PaidOrderNoticeDelivery.php';require $argv[1].'/src/shipping/ShippingOrder.php';$db=new PDO('sqlite:'.$argv[2]);FAS\Payments\PaidOrderNoticeQueue::install($db);FAS\Payments\PaidOrderNoticeDelivery::install($db);FAS\Shipping\ShippingOrder::install($db);""",str(site),str(dbfile)],env=env,check=True)
    if NOTICE_MODE in ('--notice-enabled','--notice-missing'):
        env['FAS_PAID_ORDER_NOTICE_PREPARE']='1'
    env['FAS_SECURITY_DB_PATH'] = str(base/'security.sqlite')
    env['PHP_CLI_SERVER_WORKERS'] = '4'
    subprocess.check_call(['php',str(ROOT/'scripts/security-maintenance.php'),'init'],env=env,stdout=subprocess.DEVNULL)
    # No rate-limit bypass in production. The fixture uses its own private store.
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0))
        port = sock.getsockname()[1]
    endpoint = f'http://127.0.0.1:{port}'
    with (base/'server.log').open('w') as log:
        server = subprocess.Popen(['php','-d','disable_functions=mail,curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client',
            '-S',f'127.0.0.1:{port}','-t',str(site)],env=env,stdout=log,stderr=log,start_new_session=True)
        def request(path,payload,signed=True):
            req = urllib.request.Request(endpoint+path, data=json.dumps(payload).encode(),
                  headers={'Content-Type':'application/json','PayPal-Transmission-Sig':'fixture-signed' if signed else 'invalid'})
            try:
                response=urllib.request.urlopen(req,timeout=15)
            except urllib.error.HTTPError as error:
                response=error
            with response:
                return response.status,json.loads(response.read())
        def seed(n, items, coupon=True, provider=True, status='pending', linked=True):
            paypal_id=f'PAYPALFIX{n:04d}'
            capture_id=f'CAPTUREFIX{n:04d}'
            order_number=f'FAS-FIX-{n}'
            with sqlite3.connect(dbfile) as db:
                db.execute("""INSERT INTO orders(id,order_number,customer_email,shipping_address,total_amount,
                   payment_method,payment_status,order_status,paypal_order_id,discount_code,notes)
                   VALUES(?,?,?,?,?,'paypal','pending',?,?,?,'Synthetic order note')""",
                   (n,order_number,'synthetic@example.invalid',json.dumps(ADDRESS),109,status,paypal_id if linked else None,'FIXTURE' if coupon else None))
                for product_id,qty in items:
                    db.execute('INSERT INTO order_items(order_id,product_id,quantity) VALUES(?,?,?)',(n,product_id,qty))
                if NOTICE_MODE in ('--notice-enabled','--notice-disabled') and n==104:
                    db.execute('UPDATE orders SET shipping_cost=5 WHERE id=?',(n,))
                    db.execute("INSERT INTO order_shipping(order_id,provider,courier_id,courier_name,service_name,quoted_cents,currency,quote_hash,quote_expires_at) VALUES(?,'easyship','FIXTURE','Fixture courier','Original Ground',500,'USD',?,?)",(n,'a'*64,10000))
            details={'id':paypal_id,'intent':'CAPTURE','status':'COMPLETED','purchase_units':[{
                'invoice_id':order_number,'custom_id':f'FAS-CHECKOUT-{n}','payee':{'merchant_id':'FIXTUREMERCHANT'},
                'amount':{'currency_code':'USD','value':'109.00'},
                'shipping':{'address':{'address_line_1':ADDRESS['address1'],'address_line_2':'',
                    'admin_area_2':ADDRESS['city'],'admin_area_1':ADDRESS['state'],
                    'postal_code':ADDRESS['zip'],'country_code':'US'}},
                'payments':{'captures':[{'id':capture_id,'status':'COMPLETED',
                    'amount':{'currency_code':'USD','value':'109.00'},'final_capture':True}]}
            }]}
            provider_file=base/f'provider-{paypal_id}.json'
            if provider:
                provider_file.write_text(json.dumps({'success':True,'data':details}))
            event={'event_type':'PAYMENT.CAPTURE.COMPLETED','resource':{
                'id':capture_id,'supplementary_data':{'related_ids':{'order_id':paypal_id}}}}
            browser={'action':'complete_order','order_id':n,'paypal_order_id':paypal_id,'paypal_transaction_id':capture_id}
            return event,browser,details,provider_file
        def webhook(event,signed=True):
            return request('/api/paypal-webhook.php',event,signed)
        def browser(payload):
            return request('/api/process-order.php',payload)
        def state(n,ids):
            with sqlite3.connect(dbfile) as db:
                result=db.execute('SELECT payment_status,order_status,paypal_transaction_id,notes FROM orders WHERE id=?',(n,)).fetchone()
                stock=tuple(db.execute('SELECT quantity FROM products WHERE id=?',(i,)).fetchone()[0] for i in ids)
                used=db.execute("SELECT times_used FROM coupons WHERE code='FIXTURE'").fetchone()[0]
            return result,stock,used
        def check_review(n,ids,stock,used,capture, label):
            order,actual_stock,actual_used=state(n,ids)
            check(order[:3]==('completed','pending',capture),label+' records payment but holds fulfillment')
            check(order[3].count('[PAYPAL REVIEW REQUIRED]')==1 and 'Synthetic order note' in order[3],label+' one review marker; existing notes preserved')
            check(actual_stock==stock and actual_used==used,label+' no stock or coupon deduction')
        try:
            for attempt in range(100):
                try:
                    with socket.create_connection(('127.0.0.1',port),.15):
                        break
                except OSError:
                    time.sleep(.05)
            else:
                raise RuntimeError('Fixture server unavailable')
            # Mixed stock: the previous webhook settled the available item and marked Processing.
            event,complete,_,_=seed(101,[(2,2),(1,2)])
            check(webhook(event,False)[0]==401 and state(101,[2,1])[0][0]=='pending','Unsigned webhook cannot settle order')
            check(webhook(event)[0]==200,'Webhook acknowledges captured review')
            check_review(101,[2,1],(10,1),0,complete['paypal_transaction_id'],'Webhook-first mixed stock')
            status,response=browser(complete)
            check(status==409 and response['code']=='payment_review' and 'Do not pay again' in response['error'],'Browser sees captured-review, never a new payment')
            check(webhook(event)[0]==200,'Duplicate reviewed webhook acknowledged')
            check_review(101,[2,1],(10,1),0,complete['paypal_transaction_id'],'Webhook duplicate')
            denied={**event,'event_type':'PAYMENT.CAPTURE.DENIED'}
            check(webhook(denied)[0]==200 and state(101,[2,1])[0][0]=='completed','Late denial cannot undo capture')
            refund={**event,'event_type':'PAYMENT.CAPTURE.REFUNDED'}
            check(webhook(refund)[0]==200 and webhook(refund)[0]==200,'Review refund and duplicate accepted')
            order,stock,used=state(101,[2,1])
            check(order[:2]==('refunded','cancelled') and stock==(10,1) and used==0,'Review refund cannot mint stock')
            # Browser first and duplicate/mismatched callback.
            event,complete,_,_=seed(102,[(3,2),(1,2)])
            check(browser(complete)[0]==409 and webhook(event)[0]==200,'Browser-first review and webhook share outcome')
            check_review(102,[3,1],(10,1),0,complete['paypal_transaction_id'],'Browser-first mixed stock')
            # Duplicate lines must be aggregated before inventory is touched.
            event,complete,_,_=seed(103,[(4,6),(4,6)])
            check(webhook(event)[0]==200,'Aggregate quantity conflict acknowledged')
            check_review(103,[4],(10,),0,complete['paypal_transaction_id'],'Duplicate product shortage')
            # Valid repeated lines aggregate and settle exactly once under concurrent callbacks.
            event,complete,_,_=seed(104,[(5,2),(5,3),(6,2)])
            with ThreadPoolExecutor(max_workers=4) as pool:
                results=list(pool.map(lambda i: webhook(event) if i%2 else browser(complete),range(4)))
            check(all(status==200 for status,_ in results),'Concurrent valid callbacks all acknowledge')
            order,stock,used=state(104,[5,6])
            check(order[:3]==('completed','processing',complete['paypal_transaction_id']) and stock==(5,8) and used==1,'Valid capture deducts aggregate stock and coupon once')
            bad_event=json.loads(json.dumps(event))
            bad_event['resource']['id']='WRONGCAPTURE123'
            check(webhook(bad_event)[0]==503 and state(104,[5,6])==(order,stock,used),'Different capture ID cannot mutate settled order')
            refund={**event,'event_type':'PAYMENT.CAPTURE.REFUNDED'}
            with ThreadPoolExecutor(max_workers=2) as pool:
                results=list(pool.map(lambda _: webhook(refund),range(2)))
            check(all(status==200 for status,_ in results) and state(104,[5,6])[1]==(10,10),'Duplicate refund restores valid deducted stock once')
            # Provider temporarily unavailable and wrong capture/amount never fulfill.
            event,complete,details,provider_file=seed(105,[(7,1)],provider=False)
            check(webhook(event)[0]==503 and state(105,[7])[0][0]=='pending','Unavailable provider lookup remains retryable')
            wrong=json.loads(json.dumps(details))
            wrong['purchase_units'][0]['payments']['captures'][0]['amount']['value']='1.00'
            provider_file.write_text(json.dumps({'success':True,'data':wrong}))
            check(webhook(event)[0]==503 and state(105,[7])[1]==(10,),'Mismatched amount cannot deduct')
            provider_file.write_text(json.dumps({'success':True,'data':details}))
            check(webhook(event)[0]==200 and state(105,[7])[1]==(9,),'Retry with verified provider capture succeeds')
            # A failing second stock write rolls back the first stock write, coupon and order.
            event,complete,_,_=seed(106,[(8,1),(9,1)])
            with sqlite3.connect(dbfile) as db:
                db.execute("CREATE TRIGGER reject_fixture_quantity BEFORE UPDATE OF quantity ON products WHEN OLD.id=9 BEGIN SELECT RAISE(ABORT,'fixture failure'); END")
            initial=state(106,[8,9])
            check(webhook(event)[0]==503 and state(106,[8,9])==initial,'Transaction failure rolls back entire settlement')
            with sqlite3.connect(dbfile) as db:
                db.execute('DROP TRIGGER reject_fixture_quantity')
            check(browser(complete)[0]==200 and state(106,[8,9])[1]==(9,9),'Browser retries same capture after rollback safely')
            # A genuine browser-created standard order starts with no PayPal ID.
            event,complete,details,provider_file=seed(107,[(10,2),(1,2)],linked=False)
            forged=json.loads(json.dumps(details))
            forged['purchase_units'][0]['invoice_id']='FAS-DIFFERENT'
            provider_file.write_text(json.dumps({'success':True,'data':forged}))
            check(webhook(event)[0]==503 and state(107,[10,1])[0][0]=='pending','Unlinked order rejects wrong invoice binding')
            provider_file.write_text(json.dumps({'success':True,'data':details}))
            check(webhook(event)[0]==200,'Unlinked webhook-first order recovers verified local identity')
            used_before=state(106,[8,9])[2]
            check_review(107,[10,1],(10,1),used_before,complete['paypal_transaction_id'],'Unlinked mixed stock')
            check(browser(complete)[0]==409 and webhook(event)[0]==200,'Unlinked review retries stay review')
            with sqlite3.connect(dbfile) as db:
                check(db.execute('SELECT paypal_order_id FROM orders WHERE id=107').fetchone()[0]==complete['paypal_order_id'],'Verified PayPal ID bound exactly once')
            # An unrelated provider order must not bind a local order based on webhook input.
            event,complete,details,provider_file=seed(108,[(11,1)],linked=False)
            unrelated=json.loads(json.dumps(details))
            unrelated['purchase_units'][0]['custom_id']='OTHER-CHECKOUT-108'
            provider_file.write_text(json.dumps({'success':True,'data':unrelated}))
            event['resource']['custom_id']='FAS-CHECKOUT-108'
            check(webhook(event)[0]==200 and state(108,[11])[0][0]=='pending','Unrelated provider unit does not trust webhook custom_id')
            provider_file.write_text(json.dumps({'success':True,'data':details}))
            with sqlite3.connect(dbfile) as db:
                db.execute("UPDATE orders SET payment_method='applepay' WHERE id=108")
            check(webhook(event)[0]==503 and state(108,[11])[1]==(10,),'Unlinked fallback cannot settle a wallet order')
            with sqlite3.connect(dbfile) as db:
                if NOTICE_MODE in ('--notice-enabled','--notice-disabled'):
                    rows=db.execute('SELECT order_id,settlement,shipping_state,courier_name,service_name,quoted_cents,currency,capture_hash FROM paid_order_notice_intents ORDER BY order_id').fetchall()
                    if NOTICE_MODE=='--notice-enabled':
                        check([(r[0],r[1]) for r in rows]==[(101,'review'),(102,'review'),(103,'review'),(104,'paid'),(105,'paid'),(106,'paid'),(107,'review')],'Real browser and signed webhook produce exactly one intent per verified captured transition')
                        check(rows[3][2:7]==('saved','Fixture courier','Original Ground',500,'USD'),'Original selected carrier, service and exact shipping charge saved in actual concurrent capture')
                        check(all(r[2]=='missing' for i,r in enumerate(rows) if i!=3),'Absent original selections remain missing, never invented')
                        check(all(len(r[7])==64 and 'CAPTUREFIX' not in r[7] and 'PAYPALFIX' not in r[7] for r in rows),'Only opaque capture identity stored')
                    else:check(rows==[],'Installed schema alone never enables actual browser/webhook notice capture')
                    check(db.execute('SELECT COUNT(*) FROM paid_order_notice_receipts').fetchone()[0]==0,'No real receipt or transport attempt in actual capture paths')
                elif NOTICE_MODE=='--notice-missing':
                    check(db.execute("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE 'paid_order_notice_%'").fetchone()[0]==0,'Missing optional schema never initialized during actual payment paths')
            print(f'PASS {CHECKS} HTTP capture parity assertions; provider and mail isolated mode={NOTICE_MODE}')
        except Exception:
            print((base/'server.log').read_text()[-9000:])
            raise
        finally:
            os.killpg(server.pid,signal.SIGTERM)
            server.wait(timeout=10)
