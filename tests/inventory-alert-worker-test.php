<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../src/marketing/InventoryAlertWorker.php';
require_once __DIR__.'/../src/marketing/InventoryAlertEnrollment.php';
use FAS\Marketing\InventoryAlertCatalog as Catalog;
use FAS\Marketing\InventoryAlertRequests as Requests;
use FAS\Marketing\InventoryAlertDelivery as Delivery;
use FAS\Marketing\InventoryAlertEnrollment as Enrollment;
$checks=0;
function check(bool $ok,string $why):void{global $checks;if(!$ok)throw new RuntimeException($why);$checks++;}
$dir=sys_get_temp_dir().'/fas-alert-worker-'.bin2hex(random_bytes(8));mkdir($dir,0700);
try{
 $root=realpath(__DIR__.'/..');$privatePath=$dir.'/alerts.sqlite';$catalogPath=$dir.'/catalog.sqlite';$db=new PDO('sqlite:'.$privatePath);$catalogDb=new PDO('sqlite:'.$catalogPath);
 $catalogDb->exec(file_get_contents($root.'/database/schema.sqlite.sql'));
 if(!in_array('website_override_cents',array_column($catalogDb->query('PRAGMA table_info(products)')->fetchAll(PDO::FETCH_ASSOC),'name'),true))$catalogDb->exec('ALTER TABLE products ADD COLUMN website_override_cents INTEGER');
 $insert=static function(int $id)use($catalogDb){$catalogDb->prepare("INSERT INTO products(id,sku,name,manufacturer,model,price,quantity,is_active,show_on_website,source) VALUES(?,?,'Fixture part','Fixture Make','MPN1234',100,1,1,1,'manual')")->execute([$id,'SYN-'.$id]);};
 $insert(10);$catalog=new Catalog($catalogDb);$scope=['manufacturer'=>'Fixture Make','search'=>'MPN1234'];$now=1000;
 Requests::install($db);Delivery::install($db);Enrollment::install($db);$requests=new Requests($db,600,7200,static function()use(&$now){return $now;});
 $fresh=static function(string $email,bool $verify=true)use($requests,$scope,$catalog){$r=$requests->request($email,$scope,Requests::CONSENT_VERSION,true);if($verify)check($requests->confirm($r['confirm'],fn($s)=>$catalog->discover($s)),'Explicit owned catalog baseline');return $r;};
 $accept=$fresh('accept@example.invalid');$unknown=$fresh('unknown@example.invalid');$pending=$fresh('pending@example.invalid',false);
 $cancelled=$fresh('cancelled@example.invalid',false);$requests->cancel($cancelled['cancel']);
 $db->exec("CREATE TABLE mock_worker_calls(recipient TEXT, product_id INTEGER);CREATE TABLE saved_search_leads(email TEXT);INSERT INTO saved_search_leads VALUES('legacy@example.invalid')");
 $insert(11);
 $bootstrap=$dir.'/worker.php';
 file_put_contents($bootstrap,'<?php require_once '.var_export($root.'/src/marketing/InventoryAlertWorker.php',true).'; '
 .'$private=new PDO('.var_export('sqlite:'.$privatePath,true).');$catalog=new PDO('.var_export('sqlite:'.$catalogPath,true).');$catalog->exec("PRAGMA query_only=ON");$now=(int)getenv("FAS_FIXTURE_NOW");$clock=static fn()=>$now;'
 .'$dispatch=new FAS\\Marketing\\InventoryAlertDispatch($private,600,7200,$clock,new FAS\\Marketing\\InventoryAlertMessage("https://fixture.example.invalid"),static function(array $p)use($private){'
 .'$private->prepare("INSERT INTO mock_worker_calls VALUES(?,?)")->execute([$p["recipient"],$p["candidate_id"]]);if($p["recipient"]==="unknown@example.invalid")throw new RuntimeException("SECRET_FIXTURE_ERROR");return ["status"=>"accepted","receipt"=>"fixture-receipt"];});'
 .'return new FAS\\Marketing\\InventoryAlertWorker($dispatch,new FAS\\Marketing\\InventoryAlertCatalog($catalog),new FAS\\Marketing\\InventoryAlertMaintenance($private,600,7200,3600,60,$clock));');
 $run=static function(?string $boot,array $args,int $time=1000)use($root):array{
  putenv('FAS_FIXTURE_NOW='.$time);if($boot===null)putenv('FAS_INVENTORY_ALERT_WORKER_BOOTSTRAP');else putenv('FAS_INVENTORY_ALERT_WORKER_BOOTSTRAP='.$boot);
  $cmd=[PHP_BINARY];if(php_ini_loaded_file()){$cmd[]='-c';$cmd[]=php_ini_loaded_file();}array_push($cmd,'-d','disable_functions=mail,curl_exec,curl_multi_exec',$root.'/scripts/inventory-alert-worker.php',...$args);
  $process=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($process))throw new RuntimeException('Could not start fixture worker.');
  fclose($pipes[0]);$output=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($process);
  check($errors===''&&!str_contains($output,'@')&&!str_contains($output,'SECRET')&&!str_contains($output,'fixture-receipt'),'Private result only, no capability or recipient errors');
  return [$code,json_decode($output,true,512,JSON_THROW_ON_ERROR)];
 };
 $linked=$dir.'/linked.php';symlink($bootstrap,$linked);$noisy=$dir.'/noisy.php';file_put_contents($noisy,'<?php trigger_error("SECRET_FIXTURE_ERROR");');
 $unbound=$dir.'/unbound.php';file_put_contents($unbound,'<?php return new FAS\\Marketing\\InventoryAlertWorker();');
 $args=['dispatch','--after=0','--limit=1'];
 foreach([null,$linked,$root.'/scripts/inventory-alert-worker.php',$noisy,$unbound] as $bad){[$code,$result]=$run($bad,$args);check($code===1&&$result===['status'=>'unavailable'],'Missing/private binding failure closes dispatch');}
 foreach([['dispatch','--after=0','--limit=101'],['maintain','--limit=501'],['maintain','--limit=0'],['dispatch','--limit=1']] as $invalid){[$code,$r]=$run($bootstrap,$invalid);check($code===1&&$r===['status'=>'unavailable'],'No implicit or out-of-bound action');}
 check((int)$db->query('SELECT COUNT(*) FROM mock_worker_calls')->fetchColumn()===0,'Rejected startup cannot invoke mock');
 [$code,$first]=$run($bootstrap,$args);check($code===0&&$first['counts']===['accepted'=>1]&&$first['next_after_id']===$accept['id'],'First page accepts exact newly eligible catalog listing');
 [$code,$second]=$run($bootstrap,['dispatch','--after='.$first['next_after_id'],'--limit=1']);check($code===0&&$second['counts']===['unknown'=>1]&&$second['next_after_id']===null,'Second page holds unknown, no pending/cancelled dispatch');
 [$code,$again]=$run($bootstrap,['dispatch','--after=0','--limit=100']);check($code===0&&$again['processed']===0,'No accepted or unknown replay');
 check($db->query('SELECT recipient,product_id FROM mock_worker_calls ORDER BY rowid')->fetchAll(PDO::FETCH_ASSOC)===[['recipient'=>'accept@example.invalid','product_id'=>11],['recipient'=>'unknown@example.invalid','product_id'=>11]],'Only verified recipients and exact new stock ID reach isolated mock');
 [$code,$maint]=$run($bootstrap,['maintain','--limit=10'],1600);check($code===0&&$maint===['status'=>'maintained','expired'=>1,'held_unknown'=>0,'purged'=>0],'Explicit bounded maintenance separately expires pending');
 [$code,$cleanup]=$run($bootstrap,['maintain','--limit=10'],4600);check($code===0&&$cleanup['purged']===2,'Only settled, scrubbed older accepted and cancelled records purged');
 $states=$db->query('SELECT id,status FROM inventory_alert_requests ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);check(isset($states[$unknown['id']],$states[$pending['id']])&&!isset($states[$accept['id']],$states[$cancelled['id']]),'Unknown outcome and younger expired row remain');
 check((int)$db->query('SELECT COUNT(*) FROM saved_search_leads')->fetchColumn()===1&&(int)$catalogDb->query('SELECT COUNT(*) FROM products')->fetchColumn()===2,'Historical leads and catalog unchanged');
 echo "PASS $checks actual private inventory worker CLI fixture checks; no actual sender, recipient or scheduler.\n";
}finally{putenv('FAS_FIXTURE_NOW');putenv('FAS_INVENTORY_ALERT_WORKER_BOOTSTRAP');$db=$catalogDb=null;foreach(new FilesystemIterator($dir) as $item)unlink($item->getPathname());rmdir($dir);}
