<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../src/payments/PaidOrderNoticeDelivery.php';
use FAS\Payments\PaidOrderNoticeDelivery as Delivery;
use FAS\Payments\PaidOrderNoticeQueue as Queue;
if(($argv[1]??'')==='delivery-race'){
    $path=realpath($argv[2]??'');
    if(!$path||!str_starts_with($path,realpath(sys_get_temp_dir()).'/fas-paid-notice-race-')||!is_file($path))exit(3);
    $db=new PDO('sqlite:'.$path);$delivery=new Delivery($db,static fn()=>1000);
    echo "READY\n";flush();if(trim((string)fgets(STDIN))!=='go')exit(4);
    echo $delivery->attempt((int)$argv[3],static function()use($db){
        $db->exec('INSERT INTO synthetic_invocations VALUES(1)');return ['status'=>'accepted','receipt'=>'fixture-worker'];
    })."\n";exit(0);
}
// Reuse actual provider-verified standard finalizer proof and synthetic fixture helper.
require __DIR__.'/paid-order-notice-test.php';
$previousChecks=$checks;
$db=new PDO('sqlite::memory:');
$db->exec(file_get_contents(__DIR__.'/fixtures/security-catalog.sql'));
$db->exec('UPDATE products SET quantity=100 WHERE id=1');
\FAS\Shipping\ShippingOrder::install($db);Queue::install($db);
$now=1000;$clock=static function()use(&$now){return $now;};
$delivery=new Delivery($db,$clock);
$seed=static function(int $n,int $qty=1,?int $shipping=500)use($db):int{
    $o=order($db,$n,$qty,$shipping);finish($db,$o,true);return $o[0];
};
$calls=0;$payloads=[];
$adapter=static function(array $payload)use(&$calls,&$payloads){
    $calls++;$payloads[]=$payload;return ['status'=>'accepted','receipt'=>'fixture-receipt'];
};
$id=$seed(30);
try{$delivery->attempt($id,$adapter);throw new RuntimeException('Missing receipt storage accepted');}
catch(PDOException $e){check($calls===0,'No implicit migration or call when receipt storage is absent');}
Delivery::install($db);Delivery::install($db);
$read=static fn(int $id)=>$db->query('SELECT * FROM paid_order_notice_receipts WHERE order_id='.(int)$id)->fetch(PDO::FETCH_ASSOC);
check($delivery->attempt($id,$adapter)==='accepted'&&$calls===1,'New verified paid intent produces one mock receipt');
$p=$payloads[0];$r=$read($id);
check($p['shipping_state']==='saved'&&$p['courier_name']==='Fixture carrier'&&$p['service_name']==='Ground'&&(int)$p['quoted_cents']===500,'Exact preserved original shipping snapshot');
check(($p['message']['subject']??null)==='Paid order received: internal order #'.$id
    &&str_contains($p['message']['text']??'','Payment method: PayPal')
    &&str_contains($p['message']['text']??'',"Carrier: Fixture carrier\nService: Ground\nSaved quoted shipping amount: $5.00 USD"),
    'Actual mock adapter receives exact merchant-only paid message from original captured shipping');
check($r['status']==='accepted'&&$r['receipt_hash']===hash('sha256','fixture-receipt')&&$r['claim_hash']===null,'Durable hashed receipt');
check(!str_contains(json_encode($p),'buyer@')&&!str_contains(json_encode($p),'PAYPALNOTICE')&&!str_contains(json_encode($p),'CAPTURENOTICE'),'No recipient/payment reference in mock adapter payload');
check($delivery->attempt($id,$adapter)==='held'&&$calls===1,'Accepted receipt never resends');
$id=$seed(31);
check($delivery->attempt($id,static fn()=>['status'=>'not_submitted','receipt'=>'fixture-refusal'])==='not_submitted','Known non-submission distinct');
check($delivery->attempt($id,$adapter)==='held','No implicit retry after known refusal');
$id=$seed(32);
check($delivery->attempt($id,static fn()=>throw new RuntimeException('secret synthetic error'))==='unknown','Ambiguous error held');
check($read($id)['receipt_hash']===null&&!str_contains(json_encode($read($id)),'secret')&&$delivery->attempt($id,$adapter)==='held','No raw error or retries');
$id=$seed(33);
check($delivery->attempt($id,static fn()=>['status'=>'accepted','receipt'=>"malformed\nreceipt"])==='unknown','Malformed receipt held');
$id=$seed(34);
$db->exec("UPDATE orders SET payment_status='refunded',order_status='cancelled' WHERE id=".$id);
check($delivery->attempt($id,$adapter)==='inactive'&&!$read($id),'Refund before dispatch suppresses intent');
$id=$seed(35);
$db->exec("UPDATE orders SET paypal_transaction_id='CHANGEDREF' WHERE id=".$id);
check($delivery->attempt($id,$adapter)==='inactive'&&!$read($id),'Capture identity drift suppresses intent');
$id=$seed(36);
check($delivery->attempt($id,static function()use($db,$id){
    $db->exec("UPDATE orders SET payment_status='refunded',order_status='cancelled' WHERE id=".$id);
    return ['status'=>'accepted','receipt'=>'already-called'];
})==='accepted','In-flight receipt survives later refund');
check($delivery->attempt($id,$adapter)==='inactive'&&$read($id)['status']==='accepted','Refund does not revive or erase accepted receipt');
$id=$seed(37);
check($delivery->attempt($id,static function()use(&$now,$delivery){
    $now+=61;check($delivery->holdStale(60)===1,'Stale started attempt held as unknown');
    return ['status'=>'accepted','receipt'=>'late-receipt'];
})==='unknown','Late adapter response cannot override recovered unknown state');
check($delivery->attempt($id,$adapter)==='held'&&$read($id)['receipt_hash']===null,'Stale attempt cannot retry');
$id=$seed(38,101,null);
check($delivery->attempt($id,$adapter)==='accepted'&&$payloads[1]['settlement']==='review'&&$payloads[1]['shipping_state']==='missing'&&$payloads[1]['quoted_cents']===null,'Captured review and absent original shipping distinguishable; no amount guessed');
$reviewMessage=$payloads[1]['message'];
check(str_contains($reviewMessage['subject'],'review required')&&str_contains($reviewMessage['text'],'Do not fulfill it until reviewed.')
    &&str_contains($reviewMessage['text'],'No original checkout shipping selection was saved.')&&!str_contains($reviewMessage['text'],'$'),
    'Review message distinguishes captured payment from permission to fulfill; does not guess amount');
$beforeInvalid=$calls;$id=$seed(39);
$db->prepare("UPDATE paid_order_notice_intents SET courier_name=? WHERE order_id=?")->execute(["Invalid\nheader",$id]);
check($delivery->attempt($id,$adapter)==='invalid'&&$calls===$beforeInvalid&&!$read($id),'Malformed captured shipping label authorizes no adapter or durable transport claim');
$id=$seed(40);
$db->exec("UPDATE paid_order_notice_intents SET currency='EUR' WHERE order_id=".$id);
check($delivery->attempt($id,$adapter)==='invalid'&&$calls===$beforeInvalid&&!$read($id),'Wrong currency cannot produce a misleading notice amount');
$render=\FAS\Payments\PaidOrderNoticeMessage::class;
$snapshot=['order_id'=>123,'payment_method'=>'applepay','settlement'=>'paid','shipping_state'=>'saved','provider'=>'free',
    'courier_name'=>'Free shipping','service_name'=>'Standard shipping','quoted_cents'=>0,'currency'=>'USD'];
$free=$render::render($snapshot);
check(str_contains($free['text'],'Payment method: Apple Pay')&&str_contains($free['text'],'$0.00 USD'),'Saved free shipping renders exact zero and method, not missing evidence');
$other=$render::render(array_replace($snapshot,['provider'=>'usps','courier_name'=>'USPS','service_name'=>'Fixture express','quoted_cents'=>1001,'payment_method'=>'googlepay']));
check(str_contains($other['text'],'Payment method: Google Pay')&&str_contains($other['text'],'$10.01 USD'),'Exact integer-cent amount and Google Pay rendering');
foreach(['unavailable'=>'was unavailable','inconsistent'=>'did not agree'] as $state=>$message){
    $unknown=$render::render(array_replace($snapshot,['shipping_state'=>$state,'provider'=>null,'courier_name'=>null,'service_name'=>null,'quoted_cents'=>null,'currency'=>null]));
    check(str_contains($unknown['text'],$message)&&!str_contains($unknown['text'],'$'),'Unavailable/inconsistent evidence rendered distinctly without a fabricated price');
}
foreach([['quoted_cents'=>1],['quoted_cents'=>'0'],['quoted_cents'=>-1],['provider'=>'unknown'],['courier_name'=>''],['shipping_state'=>'missing'],['payment_method'=>'bad'],['settlement'=>'other'],['order_id'=>'123']] as $invalid){
    try{$render::render(array_replace($snapshot,$invalid));throw new RuntimeException('Invalid notice snapshot passed');}
    catch(InvalidArgumentException $e){check(true,'Invalid or contradictory snapshot rejected without rendering');}
}
check(!str_contains(json_encode($free),'https:')&&!str_contains(json_encode($free),'@')&&str_contains($free['text'],'does not confirm a shipping label'),
    'No address/link/provider event or label fulfillment claim is introduced');

$path=tempnam(sys_get_temp_dir(),'fas-paid-notice-race-');chmod($path,0600);$children=[];
try{
    $race=new PDO('sqlite:'.$path);$race->exec(file_get_contents(__DIR__.'/fixtures/security-catalog.sql'));
    $race->exec('UPDATE products SET quantity=10 WHERE id=1');
    \FAS\Shipping\ShippingOrder::install($race);Queue::install($race);Delivery::install($race);
    $race->exec('CREATE TABLE synthetic_invocations(value INTEGER)');
    $o=order($race,90);finish($race,$o,true);
    $cmd=[PHP_BINARY];if(php_ini_loaded_file()){$cmd[]='-c';$cmd[]=php_ini_loaded_file();}
    array_push($cmd,__FILE__,'delivery-race',(string)$path,(string)$o[0]);
    for($i=0;$i<2;$i++){
        $process=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Cannot start fixture receipt race.');
        $children[]=[$process,$pipes];stream_set_timeout($pipes[1],5);
        check(trim((string)fgets($pipes[1]))==='READY','Independent paid notice worker at start barrier');
    }
    foreach($children as [$process,$pipes]){fwrite($pipes[0],"go\n");fclose($pipes[0]);}
    $out=[];
    foreach($children as $i=>[$process,$pipes]){
        $out[]=trim((string)fgets($pipes[1]));$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        check(proc_close($process)===0&&$err==='','Independent paid notice worker exited correctly');unset($children[$i]);
    }
    sort($out);check($out===['accepted','held'],'One accepted and one held concurrent result');
    check((int)$race->query('SELECT COUNT(*) FROM synthetic_invocations')->fetchColumn()===1,'Exactly one mock invocation across competing processes');
    check((int)$race->query("SELECT COUNT(*) FROM paid_order_notice_receipts WHERE status='accepted'")->fetchColumn()===1,'Exactly one accepted receipt');$race=null;
}finally{
    foreach($children as [$process,$pipes]){
        if(is_resource($process))proc_terminate($process);
        foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);
        if(is_resource($process))proc_close($process);
    }
    foreach([$path,$path.'-journal',$path.'-wal',$path.'-shm'] as $file)if(is_file($file))unlink($file);
}
echo 'PASS '.($checks-$previousChecks)." dormant paid notice receipt assertions; no real sender or recipient\n";
