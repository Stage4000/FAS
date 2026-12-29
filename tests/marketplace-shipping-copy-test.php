<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../src/utils/MerchantFeedBuilder.php';
require_once __DIR__.'/../src/models/Product.php';
require_once __DIR__.'/../src/utils/ProductContentQuality.php';
require_once __DIR__.'/../includes/sale-helper.php';
use FAS\Utils\{Seo, MerchantFeedBuilder};

$checks = 0;
function shippingCopyCheck($ok, string $message): void {
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    $checks++;
}
$model = (new ReflectionClass(FAS\Models\Product::class))->newInstanceWithoutConstructor();
$builder = new MerchantFeedBuilder($model);
$fixture = ['id'=>17,'sku'=>'KEEP-17','name'=>'Fixture bracket','price'=>100,'quantity'=>2,
    'manufacturer'=>'Fixture maker','model'=>'AB-123','condition_name'=>'Used',
    'category'=>'motorcycle','image_url'=>'/gallery/fixture.jpg'];
$paragraphs = json_decode(file_get_contents(__DIR__.'/fixtures/marketplace-calculator-paragraphs.json'), true, 512, JSON_THROW_ON_ERROR);
$new = $paragraphs[6]['text'];
$legacy = $paragraphs[4]['text'];
$newLead = 'These are inexpensive options that help protect against porch pirates, theft, and fraud.';
$legacyLead = 'These are inexpensive options to help protect you and cut down on porch pirates , theft and fraud. Thank you!!';
$source = 'Bracket. '.$newLead.' '.$new.' Later facts: includes bolt; NO SHIM; scratched on left side.';
$row = $fixture + ['description'=>$source];
$feed = $builder->buildItem($row);
shippingCopyCheck($feed['description'] === Seo::cleanProductSeoDescription('Bracket. '.$newLead.' Later facts: includes bolt; NO SHIM; scratched on left side.'), 'Feed must remove only the complete known shipping paragraph');

foreach ($paragraphs as $index=>$paragraph) {
    // The observed no-period legacy variant is accepted only at end of text.
    $suffix = substr($paragraph['text'], -1) === '.' ? ' Later facts: 24211-HA0-010; THIS IS FOR 1 NOT THE SET.' : '';
    $lead = $paragraph['family'] === 'new_calculator_and_label' ? $newLead : $legacyLead;
    $input = "Bracket.\n".$lead.' '.$paragraph['text'].$suffix;
    $expected = "Bracket.\n".$lead.' '.$suffix;
    $clean = Seo::cleanSourceShippingInstructions($input);
    shippingCopyCheck($clean === $expected, 'Exact paragraph variant '.$index.' is deletion-only');
    shippingCopyCheck(Seo::cleanSourceShippingInstructions($clean) === $clean, 'Cleanup is idempotent for variant '.$index);
    $product = $fixture + ['description'=>$input]; $before = $product;
    $item = $builder->buildItem($product);
    $schema = Seo::productSchema($product, [$product['image_url']], ['effective_price'=>100], Seo::productUrl($product), Seo::cleanProductSeoDescription($clean));
    shippingCopyCheck($item['description'] === $schema['description'], 'Source fallback schema/feed agree for variant '.$index);
    shippingCopyCheck($product === $before, 'Source record remains untouched for variant '.$index);
    $baseline = $builder->buildItem($fixture + ['description'=>'Other description.']);
    unset($item['description'], $baseline['description']);
    shippingCopyCheck($item === $baseline, 'No non-description field changes for variant '.$index);
}

$negatives = [
    "\u{00A0}".$new."\u{00A0}",
    '<p>'.$new.'</p>',
    'Part label says &quot;'.$new.'&quot; Do not remove label.',
    'Part label says "<span>'.$new.'</span>" Do not remove label.',
    'Part label says " '.$new.' " Do not remove label.',
    'This replacement decal says '.$new.' Its wording is authentic.',
    'Bracket. '.str_replace('no additional shipping', 'additional shipping', $new).' Later facts.',
    'Bracket. '.str_replace('your own shipping label', 'a prepaid return label', $new).' Later facts.',
    'The part is engraved "'.$legacy.'" on its label.',
    'The part is engraved “'.$new.'” on its label.',
    'PrefixEmbedded'.$new.' Later facts.',
    'Bracket. '.$new.'EmbeddedSuffix',
    'Bracket. '.substr($new, 0, -15),
    'Bracket. We do NOT set our shipping prices. Later facts: damaged tab.',
    'WILL SHIP AS SHOWN IN PICTURES. PICK UP COIL. NO SHIM. THIS IS FOR 1 NOT THE SET.',
    'Shipping Costs: ask about freight for this engine. NO RETURNS.',
    $new,
    'Bracket. '.$new.' Later facts without a known template context.',
    "<p>Bracket.</p><p>Shipping Costs:We do not set shipping prices.</p><p>Later facts.</p>",
];
foreach ([$newLead.' '.$new, $legacyLead.' '.$legacy] as $complete) {
    foreach ([
        'This replacement decal says '.$complete.' Its wording is authentic.',
        'PrefixEmbedded'.$complete.' Later facts.',
        'Label says "'.$complete.'".',
        'Label says " '.$complete.' ".',
        'Label says “'.$complete.'”.',
        'Label says &quot;'.$complete.'&quot;.',
        'Label says &ldquo;Printed sentence. '.$complete.' More wording.&rdquo;.',
        'Label says &lsquo;Printed sentence. '.$complete.' More wording.&rsquo;.',
        'Label says &#8220;Printed sentence. '.$complete.' More wording.&#8221;.',
        'Label says &#x201C;Printed sentence. '.$complete.' More wording.&#x201D;.',
        'Label says "<span>'.$complete.'</span>".',
        'Label says "Printed sentence. '.$complete.' More printed wording.".',
        "Label says 'Printed sentence. ".$complete." More printed wording.'.",
        'Bracket. '.$complete.'_EmbeddedSuffix',
    ] as $quoted) $negatives[] = $quoted;
}
$negatives[] = 'Bracket. '.$newLead.' '.str_replace('no additional shipping', 'additional shipping', $new).' Later facts.';
$negatives[] = 'Bracket. '.$newLead.' '.substr($new,0,-15);
foreach ($negatives as $index=>$input) {
    shippingCopyCheck(Seo::cleanSourceShippingInstructions($input) === $input, 'Near-match/embedded/partial text '.$index.' remains unchanged');
}
foreach ([
    $legacyLead.' ((( THIS PRICE IS FOR 1 EACH , BUY ONE OR MORE )))',
    'Buyers will be responsible for all taxes , tariffs , custom fees and any other shipper or government fees imposed.',
] as $extraLead) {
    $input = 'Part. '.$extraLead.' '.$legacy.' Later facts: NO SHIM; 24211-HA0-010.';
    shippingCopyCheck(Seo::cleanSourceShippingInstructions($input) === 'Part. '.$extraLead.'  Later facts: NO SHIM; 24211-HA0-010.', 'Observed extra legacy context is preserved exactly');
}
$raw = "Bracket.\n".$newLead.' '.str_replace(' ', "\u{00A0}", $new)."\nLater facts: crème; 72MM; uncertain brand.";
shippingCopyCheck(Seo::cleanSourceShippingInstructions($raw) === "Bracket.\n".$newLead." \nLater facts: crème; 72MM; uncertain brand.", 'Unicode whitespace matches without changing surrounding text');
$joined = $newLead.$new.'Shipping Carrier Notice: keep this unresolved policy.';
shippingCopyCheck(Seo::cleanSourceShippingInstructions($joined) === $newLead.'Shipping Carrier Notice: keep this unresolved policy.', 'Known joined template boundary is supported without deleting its neighboring policy');
$two = 'Part. '.$legacyLead.' '.$legacy.' Between: NO SHIM. '.$newLead.' '.$new.' After: 2005 KAWASAKI 636.';
shippingCopyCheck(Seo::cleanSourceShippingInstructions($two) === 'Part. '.$legacyLead.'  Between: NO SHIM. '.$newLead.'  After: 2005 KAWASAKI 636.', 'Multiple spans preserve all intervening and later facts');
$published = $fixture + ['description'=>$source, 'storefront_description'=>"Already reviewed.\n".$new.' End.'];
$publishedBefore = $published;
shippingCopyCheck($builder->buildItem($published)['description'] === Seo::limitText($published['storefront_description'],5000,''), 'Published overrides bypass the source-only cleanup');
shippingCopyCheck($published === $publishedBefore, 'Published review and source are not mutated');
$long = str_repeat('Verified fixture fact. ',210).$newLead.' '.$new.' Later included piece: bracket AB-123.';
$longFeed = $builder->buildItem($fixture + ['description'=>$long]);
shippingCopyCheck(str_contains($longFeed['description'], 'Later included piece: bracket AB-123'), 'Cleanup precedes the 5000-character feed limit and retains later facts');
shippingCopyCheck(mb_strlen($longFeed['description']) <= 5000, 'Feed output remains within its limit');

// A complete, attributed 3Dsellers block is marketplace copy, not a direct-site
// return promise. A complete DDU paragraph explicitly names eBay's checkout.
$template = "Payment\nShipping\nReturns\nPayPal is the preferred payment method.\nWe ship every day Monday - Friday.\nWe hope you will love your purchase, however if you need to return it, we have a 30 day return policy. If the item was ordered by mistake or no fault of ours there is a 20 percent restocking fee.\nPowerful eBay listing templates by 3Dsellers";
$ddu = '>>> INTERNATIONAL CUSTOMERS , If you decide to use eBay International Standard ShippingPLEASE understand eBay international standard delivery is a Delivered Duties Unpaid (DDU) shipping solution—buyers won’t pay duties and tax at checkout on eBay, but may have to pay the carrier for duties and tax on delivery.';
$generic = '⚠️ IMPORTANT BUYER NOTICE – PLEASE READ BEFORE ORDERING Buyer Responsibility:It is the buyer’s responsibility to contact us before submitting payment if you would like signature confirmation and/or shipping insurance added to your order. These are inexpensive options that help protect against porch pirates, theft, and fraud.Shipping Carrier Notice:Due to performance issues with some carriers, we may change shipping companies for your order (at no extra cost to you) to ensure timely delivery. We reserve the right to add signature required to any order.If you cannot receive packages from certain carriers (such as USPS, FedEx, or UPS), you must contact us before or immediately after placing your order.';
$prefix = "Fixture brake bracket; includes bolt AB-123.\n";
$suffix = "\nItem-specific condition: NO SHIM; FINAL SALE. ".$generic;
foreach ([$template, str_replace("\n", ' ', $template), str_replace("\n", '', $template)] as $variant) {
    $input=$prefix.$variant."\n".$ddu.$suffix;
    $expected=$prefix."\n".$suffix;
    $actual=Seo::cleanSourceShippingInstructions($input, true);
    shippingCopyCheck($actual === $expected,'Complete attributed template and DDU paragraph removed without changing neighboring bytes');
    shippingCopyCheck(Seo::cleanSourceShippingInstructions($actual, true) === $actual,'Combined cleanup idempotent');
    $item=$fixture+['source'=>'ebay','description'=>$input]; $before=$item;
    $feed=$builder->buildItem($item);
    shippingCopyCheck($feed['description']===Seo::cleanProductSeoDescription($expected),'Feed applies same exact cleanup');
    shippingCopyCheck($item===$before,'Raw source record remains untouched');
    $published=$item+['storefront_description'=>$input];
    shippingCopyCheck($builder->buildItem($published)['description']===Seo::limitText($input,5000,''),'Published website-owned description bypasses this source-only cleanup');
}
foreach ([
    $prefix.str_replace('20 percent','15 percent',$template).$suffix,
    $prefix.str_replace('Powerful eBay listing templates by 3Dsellers','',$template).$suffix,
    $prefix.str_replace('Powerful eBay listing templates by 3Dsellers','Powerful listing templates by 3Dsellers',$template).$suffix,
    $prefix.'A 20 percent restocking fee applies to this verified special order.'.$suffix,
    $prefix.'PayPal is the preferred payment method.'.$suffix,
    $prefix.$generic,
    $prefix.str_replace('on eBay','on our online store',$ddu).$suffix,
    'The decal reads "Printed instruction. '.$template.'".',
    'The decal reads “Printed instruction. '.$ddu.'”.',
    'The decal reads &quot;Printed instruction. '.$template.'&quot;.',
    'PrefixEmbedded'.$ddu,
    'PrefixEmbedded'.$template,
    $prefix.$template.'EmbeddedSuffix',
    $prefix.$ddu.'EmbeddedSuffix',
    $template,
    $ddu,
] as $index=>$input) {
    shippingCopyCheck(Seo::cleanSourceShippingInstructions($input, true)===$input,'New ambiguous policy/quotation/empty-content negative '.$index.' remains unchanged');
}

// Source provenance is mandatory for the added templates. Never mistake a
// deliberately authored manual source row, even with verbatim copy, for an import.
$rawExact=$prefix.$template."\n".$ddu.$suffix;
shippingCopyCheck(Seo::cleanSourceShippingInstructions($rawExact) === $rawExact, 'Unknown or manual source retains exact new template');
shippingCopyCheck($builder->buildItem($fixture+['source'=>'manual','description'=>$rawExact])['description']===Seo::cleanProductSeoDescription($rawExact), 'Manual source feed retains exact new template');
$quality=FAS\Utils\ProductContentQuality::issues($fixture+['source'=>'ebay','description'=>$rawExact],null,[]);
shippingCopyCheck(isset($quality['marketplace_copy']) && !isset($quality['policy_copy_review']), 'Admin still identifies imported marketplace source for review without claiming a removed fee is visible');
$manualQuality=FAS\Utils\ProductContentQuality::issues($fixture+['source'=>'manual','description'=>$rawExact],null,[]);
shippingCopyCheck(isset($manualQuality['policy_copy_review']), 'Manual-source policy wording remains visible and flagged for review');
$inches='Fixture cable 63" BLACK. Includes clip AB-123. ';
$withInches=$inches.$template."\nGeneric notice. ".$legacyLead.' '.$legacy."\n".$ddu.$suffix;
$cleanInches=Seo::cleanSourceShippingInstructions($withInches,true);
shippingCopyCheck(!str_contains($cleanInches,'3Dsellers') && !str_contains($cleanInches,'shipping calculator')
    && !str_contains($cleanInches,'(DDU)') && str_contains($cleanInches,$inches) && str_contains($cleanInches,$legacyLead),
    'Realistic inch notation does not mask later known attributed boilerplate; preserve measurement and lead');
$quotedInches='Fixture decal reads "63" printed. '.$template."\n".$ddu.$suffix;
shippingCopyCheck(!str_contains(Seo::cleanSourceShippingInstructions($quotedInches,true),'3Dsellers'),'Balanced numeric quotation still closes before separate template');
$inside='Fixture label reads "Printed sentence 63 '.$template."\n".$ddu.'" after label.';
shippingCopyCheck(Seo::cleanSourceShippingInstructions($inside,true)===$inside,'Open quotation still blocks exact later text');

// The source-only heading helper uses an immutable product snapshot and exact
// leading byte span. Use a synthetic body, never real private seller data.
$method = new ReflectionMethod(Seo::class, 'stripReviewedImportedHeading');
$actualRules = (new ReflectionClass(Seo::class))->getReflectionConstant('REVIEWED_IMPORTED_HEADINGS')->getValue();
$expectedRows = [5684=>'285921563804',5721=>'285921534875',5730=>'286556571481',5788=>'285921534872',5899=>'285921563767',6011=>'276518879635',6102=>'276518879655',6148=>'276518879671'];
shippingCopyCheck(array_keys($actualRules) === array_keys($expectedRows), 'Only the eight independently confirmed unrelated source lines are scoped');
foreach ($actualRules as $id=>$rule) {
    shippingCopyCheck($rule['sku'] === $expectedRows[$id], 'Exact reviewed source SKU '.$id);
    shippingCopyCheck(preg_match('/^[a-f0-9]{64}$/D',$rule['source_hash']) === 1, 'Current source snapshot pin '.$id);
    shippingCopyCheck(preg_match('/^[a-f0-9]{64}$/D',$rule['prefix_sha']) === 1, 'Exact heading-span pin '.$id);
    $heading = $rule['heading'];
    $body = "Actual synthetic part details. NO SHIM. Bent mount; ignition not functioning.\nSeller says shipping carrier notice remains.\n";
    $actualPrefix = $heading.(in_array($id,[5684,5788],true) ? " \n" : "\n");
    shippingCopyCheck(strlen($actualPrefix)===$rule['prefix_bytes'] && hash('sha256',$actualPrefix)===$rule['prefix_sha'], 'Independent exact prefix preimage '.$id);
    $prefix = $heading.(in_array($id,[5684,5788],true) ? " \n\n" : "\n\n");
    $product = ['id'=>$id, 'sku'=>$rule['sku'], 'source'=>'ebay', 'is_active'=>1,
        'name'=>'Synthetic verified identity', 'description'=>$prefix.$body, 'model'=>'TEST-MPN',
        'condition_name'=>'Used','image_url'=>'/gallery/fixture.jpg'];
    $syntheticRule = ['sku'=>$rule['sku'],'source_hash'=>FAS\Utils\ProductContent::sourceHash($product),
        'prefix_bytes'=>strlen($prefix),'prefix_sha'=>hash('sha256',$prefix),'heading'=>$heading];
    $before = $product;
    shippingCopyCheck($method->invoke(null,$product,$syntheticRule) === $body, 'Exact surgical deletion preserves each body byte '.$id);
    shippingCopyCheck($product === $before, 'No raw product mutation '.$id);
    shippingCopyCheck(Seo::sourceStorefrontDescription($product) === Seo::cleanSourceShippingInstructions($product['description'],true), 'Production rule refuses unmatched synthetic source snapshot '.$id);
    foreach (['sku'=>'DRIFT','source'=>'manual','is_active'=>0,'name'=>'Changed source identity',
        'model'=>'Changed MPN','condition_name'=>'Changed condition','image_url'=>'/gallery/drift.jpg',
        'description'=>$prefix.$body.'Changed seller notes.'] as $field=>$value) {
        $drift = $product; $drift[$field]=$value;
        shippingCopyCheck($method->invoke(null,$drift,$syntheticRule) === $drift['description'], 'Guard preserves source drift '.$field.' '.$id);
    }
    // Even a newly matching source hash cannot license a partial/embedded or empty body.
    foreach ([$heading.' remainder without delimiter', 'Label says '.$prefix.$body, $prefix] as $raw) {
        $invalid=$product;$invalid['description']=$raw;$r=$syntheticRule;$r['source_hash']=FAS\Utils\ProductContent::sourceHash($invalid);
        shippingCopyCheck($method->invoke(null,$invalid,$r)===$raw, 'Partial/embedded/empty heading remains '.$id);
    }
    $invalid=$syntheticRule;$invalid['heading']='A different heading';
    shippingCopyCheck($method->invoke(null,$product,$invalid)===$product['description'], 'Normalized heading must also match '.$id);
    $manual=$product;$manual['source']='manual';$r=$syntheticRule;$r['source_hash']=FAS\Utils\ProductContent::sourceHash($manual);
    shippingCopyCheck($method->invoke(null,$manual,$r)===$manual['description'], 'Exact manually owned text remains '.$id);
    $product['storefront_description']='Independent editorial text. '.$heading;
    $product['price']=100;$product['quantity']=2;$product['category']='motorcycle';$product['manufacturer']='Synthetic';
    $item=$builder->buildItem($product);
    shippingCopyCheck($item['description']===Seo::limitText($product['storefront_description'],5000,''), 'Published editorial override stays untouched '.$id);
}

// The page computes its visible fallback once and uses it for metadata/schema too.
$page = file_get_contents(__DIR__.'/../product.php');
shippingCopyCheck(str_contains($page, '$storefrontDescription = $product[\'storefront_description\'] ?? Seo::sourceStorefrontDescription($product);'), 'Product page chooses reviewed text or the shared source-only cleanup');
shippingCopyCheck(str_contains($page, '$productDescription = Seo::cleanText($storefrontDescription !== \'\' ? $storefrontDescription : $productName);'), 'Page schema and metadata derive from the same visible fallback');
shippingCopyCheck(str_contains($page, '$description = $storefrontDescription;'), 'Visible product description uses that same fallback');
echo "PASS $checks marketplace shipping-copy assertions; synthetic inventory only.\n";
