<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../src/marketing/InventoryAlertDelivery.php';
use FAS\Marketing\InventoryAlertRequests as Requests;
use FAS\Marketing\InventoryAlertDelivery as Delivery;
if(($argv[1]??'')==='delivery-race'){
    $path=realpath($argv[2]??'');
    if(!$path||!str_starts_with($path,realpath(sys_get_temp_dir()).'/fas-delivery-race-')||!is_file($path))exit(3);
    $db=new PDO('sqlite:'.$path);$delivery=new Delivery($db,600,7200,static fn()=>1000,new \FAS\Marketing\InventoryAlertMessage('https://fixture.example.invalid'));
    echo "READY\n";flush();if(trim((string)fgets(STDIN))!=='go')exit(4);
    $result=$delivery->attempt((int)$argv[3],static fn()=>[listing(10)],static fn($id)=>listing($id),
        static function()use($db){$db->exec('INSERT INTO synthetic_invocations VALUES(1)');return ['status'=>'accepted','receipt'=>'synthetic-worker-receipt'];});
    echo $result."\n";exit(0);
}
$checks=0;
function check(bool $ok,string $why):void{global $checks;if(!$ok)throw new RuntimeException($why);$checks++;}
function listing(int $id):array{
    return ['id'=>$id,'sku'=>'SYN-'.$id,'source'=>'manual','manufacturer'=>'Fixture Make','model'=>'MPN1234',
        'quantity'=>1,'is_active'=>1,'show_on_website'=>1,'price'=>100];
}
function fresh(Requests $store,int $marker,array $baseline=[]):array{
    $r=$store->request('fixture'.$marker.'@example.invalid',['manufacturer'=>'Fixture Make','search'=>'MPN1234'],Requests::CONSENT_VERSION,true);
    check($r['created']===true,'Unique synthetic request');
    check($store->confirm($r['confirm'],static fn()=>$baseline),'Actual private verification');
    return $r;
}
$db=new PDO('sqlite::memory:');
$db->exec("CREATE TABLE growth_messages(email TEXT); CREATE TABLE saved_search_leads(email TEXT); INSERT INTO saved_search_leads VALUES('legacy@example.invalid')");
$now=1000;$clock=static function()use(&$now){return $now;};
$store=new Requests($db,600,7200,$clock);$delivery=new Delivery($db,600,7200,$clock,new \FAS\Marketing\InventoryAlertMessage('https://fixture.example.invalid'));
check($db->query("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE 'inventory_alert_%'")->fetchColumn()==0,'Constructor writes nothing');
Requests::install($db);Delivery::install($db);Delivery::install($db);
$read=static fn(int $id)=>listing($id);$discover=static fn()=>[listing(10),listing(11)];
$row=static fn(int $id)=>$db->query('SELECT * FROM inventory_alert_deliveries WHERE request_id='.(int)$id)->fetch(PDO::FETCH_ASSOC);
$requestRow=static fn(int $id)=>$db->query('SELECT * FROM inventory_alert_requests WHERE id='.(int)$id)->fetch(PDO::FETCH_ASSOC);
$calls=0;$submitted=[];
$adapter=static function(array $payload)use(&$calls,&$submitted){
    $calls++;$submitted[]=$payload;check(array_keys($payload)===['request_id','candidate_id','submission_key','message'],'Only original opaque mock fields and prepared purpose-limited text');
    check($payload['message']['subject']==='New inventory matched your one-time alert'
        &&str_contains($payload['message']['text'],'https://fixture.example.invalid/products?manufacturer=fixture%20make&search=mpn1234')
        &&str_contains($payload['message']['text'],'not a recurring or promotional subscription')
        &&!str_contains(json_encode($payload['message']),'@'),'Exact same-origin purpose-limited message without recipient or capabilities');
    return ['status'=>'accepted','receipt'=>'fixture-only-receipt'];
};
$r=fresh($store,1,[listing(10)]);
check((new Delivery($db,600,7200,$clock))->attempt($r['id'],$discover,$read,$adapter)==='unavailable'&&!$row($r['id'])&&$calls===0,'Unconfigured approved message origin cannot reserve or invoke mock delivery');
check($delivery->attempt($r['id'],$discover,$read,$adapter)==='accepted','New match accepted');
check($calls===1&&$submitted[0]['candidate_id']===11,'Existing eligible listing excluded');
$d=$row($r['id']);
check($d['receipt_hash']===hash('sha256','fixture-only-receipt')&&$d['claim_hash']===null&&$d['status']==='accepted','Durable hashed receipt');
check(strlen($d['submission_key'])===64&&$d['submission_key']===$submitted[0]['submission_key'],'Stable submission key');
check($requestRow($r['id'])['status']==='completed'&&$requestRow($r['id'])['email']===''&&$requestRow($r['id'])['scope_json']==='','Completed request scrubbed');
check($delivery->attempt($r['id'],$discover,$read,$adapter)==='inactive'&&$calls===1,'No second receipt');
$r=fresh($store,2,[listing(10),listing(11)]);
check($delivery->attempt($r['id'],$discover,$read,$adapter)==='no_match'&&!$row($r['id']),'No reservation for prior stock');
$r=fresh($store,3);
check($delivery->attempt($r['id'],$discover,static fn($id)=>array_replace(listing($id),['quantity'=>0]),$adapter)==='not_eligible'&&!$row($r['id']),'Stock drift before claim suppresses');
$r=fresh($store,4);$n=0;
$withdraw=static function($id)use(&$n){return ++$n===2?array_replace(listing($id),['price'=>0]):listing($id);};
check($delivery->attempt($r['id'],$discover,$withdraw,$adapter)==='withdrawn','Invalid price after reservation withdraws');
$key=$row($r['id'])['submission_key'];
check($row($r['id'])['started_at']===null&&$calls===1,'No adapter called');
check($delivery->attempt($r['id'],$discover,$read,$adapter)==='accepted'&&$calls===2,'Unstarted local withdrawal may be replaced');
check($submitted[1]['submission_key']===$key,'Stable key on replacement');
$r=fresh($store,5);$n=0;
$cancel=static function($id)use(&$n,$store,$r){if(++$n===3)$store->cancel($r['cancel']);return listing($id);};
check($delivery->attempt($r['id'],$discover,$cancel,$adapter)==='withdrawn'&&$calls===2,'Cancellation after durable start but before adapter suppresses');
check($requestRow($r['id'])['status']==='cancelled'&&$row($r['id'])['started_at']===null,'Never revive cancelled request');
$r=fresh($store,6);$n=0;
$stale=static function($id)use(&$n,&$now,$delivery){if(++$n===3){$now+=61;check($delivery->holdStale(60)===1,'Stale recovery holds started receipt');}return listing($id);};
check($delivery->attempt($r['id'],$discover,$stale,$adapter)==='unknown'&&$calls===2,'Lost claim during callback cannot invoke adapter');
check($row($r['id'])['status']==='unknown'&&$delivery->attempt($r['id'],$discover,$read,$adapter)==='held','Lost claim held without retry');
$r=fresh($store,7);
check($delivery->attempt($r['id'],$discover,$read,static fn()=>throw new RuntimeException('sensitive synthetic transport error'))==='unknown','Ambiguous adapter exception');
check($row($r['id'])['receipt_hash']===null&&!str_contains(json_encode($row($r['id'])),'sensitive')&&$delivery->attempt($r['id'],$discover,$read,$adapter)==='held','No raw error or retry');
$r=fresh($store,8);
check($delivery->attempt($r['id'],$discover,$read,static fn()=>['status'=>'not_submitted','receipt'=>'rejection-test'])==='not_submitted','Explicit known non-submission recorded');
check($delivery->attempt($r['id'],$discover,$read,$adapter)==='held','No automatic retry even on known non-submission');
$r=fresh($store,9);
check($delivery->attempt($r['id'],$discover,$read,static fn()=>['status'=>'accepted','receipt'=>"unsafe\nreceipt"])==='unknown','Malformed receipt remains unknown');
$r=fresh($store,10);
check($delivery->attempt($r['id'],$discover,$read,static function()use($store,$r){$store->cancel($r['cancel']);return ['status'=>'accepted','receipt'=>'already-called'];})==='accepted','In-flight accepted receipt retained after cancellation');
check($requestRow($r['id'])['status']==='cancelled'&&$row($r['id'])['status']==='accepted','No cancelled state revival');
$r=fresh($store,11);$n=0;
$fail=static function($id)use(&$n){if(++$n===2)throw new RuntimeException('Fixture unavailable');return listing($id);};
check($delivery->attempt($r['id'],$discover,$fail,$adapter)==='withdrawn'&&$calls===2,'Known pre-adapter failure safely withdraws');
check($db->query('SELECT COUNT(*) FROM growth_messages')->fetchColumn()==0&&$db->query('SELECT COUNT(*) FROM saved_search_leads')->fetchColumn()==1,'No legacy or real mail write');
// Actual independent SQLite workers in a disposable database.
$path=tempnam(sys_get_temp_dir(),'fas-delivery-race-');chmod($path,0600);$children=[];
try{
    $race=new PDO('sqlite:'.$path);Requests::install($race);Delivery::install($race);$race->exec('CREATE TABLE synthetic_invocations(value INTEGER)');
    $rs=new Requests($race,600,7200,static fn()=>1000);$r=fresh($rs,12);
    $cmd=[PHP_BINARY];if(php_ini_loaded_file()){$cmd[]='-c';$cmd[]=php_ini_loaded_file();}
    array_push($cmd,__FILE__,'delivery-race',$path,(string)$r['id']);
    for($i=0;$i<2;$i++){
        $process=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Cannot start synthetic receipt race.');
        $children[]=[$process,$pipes];stream_set_timeout($pipes[1],5);
        check(trim((string)fgets($pipes[1]))==='READY','Independent worker at barrier');
    }
    foreach($children as [$process,$pipes]){fwrite($pipes[0],"go\n");fclose($pipes[0]);}
    $outcomes=[];
    foreach($children as $i=>[$process,$pipes]){
        $outcomes[]=trim((string)fgets($pipes[1]));$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        check(proc_close($process)===0&&$error==='','Independent private worker exits cleanly');unset($children[$i]);
    }
    sort($outcomes);
    check(in_array($outcomes,[['accepted','held'],['accepted','inactive'],['accepted','not_eligible']],true),'One accepted and one suppressed');
    check($race->query('SELECT COUNT(*) FROM synthetic_invocations')->fetchColumn()==1,'Exactly one mocked adapter invocation');
    check($race->query("SELECT COUNT(*) FROM inventory_alert_deliveries WHERE status='accepted'")->fetchColumn()==1,'Exactly one durable accepted receipt');$race=null;
}finally{
    foreach($children as [$process,$pipes]){
        if(is_resource($process))proc_terminate($process);
        foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);
        if(is_resource($process))proc_close($process);
    }
    foreach([$path,$path.'-journal',$path.'-wal',$path.'-shm'] as $file)if(is_file($file))unlink($file);
}
echo "PASS $checks dormant one-time receipt checks; no recipient or provider contact\n";
