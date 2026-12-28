<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
foreach(['Photo','Submission','Repository','RewardVerification','RewardPricing'] as $name)require_once __DIR__.'/../src/showcase/Showcase'.$name.'.php';
require_once __DIR__.'/../src/models/Product.php';
require_once __DIR__.'/../src/models/Coupon.php';
require_once __DIR__.'/../src/payments/CheckoutPricing.php';
use FAS\Showcase\ShowcasePhoto;
use FAS\Showcase\ShowcaseSubmission;
use FAS\Showcase\ShowcaseRepository;
use FAS\Showcase\ShowcaseRewardVerification as Verification;
use FAS\Showcase\ShowcaseRewardPricing as Pricing;
use FAS\Models\Product;
use FAS\Models\Coupon;
use FAS\Payments\CheckoutPricing;
$checks=0;
function rcheck(bool $ok,string $why):void{global $checks;if(!$ok)throw new RuntimeException($why);$checks++;}
function rreject(callable $fn,string $type,string $why):void{
 try{$fn();}catch(Throwable $e){rcheck($e instanceof $type,$why.' returned '.get_class($e));rcheck(!str_contains($e->getMessage(),'@example.invalid')&&!str_contains($e->getMessage(),'FAS-SHOWCASE-'),$why.' no private value in error');return;}
 throw new RuntimeException('Expected rejection: '.$why);
}
function rdb(string $path):PDO{
 $p=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_STRINGIFY_FETCHES=>false]);
 $p->exec('PRAGMA foreign_keys=ON');$p->exec('PRAGMA synchronous=FULL');$p->exec('PRAGMA busy_timeout=2000');return $p;
}
function rkey(string $tag):string{return str_pad($tag,40,'_');}
function rsecret():string{return hash('sha256','isolated synthetic allocation key',true);}
function rinventory():PDO{
 $db=rdb(':memory:');$db->exec(file_get_contents(__DIR__.'/fixtures/security-catalog.sql'));
 $db->exec("ALTER TABLE products ADD COLUMN website_override_cents INTEGER; INSERT INTO products(id,name,sku,price,sale_price,quantity,is_active,show_on_website,free_shipping)
 VALUES(2,'Fixture sale','S2',100,75,3,1,1,1)");
 $db->exec("CREATE TABLE coupons (id INTEGER PRIMARY KEY,code TEXT UNIQUE,description TEXT,discount_type TEXT,discount_value REAL,
 minimum_purchase REAL,max_uses INTEGER,times_used INTEGER DEFAULT 0,expires_at TEXT,is_active INTEGER,created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
 $db->exec("INSERT INTO coupons(code,description,discount_type,discount_value,minimum_purchase,max_uses,is_active) VALUES('ORDINARY5','Fixture','percentage',5,0,NULL,1)");
 return $db;
}
if(($argv[1]??'')==='--worker') {
 $repo=new ShowcaseRepository(rdb($argv[2]),static fn()=>false,100,10000000);
 $v=new Verification($repo,rdb($argv[3]),rsecret(),100,static fn()=>(int)$argv[4]);
 file_put_contents($argv[5],'ready');$deadline=microtime(true)+8;
 while(!is_file($argv[6])&&microtime(true)<$deadline)usleep(10000);
 if(!is_file($argv[6]))exit(3);
 echo json_encode($v->allocateReward($argv[7],$argv[8],3,'verified_email'),JSON_THROW_ON_ERROR);exit;
}
if(($argv[1]??'')==='--sitewide') {
 $db=rinventory();$products=new Product($db);
 $r=Pricing::quoteEffectiveMerchandise($products,[1=>1,2=>1]);
 rcheck($r===['state'=>'private_preview','merchandise_subtotal_cents'=>15500,'discount_cents'=>775],'actual 20% sitewide and lower individual price included');
 rcheck((int)$db->query('SELECT COUNT(*) FROM orders')->fetchColumn()===0,'sitewide private preview no order');
 echo "PASS $checks synthetic sitewide quote checks.\n";exit;
}
function rrace(string $dir,int $now,string $id,string $retry):array{
 $list=[];$start=$dir.'/start-allocate';
 for($i=0;$i<2;$i++){
  $ready=$dir.'/ready-allocate-'.$i;
  $p=proc_open([PHP_BINARY,__FILE__,'--worker',$dir.'/source.sqlite',$dir.'/proof.sqlite',(string)$now,$ready,$start,$id,$retry],
   [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
  if(!is_resource($p))throw new RuntimeException('Cannot start allocation race.');
  fclose($pipes[0]);$list[]=[$p,$pipes,$ready];
 }
 $deadline=microtime(true)+8;
 while((!is_file($list[0][2])||!is_file($list[1][2]))&&microtime(true)<$deadline)usleep(10000);
 file_put_contents($start,'start');$results=[];
 foreach($list as [$p,$pipes,$ready]){
  $out=stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
  rcheck(proc_close($p)===0,'Concurrent synthetic allocation completed');
  $results[]=json_decode($out,true,16,JSON_THROW_ON_ERROR);
 }
 return $results;
}
function rtree(string $dir,string $origin):void{
 // Source-only copy, never a production config or live database.
 $files=['includes/sale-helper.php','src/utils/Timezone.php','src/models/Product.php','src/models/Coupon.php',
 'src/utils/ReviewedProductFacts.php','src/utils/StoreCategoryHierarchy.php','src/utils/ProductSyncOwnership.php','src/utils/SqliteSchemaDefinition.php',
 'src/payments/CheckoutPricing.php','src/payments/ApplePayContext.php','tests/fixtures/security-catalog.sql','tests/showcase-reward-issuance-test.php'];
 foreach(['Photo','Submission','Repository','RewardVerification','RewardPricing'] as $name)$files[]='src/showcase/Showcase'.$name.'.php';
 foreach($files as $rel){$out=$dir.'/'.$rel;if(!is_dir(dirname($out)))mkdir(dirname($out),0700,true);if(!copy($origin.'/'.$rel,$out))throw new RuntimeException('Synthetic source copy failed.');}
 mkdir($dir.'/src/config',0700,true);
 file_put_contents($dir.'/src/config/config.php',"<?php return ['sale'=>['enabled'=>true,'type'=>'percentage','value'=>20,'label'=>'Synthetic sale']];\n");
}
function rremove(string $dir):void{
 foreach(scandir($dir)?:[] as $n){if($n==='.'||$n==='..')continue;$path=$dir.'/'.$n;if(is_dir($path)&&!is_link($path))rremove($path);else unlink($path);}
 rmdir($dir);
}
rcheck(method_exists(Verification::class,'allocateReward')&&method_exists(Verification::class,'quoteAllocatedReward'),'Missing dormant verified-email allocation/quote boundary');
$dir=sys_get_temp_dir().'/fas-dormant-allocation-'.bin2hex(random_bytes(8));mkdir($dir,0700);
try{
 $source=rdb($dir.'/source.sqlite');$ledger=rdb($dir.'/proof.sqlite');$empty=rdb($dir.'/empty.sqlite');
 ShowcaseRepository::initializeSchema($source);
 $repo=new ShowcaseRepository($source,static fn($actor,$action,$snapshot)=>$actor===7&&in_array($action,['review','moderate'],true),100,10000000);
 $now=time();$clock=static function()use(&$now){return $now;};$secret=rsecret();
 rreject(static fn()=>Verification::initializeRewardIssuance($repo,$empty,$secret),LogicException::class,'no implicit proof ledger provisioning');
 rcheck((int)$empty->query('SELECT COUNT(*) FROM sqlite_master')->fetchColumn()===0,'empty unrelated store unchanged');
 Verification::initialize($repo,$ledger,$secret);
 $v=new Verification($repo,$ledger,$secret,100,$clock);
 $im=imagecreatetruecolor(16,12);imagefilledrectangle($im,0,0,15,11,0x235686);ob_start();imagepng($im);$photo=ShowcasePhoto::fromBytes(ob_get_clean());
 $consent='Synthetic exact consent; no physical or customer submission.';
 $make=static function(string $tag,string $email)use($repo,$photo,$consent):array{
  return $repo->accept(ShowcaseSubmission::prepare(['display_name'=>'Fixture','email'=>$email,'caption'=>'Fixture caption','consent'=>true],$photo,'test-v1',$consent),$consent,rkey($tag));
 };
 $verify=static function(array $r,string $tag)use($v):array{
  $p=$v->prepare($r['id'],rkey($tag))['private_intent'];return $v->verify($p['challenge_id'],$p['proof']);
 };
 $first=$make('pending','Guest@EXAMPLE.INVALID');
 rreject(static fn()=>$v->allocateReward($first['id'],rkey('pending'),3,'verified_email'),LogicException::class,'allocation table must be explicitly installed');
 rcheck($ledger->query("SELECT name FROM sqlite_master WHERE name='showcase_reward_issuances'")->fetchColumn()===false,'no implicit allocation provisioning');
 rreject(static fn()=>Verification::initializeRewardIssuance($repo,$ledger,str_repeat('x',32)),LogicException::class,'wrong key refused');
 Verification::initializeRewardIssuance($repo,$ledger,$secret);Verification::initializeRewardIssuance($repo,$ledger,$secret);
 rcheck((int)$ledger->query('SELECT COUNT(*) FROM showcase_reward_issuances')->fetchColumn()===0,'explicit installer creates empty private store');
 rreject(static fn()=>$v->allocateReward($first['id'],rkey('pending'),3,'verified_email'),DomainException::class,'unverified submission cannot allocate');
 $pending=$v->prepare($first['id'],rkey('pending'));$proof=$pending['private_intent'];
 rreject(static fn()=>$v->allocateReward($first['id'],rkey('pending'),3,'verified_email'),DomainException::class,'pending proof cannot allocate');
 $ver=$v->verify($proof['challenge_id'],$proof['proof']);
 rcheck($ver['state']==='verified','actual committed pending photo verified');
 foreach([[0,'verified_email'],[-1,'bearer'],[1000001,'verified_email'],[3,''],[3,'unknown']] as [$max,$policy])
  rreject(static fn()=>$v->allocateReward($first['id'],rkey('pending'),$max,$policy),InvalidArgumentException::class,'explicit policy required, no default');
 rreject(static fn()=>$v->allocateReward($first['id'],rkey('foreign'),3,'verified_email'),DomainException::class,'wrong committed retry denied');
 $same=$make('same','Guest@example.invalid');
 rreject(static fn()=>$v->allocateReward($same['id'],rkey('same'),3,'verified_email'),DomainException::class,'same mailbox other receipt cannot allocate');
 rcheck((int)$ledger->query('SELECT COUNT(*) FROM showcase_reward_issuances')->fetchColumn()===0,'invalid allocation attempts leave no row');
 $now+=172800; // The 30-day reward clock begins at allocation, not verification.
 $sourceBefore=$source->query('SELECT * FROM showcase_submissions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
 $a=$v->allocateReward($first['id'],rkey('pending'),3,'verified_email');$intent=$a['private_intent'];$code=$intent['coupon_candidate']['code'];
 rcheck($a['state']==='allocated'&&$intent['recipient']==='Guest@EXAMPLE.INVALID'&&$intent['issued_at']===$now&&$intent['expires_at']===$now+2592000,'one private allocation, exact recipient, issuance-relative expiry');
 rcheck($intent['coupon_candidate']===['code'=>$code,'description'=>'Showcase verified photo reward','discount_type'=>'percentage','discount_value'=>5,'minimum_purchase'=>0,'max_uses'=>3,'expires_at'=>gmdate('Y-m-d H:i:s',$now+2592000),'is_active'=>0],'exact inactive existing-coupon candidate and explicit fixture-only usage cap');
 $again=$v->allocateReward($first['id'],rkey('pending'),3,'verified_email');
 rcheck($again===['state'=>'already_allocated','private_intent'=>$intent],'repeated allocation same private identity, no new coupon or expiry');
 foreach([[1,'verified_email'],[3,'bearer']] as [$max,$policy])
  rreject(static fn()=>$v->allocateReward($first['id'],rkey('pending'),$max,$policy),DomainException::class,'immutable policy, cannot change repeat');
 $stored=$ledger->query('SELECT * FROM showcase_reward_issuances')->fetch(PDO::FETCH_ASSOC);
 $raw=json_encode($stored,JSON_THROW_ON_ERROR);
 rcheck($stored['code_hash']===hash('sha256',$code)&&!str_contains($raw,$code)&&!str_contains($raw,'@')&&!str_contains($raw,$proof['proof'])&&!str_contains($raw,rkey('pending')),'private allocation ledger no raw code/contact/proof/retry');
 rcheck($source->query('SELECT * FROM showcase_submissions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$sourceBefore,'original source rows untouched');
 $db=rinventory();$products=new Product($db);$coupon=new Coupon($db);
 $quote=static function(array $cart,bool $another=false,?string $alternate=null)use($v,$first,$products,$code){
  return $v->quoteAllocatedReward($first['id'],rkey('pending'),$alternate??$code,3,'verified_email',$products,$cart,$another);
 };
 $q=$quote([1=>1,2=>1]);rcheck($q===['state'=>'private_preview','merchandise_subtotal_cents'=>17500,'discount_cents'=>875],'server reprices regular+individual sale, excludes shipping');
 rcheck($quote([2=>2])['discount_cents']===750,'effective sale-only quantity');
 $db->exec('UPDATE products SET website_override_cents=10999 WHERE id=1');
 rcheck($quote([1=>1,2=>1])['discount_cents']===925,'explicit website price override uses same canonical resolver and half-up cents');
 $db->exec('UPDATE products SET website_override_cents=0 WHERE id=1');
 rreject(static fn()=>$quote([1=>1]),\FAS\Payments\CheckoutProblem::class,'invalid stored website override fails closed');
 rreject(static fn()=>$quote([1=>2]),DomainException::class,'insufficient stock denied');
 rreject(static fn()=>$quote([1=>1],true),DomainException::class,'no other code stacking');
 rreject(static fn()=>$quote([1=>1],false,'FAS-SHOWCASE-'.str_repeat('A',32)),DomainException::class,'forged allocation code denied');
 foreach([[],[1=>0],[1=>['price'=>0.01]],['subtotal'=>1]] as $cart)
  rreject(static fn()=>$quote($cart),InvalidArgumentException::class,'malformed or forged client cart denied');
 $db->exec('UPDATE products SET show_on_website=0 WHERE id=1');
 rreject(static fn()=>$quote([1=>1]),DomainException::class,'hidden product unavailable');
 $db->exec('UPDATE products SET show_on_website=1,website_override_cents=NULL WHERE id=1');
 rcheck($coupon->validateCoupon($code,175)['valid']===false,'private code not an active generic coupon');
 // Disposable model compatibility only: future candidate is deliberately inactive.
 rcheck($coupon->create($intent['coupon_candidate']),'existing generic model accepts inactive candidate shape');
 $inactive=$coupon->getByCode($code);
 rcheck(!$coupon->validateCoupon($code,175)['valid'] && $inactive['times_used']===0 && $inactive['is_active']===0
    && $inactive['expires_at']>gmdate('Y-m-d H:i:s'),'inactive candidate with otherwise current expiry cannot apply or redeem');
 rcheck((float)$coupon->validateCoupon('ORDINARY5',175)['discount']===8.75,'ordinary generic coupon remains unchanged');
 $order=['items'=>[['product_id'=>1,'quantity'=>1,'unit_price'=>100],['product_id'=>2,'quantity'=>1,'unit_price'=>75]],
 'subtotal'=>175,'tax_amount'=>0,'discount_code'=>$code,'discount_amount'=>8.75,'total_amount'=>175.25];
 try{CheckoutPricing::calculate($order,[1=>1,2=>1],$products,900);throw new RuntimeException('Inactive reward unexpectedly priced.');}
 catch(\FAS\Payments\CheckoutProblem $e){rcheck($e->reason==='invalid_coupon','inactive current-expiry reward rejected by actual classic coupon gate');}
 rcheck((int)$db->query('SELECT COUNT(*) FROM orders')->fetchColumn()===0,'all private previews perform no order or redemption');
 $oldNow=$now;$now=$intent['issued_at']-1;
 rreject(static fn()=>$v->allocateReward($first['id'],rkey('pending'),3,'verified_email'),DomainException::class,'clock reversal denied');
 $now=$intent['expires_at']-1;rcheck($quote([2=>1])['discount_cents']===375,'last eligible second');
 $now=$intent['expires_at'];
 rreject(static fn()=>$quote([2=>1]),DomainException::class,'exact 30-day expiry denied');
 rcheck($v->allocateReward($first['id'],rkey('pending'),3,'verified_email')===['state'=>'expired_existing'],'no remint or extension after expiry');
 $ledger->exec('UPDATE showcase_reward_issuances SET max_redemptions=4');
 rreject(static fn()=>$v->allocateReward($first['id'],rkey('pending'),4,'verified_email'),UnexpectedValueException::class,'tampered issuance policy denied by hash');
 $ledger->exec('UPDATE showcase_reward_issuances SET max_redemptions=3');
 $now=$oldNow;$r=$make('race','race@example.invalid');$verify($r,'race');$race=rrace($dir,$now,$r['id'],rkey('race'));
 $states=array_column($race,'state');sort($states);
 rcheck($states===['allocated','already_allocated']&&$race[0]['private_intent']===$race[1]['private_intent'],'two real independent processes allocate exactly one durable identity and code');
 rcheck((int)$ledger->query('SELECT COUNT(*) FROM showcase_reward_issuances')->fetchColumn()===2,'exact two identities total, one per verified mailbox');
 $bearer=$make('bearer','bearer@example.invalid');$verify($bearer,'bearer');
 $explicitBearer=$v->allocateReward($bearer['id'],rkey('bearer'),2,'bearer')['private_intent'];
 rcheck($explicitBearer['redemption_binding']==='bearer'&&$explicitBearer['coupon_candidate']['max_uses']===2&&$explicitBearer['coupon_candidate']['is_active']===0,'separate explicit fixture policy remains inactive');
 rreject(static fn()=>$v->quoteAllocatedReward($first['id'],rkey('pending'),$explicitBearer['coupon_candidate']['code'],2,'bearer',$products,[1=>1],false),DomainException::class,'proposed bearer policy does not expose standalone public redemption');
 $row=$repo->readForModeration($r['id'],7);$repo->moderate($row['id'],7,$row['version'],$row['photo_sha256'],$row['consent_text_sha256'],'withdrawn','Synthetic withdrawal');
 rreject(static fn()=>$v->allocateReward($r['id'],rkey('race'),3,'verified_email'),DomainException::class,'withdrawn verified source fails closed');
 $ledger->exec('CREATE TABLE unrelated(id INTEGER)');
 rreject(static fn()=>$v->allocateReward($first['id'],rkey('pending'),3,'verified_email'),LogicException::class,'unexpected allocation schema object denied');
 $ledger->exec('DROP TABLE unrelated');
 $ledger->exec('ALTER TABLE showcase_reward_issuances ADD COLUMN extra TEXT');
 rreject(static fn()=>$v->allocateReward($first['id'],rkey('pending'),3,'verified_email'),LogicException::class,'malformed allocation table fails explicit exact schema');
 $fixture=$dir.'/sitewide';mkdir($fixture,0700);rtree($fixture,dirname(__DIR__));
 $proc=proc_open([PHP_BINARY,$fixture.'/tests/showcase-reward-issuance-test.php','--sitewide'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
 if(!is_resource($proc))throw new RuntimeException('Cannot launch isolated sitewide quote.');
 fclose($pipes[0]);$out=stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
 rcheck(proc_close($proc)===0&&str_contains($out,'PASS 2 synthetic sitewide'), 'actual isolated site-wide sale quote');
 rcheck((int)$source->query("SELECT COUNT(*) FROM sqlite_master WHERE name='coupons'")->fetchColumn()===0&&
  (int)$ledger->query("SELECT COUNT(*) FROM sqlite_master WHERE name='coupons'")->fetchColumn()===0,'private source and proof stores contain no coupon table');
 echo "PASS $checks private dormant reward allocation and eligibility checks; no real coupon, sender, order or redemption.\n";
}finally{unset($v,$repo,$source,$ledger,$db,$products,$coupon,$empty);rremove($dir);}
