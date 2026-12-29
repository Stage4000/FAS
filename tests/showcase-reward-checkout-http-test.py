"""Exercise actual coupon preview, classic and both wallet endpoints with a
synthetic committed photo/proof, independent private SQLite stores and mock
providers only. No real recipient, coupon delivery, provider or order."""
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import json, os, signal, shutil, socket, sqlite3, subprocess, tempfile, time
import urllib.request, urllib.error

ROOT=Path(__file__).resolve().parents[1]
ADDRESS={'address1':'100 Fixture Road','address2':'','city':'Test City','state':'CA','zip':'90001','country':'US'}
PROVIDER_ADDRESS={'address_line_1':ADDRESS['address1'],'address_line_2':'','admin_area_2':ADDRESS['city'],'admin_area_1':'CA','postal_code':'90001','country_code':'US'}
checks=0
def check(ok,label):
    global checks
    assert ok,label
    checks+=1

with tempfile.TemporaryDirectory(prefix='fas-reward-checkout-') as directory:
    base=Path(directory);site=base/'site';site.mkdir()
    for folder in ['src','includes','api']:
        shutil.copytree(ROOT/folder,site/folder,ignore=shutil.ignore_patterns('config.php','config.local.php','config.production.php','shipping.php','applepay.php','googlepay.php','*.db','*.sqlite','*.log'))
    for wallet in ['applepay','googlepay']:
        shutil.copy2(ROOT/f'api/{wallet}.php',site/f'api/{wallet}.php')
        (site/f'src/config/{wallet}.php').write_text("<?php return ['enabled'=>true,'admin_only'=>false];")
    (site/'database').mkdir();dbfile=site/'database/flipandstrip.db'
    with sqlite3.connect(dbfile) as db:
        db.executescript((ROOT/'tests/fixtures/applepay-schema.sql').read_text())
        db.executescript((ROOT/'database/applepay.sql').read_text())
        db.execute('ALTER TABLE orders ADD COLUMN billing_address TEXT')
        db.execute('ALTER TABLE products ADD COLUMN website_override_cents INTEGER')
        db.execute('UPDATE products SET quantity=30')
        for field,definition in [('discount_type','TEXT'),('discount_value','REAL'),('minimum_purchase','REAL'),('max_uses','INTEGER'),('expires_at','TEXT'),('is_active','INTEGER'),('description','TEXT')]:
            db.execute('ALTER TABLE coupons ADD COLUMN '+field+' '+definition)
        db.execute("INSERT INTO coupons(code,times_used,discount_type,discount_value,minimum_purchase,is_active) VALUES('GENERIC5',0,'percentage',5,0,1)")
    (site/'src/config/config.php').write_text(r"""<?php
$c=require __DIR__.'/config.example.php';
$c['paypal']['mode']='live'; // Synthetic gateway is replaced; never a provider connection.
$c['paypal']['client_id']='synthetic';$c['paypal']['client_secret']='synthetic';
$c['sale']=['enabled'=>true,'type'=>'percentage','value'=>20];
$base=dirname(__DIR__,3);
$c['showcase_reward_checkout']=['enabled'=>!is_file($base.'/hold'),'max_redemptions'=>1,'redemption_binding'=>'verified_email',
 'source_path'=>$base.'/source.sqlite','proof_path'=>$base.'/proof.sqlite','public_roots'=>[dirname(__DIR__,2)],
 'secret'=>hash('sha256','isolated synthetic checkout key',true)];
return $c;
""")
    (site/'setup.php').write_text(r"""<?php
foreach(['Photo','Submission','Repository','RewardVerification'] as $f)require __DIR__.'/src/showcase/Showcase'.$f.'.php';
require __DIR__.'/src/config/Database.php';require __DIR__.'/src/payments/ShowcaseRewardReservations.php';require __DIR__.'/src/shipping/ShippingOrder.php';
use FAS\Showcase\ShowcaseRepository as Repo;use FAS\Showcase\ShowcaseRewardVerification as Verification;
use FAS\Showcase\ShowcaseSubmission;use FAS\Showcase\ShowcasePhoto;
function db($path){$d=new PDO('sqlite:'.$path);$d->exec('PRAGMA foreign_keys=ON');$d->exec('PRAGMA synchronous=FULL');return $d;}
$source=db(dirname(__DIR__).'/source.sqlite');$proof=db(dirname(__DIR__).'/proof.sqlite');
Repo::initializeSchema($source);$repo=new Repo($source,static fn()=>true,100,10000000);
$key=hash('sha256','isolated synthetic checkout key',true);Verification::initialize($repo,$proof,$key);
Verification::initializeRewardIssuance($repo,$proof,$key);
$v=new Verification($repo,$proof,$key,100);
$im=imagecreatetruecolor(16,12);imagefill($im,0,0,0x123456);ob_start();imagepng($im);$photo=ShowcasePhoto::fromBytes(ob_get_clean());
$res=[];
foreach(['classic','applepay','googlepay','race','abandon','review','expired','bearer','unverified','altered','uncertain','override'] as $tag){
 $retry=str_pad($tag,40,'_');$email=$tag.'@example.invalid';
 $text='Synthetic approved consent only';
 $r=$repo->accept(ShowcaseSubmission::prepare(['display_name'=>'Fixture','email'=>$email,'caption'=>'Fixture','consent'=>true],$photo,'fixture-v1',$text),$text,$retry);
 if($tag==='expired')$v=new Verification($repo,$proof,$key,100,static fn()=>time()-2592001);
 else $v=new Verification($repo,$proof,$key,100);
 $intent=$v->prepare($r['id'],$retry)['private_intent'];
 if($tag==='unverified')continue;
 $v->verify($intent['challenge_id'],$intent['proof']);
 $a=$v->allocateReward($r['id'],$retry,1,$tag==='bearer'?'bearer':'verified_email')['private_intent'];
 $res[$tag]=$a['coupon_candidate']['code'];
}
$d=FAS\Config\Database::getInstance()->getConnection();
FAS\Payments\ShowcaseRewardReservations::initialize($d);
FAS\Shipping\ShippingOrder::install($d);
echo json_encode($res,JSON_THROW_ON_ERROR);
""")
    # No transport exists in these synthetic copies; only local JSON files.
    (site/'src/payments/WalletPayPalClient.php').write_text(r"""<?php
namespace FAS\Payments;
interface WalletPayPalGateway {public function create(array $payload,string $requestId):array;public function get(string $id):array;public function capture(string $id,string $requestId):array;}
final class WalletPayPalClient implements WalletPayPalGateway {
 public function __construct(array $config){}
 public function create(array $payload,string $requestId):array {
  $id='ORDER'.strtoupper(substr(hash('sha256',$requestId),0,12));
  $payload['id']=$id;$payload['status']='CREATED';$payload['purchase_units'][0]['payee']=['merchant_id'=>'FIXTURE'];
  file_put_contents(__DIR__.'/../../../wallet-'.$id.'.json',json_encode($payload));
  file_put_contents(__DIR__.'/../../../calls','create '.$id."\n",FILE_APPEND);
  if(is_file(__DIR__.'/../../../uncertain-create'))throw new \RuntimeException('Synthetic lost create response');
  return $payload;
 }
 public function get(string $id):array {return json_decode(file_get_contents(__DIR__.'/../../../wallet-'.$id.'.json'),true,512,JSON_THROW_ON_ERROR);}
 public function capture(string $id,string $key):array {throw new \RuntimeException('Synthetic test uses only captured receipt lookup.');}
}
""")
    (site/'src/integrations/PayPalAPI.php').write_text(r"""<?php
namespace FAS\Integrations;
class PayPalAPI {
 public function getOrderDetails($id) {return json_decode(file_get_contents(__DIR__.'/../../../classic-'.$id.'.json'),true);}
 public function verifyWebhookSignature($headers,$body){return ($headers['paypal-transmission-sig']??'')==='fixture-signed';}
}
""")
    (site/'seed.php').write_text(r"""<?php
require __DIR__.'/src/payments/ApplePayContext.php';
$token=\FAS\Payments\ApplePayContext::csrf();
$_SESSION['fas_applepay_quotes'][str_repeat('c',32)]=['cart'=>[1=>1,2=>1],
 'address'=>['address1'=>'100 Fixture Road','address2'=>'','city'=>'Test City','state'=>'CA','zip'=>'90001','country'=>'US'],
 'rates'=>[['total_charge'=>5,'courier_id'=>123,'courier_name'=>'Fixture','service_name'=>'Ground','provider'=>'easyship']],
 'expires'=>time()+600];
header('Content-Type: application/json');echo json_encode(['csrf'=>$token]);
""")
    shipping=base/'shipping.php';shipping.write_text("<?php return ['mode'=>'easyship'];")
    env={k:v for k,v in os.environ.items() if not k.startswith('FAS_')}
    env.update(FAS_SECURITY_DB_PATH=str(base/'security.sqlite'),FAS_SHIPPING_CONFIG_PATH=str(shipping),PHP_CLI_SERVER_WORKERS='4')
    setup=subprocess.run(['php',str(site/'setup.php')],env=env,check=True,capture_output=True,text=True)
    codes=json.loads(setup.stdout)
    (site/'setup.php').unlink()
    subprocess.run(['php',str(ROOT/'scripts/security-maintenance.php'),'init'],env=env,check=True,stdout=subprocess.DEVNULL)
    with socket.socket() as sock: sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    origin=f'http://127.0.0.1:{port}'
    (base/'sessions').mkdir(mode=0o700)
    log=(base/'server.log').open('w')
    server=subprocess.Popen(['php','-d','session.save_path='+str(base/'sessions'),'-d','disable_functions=mail,curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client','-S',f'127.0.0.1:{port}','-t',str(site)],env=env,stdout=log,stderr=log,start_new_session=True)
    def request(path,data=None,headers=None):
        req=urllib.request.Request(origin+path,data=None if data is None else json.dumps(data).encode(),headers=headers or {})
        try: response=urllib.request.urlopen(req,timeout=15)
        except urllib.error.HTTPError as error: response=error
        with response:
            body=response.read()
            try: parsed=json.loads(body)
            except ValueError: raise AssertionError(f'{path} nonJSON {response.status}: {body[:200]!r}\n'+(base/'server.log').read_text()[-2000:])
            return response.status,parsed,response.headers
    def seed():
        status,body,headers=request('/seed.php');assert status==200
        return {'Cookie':headers['Set-Cookie'].split(';')[0],'X-CSRF-Token':body['csrf'],'Content-Type':'application/json'}
    ITEMS=[{'product_id':1,'quantity':1,'unit_price':8},{'product_id':2,'quantity':1,'unit_price':15}]
    def preview(tag,auth,**override):
        data={'code':codes[tag],'subtotal':23,'email':tag+'@example.invalid','items':ITEMS}
        return request('/api/validate-coupon.php',dict(data,**override),auth)[:2]
    def classic(tag,auth,**override):
        return request('/api/process-order.php',dict({'action':'create_order','customer_email':tag+'@example.invalid',
            'items':ITEMS,'subtotal':23,'tax_amount':0,'discount_code':codes[tag],'discount_amount':1.15,'total_amount':26.85,
            'shipping_cost':5,'shipping_quote':'c'*32,'shipping_index':0,'shipping_address':ADDRESS},**override),auth)[:2]
    def wallet(tag,kind,seq,auth,**override):
        return request('/api/'+kind+'.php',dict({'action':'create','attempt_id':f'{seq:032x}','items':[dict(item,unit_price=f"{item['unit_price']:.2f}") for item in ITEMS],
            'email':tag+'@example.invalid','first_name':'Fixture','last_name':'Buyer','address':ADDRESS,
            'coupon_code':codes[tag],'expected_total':'26.85','shipping_quote':'c'*32,'shipping_index':0},**override),auth)[:2]
    def rows():
        with sqlite3.connect(dbfile) as db:
            return db.execute('SELECT o.id,o.discount_code,o.subtotal,o.discount_amount,o.total_amount,r.state,r.capture_digest FROM orders o LEFT JOIN showcase_reward_reservations r ON r.order_id=o.id ORDER BY o.id').fetchall()
    def capture_classic(reply,auth,n,review=False,rejected=False):
        order_id=int(reply['order_id']);pid=f'PAYPALFIX{n:04d}';cid=f'CAPTUREFIX{n:04d}'
        details={'id':pid,'intent':'CAPTURE','status':'COMPLETED','purchase_units':[{
            'invoice_id':reply['order_number'],'custom_id':f'FAS-CHECKOUT-{order_id}','payee':{'merchant_id':'FIXTURE'},
            'amount':{'currency_code':'USD','value':'26.85'},'shipping':{'address':PROVIDER_ADDRESS},
            'payments':{'captures':[{'id':cid,'status':'COMPLETED','amount':{'currency_code':'USD','value':'26.85'},'final_capture':True}]}}]}
        (base/f'classic-{pid}.json').write_text(json.dumps({'success':True,'data':details}))
        payload={'action':'complete_order','order_id':order_id,'paypal_order_id':pid,'paypal_transaction_id':cid}
        status,body,_=request('/api/process-order.php',payload,auth)
        check(status==(409 if review or rejected else 200), 'classic verified capture/review '+repr((status,body)))
        status2,body2,_=request('/api/process-order.php',payload,auth)
        check(status2==status,'classic duplicate capture same state')
        return order_id
    def capture_wallet(kind,seq,auth,reply,review=False,amount='26.85'):
        pid=reply['paypal_order_id'];path=base/f'wallet-{pid}.json'
        data=json.loads(path.read_text());data['status']='COMPLETED'
        data['payment_source']={('apple_pay' if kind=='applepay' else 'google_pay'): {}}
        data['purchase_units'][0]['payments']={'captures':[{'id':f'WALLETCAP{seq:04d}','status':'COMPLETED','final_capture':True,
            'amount':{'currency_code':'USD','value':amount}}]}
        path.write_text(json.dumps(data))
        for _ in range(2):
            status,body,_=request('/api/'+kind+'.php',{'action':'capture','attempt_id':f'{seq:032x}'},auth)
            check(status==200 and body.get('state')==('review' if review else 'paid'),kind+' verified capture replay '+repr((status,body)))
    try:
        for _ in range(100):
            try: request('/seed.php');break
            except urllib.error.URLError: time.sleep(.05)
        auth=seed()
        # Default-off and ordinary fallback must not even create an order.
        (base/'hold').touch()
        check(preview('classic',auth)[0]==409,'default-off reward preview')
        check(classic('classic',auth)[0]==409,'default-off classic create')
        (base/'hold').unlink()
        check(not rows(),'default off leaves no order')
        check(preview('classic',auth,email='other@example.invalid')[0]==409,'wrong buyer refused')
        check(preview('classic',auth,subtotal=25)[0]==409,'stale price denied')
        check(preview('bearer',auth)[0]==409,'non-approved bearer policy denied')
        check(preview('expired',auth)[0]==409,'allocation older than 30 days denied')
        check(preview('classic',auth,code='FAS-SHOWCASE-'+'A'*32,email='unverified@example.invalid')[0]==409,'unverified committed submission denied')
        check(preview('classic',auth,code='FAS-SHOWCASE-REWARD')[0]==409,'stored order marker is not a buyer code')
        status,body=preview('classic',auth)
        check(status==200 and body['discount_amount']==1.15,'5% of $8 site-sale + $15 individual sale, not shipping')
        check(not rows(),'preview no reservation')
        status,body=classic('classic',auth,total_amount=28)
        check(status==409 and body['code']=='total_changed' and not rows(),'stale total rejected before persistence')
        status,body=classic('classic',auth)
        check(status==200 and body['success'],'actual classic reserve '+repr((status,body)))
        order_id=int(body['order_id'])
        check(rows()[0][1:6]==('FAS-SHOWCASE-REWARD',23,1.15,26.85,'reserved'),'private marker and exact effective amount')
        check(wallet('classic','applepay',1,seed())[0]==409,'same code cannot reserve second wallet order')
        check(preview('classic',auth)[0]==409,'reserved reward cannot be reused')
        capture_classic(body,auth,1)
        check(rows()[0][5]=='consumed' and rows()[0][6],'classic capture consumes once')
        for i,kind in enumerate(('applepay','googlepay'),2):
            auth=seed()
            status,body=wallet(kind,kind,i,auth)
            check(status==200 and body['state']=='created' and body['amount']=='26.85',kind+' real factory reserve '+repr((status,body)))
            # Recovery of identical same attempt is allowed, not a second order.
            status2,again=wallet(kind,kind,i,auth)
            check(status2==200 and again['order_id']==body['order_id'],kind+' same attempt idempotent')
            check(classic(kind,seed())[0]==409,kind+' reservation blocks classic')
            # A pending verified provider receipt is not consumption and never
            # releases the reservation. The following completed receipt settles it.
            pid=body['paypal_order_id'];path=base/f'wallet-{pid}.json';pending=json.loads(path.read_text())
            pending['status']='PENDING';pending['payment_source']={('apple_pay' if kind=='applepay' else 'google_pay'):{}}
            pending['purchase_units'][0]['payments']={'captures':[{'id':f'WALLETCAP{i:04d}','status':'PENDING','amount':{'currency_code':'USD','value':'26.85'}}]}
            path.write_text(json.dumps(pending))
            pending_status,pending_body,_=request('/api/'+kind+'.php',{'action':'capture','attempt_id':f'{i:032x}'},auth)
            check(pending_status==200 and pending_body['state']=='pending' and rows()[-1][5]=='reserved',kind+' pending capture preserves reservation')
            (base/'hold').touch()
            capture_wallet(kind,i,auth,body)
            (base/'hold').unlink()
            check(rows()[-1][5]=='consumed',kind+' capture succeeds even when new reward intake disabled')
        # Independent PHP workers and sessions compete for one allocation.
        a,b=seed(),seed()
        with ThreadPoolExecutor(max_workers=2) as pool:
            f=pool.submit(classic,'race',a);g=pool.submit(wallet,'race','googlepay',4,b)
            left,right=f.result(),g.result()
        check(sorted([left[0],right[0]])==[200,409],'concurrent classic/wallet exactly one accepted '+repr((left,right)))
        check(len(rows())==4 and rows()[-1][5]=='reserved','one durable race reservation')
        # Abandon does not silently free a potentially ambiguous reward.
        auth=seed();status,body=wallet('abandon','applepay',5,auth)
        check(status==200,'abandon fixture reserve')
        status,body,_=request('/api/applepay.php',{'action':'abandon','attempt_id':f'{5:032x}'},auth)
        check(status==200 and body['state']=='abandoned' and rows()[-1][5]=='needs_review','abandoned provider order remains held')
        check(classic('abandon',seed())[0]==409,'abandoned reward never replayed')
        # A provider may have created an order before its response disappears.
        # The same wallet attempt can recover its original request; a new
        # attempt or different wallet cannot receive another local reservation.
        auth=seed();(base/'uncertain-create').touch()
        status,body=wallet('uncertain','googlepay',7,auth)
        check(status==502 and body['code']=='payment_uncertain' and rows()[-1][5]=='reserved','unknown provider creation keeps original durable reservation')
        check(classic('uncertain',seed())[0]==409,'unknown wallet creation cannot retry through classic')
        (base/'uncertain-create').unlink()
        status,body=wallet('uncertain','googlepay',7,auth)
        check(status==200 and body['state']=='created','same wallet request recovers I/O uncertainty')
        capture_wallet('googlepay',7,auth,body)
        check(rows()[-1][5]=='consumed','recovered original attempt alone consumes')
        # Existing ordinary coupon remains independent even with the reward
        # ledger installed. The identical generic 5% amount does not consume it.
        auth=seed();status,body=classic('classic',auth,discount_code='GENERIC5')
        check(status==200 and rows()[-1][1]=='GENERIC5' and rows()[-1][5] is None,'ordinary coupon creates ordinary order')
        capture_classic(body,auth,10)
        with sqlite3.connect(dbfile) as db:check(db.execute("SELECT times_used FROM coupons WHERE code='GENERIC5'").fetchone()[0]==1,'ordinary coupon usage increments once')
        # Changing a saved order's marker does not turn a reserved reward into
        # a generic coupon or a newly payable reward, even with a valid capture.
        auth=seed();status,body=classic('altered',auth)
        check(status==200,'altered fixture reserve')
        oid=int(body['order_id'])
        with sqlite3.connect(dbfile) as db:db.execute("UPDATE orders SET discount_code='GENERIC5' WHERE id=?",(oid,))
        capture_classic(body,auth,11,rejected=True)
        with sqlite3.connect(dbfile) as db:
            check(db.execute('SELECT payment_status FROM orders WHERE id=?',(oid,)).fetchone()[0]=='pending','marker mutation refuses finalization')
            check(db.execute("SELECT times_used FROM coupons WHERE code='GENERIC5'").fetchone()[0]==1,'marker mutation rolls back generic usage')
            db.execute("UPDATE orders SET discount_code='FAS-SHOWCASE-REWARD' WHERE id=?",(oid,))
        capture_classic(body,auth,11)
        check(rows()[-1][5]=='consumed','same verified receipt reconciles after exact marker restored')
        # The separately approved reward applies to the precise override,
        # never the bypassed product or site sale and never shipping.
        with sqlite3.connect(dbfile) as db: db.execute('UPDATE products SET website_override_cents=1250 WHERE id=1')
        auth=seed();override_items=[{'product_id':1,'quantity':1,'unit_price':'12.50'},{'product_id':2,'quantity':1,'unit_price':'15.00'}]
        status,body=preview('override',auth,subtotal=27.5,items=override_items)
        check(status==200 and body['discount_amount']==1.38,'reward rounds 5% of explicit override plus individual sale')
        status,body=wallet('override','applepay',8,auth,items=override_items,expected_total='31.12')
        check(status==200 and body['amount']=='31.12','wallet exact override and reward amount')
        capture_wallet('applepay',8,auth,body,amount='31.12')
        check(rows()[-1][2:6]==(27.5,1.38,31.12,'consumed'),'override line reward consumed once')
        with sqlite3.connect(dbfile) as db: db.execute('UPDATE products SET website_override_cents=NULL WHERE id=1')
        # Genuine captured but inventory lost: consume exactly once, hold fulfillment.
        auth=seed();status,body=classic('review',auth)
        check(status==200,'review fixture reserve')
        with sqlite3.connect(dbfile) as db:db.execute('UPDATE products SET quantity=0 WHERE id=1')
        capture_classic(body,auth,6,True)
        check(rows()[-1][5]=='consumed_review','captured inventory conflict consumes once without ordinary coupon deduction')
        with sqlite3.connect(dbfile) as db:
            check(db.execute("SELECT times_used FROM coupons WHERE code='GENERIC5'").fetchone()[0]==1,'reward settlement does not increment ordinary coupons')
            check(db.execute('SELECT COUNT(*) FROM showcase_reward_reservations').fetchone()[0]==9,'exact nine reservations')
            content=str(db.execute('SELECT * FROM orders').fetchall())+str(db.execute('SELECT * FROM applepay_attempts').fetchall())+str(db.execute('SELECT * FROM showcase_reward_reservations').fetchall())
            check(not any(code in content for code in codes.values()),'no raw capability in commerce rows, attempts or reservations')
        # Private CLI is separately read-only and emits no buyer or capability.
        # The repo itself has no fixture config; exercise the exact script in
        # the synthetic checkout instead of relying on the dev checkout.
        (site/'scripts').mkdir();shutil.copy2(ROOT/'scripts/showcase-reward-reservations.php',site/'scripts/showcase-reward-reservations.php')
        review_result=subprocess.run(['php',str(site/'scripts/showcase-reward-reservations.php'),'--review','1'],env=env,capture_output=True,text=True,check=True)
        report=json.loads(review_result.stdout)
        check(report['reservation']['state']=='consumed' and report['release']=='manual_review_only' and '@' not in review_result.stdout and not any(c in review_result.stdout for c in codes.values()),'private review CLI redacted existing receipt')
        check(not any(code in (base/'server.log').read_text() for code in codes.values()),'no raw capability in server logs')
        print(f'PASS {checks} actual synthetic Showcase checkout HTTP checks.')
    finally:
        os.killpg(server.pid,signal.SIGTERM);server.wait(timeout=10);log.close()
