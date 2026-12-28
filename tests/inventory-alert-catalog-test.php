<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../src/marketing/InventoryAlertCatalog.php';
require_once __DIR__.'/../src/marketing/InventoryAlertDelivery.php';
use FAS\Marketing\InventoryAlertCatalog as Catalog;
use FAS\Marketing\InventoryAlertMatch as MatchRules;
use FAS\Marketing\InventoryAlertRequests as Requests;
use FAS\Marketing\InventoryAlertDelivery as Delivery;
$checks=0;
function check(bool $condition,string $reason):void{global $checks;if(!$condition)throw new RuntimeException($reason);$checks++;}
function rejects(callable $f,string $reason):void{try{$f();}catch(InvalidArgumentException|RuntimeException $e){check(true,$reason);return;}throw new RuntimeException($reason);}
$db=new PDO('sqlite::memory:');
$db->exec(file_get_contents(__DIR__.'/../database/schema.sqlite.sql'));
$columns=array_column($db->query('PRAGMA table_info(products)')->fetchAll(PDO::FETCH_ASSOC),'name');
if(!in_array('website_override_cents',$columns,true))$db->exec('ALTER TABLE products ADD COLUMN website_override_cents INTEGER');
$scope=['manufacturer'=>'Fixture Make','search'=>'MPN-1234'];
$base=['id'=>10,'sku'=>'SYN-10','name'=>'Fixture listing','manufacturer'=>'Fixture Make','model'=>'MPN-1234','price'=>100,
    'sale_price'=>null,'quantity'=>1,'is_active'=>1,'show_on_website'=>1,'source'=>'manual','website_override_cents'=>null];
$insert=static function(array $overrides)use($db,$base):void{
    $row=array_replace($base,$overrides);
    $db->prepare('INSERT INTO products('.implode(',',array_keys($row)).') VALUES('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
};
foreach([
    [],['id'=>11,'sku'=>'SYN-11','manufacturer'=>' fixture make ','model'=>'mpn1234'],
    ['id'=>12,'sku'=>'MPN 1234','model'=>'Different'],['id'=>13,'sku'=>'SYN-13','model'=>'MPN/1234'],
    ['id'=>14,'sku'=>'SYN-14','model'=>'MPN1234x'],['id'=>15,'sku'=>'SYN-15','manufacturer'=>'Different make'],
    ['id'=>16,'sku'=>'SYN-16','model'=>'different','name'=>'MPN-1234 title only'],['id'=>17,'sku'=>'SYN-17','quantity'=>0],
    ['id'=>18,'sku'=>'SYN-18','is_active'=>0],['id'=>19,'sku'=>'SYN-19','show_on_website'=>0],
    ['id'=>20,'sku'=>'SYN-20','price'=>0],['id'=>21,'sku'=>'SYN-21','website_override_cents'=>'invalid'],
    ['id'=>22,'sku'=>'SYN-22','price'=>0,'website_override_cents'=>100],
    ['id'=>6305,'sku'=>'10171 FAS','manufacturer'=>'Imported brand','model'=>'Imported123'],
    ['id'=>6330,'sku'=>'10195 FAS','manufacturer'=>'Other imported brand','model'=>'Other123']
] as $r)$insert($r);
$sourceRows=fn()=>$db->query('SELECT * FROM products ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$before=$sourceRows();$catalog=new Catalog($db);$db->exec('PRAGMA query_only=ON');
$discover=fn(array $s)=>$catalog->discover($s);$current=fn(int $id)=>$catalog->readCurrent($id);
$ids=fn(array $s)=>array_keys(MatchRules::snapshot($s,$catalog->discover($s))['matches']);
check($ids($scope)===[10,11,12,22],'Actual catalog exact stocked purchasable IDs; no ranked title or prefix');
check($ids(['manufacturer'=>'Wiseco','search'=>'PWR128101'])===[6305],'Reviewed source overrides raw imported identifier');
check($ids(['manufacturer'=>'EBC','search'=>'MD6332D'])===[6330],'Independent exact reviewed SKU association');
check($ids(['manufacturer'=>'Imported brand','search'=>'Imported123'])===[],'Raw superseded source cannot alert');
check($ids(['manufacturer'=>'Different make','search'=>'MPN1234'])===[15],'Exact manufacturer boundary');
check($catalog->readCurrent(999)===null,'Missing ID no substitution');
check($catalog->readCurrent(19)['show_on_website']===0,'Hidden exact existing ID returned for matcher veto');
rejects(fn()=>$catalog->readCurrent(-1),'Malformed ID rejected');
rejects(fn()=>iterator_to_array($catalog->discover($scope+['category'=>'anything'])),'Unsupported scope cannot widen');
check(iterator_to_array($catalog->discover(['manufacturer'=>"Fixture Make' OR 1=1 --",'search'=>'MPN1234']))===[],'Prepared SQL input cannot expand scope');
check($sourceRows()===$before,'Actual query-only catalog unchanged');
$private=new PDO('sqlite::memory:');Requests::install($private);Delivery::install($private);
$requests=new Requests($private,600,7200,static fn()=>1000);$delivery=new Delivery($private,600,7200,static fn()=>1000,new \FAS\Marketing\InventoryAlertMessage('https://fixture.example.invalid'));
$r=$requests->request('pipeline@example.invalid',$scope,Requests::CONSENT_VERSION,true);
check($requests->confirm($r['confirm'],$discover),'Verified current server-owned baseline');
check($delivery->attempt($r['id'],$discover,$current,static fn()=>throw new RuntimeException('Unexpected call'))==='no_match','Existing match never emits mock receipt');
$db->exec('PRAGMA query_only=OFF');$insert(['id'=>50,'sku'=>'SYN-50']);$db->exec('PRAGMA query_only=ON');
$payloads=[];$adapter=static function(array $payload)use(&$payloads){$payloads[]=$payload;return ['status'=>'accepted','receipt'=>'mock-catalog-receipt'];};
check($delivery->attempt($r['id'],$discover,$current,$adapter)==='accepted'&&count($payloads)===1&&$payloads[0]['candidate_id']===50,'New exact raw catalog row yields one mock receipt only');
check($delivery->attempt($r['id'],$discover,$current,$adapter)==='inactive','No repeat receipt');
$db->exec('PRAGMA query_only=OFF');$db->exec("UPDATE products SET sku='stale-association' WHERE id=6305");$db->exec('PRAGMA query_only=ON');
check($ids(['manufacturer'=>'Wiseco','search'=>'PWR128101'])===[],'Reviewed drift withheld');
check($ids(['manufacturer'=>'Imported brand','search'=>'Imported123'])===[],'Held reviewed record not matched under raw scope');
$db->exec('PRAGMA query_only=OFF');
$db->exec("WITH RECURSIVE seq(x) AS (SELECT 20000 UNION ALL SELECT x+1 FROM seq WHERE x<30000)
INSERT INTO products(id,sku,name,manufacturer,model,quantity,is_active,show_on_website,price,source)
SELECT x,'LIMIT-'||x,'Synthetic limit row','Limit Make','XYZ123',1,1,1,0,'manual' FROM seq");
$db->exec('PRAGMA query_only=ON');
rejects(fn()=>iterator_to_array($catalog->discover(['manufacturer'=>'Limit Make','search'=>'XYZ123'])),'Bounded coarse input refuses truncated baseline');
$missing=new Catalog(new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_SILENT]));
rejects(fn()=>iterator_to_array($missing->discover($scope)),'Unavailable silent catalog cannot establish empty baseline');
rejects(fn()=>$missing->readCurrent(50),'Unavailable silent catalog cannot become missing ID');
echo "PASS $checks actual catalog adapter and private mock lifecycle checks; no live or provider operations\n";
