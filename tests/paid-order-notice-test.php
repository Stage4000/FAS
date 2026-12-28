<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../src/payments/PayPalCaptureFinalizer.php';
require_once __DIR__.'/../src/shipping/ShippingOrder.php';
use FAS\Payments\PayPalCaptureFinalizer as Finalizer;
use FAS\Payments\PaidOrderNoticeQueue as Queue;
use FAS\Payments\CheckoutProblem;
use FAS\Shipping\ShippingOrder;
$checks=0;
function check(bool $ok,string $why):void{global $checks;if(!$ok)throw new RuntimeException($why);$checks++;}
$db=new PDO('sqlite::memory:');
$db->exec(file_get_contents(__DIR__.'/fixtures/security-catalog.sql'));
$db->exec('UPDATE products SET quantity=100 WHERE id=1');
ShippingOrder::install($db);
function order(PDO $db,int $n,int $qty=1,?int $shipping=500):array {
    $number='NOTICE-'.$n;$paypal='PAYPALNOTICE'.$n;$capture='CAPTURENOTICE'.$n;
    $address=['address1'=>'100 Fixture Road','address2'=>'','city'=>'Test City','state'=>'CA','zip'=>'90001','country'=>'US'];
    $subtotal=100*$qty;$total=$subtotal+5;
    $db->prepare("INSERT INTO orders(order_number,customer_email,customer_name,shipping_address,subtotal,shipping_cost,tax_amount,total_amount,payment_method,payment_status,order_status)
        VALUES(?,?,?,?,?,5,0,?,'paypal','pending','pending')")->execute([$number,'buyer@example.invalid','Synthetic buyer',json_encode($address),$subtotal,$total]);
    $id=(int)$db->lastInsertId();
    $db->prepare('INSERT INTO order_items(order_id,product_id,product_name,product_sku,quantity,unit_price,total_price) VALUES(?,1,\'Synthetic fixture\',\'TEST-1\',?,100,?)')->execute([$id,$qty,$subtotal]);
    if($shipping!==null){
        $db->prepare("INSERT INTO order_shipping(order_id,provider,courier_id,courier_name,service_name,quoted_cents,currency,quote_hash,quote_expires_at)
          VALUES(?,'easyship','FIXTURE01','Fixture carrier','Ground',?,'USD',?,?)")
          ->execute([$id,$shipping,hash('sha256','fixture-'.$id),time()+600]);
    }
    $amount=['currency_code'=>'USD','value'=>number_format($total,2,'.','')];
    $provider=['id'=>$paypal,'status'=>'COMPLETED','intent'=>'CAPTURE','purchase_units'=>[[
        'invoice_id'=>$number,'custom_id'=>'FAS-CHECKOUT-'.$id,'payee'=>['merchant_id'=>'FIXTUREMERCHANT'],
        'amount'=>$amount,'shipping'=>['address'=>['address_line_1'=>$address['address1'],'address_line_2'=>'',
        'admin_area_2'=>$address['city'],'admin_area_1'=>$address['state'],'postal_code'=>$address['zip'],'country_code'=>'US']],
        'payments'=>['captures'=>[['id'=>$capture,'status'=>'COMPLETED','amount'=>$amount,'final_capture'=>true]]]
    ]]];
    return [$id,$paypal,$provider,$capture];
}
function finish(PDO $db,array $o,bool $enabled):array{return Finalizer::finalize($db,$o[0],$o[1],$o[2],$o[3],$enabled);}
$rows=static fn()=>$db->query('SELECT * FROM paid_order_notice_intents ORDER BY order_id')->fetchAll(PDO::FETCH_ASSOC);
$stock=static fn()=>(int)$db->query('SELECT quantity FROM products WHERE id=1')->fetchColumn();
$o=order($db,1);
check(finish($db,$o,true)['state']==='completed'&&$stock()===99,'Missing optional queue migration never blocks actual verified payment finalizer');
check($db->query("SELECT COUNT(*) FROM sqlite_master WHERE name='paid_order_notice_intents'")->fetchColumn()==0,'Missing table not initialized during payment');
Queue::install($db);Queue::install($db);
check($rows()===[],'Explicit migration never scans or backfills prior paid orders');
check(finish($db,$o,true)['state']==='already_completed'&&$rows()===[]&&$stock()===99,'Historical duplicate callback does not create a notice');
$o=order($db,2);check(finish($db,$o,false)['state']==='completed'&&$rows()===[]&&$stock()===98,'Feature off by default/false remains inert');
$o=order($db,3);check(finish($db,$o,true)['state']==='completed'&&$stock()===97,'Current verified transition succeeds');
$r=$rows()[0];
check((int)$r['order_id']===$o[0]&&$r['settlement']==='paid'&&$r['payment_method']==='paypal'&&$r['status']==='queued','One dormant intent only for fresh verified transition');
check($r['shipping_state']==='saved'&&$r['provider']==='easyship'&&$r['courier_name']==='Fixture carrier'&&$r['service_name']==='Ground'&&(int)$r['quoted_cents']===500&&$r['currency']==='USD','Exact saved shipping selection not reconstructed');
check(!str_contains(json_encode($r),$o[1])&&!str_contains(json_encode($r),$o[3])&&!str_contains(json_encode($r),'buyer@'),'No raw capture reference or customer identity in intent');
check(finish($db,$o,true)['state']==='already_completed'&&count($rows())===1&&$stock()===97,'Repeated shared browser/webhook finalizer path neither queues nor deducts twice');
$o=order($db,4,101);
check(finish($db,$o,true)['state']==='review'&&$stock()===97,'Captured inventory conflict records review, no stock deduction');
check($rows()[1]['settlement']==='review','Captured but held fulfillment is distinguishable from ordinary paid processing');
$o=order($db,5,1,null);
check(finish($db,$o,true)['state']==='completed'&&$rows()[2]['shipping_state']==='missing'&&$rows()[2]['service_name']===null,'Absent saved selection remains absent; no inferred service');
$o=order($db,6,1,999);
check(finish($db,$o,true)['state']==='completed'&&$rows()[3]['shipping_state']==='inconsistent'&&$rows()[3]['quoted_cents']===null,'Divergent order charge and saved quote never invent notice price');
$db->exec("CREATE TRIGGER synthetic_queue_failure BEFORE INSERT ON paid_order_notice_intents BEGIN SELECT RAISE(ABORT,'synthetic queue unavailable'); END;");
$o=order($db,7);$before=$stock();
check(finish($db,$o,true)['state']==='completed'&&$stock()===$before-1&&count($rows())===4,'Recoverable optional queue write failure does not undo verified payment or stock deduction');
$db->exec('DROP TRIGGER synthetic_queue_failure');
$o=order($db,8);$bad=$o;$bad[2]['status']='APPROVED';$before=$stock();
try{finish($db,$bad,true);throw new RuntimeException('Unverified payment accepted');}catch(CheckoutProblem $e){
    check($e->reason==='payment_pending'&&$stock()===$before&&count($rows())===4,'Unverified payment cannot create notice or deduct stock');
}
check(Queue::recordFresh($db,$o[0],'paid')==='unavailable','Out-of-transition caller cannot insert intent outside transaction');
$db->beginTransaction();
check(Queue::recordFresh($db,$o[0],'paid')==='unavailable'&&count($rows())===4,'Pending order rejected even under writer transaction');
$db->rollBack();
$db->exec('DROP TABLE order_shipping');
$o=order($db,9,1,null);
check(finish($db,$o,true)['state']==='completed'&&$rows()[4]['shipping_state']==='unavailable'&&$rows()[4]['quoted_cents']===null,'Unavailable shipping schema distinct from absent saved selection');
echo "PASS $checks actual synthetic prepared paid-order intent assertions; no sender, provider or historical scan\n";
