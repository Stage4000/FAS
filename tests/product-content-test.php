<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../src/utils/ProductContentQuality.php';
require_once __DIR__.'/../src/models/Product.php';
require_once __DIR__.'/../src/utils/MerchantFeedBuilder.php';
require_once __DIR__.'/../includes/sale-helper.php';
use FAS\Utils\{ProductContent, ProductContentQuality, Seo, MerchantFeedBuilder};
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec(file_get_contents(__DIR__.'/fixtures/security-catalog.sql'));
$model=new FAS\Models\Product($db);
$product=$model->getById(1);
$checks=0;
function contentCheck($ok,$message) { global $checks; if (!$ok) throw new RuntimeException($message); $checks++; }
function contentReject(callable $action,string $class,string $message) {
    try { $action(); } catch (Throwable $e) { contentCheck($e instanceof $class,$message.' ('.get_class($e).')'); return; }
    throw new RuntimeException($message.' was accepted');
}
contentCheck(ProductContent::applyPublished($db,[$product])===[$product],'Uninitialized feature preserves existing storefront');
contentCheck(!ProductContent::installed($db),'Read path never creates schema');
ProductContent::install($db); ProductContent::install($db);
contentCheck(ProductContent::installed($db),'Initialization is repeatable');
$hash=ProductContent::sourceHash($product);
$copy=['description'=>"Synthetic test part for fixture-only validation.\n".rtrim(str_repeat('Verified fixture detail, with complete included-pieces and condition notes. ',5)),
    'seo_title'=>'Synthetic test part | Fixture','seo_description'=>'Reviewed synthetic description for isolated tests.'];
ProductContent::save($db,1,0,$hash,'draft',$copy,7);
contentCheck(!isset(ProductContent::applyPublished($db,[$product])[0]['storefront_description']),'Draft never leaks into public content');
contentCheck(ProductContent::state($product,ProductContent::get($db,1))==='Draft only','Draft state recorded');
contentReject(fn()=>ProductContent::save($db,1,0,$hash,'publish',$copy,7),DomainException::class,'Concurrent stale review rejected');
contentCheck((int)ProductContent::get($db,1)['revision']===1,'Conflict does not increment revision');
ProductContent::save($db,1,1,$hash,'publish',$copy,7);
$published=ProductContent::applyPublished($db,[$product])[0];
contentCheck($published['storefront_description']===$copy['description'],'Published description applied');
contentCheck($model->getAllVisibleForFeed()[0]['storefront_description']===$copy['description'],'Feed inventory automatically gets published review');
contentCheck($model->getById(1)['description']===$product['description'],'Source description never overwritten');
contentCheck(Seo::productUrl($published)===Seo::productUrl($product),'Editorial review preserves canonical URL and slug');
$schema=Seo::productSchema($published,[$product['image_url']],['effective_price'=>100],Seo::productUrl($product),'ignored');
$feed=(new MerchantFeedBuilder($model))->buildItem($published);
contentCheck($schema['description']===$feed['description'] && mb_strlen($schema['description'])>160,'Schema/feed share full reviewed content beyond snippet length');
contentCheck($schema['offers']['price']==='100.00' && $feed['price']==='100.00 USD','Review does not change prices');
$draft=$copy; $draft['description']='Another draft awaiting review.';
ProductContent::save($db,1,2,$hash,'draft',$draft,8);
contentCheck(ProductContent::applyPublished($db,[$product])[0]['storefront_description']===$copy['description'],'Editing a draft preserves published content');
contentCheck(ProductContent::state($product,ProductContent::get($db,1))==='Unpublished changes','Unpublished changes visible to editors');
$model->update(1,['description'=>'Changed by synthetic import','name'=>'Synthetic test part','model'=>'2203143']);
$changed=$model->getById(1);
contentCheck(ProductContent::applyPublished($db,[$changed])[0]['storefront_description']===$copy['description'],'Model update used by imports cannot overwrite reviewed text');
contentCheck(ProductContent::state($changed,ProductContent::get($db,1))==='Source changed','Source change triggers review warning');
contentReject(fn()=>ProductContent::save($db,1,3,$hash,'publish',$copy,7),DomainException::class,'Changed source blocks stale publication');
$newHash=ProductContent::sourceHash($changed);
$model->update(1,['price'=>120,'quantity'=>2]);
contentCheck(ProductContent::sourceHash($model->getById(1))===$newHash,'Stock and price refreshes do not create false editorial changes');
foreach (['name','description','manufacturer','model','condition_name','category','image_url','images'] as $field) {
    $variant=$changed; $variant[$field]='different';
    contentCheck(ProductContent::sourceHash($variant)!==$newHash,'Review fingerprint covers '.$field);
}
ProductContent::save($db,1,3,$newHash,'withdraw',[],7);
contentCheck(!isset(ProductContent::applyPublished($db,[$changed])[0]['storefront_description']),'Explicit withdrawal restores source');
contentCheck(ProductContent::decode(ProductContent::get($db,1)['draft_json'])===$draft,'Withdrawal preserves saved draft');
foreach ([
    ['description'=>str_repeat('x',5001)],['description'=>'<script>alert(1)</script>'],
    ['description'=>["bad"]],['description'=>"bad\0text"],['description'=>''],
    ['description'=>'OK','seo_title'=>str_repeat('x',111)],['description'=>'OK','seo_description'=>str_repeat('x',161)]
] as $invalid) contentReject(fn()=>ProductContent::save($db,1,4,$newHash,'publish',$invalid,7),InvalidArgumentException::class,'Invalid content rejected');
contentReject(fn()=>ProductContent::save($db,1,4,$newHash,'delete',[],7),InvalidArgumentException::class,'Unknown action rejected');
$db->exec('UPDATE products SET is_active=0 WHERE id=1');
contentReject(fn()=>ProductContent::save($db,1,4,$newHash,'draft',$draft,7),InvalidArgumentException::class,'Inactive product rejects review writes');
$db->exec('UPDATE products SET is_active=1 WHERE id=1');
contentCheck((int)$db->query('SELECT COUNT(*) FROM product_content_history')->fetchColumn()===4,'Only successful changes have audit events');
$latest=$model->getById(1);
ProductContent::save($db,1,4,ProductContent::sourceHash($latest),'publish',$copy,7);
$db->exec("UPDATE product_content_reviews SET published_json='invalid'");
contentReject(fn()=>ProductContent::applyPublished($db,[$latest]),JsonException::class,'Corrupt review fails rather than reverting to incorrect source copy');
$db->exec("UPDATE product_content_reviews SET published_json=NULL");
$legacy='Fixture product. Please visit our eBay Store for more parts! Later facts: includes bracket; scratched on left side.';
$clean=Seo::cleanProductSeoDescription($legacy);
contentCheck(str_contains($clean,'Later facts: includes bracket; scratched on left side'),'Boilerplate cleanup retains later item facts');
contentCheck(!str_contains($clean,'Please visit'),'Only the known template phrase is removed');
$reviewItem=$latest; $reviewItem['name']='2000 Victory V92SC crankshaft and connecting rods';
$reviewItem['description']='Harley Sportster clutch cover for the motorcycle. This long unrelated opening repeats on many different inventory items.';
$reviewItem['model']='Does Not Apply';
$second=$reviewItem; $second['id']=2;
$openings=ProductContentQuality::openings([$reviewItem,$second],[]);
$issues=ProductContentQuality::issues($reviewItem,null,$openings);
contentCheck(isset($issues['description_relevance'],$issues['duplicate_opening'],$issues['placeholder_mpn'],$issues['content_review']),'Wrong-item opening, duplication and placeholder are reviewable warnings');
$reviewItem['description']='Use the eBay shipping calculator. IMPORTANT BUYER NOTICE';
contentCheck(isset(ProductContentQuality::issues($reviewItem,null,[])['marketplace_copy']),'Marketplace shipping text flagged for review');

$reviewItem['description']='Fixture part, wear visible. A 20% restocking fee will apply.';
contentCheck(isset(ProductContentQuality::issues($reviewItem,null,[])['policy_copy_review']),'Restocking charge language is an explicit policy review hint');
$reviewItem['description']='Fixture part. Use the eBay shipping calculator.';
contentCheck(isset(ProductContentQuality::issues($reviewItem,null,[])['policy_copy_review']),'Remaining marketplace calculator wording needs review');
$reviewItem['description']='Fixture bracket. You can use your own shipping label.';
contentCheck(isset(ProductContentQuality::issues($reviewItem,null,[])['policy_copy_review']),'Customer-provided shipping label wording needs review');
$reviewItem['description']='Fixture part. Restocking our warehouse next week. A shipping label is on the original box.';
contentCheck(!isset(ProductContentQuality::issues($reviewItem,null,[])['policy_copy_review']),'Ordinary inventory and packaging notes do not imply a policy warning');
$reviewItem['description']="Fixture part.\n\nShipping Costs: We do not set shipping prices. Shipping fees are automatically calculated by the eBay shipping calculator based on package weight, size, and your destination. If you believe you can ship the item cheaper or faster, we are happy to use your own shipping label. In that case, there will be no additional shipping or handling charges from us.";
contentCheck(isset(ProductContentQuality::issues($reviewItem,null,[])['policy_copy_review']),'Unreviewed context remains visible and still needs review');
$reviewItem['description']=str_replace('Shipping Costs:','These are inexpensive options that help protect against porch pirates, theft, and fraud. Shipping Costs:',$reviewItem['description']);
contentCheck(!isset(ProductContentQuality::issues($reviewItem,null,[])['policy_copy_review']),'Existing exact source-only suppressed calculator paragraph is not a remaining visible-policy warning');
$reviewItem['description']='Fixture part. A 20% restocking fee applies.';
$record=['published_json'=>json_encode(['description'=>'Verified fixture part; visible scratch and bracket included.','seo_title'=>'Fixture','seo_description'=>'Fixture.']),
    'draft_json'=>json_encode(['description'=>'Draft 20% restocking fee','seo_title'=>'Fixture','seo_description'=>'Fixture.']),
    'source_hash'=>ProductContent::sourceHash($reviewItem)];
contentCheck(!isset(ProductContentQuality::issues($reviewItem,$record,[])['policy_copy_review']),'Published clean copy controls current-visible policy review, not old source or private draft');
$record['published_json']=json_encode(['description'=>'Published fixture text; 20% restocking fee applies.','seo_title'=>'Fixture','seo_description'=>'Fixture.']);
contentCheck(isset(ProductContentQuality::issues($reviewItem,$record,[])['policy_copy_review']),'Published policy copy remains reviewable even if owner-written');

// Read-only quality classification agrees with the public exact-current evidence boundary.
$fitmentProduct=$latest;
$fitmentProduct['model']='SYNTHETIC-MPN-QUALITY';
$cleanCopy=['description'=>'Approved fixture description.','seo_title'=>'Fixture','seo_description'=>'Fixture.'];
$claims=$cleanCopy+['verified_fitment'=>'Synthetic variant A only','fitment_evidence'=>'Private synthetic reference'];
$makeReview=static fn(array $published,array $draft,array $item): array=>[
    'published_json'=>json_encode($published), 'draft_json'=>json_encode($draft),
    'source_hash'=>ProductContent::sourceHash($item)];
$needsFitment=static fn(array $item,?array $record): bool=>isset(ProductContentQuality::issues($item,$record,[])['fitment_review']);
contentCheck($needsFitment($fitmentProduct,null),'Source model without fitment evidence needs review');
contentCheck($needsFitment($fitmentProduct,$makeReview($cleanCopy,$claims,$fitmentProduct)),'Private draft cannot certify fitment');
$currentFitment=$makeReview($claims,$claims,$fitmentProduct);
contentCheck(!$needsFitment($fitmentProduct,$currentFitment),'Validated current published fitment clears only the misleading warning');
contentCheck(!$needsFitment($fitmentProduct,$makeReview($claims,$cleanCopy,$fitmentProduct)),'Unpublished replacement draft leaves current published fitment reviewed');
$conditionOnly=$cleanCopy+['visible_damage'=>'Synthetic scratch','condition_evidence'=>'Private synthetic inspection'];
contentCheck($needsFitment($fitmentProduct,$makeReview($conditionOnly,$conditionOnly,$fitmentProduct)),'Condition-only evidence does not certify compatibility');
$missingReference=$cleanCopy+['verified_fitment'=>'Synthetic variant A only'];
contentCheck($needsFitment($fitmentProduct,$makeReview($missingReference,$missingReference,$fitmentProduct)),'Invalid published evidence remains a warning');
$emptySku=$fitmentProduct;$emptySku['sku']='';
contentCheck($needsFitment($emptySku,$makeReview($claims,$claims,$emptySku)),'Missing SKU remains a warning even for a matching source hash');
foreach (['name','description','manufacturer','model','condition_name','category','image_url','images'] as $field) {
    $changedFitment=$fitmentProduct; $changedFitment[$field]='Changed synthetic source';
    contentCheck($needsFitment($changedFitment,$currentFitment),'Stale fitment remains reviewable after source change: '.$field);
}
$stockChange=$fitmentProduct;$stockChange['quantity']=10;$stockChange['price']=500;
contentCheck(!$needsFitment($stockChange,$currentFitment),'Stock and price-only edits preserve the exact reviewed fitment');
$withdrawn=$currentFitment;$withdrawn['published_json']=null;
contentCheck($needsFitment($fitmentProduct,$withdrawn),'Withdrawn review cannot certify fitment');
$longPart=$fitmentProduct;$longPart['model']=str_repeat('X',71);
$longIssues=ProductContentQuality::issues($longPart,$makeReview($claims,$claims,$longPart),[]);
contentCheck(isset($longIssues['unsupported_mpn'])&&!isset($longIssues['fitment_review']),'Verified fitment does not clear independent source identifier output warning');

$corrupt=$currentFitment;$corrupt['published_json']='invalid-json';
contentCheck(ProductContentQuality::description($fitmentProduct,$corrupt)===null,'Malformed published content does not silently fall back to imported copy');
contentCheck(isset(ProductContentQuality::issues($fitmentProduct,$corrupt,[])['editorial_unavailable']) && $needsFitment($fitmentProduct,$corrupt),'Corrupt published evidence is unavailable and cannot certify fitment');
$invalidShape=$currentFitment;$invalidShape['published_json']='{"description":[],"seo_title":"Fixture"}';
contentCheck(ProductContentQuality::description($fitmentProduct,$invalidShape)===null,'Invalid published field shape is unavailable');
$invalidDraft=$currentFitment;$invalidDraft['draft_json']='invalid-private-draft';
contentCheck(ProductContentQuality::description($fitmentProduct,$invalidDraft)===$claims['description']
    && isset(ProductContentQuality::issues($fitmentProduct,$invalidDraft,[])['editorial_unavailable'])
    && !$needsFitment($fitmentProduct,$invalidDraft),'Corrupt draft marks staff review unavailable while valid current public fitment remains intact');
$other=$fitmentProduct;$other['id']=999;$other['description']=str_repeat('Other known description. ',7);
$openings=ProductContentQuality::openings([$fitmentProduct,$other],[(int)$fitmentProduct['id']=>$corrupt]);
contentCheck(count($openings)===1&&array_sum($openings)===1,'Corrupt published content is not counted in opening similarity or duplicate checks');
echo "PASS $checks editorial assertions; synthetic inventory only.\n";
