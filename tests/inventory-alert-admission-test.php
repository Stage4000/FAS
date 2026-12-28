<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../src/marketing/InventoryAlertAdmission.php';
use FAS\Marketing\InventoryAlertAdmission as Quota;
const SECRET='synthetic-admission-fixture-secret-not-live';
function quota(PDO $db,int &$now,int $actor=2,int $recipient=2,int $global=5,string $secret=SECRET):Quota{
    return new Quota($db,$secret,$actor,$recipient,$global,120,static function()use(&$now){return $now;});
}
if(($argv[1]??'')==='quota-race'){
    $db=new PDO('sqlite:'.$argv[2]);$db->exec('PRAGMA busy_timeout=5000');$t=1000;
    $q=quota($db,$t,1,1,2);
    echo "READY\n";flush();
    if(trim((string)fgets(STDIN))!=='go')exit(2);
    echo $q->admit($argv[3],'race@example.invalid')?"ADMITTED\n":"DENIED\n";
    exit(0);
}
$checks=0;
function check(bool $ok,string $message):void{global $checks;if(!$ok)throw new RuntimeException($message);$checks++;}
function reject(callable $fn,string $message):void{try{$fn();}catch(RuntimeException|InvalidArgumentException|PDOException $e){check(true,$message);return;}throw new RuntimeException($message.' accepted');}
$t=1000;$db=new PDO('sqlite::memory:');$q=quota($db,$t);
reject(fn()=>$q->admit('actor','first@example.invalid'),'Uninstalled quota cannot charge or create rows');
check((int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE 'inventory_alert_quota%'")->fetchColumn()===0,'Uninstalled read creates no schema');
$q->install();$q->install();
check($q->admit('actor-A','first@example.invalid'),'First actor recipient admitted');
check($q->admit('actor-A','second@example.invalid'),'Second actor allowance admitted');
check(!$q->admit('actor-A','third@example.invalid'),'Actor quota prevents another recipient');
check($q->admit('actor-B','first@example.invalid'),'Different actor second recipient allowance admitted');
check(!$q->admit('actor-C','first@example.invalid'),'Recipient quota cannot be bypassed by new actor');
check($q->admit('actor-C','third@example.invalid'),'Different actor and recipient admitted');
check($q->admit('actor-D','fourth@example.invalid'),'Fifth global admission allowed');
check(!$q->admit('actor-E','fifth@example.invalid'),'Global cap cannot be bypassed');
$rows=$db->query('SELECT kind,token,used FROM inventory_alert_quota ORDER BY kind,token')->fetchAll(PDO::FETCH_ASSOC);
$raw=json_encode($rows,JSON_THROW_ON_ERROR);
check(!str_contains($raw,'actor-A')&&!str_contains($raw,'first@example.invalid')&&count($rows)<=10,'No raw identities and finite cardinality');
check(count(array_unique(array_column($rows,'token')))===count($rows),'Purpose-separated tokens');
check(!$q->expire(),'Active quota cannot be removed early');
$t=1119;check(!$q->admit('actor-E','fifth@example.invalid'),'One second before boundary remains denied');
$t=1120;check($q->admit('actor-A','first@example.invalid'),'Window boundary admits fresh capacity');
check((int)$db->query('SELECT COUNT(*) FROM inventory_alert_quota')->fetchColumn()===2,'Prior window identities are removed before new admission');
$t=1119;reject(fn()=>$q->admit('actor-B','first@example.invalid'),'Clock rollback fails closed');
$t=1120;reject(fn()=>quota($db,$t,2,2,5,str_repeat('x',32))->install(),'Secret replacement cannot silently reset quotas');
reject(fn()=>quota($db,$t,3,2,5)->install(),'Policy replacement cannot silently reset quotas');
check((int)$db->query('SELECT used FROM inventory_alert_quota_state')->fetchColumn()===1,'Rejected rotation preserves ledger');
$t=1240;check($q->expire(),'Explicit expired-window maintenance removes obsolete identity hashes');
check((int)$db->query('SELECT COUNT(*) FROM inventory_alert_quota')->fetchColumn()===0,'Expired identities scrubbed');
check($q->admit('actor-A','first@example.invalid'),'Fresh window after retention cleanup');
reject(fn()=>$q->admit('', 'first@example.invalid'),'Missing trusted actor rejected');
reject(fn()=>$q->admit('actor-A','FIRST@example.invalid'),'Noncanonical recipient rejected');
$db->exec("DELETE FROM inventory_alert_quota WHERE kind='recipient'");
reject(fn()=>$q->admit('actor-C','different@example.invalid'),'Incomplete bucket ledger fails closed');
check((int)$db->query('SELECT used FROM inventory_alert_quota_state')->fetchColumn()===1,'Corrupt ledger not reset');
$path=tempnam(sys_get_temp_dir(),'fas-quota-race-');$processes=[];
try{
    $race=new PDO('sqlite:'.$path);$rtime=1000;quota($race,$rtime,1,1,2)->install();
    for($i=0;$i<2;$i++){
        $cmd=[PHP_BINARY];if(php_ini_loaded_file()){$cmd[]='-c';$cmd[]=php_ini_loaded_file();}
        array_push($cmd,__FILE__,'quota-race',$path,'actor-'.$i);
        $p=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($p))throw new RuntimeException('Fixture process failed');
        $processes[]=[$p,$pipes];stream_set_timeout($pipes[1],5);
        check(trim((string)fgets($pipes[1]))==='READY','Independent connection at race barrier');
    }
    foreach($processes as [$p,$pipes]){fwrite($pipes[0],"go\n");fclose($pipes[0]);}
    $outcomes=[];
    foreach($processes as $i=>[$p,$pipes]){
        $outcomes[]=trim((string)fgets($pipes[1]));$error=stream_get_contents($pipes[2]);
        fclose($pipes[1]);fclose($pipes[2]);check(proc_close($p)===0&&$error==='','Concurrent worker finished without raw identity');
        unset($processes[$i]);
    }
    sort($outcomes);check($outcomes===['ADMITTED','DENIED'],'Two independent writers cannot overrun same recipient');
    check((int)$race->query('SELECT used FROM inventory_alert_quota_state')->fetchColumn()===1,'Exactly one durable global charge');$race=null;
}finally{
    foreach($processes as [$p,$pipes]){
        if(is_resource($p))proc_terminate($p);
        foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);
        if(is_resource($p))proc_close($p);
    }
    foreach([$path,$path.'-journal',$path.'-wal',$path.'-shm'] as $fixture)if(is_file($fixture))unlink($fixture);
}
echo "PASS $checks dormant abuse-admission checks; no actual recipient or provider.\n";
