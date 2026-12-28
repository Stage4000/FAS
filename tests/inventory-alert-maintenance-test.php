<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../src/marketing/InventoryAlertMaintenance.php';
require_once __DIR__.'/../src/marketing/InventoryAlertEnrollment.php';
use FAS\Marketing\InventoryAlertMaintenance as Maintenance;
use FAS\Marketing\InventoryAlertRequests as Requests;
use FAS\Marketing\InventoryAlertDelivery as Delivery;
use FAS\Marketing\InventoryAlertEnrollment as Enrollment;
$checks=0;
function check(bool $ok,string $reason):void{global $checks;if(!$ok)throw new RuntimeException($reason);$checks++;}
function rejects(callable $f,string $reason):void{try{$f();}catch(InvalidArgumentException|RuntimeException $e){check(true,$reason);return;}throw new RuntimeException($reason);}
$now=1000;$clock=static function()use(&$now){return $now;};
$db=new PDO('sqlite::memory:');$scope=['manufacturer'=>'Fixture Make','search'=>'MPN1234'];
$store=new Requests($db,600,7200,$clock);$maintenance=new Maintenance($db,600,7200,3600,60,$clock);
Requests::install($db);Delivery::install($db);
$pending=$store->request('pending@example.invalid',$scope,Requests::CONSENT_VERSION,true);
$now=2000;rejects(fn()=>$maintenance->maintain(),'Missing verification schema fails before expiration');
check($db->query('SELECT status FROM inventory_alert_requests')->fetchColumn()==='pending','Missing setup cannot mutate private request');
$now=1000;Enrollment::install($db);
$listing=static fn()=>['id'=>10,'sku'=>'SYN-10','manufacturer'=>'Fixture Make','model'=>'MPN1234','source'=>'manual','quantity'=>1,'is_active'=>1,'show_on_website'=>1,'price'=>100];
$delivery=new Delivery($db,600,7200,$clock,new FAS\Marketing\InventoryAlertMessage('https://fixture.example.invalid'));
$fresh=static function(string $email,bool $verify=true)use($store,$scope){
    $r=$store->request($email,$scope,Requests::CONSENT_VERSION,true);
    if($verify)check($store->confirm($r['confirm'],static fn()=>[]),'Synthetic exact verified request');
    return $r;
};
$accepted=$fresh('accepted@example.invalid');
check($delivery->attempt($accepted['id'],fn()=>[$listing()],fn()=>$listing(),static fn()=>['status'=>'accepted','receipt'=>'receipt-accepted'])==='accepted','Mock accepted current request');
$cancelled=$fresh('cancelled@example.invalid',false);$store->cancel($cancelled['cancel']);
$known=$fresh('known@example.invalid',false);$store->cancel($known['cancel']);
$db->prepare("INSERT INTO inventory_alert_confirmations(request_id,submission_key,state,receipt_hash) VALUES(?,?,'not_submitted',NULL)")
    ->execute([$known['id'],str_repeat('a',64)]);
$verifyUnknown=$fresh('verify-unknown@example.invalid',false);$store->cancel($verifyUnknown['cancel']);
$db->prepare("INSERT INTO inventory_alert_confirmations(request_id,submission_key,state,receipt_hash) VALUES(?,?,'unknown',NULL)")
    ->execute([$verifyUnknown['id'],str_repeat('b',64)]);
$unknown=$fresh('unknown@example.invalid');
check($delivery->attempt($unknown['id'],fn()=>[$listing()],fn()=>$listing(),static fn()=>throw new RuntimeException('mock uncertain'))==='unknown','Actual mock uncertain outcome retained');
$store->cancel($unknown['cancel']);
$corrupt=$fresh('corrupt@example.invalid',false);$store->cancel($corrupt['cancel']);
$db->prepare("UPDATE inventory_alert_requests SET email=? WHERE id=?")->execute(['synthetic-unscrubbed@example.invalid',$corrupt['id']]);
$missingAccepted=$fresh('missing-accepted@example.invalid');
check($delivery->attempt($missingAccepted['id'],fn()=>[$listing()],fn()=>$listing(),static fn()=>['status'=>'accepted','receipt'=>'fixture-receipt'])==='accepted','Second accepted fixture');
$db->exec('DELETE FROM inventory_alert_deliveries WHERE request_id='.$missingAccepted['id']);
$blocked=$fresh('started@example.invalid');$store->cancel($blocked['cancel']);
$db->prepare("INSERT INTO inventory_alert_deliveries(request_id,candidate_id,fingerprint,scope_hash,submission_key,claim_hash,status,reserved_at,started_at)
    VALUES(?,10,?,?,?,?,'submitting',1000,1000)")->execute([$blocked['id'],str_repeat('c',64),str_repeat('d',64),str_repeat('e',64),str_repeat('f',64)]);
$db->exec("CREATE TABLE saved_search_leads(email TEXT);INSERT INTO saved_search_leads VALUES('historical@example.invalid')");
$ids=static fn()=>array_map('intval',$db->query('SELECT id FROM inventory_alert_requests ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$now=1059;check($maintenance->maintain()===['expired'=>0,'held_unknown'=>0,'purged'=>0],'Before stale/retention thresholds no mutation');
$now=1060;check($maintenance->maintain()===['expired'=>0,'held_unknown'=>1,'purged'=>0],'Boundary holds unresolved started receipt as unknown, not retry');
$now=1600;check($maintenance->maintain()===['expired'=>1,'held_unknown'=>0,'purged'=>0],'Bounded expiration scrubs pending without premature purge');
$now=4599;check($maintenance->maintain()['purged']===0,'Closed rows remain until exact explicit retention boundary');
$now=4600;$first=$maintenance->maintain(2);
check($first['purged']===2&&!in_array($accepted['id'],$ids(),true)&&!in_array($cancelled['id'],$ids(),true),'Finite first purge removes oldest known terminal rows only');
check($maintenance->maintain(2)['purged']===1&&!in_array($known['id'],$ids(),true),'Next bounded pass removes known local non-submission');
$remain=$ids();
foreach([$pending,$verifyUnknown,$unknown,$corrupt,$missingAccepted,$blocked] as $r)check(in_array($r['id'],$remain,true),'Retain younger, unresolved, incomplete or unsanitized fixture');
$now=5200;check($maintenance->maintain()['purged']===1&&!in_array($pending['id'],$ids(),true),'Expired and scrubbed request retained until own closure cutoff then purged');
check($maintenance->maintain()['purged']===0,'Repeated maintenance never clears uncertain or incomplete receipts');
check((int)$db->query('SELECT COUNT(*) FROM saved_search_leads')->fetchColumn()===1,'Legacy saved-search data untouched');
$now=5300;$new=$store->request('accepted@example.invalid',$scope,Requests::CONSENT_VERSION,true);
check($new['id']>max($remain)&&$new['created'],'Fresh consent creates new generation with no reused historical ID');
rejects(fn()=>new Maintenance($db,600,7200,1,60,$clock),'Retention cannot be unbounded or trivially short');
rejects(fn()=>$maintenance->maintain(501),'Finite maintenance maximum enforced');
echo "PASS $checks dormant explicit retention maintenance checks; synthetic database only.\n";
