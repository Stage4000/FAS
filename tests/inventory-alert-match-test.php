<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);

require_once __DIR__.'/../src/marketing/InventoryAlertMatch.php';
require_once __DIR__.'/../src/models/Product.php';

use FAS\Marketing\InventoryAlertMatch as AlertMatch;
use FAS\Models\Product;

$checks=0;
function check(bool $value,string $message):void {
    global $checks;
    if(!$value)throw new RuntimeException($message);
    $checks++;
}
function rejects(callable $f,string $message):void {
    try {$f();} catch(InvalidArgumentException|RuntimeException $error){check(true,$message);return;}
    throw new RuntimeException($message);
}
$scope=['manufacturer'=>'Fixture Make','search'=>'MPN-AB 44122'];
$canonical=['manufacturer'=>'fixture make','search'=>'mpnab44122'];
check(AlertMatch::scope($scope)===$canonical,'Canonical exact hyphen/space identifier and manufacturer');
check(AlertMatch::scope(['search'=>'mpnab44122','manufacturer'=>' FIXTURE MAKE '])===$canonical,'Equivalent scope identity');
check(AlertMatch::catalogPath($scope)==='/products?manufacturer=fixture%20make&search=mpnab44122','Safe same-origin catalog path');
foreach([
    [],['search'=>'MPNAB44122'],['search'=>'','manufacturer'=>'Fixture Make'],
    ['search'=>'MPNAB44122','manufacturer'=>[]],['search'=>['MPNAB44122'],'manufacturer'=>'Fixture Make'],
    ['search'=>'MPN/AB/44122','manufacturer'=>'Fixture Make'],['search'=>'UNKNOWN','manufacturer'=>'Fixture Make'],
    ['search'=>'MPNAB44122','manufacturer'=>'N/A'],['search'=>'MPNAB44122','manufacturer'=>'https://example.invalid'],
    ['search'=>'MPNAB44122','manufacturer'=>'<b>Fixture Make</b>'],
    ['search'=>'MPNAB44122','manufacturer'=>"Fixture\x00Make"],['search'=>str_repeat('a',71),'manufacturer'=>'Fixture Make'],
    $scope+['cat1'=>1],$scope+['category'=>'motorcycle'],$scope+['model'=>'ABC'],
    $scope+['collection'=>'recent'],$scope+['url'=>'https://example.invalid'],
    $scope+['no_results'=>true],$scope+['show_hidden'=>'1'],
] as $invalid)rejects(fn()=>AlertMatch::scope($invalid),'Unsupported, malformed or broadened scope refused');
$base=['id'=>1,'sku'=>'SYN-1','source'=>'manual','ebay_item_id'=>null,'manufacturer'=>'Fixture Make','model'=>'MPN-AB-44122',
    'price'=>100,'sale_price'=>null,'quantity'=>1,'is_active'=>1,'show_on_website'=>1];
$row=fn(array $changes=[]):array=>array_replace($base,$changes);
$eligible=[
    $row(),
    $row(['id'=>2,'sku'=>'SYN-2','model'=>'mpnab44122']),
    $row(['id'=>3,'sku'=>'MPN AB 44122','model'=>'different']),
    $row(['id'=>4,'sku'=>'SYN-4','model'=>'MPN AB 44122','price'=>'invalid','website_override_cents'=>6599]),
];
$others=[
    $row(['id'=>5,'model'=>'MPN/AB/44122']),$row(['id'=>6,'model'=>'MPNAB44122ZZ']),
    $row(['id'=>7,'model'=>'different','name'=>'MPNAB44122 title only']),
    $row(['id'=>8,'manufacturer'=>'Other Make']),$row(['id'=>9,'quantity'=>0]),
    $row(['id'=>10,'is_active'=>0]),$row(['id'=>11,'show_on_website'=>0]),
    $row(['id'=>12,'price'=>'invalid']),$row(['id'=>13,'price'=>0]),
    $row(['id'=>14,'sale_price'=>'invalid']),$row(['id'=>15,'website_override_cents'=>'INVALID']),
    $row(['id'=>16,'website_override_cents'=>0]),$row(['id'=>17,'sku'=>'']),
    $row(['id'=>18,'sku'=>['malformed']]),$row(['id'=>19,'quantity'=>-1]),
    $row(['id'=>20,'manufacturer'=>"Fixture Make\xFF"]),$row(['id'=>21,'model'=>"\xFF",'sku'=>'MPNAB44122']),
    $row(['id'=>22,'price'=>NAN]),$row(['id'=>23,'quantity'=>'1.5']),
    $row(['id'=>24,'source'=>'']),$row(['id'=>25,'ebay_item_id'=>[]]),
];
$snapshot=AlertMatch::snapshot($scope,array_merge(array_reverse($eligible),$others));
check(array_keys($snapshot['matches'])===[1,2,3,4],'Only exact visible, active, available authoritative-price matches');
check($snapshot===AlertMatch::snapshot($canonical,array_merge($eligible,$others)),'Snapshot stable under row order and canonical equivalents');
check(count(array_unique($snapshot['matches']))===4,'Distinct eligible listing fingerprints');
$known=$row(['id'=>6305,'sku'=>'10171 FAS','manufacturer'=>'Legacy brand','model'=>'Legacy123']);
$reviewedScope=['manufacturer'=>'Wiseco','search'=>'PWR128101'];
check(array_keys(AlertMatch::snapshot($reviewedScope,[$known])['matches'])===[6305],'Exact reviewed source identifier matches despite imported legacy fields');
check(AlertMatch::snapshot(['manufacturer'=>'Legacy brand','search'=>'Legacy123'],[$known])['matches']===[],'Reviewed source identifier takes priority');
$drift=array_replace($known,['sku'=>'changed']);
check(AlertMatch::snapshot($reviewedScope,[$drift])['matches']===[],'Held reviewed source drift cannot create false match');
$initial=AlertMatch::snapshot($scope,[$eligible[0],$others[4]]);
$new=AlertMatch::snapshot($scope,[$row(['sku'=>'changed']),$eligible[1],$row(['id'=>9,'sku'=>'SYN-9'])]);
$diff=AlertMatch::newlyEligible($initial,$new);
check(array_keys($diff)===[2,9],'New and newly available listing IDs only; changed existing SKU is not new');
check(AlertMatch::newlyEligible($new,$new)===[],'Repeated discovery of same snapshot creates no new result');
check(AlertMatch::stillEligible($scope,2,$diff[2],$eligible[1]),'Recheck exact current identity');
foreach(['sku'=>'changed','quantity'=>0,'show_on_website'=>0,'is_active'=>0,'price'=>'invalid','model'=>'OTHER',
    'manufacturer'=>'Another','source'=>'ebay','ebay_item_id'=>'changed'] as $field=>$value) {
    check(!AlertMatch::stillEligible($scope,2,$diff[2],array_replace($eligible[1],[$field=>$value])),'Changed or unavailable current row suppresses '.$field);
}
check(!AlertMatch::stillEligible($scope,2,$diff[2],$eligible[0]),'Different ID cannot reuse another fingerprint');
rejects(fn()=>AlertMatch::newlyEligible([1=>'bad'],$snapshot),'Malformed baseline rejected');
rejects(fn()=>AlertMatch::newlyEligible(AlertMatch::snapshot(['manufacturer'=>'Other Make','search'=>'mpnab44122'],[]),$snapshot),'Different scope baseline cannot authorize new matches');
check(!AlertMatch::stillEligible(['manufacturer'=>'Fixture Make','search'=>'SYN-2'],2,$diff[2],$eligible[1]),'A different exact request cannot reuse another scope fingerprint');
rejects(fn()=>AlertMatch::snapshot($scope,[$eligible[0],$eligible[0]]),'Duplicate eligible identities rejected');
$many=(function()use($row){for($i=1;$i<=501;$i++)yield $row(['id'=>$i,'sku'=>'SYN-'.$i]);})();
rejects(fn()=>AlertMatch::snapshot($scope,$many),'Eligible scope cap refuses instead of silently truncating');
$scan=(function()use($row){for($i=1;$i<=10001;$i++)yield $row(['id'=>$i,'quantity'=>0]);})();
rejects(fn()=>AlertMatch::snapshot($scope,$scan),'Scan cap refuses instead of silently truncating');

// Actual catalog model for the supported plain manufacturer + exact search
// scope: the broader public search may include title/prefix matches, which
// must not become inventory-alert matches. Read only synthetic source rows.
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec(file_get_contents(__DIR__.'/fixtures/security-catalog.sql'));
$db->exec('DELETE FROM products');
$db->exec('ALTER TABLE products ADD COLUMN website_override_cents INTEGER');
$insert=$db->prepare('INSERT INTO products(id,sku,source,ebay_item_id,manufacturer,model,price,sale_price,quantity,is_active,show_on_website,name,description,created_at,website_override_cents) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
foreach(array_merge($eligible,$others) as $r){
    // Actual SQLite source-shaped rows only; malformed arbitrary PHP values
    // are already exercised above and not coerced into a database fixture.
    if(!is_string($r['sku']) || !is_string($r['manufacturer']) || !is_string($r['model'])
        || preg_match('//u',$r['manufacturer'])!==1 || preg_match('//u',$r['model'])!==1
        || !is_int($r['quantity']) || !is_finite((float)$r['price']) || is_array($r['ebay_item_id']))continue;
    $insert->execute([$r['id'],$r['sku'],$r['source'],$r['ebay_item_id'],$r['manufacturer'],$r['model'],$r['price'],$r['sale_price'],
        $r['quantity'],$r['is_active'],$r['show_on_website'],$r['name']??'Synthetic part','Synthetic fixture','2026-01-01',$r['website_override_cents']??null]);
}
$catalog=new Product($db);
$before=$db->query('SELECT * FROM products ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$found=$catalog->getAllByEbayCategory(1,0,null,null,null,$canonical['search'],$canonical['manufacturer'],false);
$ids=array_map(static fn($r)=>(int)$r['id'],$found);
check(in_array(7,$ids,true) && in_array(6,$ids,true),'Actual ranked search includes title and prefix suggestions');
check(array_keys(AlertMatch::snapshot($scope,$found)['matches'])===[1,2,3,4],'Alert filter is stricter than actual public ranked search');
check($db->query('SELECT * FROM products ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$before,'Matching and catalog reads never change source rows');
check($db->query("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE '%alert%' OR name LIKE 'growth_%'")->fetchColumn()==0,'Matcher creates no queue or subscriber data');
echo "PASS $checks dormant inventory-alert matching checks; no enrollment or delivery\n";
