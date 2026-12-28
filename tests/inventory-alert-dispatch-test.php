<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../src/marketing/InventoryAlertDispatch.php';
use FAS\Marketing\InventoryAlertDispatch as Dispatch;
use FAS\Marketing\InventoryAlertDelivery as Delivery;
use FAS\Marketing\InventoryAlertMessage as Message;
use FAS\Marketing\InventoryAlertRequests as Requests;
const FIXTURE_ORIGIN='https://fixture.example.invalid';
function listing(int $id):array{return ['id'=>$id,'sku'=>'SYN-'.$id,'manufacturer'=>'Fixture Make','model'=>'MPN1234','source'=>'manual','quantity'=>1,'is_active'=>1,'show_on_website'=>1,'price'=>100];}
if(($argv[1]??'')==='race'){
    $db=new PDO('sqlite:'.$argv[2]);$db->exec('PRAGMA busy_timeout=5000');$dispatch=new Dispatch($db,600,7200,static fn()=>1000,new Message(FIXTURE_ORIGIN),static function(array $envelope)use($db){
        if($envelope['recipient']!=='race@example.invalid')throw new RuntimeException('Fixture recipient mismatch');
        $db->exec('INSERT INTO mock_invocations VALUES(1)');return ['status'=>'accepted','receipt'=>'mock-concurrent'];
    });
    echo "READY\n";flush();if(trim((string)fgets(STDIN))!=='go')exit(3);
    $result=$dispatch->runBatch(static fn()=>[listing(10)],static fn($id)=>listing($id),0,1);
    echo json_encode($result,JSON_THROW_ON_ERROR)."\n";exit(0);
}
$checks=0;
function check(bool $ok,string $reason):void{global $checks;if(!$ok)throw new RuntimeException($reason);$checks++;}
$clock=static fn()=>1000;$db=new PDO('sqlite::memory:');$message=new Message(FIXTURE_ORIGIN);
$unexpected=static fn()=>throw new RuntimeException('Unexpected mock transport');
$discover=static fn()=>[listing(10),listing(11)];$current=static fn($id)=>listing($id);
foreach([new Dispatch($db,600,7200,$clock),new Dispatch($db,600,7200,$clock,null,$unexpected)] as $off){
    check($off->runBatch($discover,$current)['status']==='unavailable','Missing actual approved message or transport cannot scan/create source state');
}
check((int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE 'inventory_alert_%'")->fetchColumn()===0,'Disabled worker performs no implicit setup');
Requests::install($db);Delivery::install($db);
$db->exec("CREATE TABLE saved_search_leads(email TEXT);CREATE TABLE growth_messages(email TEXT);INSERT INTO saved_search_leads VALUES('legacy@example.invalid');INSERT INTO growth_messages VALUES('newsletter@example.invalid')");
$requests=new Requests($db,600,7200,$clock);
$scope=['manufacturer'=>'Fixture Make','search'=>'MPN1234'];
$fresh=static function(string $email,array $baseline,bool $verify=true)use($requests,$scope):array{
    $r=$requests->request($email,$scope,Requests::CONSENT_VERSION,true);
    if($verify)check($requests->confirm($r['confirm'],static fn()=>$baseline),'Synthetic explicit verified request');
    return $r;
};
$a=$fresh('existing@example.invalid',[listing(10),listing(11)]);
$b=$fresh('new@example.invalid',[listing(10)]);
$c=$fresh('unknown@example.invalid',[listing(10)]);
$d=$fresh('pending@example.invalid',[],false);
$pendingDrift=$fresh('original-pending@example.invalid',[],false);
check($requests->verificationReady($pendingDrift['id'],$pendingDrift['confirm']),'Original pending recipient proof authorizes mock verification only');
$db->prepare('UPDATE inventory_alert_requests SET email=? WHERE id=?')->execute(['changed-pending@example.invalid',$pendingDrift['id']]);
check(!$requests->verificationReady($pendingDrift['id'],$pendingDrift['confirm'])&&!$requests->confirm($pendingDrift['confirm'],static fn()=>[]),
    'Changing pending address cannot redirect a verification capability to somebody else');

$e=$fresh('cancelled@example.invalid',[listing(10)]);$requests->cancel($e['cancel']);
$f=$fresh('bad@example.invalid',[listing(10)]);
$g=$fresh('original@example.invalid',[listing(10)]);
$h=$fresh('old-verified@example.invalid',[listing(10)]);
$db->prepare('UPDATE inventory_alert_requests SET email=? WHERE id=?')->execute(["bad\\naddress",$f['id']]);
$db->prepare('UPDATE inventory_alert_requests SET email=? WHERE id=?')->execute(['changed@example.invalid',$g['id']]);
$db->exec('UPDATE inventory_alert_requests SET verified_recipient_hash=NULL WHERE id='.$h['id']);
$calls=[];$transport=static function(array $envelope)use(&$calls){
    check(array_keys($envelope)===['recipient','message','submission_key','request_id','candidate_id'],'Only private purpose-bound envelope fields');
    check($envelope['candidate_id']===11&&str_contains($envelope['message']['text'],'https://fixture.example.invalid/products?'),'Exact newly eligible ID and safe prepared message');
    $calls[]=$envelope;
    if($envelope['recipient']==='unknown@example.invalid')throw new RuntimeException('Sensitive fixture adapter error');
    return ['status'=>'accepted','receipt'=>'mock-private-receipt'];
};
$dispatch=new Dispatch($db,600,7200,$clock,$message,$transport);
$batch1=$dispatch->runBatch($discover,$current,0,1);
check($batch1===['status'=>'checked','processed'=>1,'counts'=>['no_match'=>1],'next_after_id'=>$a['id']]&&!$calls,'No-match first request does not starve later cursor pages');
$batch2=$dispatch->runBatch($discover,$current,$batch1['next_after_id'],1);
check($batch2['counts']===['accepted'=>1]&&$batch2['next_after_id']===$b['id']&&count($calls)===1,'Next cursor sends exactly one private synthetic envelope');
check($calls[0]['recipient']==='new@example.invalid'&&$calls[0]['request_id']===$b['id'],'Only exact current verified recipient selected for that claim');
check(!str_contains(json_encode($batch2),'@'),'Batch aggregate never returns recipient or message');
$row=$db->query('SELECT status,email,scope_json,verified_recipient_hash FROM inventory_alert_requests WHERE id='.$b['id'])->fetch(PDO::FETCH_ASSOC);
check($row['status']==='completed'&&$row['email']===''&&$row['scope_json']===''&&$row['verified_recipient_hash']===null,'Accepted receipt scrubs private recipient as before');
$batch3=$dispatch->runBatch($discover,$current,$batch2['next_after_id'],100);
check($batch3['counts']===['unknown'=>1,'inactive'=>2]&&$batch3['processed']===3&&$batch3['next_after_id']===null,'Unknown adapter outcome held, corrupt/changed email inactive; pending, cancelled and unproven legacy excluded');
check(count($calls)===2&&$calls[1]['recipient']==='unknown@example.invalid','Corrupt recipient never reaches mock transport');
$ledger=json_encode($db->query('SELECT * FROM inventory_alert_deliveries ORDER BY request_id')->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR);
check(!str_contains($ledger,'@')&&!str_contains($ledger,'Sensitive fixture')&&!str_contains($ledger,'mock-private-receipt'),'Receipts hold hashes and states only, no raw envelope');
$next=$dispatch->runBatch($discover,$current,0,100);
check($next['processed']===3&&$next['counts']===['no_match'=>1,'inactive'=>2]&&count($calls)===2,'Unknown/not-submitted held; no automatic retry, active no-match remains');
check((int)$db->query('SELECT COUNT(*) FROM saved_search_leads')->fetchColumn()===1&&(int)$db->query('SELECT COUNT(*) FROM growth_messages')->fetchColumn()===1,'Old saved leads and newsletter records untouched');
$badBounds=false;try{$dispatch->runBatch($discover,$current,0,101);}catch(InvalidArgumentException $e){$badBounds=true;}check($badBounds,'Finite worker limit enforced');
// Simulate the earlier dormant private schema with pre-proof rows. Explicit
// setup may add only nullable proof columns, never backfill authority.
$legacy=new PDO('sqlite::memory:');
$legacy->exec("CREATE TABLE inventory_alert_requests(
    id INTEGER PRIMARY KEY AUTOINCREMENT,email TEXT NOT NULL,scope_json TEXT NOT NULL,scope_hash TEXT NOT NULL,
    consent_version TEXT NOT NULL,consented_at INTEGER NOT NULL,status TEXT NOT NULL,confirm_hash TEXT UNIQUE,cancel_hash TEXT UNIQUE,
    confirm_expires INTEGER NOT NULL,verified_at INTEGER,active_expires INTEGER,baseline_json TEXT,closed_at INTEGER)");
$legacy->prepare("INSERT INTO inventory_alert_requests(email,scope_json,scope_hash,consent_version,consented_at,status,confirm_hash,cancel_hash,confirm_expires,verified_at,active_expires,baseline_json)
    VALUES(?,?,?,?,?,'active',NULL,NULL,?,?,?,?)")->execute(['historical@example.invalid','{}',str_repeat('c',64),Requests::CONSENT_VERSION,1000,1600,1000,8200,'{}']);
Requests::install($legacy);Requests::install($legacy);Delivery::install($legacy);
$old=$legacy->query('SELECT email,verified_recipient_hash,pending_recipient_hash FROM inventory_alert_requests WHERE id=1')->fetch(PDO::FETCH_ASSOC);
check($old['email']==='historical@example.invalid'&&$old['verified_recipient_hash']===null&&$old['pending_recipient_hash']===null,
    'Explicit additive legacy setup never backfills verification authority or edits preexisting address');
$oldStore=new Requests($legacy,600,7200,$clock);check($oldStore->active(1)===null,'Legacy unproven row cannot become an active dispatch view');
check((new Dispatch($legacy,600,7200,$clock,$message,$unexpected))->runBatch($discover,$current)['processed']===0,
    'Unproven legacy active rows are excluded from bounded scan');
$path=tempnam(sys_get_temp_dir(),'fas-alert-dispatch-race-');chmod($path,0600);$workers=[];
try{
    $race=new PDO('sqlite:'.$path);Requests::install($race);Delivery::install($race);$race->exec('CREATE TABLE mock_invocations(n INTEGER)');
    $rstore=new Requests($race,600,7200,$clock);$r=$rstore->request('race@example.invalid',$scope,Requests::CONSENT_VERSION,true);
    check($rstore->confirm($r['confirm'],static fn()=>[]),'Independent worker race fixture verified');
    for($i=0;$i<2;$i++){
        $cmd=[PHP_BINARY];if(php_ini_loaded_file()){$cmd[]='-c';$cmd[]=php_ini_loaded_file();}
        array_push($cmd,__FILE__,'race',$path);$p=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($p))throw new RuntimeException('Race fixture unavailable');
        $workers[]=[$p,$pipes];stream_set_timeout($pipes[1],5);check(trim((string)fgets($pipes[1]))==='READY','Independent private worker barrier');
    }
    foreach($workers as [$p,$pipes]){fwrite($pipes[0],"go\n");fclose($pipes[0]);}
    $accepted=0;
    foreach($workers as $i=>[$p,$pipes]){
        $out=json_decode((string)fgets($pipes[1]),true,8,JSON_THROW_ON_ERROR);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        check(proc_close($p)===0&&$err===''&&!str_contains(json_encode($out),'@'),'Independent worker result contains only aggregate');
        $accepted+=$out['counts']['accepted']??0;unset($workers[$i]);
    }
    check($accepted===1&&(int)$race->query('SELECT COUNT(*) FROM mock_invocations')->fetchColumn()===1,'Two independent batches yield one actual mock private submission');
    $race=null;
}finally{
    foreach($workers as [$p,$pipes]){if(is_resource($p))proc_terminate($p);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($p))proc_close($p);}
    foreach([$path,$path.'-journal',$path.'-wal',$path.'-shm'] as $file)if(is_file($file))unlink($file);
}
echo "PASS $checks dormant private dispatch worker checks; no real recipient, scheduler or provider.\n";
