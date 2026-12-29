"""Actual Apple/Google endpoints, factory/resolver and isolated order pricing.
Only the disposable provider client is replaced. No live credentials or calls.
"""
from pathlib import Path
import json, os, shutil, socket, sqlite3, subprocess, tempfile, time
import urllib.request, urllib.error

ROOT=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='fas-wallet-price-') as directory:
    base=Path(directory); site=base/'site'; site.mkdir()
    for folder in ['src','includes','api']:
        shutil.copytree(ROOT/folder,site/folder,ignore=shutil.ignore_patterns(
            'config.php','config.local.php','config.production.php','shipping.php','applepay.php','googlepay.php',
            '*.db','*.sqlite','*.log'))
    for wallet in ['applepay','googlepay']:
        shutil.copy2(ROOT/f'api/{wallet}.php',site/f'api/{wallet}.php')
    (site/'database').mkdir(); dbfile=site/'database/flipandstrip.db'
    with sqlite3.connect(dbfile) as db:
        db.executescript((ROOT/'tests/fixtures/applepay-schema.sql').read_text())
        db.executescript((ROOT/'database/applepay.sql').read_text())
        # Generic coupon proof, not a showcase reward code or actual issuance.
        for field,definition in [('discount_type','TEXT'),('discount_value','REAL'),('minimum_purchase','REAL'),
            ('max_uses','INTEGER'),('expires_at','TEXT'),('is_active','INTEGER'),('description','TEXT')]:
            db.execute('ALTER TABLE coupons ADD COLUMN '+field+' '+definition)
        db.execute("INSERT INTO coupons(code,times_used,discount_type,discount_value,minimum_purchase,max_uses,expires_at,is_active,description) VALUES('GENERIC5',0,'percentage',5,0,NULL,NULL,1,'Synthetic general coupon')")
        db.execute('ALTER TABLE products ADD COLUMN website_override_cents INTEGER')
        db.execute('UPDATE products SET website_override_cents=1250 WHERE id=1')
        db.executemany('INSERT INTO products(id,name,sku,quantity,price,sale_price,is_active,show_on_website,website_override_cents) VALUES(?,?,?,?,?,?,?,?,?)',[
            (3,'Synthetic override sale','FIX-3',10,20,15,1,1,1900),
            (4,'Synthetic regular','FIX-4',10,10,None,1,1,None),
        ])
    (site/'src/config/config.php').write_text("""<?php
$c=require __DIR__.'/config.example.php';
$c['paypal']['mode']='live'; // Local factory fixture only, provider transport replaced.
$c['paypal']['client_id']='synthetic';$c['paypal']['client_secret']='synthetic';
$c['sale']=is_file(__DIR__.'/../../site-sale')?['enabled'=>true,'type'=>'percentage','value'=>20]:['enabled'=>false];
return $c;
""")
    for wallet in ['applepay','googlepay']:
        (site/f'src/config/{wallet}.php').write_text("<?php return ['enabled'=>true,'admin_only'=>false];")
    shipping=base/'shipping.php';shipping.write_text("<?php return ['mode'=>'easyship'];")
    # Retain the actual factory, including its real price and coupon closures.
    # Only the synthetic provider client at the construction seam is replaced.
    (site/'src/payments/WalletPayPalClient.php').write_text(r'''<?php
namespace FAS\Payments;
interface WalletPayPalGateway {
 public function create(array $payload,string $requestId):array;
 public function get(string $orderId):array;
 public function capture(string $orderId,string $requestId):array;
}
final class WalletPayPalClient implements WalletPayPalGateway {
 public function __construct(array $config){}
 public function create(array $payload,string $id):array {
  file_put_contents(__DIR__.'/../../../calls.jsonl',json_encode($payload)."\n",FILE_APPEND);
  if(is_file(__DIR__.'/../../../indeterminate-create'))throw new \RuntimeException('Synthetic provider indeterminate');
  $payload['id']='ORDER'.strtoupper(substr(hash('sha256',$id),0,12));
  $payload['status']='CREATED';
  $payload['purchase_units'][0]['payee']=['merchant_id'=>'FIXTURE'];
  return $payload;
 }
 public function get(string $id):array {throw new \RuntimeException('Unexpected synthetic lookup');}
 public function capture(string $id,string $key):array {throw new \RuntimeException('No capture in pricing fixture');}
}
''')
    (site/'seed.php').write_text(r'''<?php
require __DIR__.'/src/payments/ApplePayContext.php';
require __DIR__.'/src/config/Database.php';
require __DIR__.'/src/shipping/ShippingOrder.php';
\FAS\Shipping\ShippingOrder::install(\FAS\Config\Database::getInstance()->getConnection());
$id=(int)($_GET['id']??0);
if(!in_array($id,[1,2,3,4],true)){http_response_code(400);exit;}
$cart=isset($_GET['mixed'])&&$_GET['mixed']==='1'?[2=>1,4=>1]:[$id=>1];
$token=\FAS\Payments\ApplePayContext::csrf();
$_SESSION['fas_applepay_quotes'][str_repeat('c',32)]=['cart'=>$cart,
 'address'=>['address1'=>'100 Test Road','address2'=>'','city'=>'Test City','state'=>'CA','zip'=>'90001','country'=>'US'],
 'rates'=>[['total_charge'=>5,'courier_id'=>123,'courier_name'=>'Fixture','service_name'=>'Ground','provider'=>'easyship']],
 'expires'=>time()+600];
header('Content-Type: application/json');echo json_encode(['csrf'=>$token]);
''')
    env={k:v for k,v in os.environ.items() if not k.startswith('FAS_')}
    env.update(FAS_SECURITY_DB_PATH=str(base/'security.sqlite'),FAS_SHIPPING_CONFIG_PATH=str(shipping))
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    origin=f'http://127.0.0.1:{port}'
    log=(base/'server.log').open('w')
    server=subprocess.Popen(['php','-d','disable_functions=mail,curl_exec,curl_multi_exec','-S',f'127.0.0.1:{port}','-t',str(site)],stdout=log,stderr=log,env=env)
    checks=0
    def check(condition,message):
        global checks
        assert condition,message
        checks+=1
    def request(path,data=None,headers=None):
        req=urllib.request.Request(origin+path,data=None if data is None else json.dumps(data).encode(),headers=headers or {})
        try: response=urllib.request.urlopen(req,timeout=15)
        except urllib.error.HTTPError as error: response=error
        with response:
            body=response.read()
            try:parsed=json.loads(body)
            except ValueError:
                raise AssertionError(f'Fixture returned non-JSON: {path} {response.status} {body[:200]!r}\n'+(base/'server.log').read_text()[-2000:])
            return response.status,parsed,response.headers
    def calls():
        p=base/'calls.jsonl'
        return [json.loads(line) for line in p.read_text().splitlines()] if p.exists() else []
    try:
        for _ in range(50):
            try:request('/seed.php?id=1');break
            except urllib.error.URLError:time.sleep(.1)
        seq=0
        # Each expected unit matches canonical classic website price policy;
        # stale totals represent catalog/base/sale price before explicit override.
        cases=[('override-higher',1,12.50,10.00,False),('override-above-sale',3,19.00,15.00,False),
               ('ordinary-individual-sale',2,15.00,20.00,False),('ordinary-null-override',4,10.00,9.00,False),
               ('override-during-site-sale',1,12.50,8.00,True),('ordinary-site-sale',4,8.00,10.00,True)]
        for wallet in ['applepay','googlepay']:
            for name,product,unit,stale,site_sale in cases:
                seq+=1;flag=site/'site-sale'
                if site_sale:flag.touch()
                else:flag.unlink(missing_ok=True)
                status,seed,headers=request(f'/seed.php?id={product}')
                check(status==200,wallet+' seed fixture')
                auth={'Cookie':headers.get('Set-Cookie').split(';')[0],'Content-Type':'application/json','X-CSRF-Token':seed['csrf']}
                data={'action':'create','attempt_id':f'{seq:032x}','items':[{'product_id':str(product),'quantity':1,'unit_price':f'{unit:.2f}'}],
                      'email':'test@example.invalid','first_name':'Test','last_name':'Buyer',
                      'address':{'address1':'100 Test Road','address2':'','city':'Test City','state':'CA','zip':'90001','country':'US'},
                      'shipping_quote':'c'*32,'shipping_index':0,'expected_total':f'{unit+5:.2f}'}
                before=len(calls());reply=request('/api/'+wallet+'.php',data,auth)
                check(reply[0]==200 and reply[1].get('state')=='created' and reply[1].get('amount')==f'{unit+5:.2f}',
                      wallet+' '+name+' canonical displayed amount accepted '+repr(reply[:2]))
                check(len(calls())==before+1 and calls()[-1]['purchase_units'][0]['amount']['value']==f'{unit+5:.2f}',
                      wallet+' '+name+' isolated provider payload uses canonical amount')
                with sqlite3.connect(dbfile) as db:
                    row=db.execute('SELECT payment_method,subtotal,shipping_cost,total_amount,payment_status FROM orders ORDER BY id DESC LIMIT 1').fetchone()
                    check(row==(wallet,unit,5,unit+5,'Pending') or row==(wallet,unit,5,unit+5,'pending'),
                          wallet+' '+name+' stored pending order canonical amount')
                    count=db.execute('SELECT COUNT(*) FROM orders').fetchone()[0]
                bad=dict(data,attempt_id=f'{seq+1000:032x}',expected_total=f'{stale+5:.2f}')
                before=len(calls());reply=request('/api/'+wallet+'.php',bad,auth)
                check(reply[0]==409 and reply[1].get('code')=='total_changed',
                      wallet+' '+name+' stale amount rejected')
                with sqlite3.connect(dbfile) as db:
                    check(len(calls())==before and db.execute('SELECT COUNT(*) FROM orders').fetchone()[0]==count,
                          wallet+' '+name+' no provider or order on rejected total')
        # Source-only reward acceptance preflight: a generic 5% coupon is
        # intentionally applied to the full $25 subtotal ($10 regular, $15 sale).
        # The approved 5% future reward also uses the effective full subtotal,
        # but the generic coupon is not a verified reward entitlement.
        flag=site/'site-sale';flag.unlink(missing_ok=True)
        preview=request('/api/validate-coupon.php',{'code':'GENERIC5','subtotal':25},
                        {'Content-Type':'application/json'})
        check(preview[0]==200 and preview[1].get('discount_amount')==1.25,
              'Generic coupon preview uses full subtotal, no product eligibility')
        for wallet in ['applepay','googlepay']:
            seq+=1
            status,seed,headers=request('/seed.php?id=2&mixed=1')
            check(status==200,wallet+' mixed reward-proof synthetic quote')
            auth={'Cookie':headers.get('Set-Cookie').split(';')[0],'Content-Type':'application/json','X-CSRF-Token':seed['csrf']}
            data={'action':'create','attempt_id':f'{seq:032x}',
                  'items':[{'product_id':'2','quantity':1,'unit_price':'15.00'},{'product_id':'4','quantity':1,'unit_price':'10.00'}],
                  'email':'test@example.invalid','first_name':'Test','last_name':'Buyer',
                  'address':{'address1':'100 Test Road','address2':'','city':'Test City','state':'CA','zip':'90001','country':'US'},
                  'shipping_quote':'c'*32,'shipping_index':0,'coupon_code':'GENERIC5','expected_total':'28.75'}
            before=len(calls());reply=request('/api/'+wallet+'.php',data,auth)
            check(reply[0]==200 and reply[1].get('state')=='created' and reply[1].get('amount')=='28.75',
                  wallet+' generic percentage applies whole mixed subtotal')
            check(len(calls())==before+1 and calls()[-1]['purchase_units'][0]['amount']['value']=='28.75',
                  wallet+' mock provider total represents generic coupon, not approved reward')
            with sqlite3.connect(dbfile) as db:
                count=db.execute('SELECT COUNT(*) FROM orders').fetchone()[0]
                row=db.execute('SELECT subtotal,discount_amount,total_amount FROM orders ORDER BY id DESC LIMIT 1').fetchone()
                check(row==(25,1.25,28.75),wallet+' immutable order stores generic mixed discount')
            reward=dict(data,attempt_id=f'{seq+1000:032x}',expected_total='29.50')
            before=len(calls());reply=request('/api/'+wallet+'.php',reward,auth)
            check(reply[0]==409 and reply[1].get('code')=='total_changed',
                  wallet+' submitting an incorrect sale-excluding total is rejected')
            with sqlite3.connect(dbfile) as db:
                check(len(calls())==before and db.execute('SELECT COUNT(*) FROM orders').fetchone()[0]==count
                      and db.execute("SELECT times_used FROM coupons WHERE code='GENERIC5'").fetchone()[0]==0,
                      wallet+' rejected amount has no provider call, order, redemption or capture')
        # Actual site-wide sale is priced before the generic coupon; the
        # approved separate reward's dormant pricing scope is the same effective
        # subtotal, but no actual reward code is issued or used in this fixture.
        flag.write_text('active')
        for wallet in ['applepay','googlepay']:
            seq+=1
            status,seed,headers=request('/seed.php?id=2&mixed=1')
            check(status==200,wallet+' sitewide plus individual synthetic quote')
            auth={'Cookie':headers.get('Set-Cookie').split(';')[0],'Content-Type':'application/json','X-CSRF-Token':seed['csrf']}
            data={'action':'create','attempt_id':f'{seq:032x}',
                  'items':[{'product_id':'2','quantity':1,'unit_price':'15.00'},{'product_id':'4','quantity':1,'unit_price':'8.00'}],
                  'email':'test@example.invalid','first_name':'Test','last_name':'Buyer',
                  'address':{'address1':'100 Test Road','address2':'','city':'Test City','state':'CA','zip':'90001','country':'US'},
                  'shipping_quote':'c'*32,'shipping_index':0,'coupon_code':'GENERIC5','expected_total':'26.85'}
            before=len(calls());reply=request('/api/'+wallet+'.php',data,auth)
            check(reply[0]==200 and reply[1].get('state')=='created' and reply[1].get('amount')=='26.85',
                  wallet+' own 20% sale and lower individual $15 effective pricing receives whole 5% generic calculation')
            with sqlite3.connect(dbfile) as db:
                count=db.execute('SELECT COUNT(*) FROM orders').fetchone()[0]
                row=db.execute('SELECT subtotal,discount_amount,shipping_cost,total_amount FROM orders ORDER BY id DESC LIMIT 1').fetchone()
                check(row==(23,1.15,5,26.85),wallet+' effective merchandise only; shipping unchanged')
            stale=dict(data,attempt_id=f'{seq+1000:032x}',expected_total='28.75')
            response=request('/api/'+wallet+'.php',stale,auth)
            check(response[0]==409 and response[1].get('code')=='total_changed',wallet+' stale pre-sitewide quote rejected')
            with sqlite3.connect(dbfile) as db:
                check(len(calls())==before+1 and db.execute('SELECT COUNT(*) FROM orders').fetchone()[0]==count,
                      wallet+' rejected stale quote no extra mock order/provider')
        flag.unlink(missing_ok=True)
        # Two independently changed price lines can cancel in the aggregate.
        # Both actual wallet routes must reject until the shopper accepts each
        # displayed unit, even though the $25 merchandise total is unchanged.
        with sqlite3.connect(dbfile) as db:
            db.execute('UPDATE products SET sale_price=14 WHERE id=2')
            db.execute('UPDATE products SET website_override_cents=1100 WHERE id=4')
        for kind in ['applepay','googlepay']:
            seq+=1
            status,seed,headers=request('/seed.php?id=2&mixed=1')
            check(status==200,kind+' offset pricing quote')
            auth={'Cookie':headers.get('Set-Cookie').split(';')[0],'Content-Type':'application/json','X-CSRF-Token':seed['csrf']}
            data={'action':'create','attempt_id':f'{seq:032x}',
                  'items':[{'product_id':'2','quantity':1,'unit_price':'15.00'},{'product_id':'4','quantity':1,'unit_price':'10.00'}],
                  'email':'test@example.invalid','first_name':'Test','last_name':'Buyer',
                  'address':{'address1':'100 Test Road','address2':'','city':'Test City','state':'CA','zip':'90001','country':'US'},
                  'shipping_quote':'c'*32,'shipping_index':0,'expected_total':'30.00'}
            before=len(calls())
            with sqlite3.connect(dbfile) as db: count=db.execute('SELECT COUNT(*) FROM orders').fetchone()[0]
            reply=request('/api/'+kind+'.php',data,auth)
            check(reply[0]==409 and reply[1].get('code')=='price_changed',kind+' offsetting displayed price change rejected')
            with sqlite3.connect(dbfile) as db:
                check(len(calls())==before and db.execute('SELECT COUNT(*) FROM orders').fetchone()[0]==count,
                      kind+' offset mismatch no order/provider call')
            data['items'][0]['unit_price']='14.00';data['items'][1]['unit_price']='11.00'
            reply=request('/api/'+kind+'.php',data,auth)
            check(reply[0]==200 and reply[1].get('amount')=='30.00',kind+' independently accepted current price lines')
            with sqlite3.connect(dbfile) as db:
                check(db.execute('SELECT product_id,unit_price FROM order_items WHERE order_id=? ORDER BY product_id',(reply[1]['order_id'],)).fetchall()==[(2,14),(4,11)],
                    kind+' exact new line prices stored')
        with sqlite3.connect(dbfile) as db:
            db.execute('UPDATE products SET sale_price=15 WHERE id=2')
            db.execute('UPDATE products SET website_override_cents=NULL WHERE id=4')
        # Invalid explicit stored price cannot start a payment or create an
        # order using the stale base/individual-sale value, in any transport.
        flag.unlink(missing_ok=True)
        with sqlite3.connect(dbfile) as db:
            db.execute("UPDATE products SET website_override_cents='invalid-price-do-not-display' WHERE id=1")
            count=db.execute('SELECT COUNT(*) FROM orders').fetchone()[0]
        before=len(calls())
        for channel in ['applepay','googlepay','classic']:
            seq+=1
            status,seed,headers=request('/seed.php?id=1')
            check(status==200,channel+' valid synthetic quote before invalid-price rejection')
            auth={'Cookie':headers.get('Set-Cookie').split(';')[0],'Content-Type':'application/json','X-CSRF-Token':seed['csrf']}
            address={'address1':'100 Test Road','address2':'','city':'Test City','state':'CA','zip':'90001','country':'US'}
            if channel=='classic':
                data={'action':'create_order','items':[{'product_id':'1','quantity':1,'unit_price':10}],
                      'customer_email':'test@example.invalid','shipping_address':address,
                      'shipping_quote':'c'*32,'shipping_index':0,'shipping_cost':5,'subtotal':10,'tax_amount':0,'total_amount':15}
                reply=request('/api/process-order.php',data,auth)
                check(reply[0]==409 and reply[1].get('code')=='price_unavailable','Classic price validation did not reject invalid stored override: '+repr(reply[:2]))
            else:
                data={'action':'create','attempt_id':f'{seq:032x}','items':[{'product_id':'1','quantity':1,'unit_price':'10.00'}],
                      'email':'test@example.invalid','first_name':'Test','last_name':'Buyer','address':address,
                      'shipping_quote':'c'*32,'shipping_index':0,'expected_total':'15.00'}
                reply=request('/api/'+channel+'.php',data,auth)
                check(reply[0]==409 and reply[1].get('code')=='price_unavailable',channel+' invalid stored price was not rejected: '+repr(reply[:2]))
            check('invalid-price-do-not-display' not in json.dumps(reply[1]),channel+' exposed raw invalid value')
            with sqlite3.connect(dbfile) as db:
                check(len(calls())==before and db.execute('SELECT COUNT(*) FROM orders').fetchone()[0]==count,
                      channel+' invalid price reached provider or created order')
        # A real transport failure occurs after valid pricing/preparation:
        # it must still report payment uncertainty rather than price unavailable.
        marker=base/'indeterminate-create';marker.touch()
        for channel in ['applepay','googlepay']:
            seq+=1
            status,seed,headers=request('/seed.php?id=4')
            check(status==200,channel+' valid quote for uncertain transport control')
            auth={'Cookie':headers.get('Set-Cookie').split(';')[0],'Content-Type':'application/json','X-CSRF-Token':seed['csrf']}
            data={'action':'create','attempt_id':f'{seq:032x}','items':[{'product_id':'4','quantity':1,'unit_price':'10.00'}],
                  'email':'test@example.invalid','first_name':'Test','last_name':'Buyer','address':address,
                  'shipping_quote':'c'*32,'shipping_index':0,'expected_total':'15.00'}
            before=len(calls())
            with sqlite3.connect(dbfile) as db: count=db.execute('SELECT COUNT(*) FROM orders').fetchone()[0]
            reply=request('/api/'+channel+'.php',data,auth)
            check(reply[0]==502 and reply[1].get('code')=='payment_uncertain',
                  channel+' true synthetic provider uncertainty was misclassified')
            check(len(calls())==before+1 and calls()[-1]['purchase_units'][0]['amount']['value']=='15.00',
                  channel+' valid canonical amount reached only the synthetic failing provider')
            with sqlite3.connect(dbfile) as db:
                check(db.execute('SELECT COUNT(*) FROM orders').fetchone()[0]==count+1 and
                      db.execute("SELECT status FROM applepay_attempts WHERE id=?",(data['attempt_id'],)).fetchone()==('creating',),
                      channel+' uncertain transport recovery attempt must stay persisted')
        marker.unlink()
        log.flush();server_log=(base/'server.log').read_text()
        check(not any(marker in server_log for marker in ['PHP Warning:','PHP Fatal error:','PHP Notice:']),'Synthetic pricing routes remain warning-free')
        print(f'PASS {checks} actual wallet factory HTTP checks; isolated provider transport only, no capture.')
    finally:
        server.terminate();server.wait(timeout=10);log.close()
