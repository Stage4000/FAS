<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../src/marketing/InventoryAlertCatalog.php';
require_once __DIR__.'/../src/marketing/InventoryAlertDelivery.php';
require_once __DIR__.'/../src/models/Product.php';
use FAS\Marketing\InventoryAlertCategoryScope as Category;
use FAS\Marketing\InventoryAlertCatalog as Catalog;
use FAS\Marketing\InventoryAlertMatch as Rules;
use FAS\Marketing\InventoryAlertRequests as Requests;
use FAS\Marketing\InventoryAlertDelivery as Delivery;
use FAS\Utils\CatalogCategoryGroups;
$checks=0;
function check(bool $condition,string $reason):void{global $checks;if(!$condition)throw new RuntimeException($reason);$checks++;}
function rejects(callable $f,string $reason):void{try{$f();}catch(InvalidArgumentException|RuntimeException $e){check(true,$reason);return;}throw new RuntimeException($reason);}
$node=static fn(int $id,string $name,array $children=[]):array=>['id'=>$id,'name'=>$name,'children'=>$children];
$tree=[
    $node(1,'Other',[$node(11,'HONDA',[$node(111,'XR'),$node(112,'xr'),$node(113,'XR-100'),$node(114,'XR 100')])]),
    $node(2,'OTHER',[$node(21,'Honda',[$node(211,'Xr')])]),
    $node(3,'Motorcycle',[$node(31,'Honda',[$node(311,'XR')])]),
];
$original=$tree;
$category=Category::resolve(['cat1'=>2,'cat2'=>21,'cat3'=>211],$tree);
check($category['selected']===['1','11','111']&&$category['labels']===['other','honda','xr'],'Public canonical alias group retained without inferring fitment');
check($category['paths']===[['1','11','111'],['1','11','112'],['2','21','211']],'Exact raw ancestry for all verified source aliases');
check(Category::resolve(['cat3'=>'211'],$tree)===$category&&Category::resolve(['cat3'=>111],$tree)===$category,'Equivalent legacy aliases and leaf-only canonicalize one scope');
check(Category::resolve(['cat1'=>3,'cat3'=>311],$tree)['paths']===[['3','31','311']],'Same name under another root remains separate');
check(Category::resolve(['cat3'=>113],$tree)['paths']===[['1','11','113']],'Punctuation-distinct sibling stays independent');
check($tree===$original,'Raw taxonomy unchanged');
foreach([[],['cat1'=>999],['cat3'=>999],['cat1'=>3,'cat3'=>111],['cat2'=>31,'cat3'=>211],['cat1'=>111],['cat1'=>[1]],['cat3'=>'00111'],['category'=>'Other']] as $bad){
    rejects(fn()=>Category::resolve($bad,$tree),'Invalid/contradictory category never widens');
}
$duplicate=$tree;$duplicate[]= $node(1,'Duplicate');
rejects(fn()=>Category::resolve(['cat3'=>111],$duplicate),'Ambiguous source category identity rejected');
$changed=$tree;$changed[0]['children'][0]['children'][]=$node(115,'XR');
rejects(fn()=>Category::assertCurrent($category,$changed),'Added source alias does not broaden existing request');
$renamed=$tree;$renamed[0]['children'][0]['children'][0]['name']='Different';
rejects(fn()=>Category::assertCurrent($category,$renamed),'Changed source name cannot retain stale category authority');
$missing=$category;array_pop($missing['paths']);
rejects(fn()=>Category::assertCurrent($missing,$tree),'Stored alias loss does not become a silent partial match');
$scope=['manufacturer'=>'Fixture Make','search'=>'MPN-1234','category_scope'=>$category];
check(Rules::catalogPath($scope)==='/products?manufacturer=fixture%20make&search=mpn1234&cat1=1&cat2=11&cat3=111','Same-origin path retains exact selected canonical category, no client URL');
$db=new PDO('sqlite::memory:');$db->exec(file_get_contents(__DIR__.'/../database/schema.sqlite.sql'));
$cols=array_column($db->query('PRAGMA table_info(products)')->fetchAll(PDO::FETCH_ASSOC),'name');
if(!in_array('website_override_cents',$cols,true))$db->exec('ALTER TABLE products ADD COLUMN website_override_cents INTEGER');
$base=['id'=>10,'sku'=>'SYN-10','name'=>'Fixture listing','manufacturer'=>'Fixture Make','model'=>'MPN-1234','price'=>100,'quantity'=>1,'is_active'=>1,'show_on_website'=>1,'source'=>'manual','ebay_store_cat1_id'=>1,'ebay_store_cat2_id'=>11,'ebay_store_cat3_id'=>111];
$insert=static function(array $changes)use($db,$base):void{
    $row=array_replace($base,$changes);$db->prepare('INSERT INTO products('.implode(',',array_keys($row)).') VALUES('.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
};
foreach([
    [],['id'=>11,'sku'=>'SYN-11','ebay_store_cat1_id'=>2,'ebay_store_cat2_id'=>21,'ebay_store_cat3_id'=>211],
    ['id'=>12,'sku'=>'SYN-12','ebay_store_cat1_id'=>3,'ebay_store_cat2_id'=>31,'ebay_store_cat3_id'=>311],
    ['id'=>13,'sku'=>'SYN-13','ebay_store_cat3_id'=>113],['id'=>14,'sku'=>'SYN-14','ebay_store_cat1_id'=>1,'ebay_store_cat2_id'=>21,'ebay_store_cat3_id'=>211],
    ['id'=>15,'sku'=>'SYN-15','model'=>'MPN1234-extra'],['id'=>16,'sku'=>'SYN-16','model'=>'different','name'=>'MPN1234 title only'],
    ['id'=>17,'sku'=>'SYN-17','quantity'=>0],['id'=>18,'sku'=>'SYN-18','show_on_website'=>0],
    ['id'=>19,'sku'=>'SYN-19','price'=>0],['id'=>20,'sku'=>'SYN-20','ebay_store_cat3_id'=>null]
] as $changes)$insert($changes);
$sourceRows=static fn()=>$db->query('SELECT * FROM products ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$model=new FAS\Models\Product($db);
$before=$sourceRows();$db->exec('PRAGMA query_only=ON');
$grouped=CatalogCategoryGroups::selection(CatalogCategoryGroups::groupSiblings($tree),[2,21,211])['scope'];
$public=array_column($model->getAllByEbayCategory(1,50,$grouped[0],$grouped[1],$grouped[2],'MPN1234','Fixture Make'), 'id');
check(in_array(10,$public,true)&&in_array(11,$public,true)&&!in_array(12,$public,true)&&!in_array(13,$public,true),'Actual public model category alias selection matches verified leaves, rejects other branches');
$catalog=new Catalog($db,static function()use(&$tree){return $tree;});
$discover=[$catalog,'discover'];$current=[$catalog,'readCurrent'];
$baseline=Rules::snapshot($scope,$catalog->discover($scope));
check(array_keys($baseline['matches'])===[10,11],'Only exact source ancestry, exact identifier, visible stocked purchasable rows eligible');
check($sourceRows()===$before,'Read-only category scope does not mutate source inventory');
check(Rules::snapshot($scope,[$catalog->readCurrent(10)])['matches']===[],'Rows without current trusted taxonomy proof cannot authorize category alert');
check(Rules::stillEligible($scope,10,$baseline['matches'][10],$catalog->readCurrent(10,$scope)),'Current trusted catalog proof and exact item path agree');
check(!Rules::stillEligible($scope,10,$baseline['matches'][10],array_replace($catalog->readCurrent(10,$scope),['ebay_store_cat1_id'=>2,'ebay_store_cat2_id'=>21,'ebay_store_cat3_id'=>211])),'Category alias change on the same item cannot reuse original source fingerprint');
rejects(fn()=>iterator_to_array((new Catalog($db))->discover($scope)),'Missing trusted current category tree fails closed');
$tree=$changed;rejects(fn()=>iterator_to_array($catalog->discover($scope)),'Changed alias group prevents a broadened baseline');
rejects(fn()=>$catalog->readCurrent(10,$scope),'Changed alias group vetoes current item read');
$tree=$original;
$private=new PDO('sqlite::memory:');Requests::install($private);Delivery::install($private);
$requests=new Requests($private,600,7200,static fn()=>1000);$delivery=new Delivery($private,600,7200,static fn()=>1000,new \FAS\Marketing\InventoryAlertMessage('https://fixture.example.invalid'));
$r=$requests->request('filtered@example.invalid',$scope,Requests::CONSENT_VERSION,true);
check($requests->confirm($r['confirm'],$discover),'Verified category scope activates exact bounded baseline');
check($delivery->attempt($r['id'],$discover,$current,static fn()=>throw new RuntimeException('Unexpected call'))==='no_match','Prior matching inventory does not trigger');
$db->exec('PRAGMA query_only=OFF');
$insert(['id'=>50,'sku'=>'SYN-50','ebay_store_cat1_id'=>3,'ebay_store_cat2_id'=>31,'ebay_store_cat3_id'=>311]);
$insert(['id'=>51,'sku'=>'SYN-51','ebay_store_cat1_id'=>2,'ebay_store_cat2_id'=>21,'ebay_store_cat3_id'=>211]);$db->exec('PRAGMA query_only=ON');
$calls=0;$adapter=static function(array $payload)use(&$calls){$calls++;if($payload['candidate_id']!==51)throw new RuntimeException('Wrong candidate');return ['status'=>'accepted','receipt'=>'fixture-receipt'];};
check($delivery->attempt($r['id'],$discover,$current,$adapter)==='accepted'&&$calls===1,'Only newly eligible exact category alias yields one mock receipt');
$r=$requests->request('drift@example.invalid',$scope,Requests::CONSENT_VERSION,true);
check($requests->confirm($r['confirm'],$discover),'Second verified synthetic request obtains own baseline');
$db->exec('PRAGMA query_only=OFF');$insert(['id'=>52,'sku'=>'SYN-52']);$db->exec('PRAGMA query_only=ON');
$reads=0;$driftCurrent=static function(int $id,array $s)use(&$reads,&$tree,$changed,$catalog){
    if(++$reads>1)$tree=$changed;
    return $catalog->readCurrent($id,$s);
};
check($delivery->attempt($r['id'],$discover,$driftCurrent,$adapter)==='withdrawn'&&$calls===1,'Taxonomy drift between discovery and pre-call read withdraws the reserved claim without adapter');
echo "PASS $checks scoped category and actual catalog lifecycle checks; no real mail or taxonomy provider.\n";
