<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../src/marketing/InventoryAlertRequests.php';
use FAS\Marketing\InventoryAlertRequests as Requests;
use FAS\Marketing\InventoryAlertMatch;

if(($argv[1]??'')==='request-race'){
    $path=realpath($argv[2]??'');
    if(!$path||!str_starts_with($path,realpath(sys_get_temp_dir()).'/fas-alert-race-')||!is_file($path))exit(3);
    $db=new PDO('sqlite:'.$path);
    $store=new Requests($db,600,7200,static fn()=>1000);
    echo "READY\n";flush();
    if(trim((string)fgets(STDIN))!=='go')exit(4);
    $result=$store->request('race@example.invalid',['manufacturer'=>'Fixture','search'=>'ABC-123'],Requests::CONSENT_VERSION,true);
    echo $result['created']?"CREATED\n":"DUPLICATE\n";
    exit(0);
}
$checks=0;
function check(bool $ok,string $why):void{
    global $checks;
    if(!$ok)throw new RuntimeException($why);
    $checks++;
}
function rejects(callable $f,string $why):void{
    try{$f();}catch(InvalidArgumentException|RuntimeException|PDOException $e){check(true,$why);return;}
    throw new RuntimeException($why);
}
$db=new PDO('sqlite::memory:');
$db->exec("CREATE TABLE saved_search_leads(email TEXT); INSERT INTO saved_search_leads VALUES('old@example.invalid');
CREATE TABLE growth_contacts(email TEXT,status TEXT); INSERT INTO growth_contacts VALUES('newsletter@example.invalid','subscribed');
CREATE TABLE growth_messages(email TEXT)");
$ordinary=fn()=>[$db->query('SELECT * FROM saved_search_leads')->fetchAll(PDO::FETCH_ASSOC),
    $db->query('SELECT * FROM growth_contacts')->fetchAll(PDO::FETCH_ASSOC),
    $db->query('SELECT * FROM growth_messages')->fetchAll(PDO::FETCH_ASSOC)];
$before=$ordinary();$now=1000;$clock=static function()use(&$now){return $now;};
$store=new Requests($db,600,7200,$clock);
check($db->query("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE 'inventory_alert_%'")->fetchColumn()==0,'Constructor does not create tables');
$scope=['manufacturer'=>'Fixture Make','search'=>'MPN-1234'];$email='fixture@example.invalid';$version=Requests::CONSENT_VERSION;
rejects(fn()=>$store->request($email,$scope,$version,true),'Without explicit migration request cannot create tables');
Requests::install($db);Requests::install($db);
check($db->query('SELECT COUNT(*) FROM inventory_alert_requests')->fetchColumn()==0,'No automatic legacy enrollment');
check($ordinary()===$before,'Migration never changes existing consent or mail');
foreach([[false,$version],[true,'newsletter'],['1',$version],[true,null]] as [$consent,$v])
    rejects(fn()=>$store->request($email,$scope,$v,$consent),'Missing or different consent rejected');
foreach(['bad',"hello\r\n@example.invalid",['fixture@example.invalid']] as $bad)
    rejects(fn()=>$store->request($bad,$scope,$version,true),'Malformed address denied');
rejects(fn()=>$store->request($email,$scope+['url'=>'https://example.invalid'],$version,true),'Untrusted URL scope rejected');
check($db->query('SELECT COUNT(*) FROM inventory_alert_requests')->fetchColumn()==0,'Invalid requests create nothing');
$created=$store->request(' Fixture@EXAMPLE.invalid ',$scope,$version,true);
check($created['created']===true&&preg_match('/^[a-f0-9]{64}$/D',$created['confirm'])===1&&$created['confirm']!==$created['cancel'],'Separate internal one-time capabilities');
$id=$created['id'];$read=fn($id)=>$db->query('SELECT * FROM inventory_alert_requests WHERE id='.(int)$id)->fetch(PDO::FETCH_ASSOC);
$row=$read($id);
check($row['status']==='pending'&&$row['verified_at']===null&&$row['baseline_json']===null&&is_string($row['pending_recipient_hash'])&&$row['verified_recipient_hash']===null,'Capture is not active');
check($row['email']===$email&&$row['consent_version']===$version&&(int)$row['consented_at']===$now,'Separate version and normalized recipient');
check($row['confirm_hash']===hash('sha256',$created['confirm'])&&$row['cancel_hash']===hash('sha256',$created['cancel']),'Hashed internal capabilities only');
check(!str_contains(json_encode($row),$created['confirm'])&&!str_contains(json_encode($row),$created['cancel']),'No raw capabilities persisted');
check($store->active($id)===null,'Unverified request unavailable to future dispatcher');
$clockBefore=$row['confirm_expires'];$now+=10;
check($store->request($email,['manufacturer'=>' fixture make ','search'=>'mpn1234'],$version,true)===['created'=>false],'Equivalent repeat creates no token');
check($read($id)['confirm_expires']===$clockBefore&&$db->query('SELECT COUNT(*) FROM inventory_alert_requests')->fetchColumn()==1,'Repeat cannot extend or duplicate');
$other=$store->request($email,['manufacturer'=>'Fixture Make','search'=>'MPN-999'],$version,true);
check($other['created']===true&&$other['id']!==$id,'Distinct scope independent');
$rowInput=['id'=>10,'sku'=>'SYN-10','source'=>'manual','manufacturer'=>'Fixture Make','model'=>'MPN1234','quantity'=>1,'is_active'=>1,'show_on_website'=>1,'price'=>100];
$callbacks=0;
$catalog=function(array $s)use(&$callbacks,$rowInput){$callbacks++;check($s===['manufacturer'=>'fixture make','search'=>'mpn1234'],'Catalog exact server canonical scope');return [$rowInput];};
check(!$store->confirm('bad',$catalog)&&!$store->confirm(str_repeat('a',64),$catalog)&&$callbacks===0,'Invalid confirmation never reads catalog');
check($store->confirm($created['confirm'],$catalog)&&$callbacks===1,'Verification captures baseline exactly once');
$active=$store->active($id);
check($active['scope']===InventoryAlertMatch::scope($scope)&&array_keys($active['baseline']['matches'])===[10],'Existing stock captured in activation baseline');
check($active['verified_at']===$now&&$active['expires']===$now+7200,'Independent activation expiry');
check(!array_key_exists('email',$active)&&!array_key_exists('confirm',$active),'No recipient or capability in active view');
check($read($id)['confirm_hash']===null&&$read($id)['pending_recipient_hash']===null&&is_string($read($id)['verified_recipient_hash'])&&!$store->confirm($created['confirm'],$catalog)&&$callbacks===1,'Consumed confirmation cannot reactivate');
check($store->request($email,$scope,$version,true)===['created'=>false],'Equivalent verified request not reactivated');
check($store->cancel($created['cancel'])&&$store->active($id)===null,'Cancel suppresses preparation');
$closed=$read($id);check($closed['email']===''&&$closed['scope_json']===''&&$closed['baseline_json']===null&&$closed['confirm_hash']===null&&$closed['cancel_hash']===null&&$closed['pending_recipient_hash']===null&&$closed['verified_recipient_hash']===null,'Cancellation scrubs recipient/scope/baseline/capabilities');
check(!$store->cancel($created['cancel']),'Consumed cancellation cannot reopen');
$new=$store->request($email,$scope,$version,true);
check($new['created']===true&&$new['id']!==$id&&$new['confirm']!==$created['confirm'],'Fresh consent creates independent future generation');
$race=function(array $s)use($store,$new,$rowInput){check($store->cancel($new['cancel']),'Concurrent cancellation during catalog capture');return [$rowInput];};
check(!$store->confirm($new['confirm'],$race)&&$store->active($new['id'])===null,'Cancellation during catalog discovery wins');
$failed=$store->request($email,$scope,$version,true);
rejects(fn()=>$store->confirm($failed['confirm'],static fn()=>throw new RuntimeException('Fixture unavailable')),'Unavailable catalog cannot establish false empty baseline');
check($read($failed['id'])['status']==='pending'&&$store->active($failed['id'])===null,'Catalog failure keeps pending');
$expiredDuring=function(array $s)use(&$now,$rowInput){$now+=601;return [$rowInput];};
check(!$store->confirm($failed['confirm'],$expiredDuring),'Expiry during verification prevents activation');
check($store->expire(1)===1&&$store->expire(500)===1,'Bounded expiry deterministic order');
check($read($failed['id'])['status']==='expired'&&$read($failed['id'])['email']===''&&$read($other['id'])['scope_json']==='','Expiry scrubs recipient and scope');
$future=$store->request($email,$scope,$version,true);
check($store->confirm($future['confirm'],static fn()=>[]),'Real empty baseline permitted');
check($store->active($future['id'])['baseline']['matches']===[],'No invented stock at activation');
$now+=7200;
check($store->active($future['id'])===null&&$store->expire()===1,'Active expiry suppresses and closes');
$fresh=$store->request($email,$scope,$version,true);
$otherStore=new Requests($db,600,7200,$clock);
check($otherStore->request($email,$scope,$version,true)===['created'=>false],'Independent store respects unique scope');
$db->exec("UPDATE inventory_alert_requests SET consent_version='obsolete' WHERE id=".(int)$fresh['id']);
check(!$store->confirm($fresh['confirm'],$catalog),'Obsolete consent cannot activate');
$replacement=$store->request($email,$scope,$version,true);
check($replacement['created']===true&&$read($fresh['id'])['status']==='expired','New consent does not revive obsolete generation');
check($store->confirm($replacement['confirm'],static fn()=>[]),'New verified generation retained');
$db->exec("UPDATE inventory_alert_requests SET baseline_json='{}' WHERE id=".(int)$replacement['id']);
rejects(fn()=>$store->active($replacement['id']),'Malformed baseline fails closed');
check($ordinary()===$before,'No old lead/newsletter/mail write');
check($db->query("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE '%outbox%' OR name LIKE '%dispatch%'")->fetchColumn()==0,'No outbox or transport created');
rejects(fn()=>new Requests($db,0,7200,$clock),'Explicit bounded retention required');
rejects(fn()=>new Requests(new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_SILENT]),600,7200,$clock),'Silent private database refused');
// Two separate actual SQLite writers.
$racePath=tempnam(sys_get_temp_dir(),'fas-alert-race-');chmod($racePath,0600);$children=[];
try{
    $raceDb=new PDO('sqlite:'.$racePath);Requests::install($raceDb);
    $cmd=[PHP_BINARY];if(php_ini_loaded_file()){$cmd[]='-c';$cmd[]=php_ini_loaded_file();}
    array_push($cmd,__FILE__,'request-race',$racePath);
    for($i=0;$i<2;$i++){
        $process=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Fail to start fixture race');
        $children[]=[$process,$pipes];stream_set_timeout($pipes[1],5);
        check(trim((string)fgets($pipes[1]))==='READY','Independent SQLite writer at barrier');
    }
    foreach($children as [$process,$pipes]){fwrite($pipes[0],"go\n");fclose($pipes[0]);}
    $outcomes=[];
    foreach($children as $i=>[$process,$pipes]){
        $outcomes[]=trim((string)fgets($pipes[1]));$error=stream_get_contents($pipes[2]);
        fclose($pipes[1]);fclose($pipes[2]);
        check(proc_close($process)===0&&$error==='','Concurrent writer finished without raw token');
        unset($children[$i]);
    }
    sort($outcomes);
    check($outcomes===['CREATED','DUPLICATE'],'Two actual simultaneous writers create one generation');
    check($raceDb->query('SELECT COUNT(*) FROM inventory_alert_requests')->fetchColumn()==1,'Real private database contains one pending generation');$raceDb=null;
}finally{
    foreach($children as [$process,$pipes]){
        if(is_resource($process))proc_terminate($process);
        foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);
        if(is_resource($process))proc_close($process);
    }
    foreach([$racePath,$racePath.'-journal',$racePath.'-wal',$racePath.'-shm'] as $path)if(is_file($path))unlink($path);
}
echo "PASS $checks dormant inventory-request lifecycle checks; no actual recipient or delivery\n";
