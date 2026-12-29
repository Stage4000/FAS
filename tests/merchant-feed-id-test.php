<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../src/utils/MerchantFeedBuilder.php';
require_once __DIR__ . '/../src/models/Product.php';
require_once __DIR__ . '/../includes/sale-helper.php';

use FAS\Utils\{MerchantFeedBuilder, Seo};

$checks = 0;
function checkFeedId($ok, string $message): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    $checks++;
}

// Exercise the real builders without the model constructor's database work.
$model = (new ReflectionClass(FAS\Models\Product::class))->newInstanceWithoutConstructor();
$builder = new MerchantFeedBuilder($model);
$fixture = [
    'name' => 'Synthetic feed identity fixture', 'description' => 'Fixture description.',
    'manufacturer' => 'Fixture maker', 'price' => 100, 'quantity' => 2,
    'condition_name' => 'Used', 'category' => 'motorcycle',
    'image_url' => '/gallery/fixture.jpg', 'model' => 'AB-123',
];
$helmet = array_replace($fixture, ['id' => 6331, 'sku' => '10196 FAS']);
$axle = array_replace($fixture, ['id' => 6333, 'sku' => '10196 FAS']);
$unaffected = array_replace($fixture, ['id' => 17, 'sku' => 'KEEP-17']);
$products = [$helmet, $axle, $unaffected];
$before = $products;
$result = $builder->buildItems($products);
$ids = array_column($result['items'], 'id');
checkFeedId(count($ids) === count(array_unique($ids)), 'Distinct products with the known colliding SKU must have unique feed IDs');
checkFeedId($ids === ['FAS-P6331', 'FAS-P6333', 'KEEP-17'], 'Only the two reviewed product records get permanent feed-only IDs');
checkFeedId($result['skipped'] === [], 'Neither affected listing is dropped');
checkFeedId($products === $before, 'Inventory source rows, including source SKUs, remain unchanged');

foreach ([$helmet, $axle] as $product) {
    $expected = 'FAS-P' . $product['id'];
    $item = $builder->buildItem($product);
    checkFeedId($item['id'] === $expected, 'Single-item build uses the same permanent ID');
    checkFeedId($builder->buildItems([$product])['items'][0]['id'] === $expected, 'ID is stable when the other duplicate is absent');
    $changedSku = array_replace($product, ['sku' => 'CORRECTED-SOURCE-SKU']);
    checkFeedId($builder->buildItem($changedSku)['id'] === $expected, 'Later SKU edits do not churn a migrated feed ID');
    $stringId = array_replace($product, ['id' => (string) $product['id']]);
    checkFeedId($builder->buildItem($stringId)['id'] === $expected, 'Database string IDs use the same mapping');
    $schema = Seo::productSchema($product, [$product['image_url']], ['effective_price' => 100], Seo::productUrl($product), $product['description']);
    checkFeedId($schema['sku'] === '10196 FAS', 'Feed-only identity must not fabricate a storefront SKU');
    checkFeedId($schema['mpn'] === 'AB-123' && $item['mpn'] === 'AB-123', 'Manufacturer identifier is not replaced by a feed ID');
    checkFeedId($item['price'] === '100.00 USD' && $item['availability'] === 'in_stock', 'Price and stock are unchanged');
    checkFeedId($item['link'] === Seo::productUrl($product), 'Canonical product URL is unchanged');
    checkFeedId(strlen($expected) <= 50 && preg_match('/^[A-Za-z0-9_-]+$/', $expected) === 1, 'Mapped ID meets Google length and character guidance');
}

$reversed = $builder->buildItems(array_reverse($products));
checkFeedId(array_column($reversed['items'], 'id') === array_reverse($ids), 'Mapping is independent of feed row order');
foreach ([
    ['sku' => 'KEEP-17', 'ebay_item_id' => 'EBAY-17', 'expected' => 'KEEP-17'],
    ['sku' => '', 'ebay_item_id' => 'EBAY-17', 'expected' => 'EBAY-17'],
    ['sku' => '', 'ebay_item_id' => '', 'expected' => '17'],
    ['sku' => '  KEEP-17  ', 'ebay_item_id' => '', 'expected' => 'KEEP-17'],
] as $case) {
    $row = array_replace($fixture, ['id' => 17, 'sku' => $case['sku'], 'ebay_item_id' => $case['ebay_item_id']]);
    checkFeedId($builder->buildItem($row)['id'] === $case['expected'], 'Unmapped products retain the existing ID fallback and whitespace rules');
}

// Future unknown duplicate source IDs must be visible as an explicit
// diagnostic. The internal receipt keeps every offer, not a guessed winner.
$unknownA = array_replace($fixture, ['id'=>99001, 'sku'=>'UNREVIEWED-COLLISION']);
$unknownB = array_replace($fixture, ['id'=>99002, 'sku'=>' UNREVIEWED-COLLISION ']);
$unknownProducts = [$unknownA,$unaffected,$unknownB];
$unknownBefore = $unknownProducts;
$unknown = $builder->buildItems($unknownProducts);
$expectedCollision = [['feed_id'=>'UNREVIEWED-COLLISION','product_ids'=>['99001','99002']]];
checkFeedId($unknown['collisions'] === $expectedCollision,'Unknown duplicate reports both exact product IDs');
checkFeedId(count($unknown['items']) === 3 && $unknown['skipped'] === [],'Unknown duplicate receipt retains all offers and is not an implicit skip');
checkFeedId($unknownProducts === $unknownBefore,'Duplicate diagnostic does not mutate source identity');
checkFeedId($builder->buildItems(array_reverse($unknownProducts))['collisions'] === $expectedCollision,'Duplicate receipt is order independent');
checkFeedId($builder->buildItems([$unknownA,$unaffected])['collisions'] === [],'Presence of one source SKU is not a collision');
checkFeedId($builder->buildItems($products)['collisions'] === [],'Previously reviewed explicit mapping still has no collision');
$namespaceClash = array_replace($fixture,['id'=>99003,'sku'=>'FAS-P6331']);
checkFeedId($builder->buildItems([$helmet,$namespaceClash])['collisions'] === [['feed_id'=>'FAS-P6331','product_ids'=>['6331','99003']]],'Unreviewed source SKU conflicting with established mapped ID is warned, never reminted');
$numeric = array_replace($fixture,['id'=>99004,'sku'=>'17']);
$numericPadded = array_replace($fixture,['id'=>99005,'sku'=>'017']);
checkFeedId($builder->buildItems([$numeric,$numericPadded])['collisions'] === [],'Distinct numeric-string offer IDs remain distinct');

// Held 10412 FAS collision mapping proposal: both offers were observed
// sharing one new ID in the latest public snapshot. The actual item facts
// below come from that authorized public receipt; no private rows are used.
$fender = array_replace($fixture, ['id'=>6564,'sku'=>'10412 FAS','name'=>'Kawasaki KX250/KX450 Acerbis green front fender','manufacturer'=>'Acerbis','model'=>'2449500006','price'=>29.95,'sale_price'=>26.06,'quantity'=>1]);
$cowling = array_replace($fixture, ['id'=>6563,'sku'=>'10412 FAS','name'=>'Suzuki GSX-R750 right cowling','manufacturer'=>'Suzuki','model'=>'94490-02H20-YBA','price'=>309.95,'sale_price'=>269.66,'quantity'=>1]);
$newProducts=[$helmet,$axle,$unaffected,$fender,$cowling];
$newBefore=$newProducts;
$newItems=$builder->buildItems($newProducts);
checkFeedId(array_column($newItems['items'],'id')===['FAS-P6331','FAS-P6333','KEEP-17','FAS-P6564','FAS-P6563'],'Exactly the two newly reviewed IDs receive stable new mappings, prior IDs unchanged');
checkFeedId($newItems['collisions']===[] && $newItems['skipped']===[] && $newProducts===$newBefore,'Both offers are kept without source mutation or collision');
foreach ([$fender,$cowling] as $p) {
    $id='FAS-P'.$p['id'];
    $item=$builder->buildItem($p);
    checkFeedId($item['id']===$id && $builder->buildItems([$p])['items'][0]['id']===$id,'Mapping is permanent even if the paired item disappears');
    checkFeedId($builder->buildItem(array_replace($p,['sku'=>'SOURCE-CORRECTION']))['id']===$id,'Later source SKU correction does not churn mapped Merchant identity');
    $schema=Seo::productSchema($p,[$p['image_url']],['effective_price'=>$p['sale_price']],Seo::productUrl($p),$p['description']);
    checkFeedId($schema['sku']==='10412 FAS' && $item['mpn']===$p['model'],'Actual source SKU and manufacturer identifier are not changed into the Merchant ID');
    checkFeedId($item['link']===Seo::productUrl($p) && $item['availability']==='in_stock','Canonical link and stock are unchanged');
    checkFeedId($item['price']===number_format($p['price'],2,'.','').' USD' && $item['sale_price']===number_format($p['sale_price'],2,'.','').' USD','Exact offer price and sale price preserved');
}
checkFeedId(array_column($builder->buildItems(array_reverse($newProducts))['items'],'id')===array_reverse(array_column($newItems['items'],'id')),'Mapping does not depend on row ordering');
$clash = array_replace($fixture,['id'=>99006,'sku'=>'FAS-P6563']);
checkFeedId($builder->buildItems([$cowling,$clash])['collisions'] === [['feed_id'=>'FAS-P6563','product_ids'=>['6563','99006']]],'A future collision with a newly mapped ID is blocked, not reassigned');

// Full-catalog acceptance reproduces 678 previously unique offers and
// two newly observed records sharing the same SKU. Compare by canonical URL,
// never by the duplicated preimage g:id (which would silently lose a row).
$imageRules=require __DIR__.'/../src/utils/merchant-feed-image-pairs.php';
$galleryRules=require __DIR__.'/../src/utils/merchant-feed-gallery-rules.php';
foreach (['10412 FAS','FAS-P6563','FAS-P6564'] as $id) {
    checkFeedId(!isset($imageRules[$id]) && !isset($galleryRules[$id]),'No existing feed-keyed image substitution is lost or inherited for '.$id);
}
$singleRule=$imageRules['10103 FAS'][0];
$singleImage=array_replace($fixture,['id'=>100001,'sku'=>'10103 FAS','name'=>'Synthetic mapped image baseline',
    'image_url'=>$singleRule[0],'images'=>json_encode(['/gallery/side-b.jpg','/gallery/side-a.jpg'])]);
$gallery=$galleryRules['0008 FAS'];
$galleryItem=array_replace($fixture,['id'=>100002,'sku'=>'0008 FAS','name'=>'Synthetic promoted gallery baseline',
    'image_url'=>$gallery['primary'][0],
    'images'=>json_encode([$gallery['omit'][1],$imageRules['0008 FAS'][2][0],$imageRules['0008 FAS'][3][0],$imageRules['0008 FAS'][4][0]])]);
$largeBaseline=[$helmet,$axle,$unaffected,$singleImage,$galleryItem];
for ($i=0;$i<673;$i++) {
    $pid=100100+$i;
    $largeBaseline[]=array_replace($fixture,['id'=>$pid,'sku'=>'STABLE-FIXTURE-'.$pid,'name'=>'Synthetic catalog item '.$pid,
        'image_url'=>'/gallery/'.$pid.'-lead.jpg','images'=>json_encode(['/gallery/'.$pid.'-side-b.jpg','/gallery/'.$pid.'-side-a.jpg'])]);
}
$fender=array_replace($fender,['image_url'=>'/gallery/6564-lead.jpg','images'=>json_encode(['/gallery/6564-side-b.jpg','/gallery/6564-side-a.jpg'])]);
$cowling=array_replace($cowling,['image_url'=>'/gallery/6563-lead.jpg','images'=>json_encode(['/gallery/6563-side-b.jpg','/gallery/6563-side-a.jpg'])]);
$largeCandidate=array_merge($largeBaseline,[$fender,$cowling]);$sourceBefore=$largeCandidate;
$baselineItems=$builder->buildItems($largeBaseline);$afterItems=$builder->buildItems($largeCandidate);
$byUrl = static function(array $items): array {
    $indexed=[];
    foreach ($items as $item) {
        if (isset($indexed[$item['link']])) throw new RuntimeException('Duplicate canonical fixture URL');
        $indexed[$item['link']]=$item;
    }
    return $indexed;
};
$baselineByUrl=$byUrl($baselineItems['items']);$afterByUrl=$byUrl($afterItems['items']);
checkFeedId(count($baselineByUrl)===678 && count(array_unique(array_column($baselineItems['items'],'id')))===678,'All 678 prior canonical URLs and IDs are unique');
checkFeedId(count($afterByUrl)===680 && count(array_unique(array_column($afterItems['items'],'id')))===680,'Both new offers survive with unique IDs, 680 canonical URLs total');
checkFeedId($afterItems['collisions']===[] && $afterItems['skipped']===[] && $sourceBefore===$largeCandidate,'No collision, skip or source mutation in full synthetic catalog');
checkFeedId(array_intersect_key($afterByUrl,$baselineByUrl)===$baselineByUrl,'Every single prior ID-to-URL and entire prior offer payload including ordered images is unchanged');
$singleOut=$afterByUrl[Seo::productUrl($singleImage)];
checkFeedId($singleOut['image_link']===$singleRule[1] && $singleOut['additional_image_links']===['https://flipandstrip.com/gallery/side-b.jpg','https://flipandstrip.com/gallery/side-a.jpg'],'Prior verified lead image upgrade and side-image order preserved');
$galleryOut=$afterByUrl[Seo::productUrl($galleryItem)];
checkFeedId($galleryOut['image_link']===$gallery['primary'][2] && $galleryOut['additional_image_links']===[$imageRules['0008 FAS'][2][1],$imageRules['0008 FAS'][3][1]],'Prior verified gallery promotion, exact omission and survivor order preserved');
$preImageByUrl=$baselineByUrl;
foreach ([$fender,$cowling] as $row) {
    $pid=$row['id']; $url=Seo::productUrl($row); $candidate=$afterByUrl[$url];
    // Independently exercise the unassigned-SKU fallback on an unmapped
    // synthetic internal identity, then restore only the expected fixture
    // canonical URL. Neither old nor new SKU has a keyed photo rule.
    $proxyRow=array_replace($row,['id'=>900000+$pid]);
    $preImage=$builder->buildItem($proxyRow);
    checkFeedId($preImage['id']==='10412 FAS','Unassigned fallback reproduces the old duplicate for '.$pid);
    $preImage['link']=$url;
    $preImageByUrl[$url]=$preImage;
    checkFeedId($candidate['id']==='FAS-P'.$pid
        && $candidate['image_link']==='https://flipandstrip.com/gallery/'.$pid.'-lead.jpg'
        && $candidate['additional_image_links']===['https://flipandstrip.com/gallery/'.$pid.'-side-b.jpg','https://flipandstrip.com/gallery/'.$pid.'-side-a.jpg'],
        'New exact offer '.$pid.' survives by URL with original lead and ordered additional images');
    $preImage['id']='FAS-P'.$pid;
    checkFeedId($preImage===$candidate,'Every non-ID field of new offer '.$pid.' matches independent fallback preimage');
}
checkFeedId(count($preImageByUrl)===680 && count(array_unique(array_column($preImageByUrl,'id')))===679,
    'Comparison keys preserve both exact duplicate preimage rows (680 URLs, 679 unique IDs)');
checkFeedId(array_keys(array_diff_key($afterByUrl,$baselineByUrl))===[Seo::productUrl($fender),Seo::productUrl($cowling)],'Only the two exact new URL records are added');

echo "PASS $checks merchant feed ID assertions; no database or network used.\n";
