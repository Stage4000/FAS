<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function feedPriceCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

if (($argv[1] ?? '') === '--fixture') {
    require $argv[2] . '/includes/sale-helper.php';
    require __DIR__ . '/../src/models/Product.php';
    require __DIR__ . '/../src/utils/MerchantFeedBuilder.php';
    $active = $argv[3] === 'active';
    $model = (new ReflectionClass(FAS\Models\Product::class))->newInstanceWithoutConstructor();
    $builder = new FAS\Utils\MerchantFeedBuilder($model, ['site'=>['url'=>'https://example.test']]);
    $template = ['name'=>'Synthetic price fixture','description'=>'Fixture','category'=>'motorcycle',
        'price'=>100,'quantity'=>2,'manufacturer'=>'Fixture maker','model'=>'TEST-1',
        'image_url'=>'https://example.test/front.jpg',
        'images'=>json_encode(['https://example.test/side.jpg','https://example.test/front.jpg','https://example.test/back.jpg'])];
    $rows = [
        array_replace($template,['id'=>6331,'sku'=>'10196 FAS']),
        array_replace($template,['id'=>6333,'sku'=>'10196 FAS']),
        array_replace($template,['id'=>17,'sku'=>'SYNTHETIC-17']),
        array_replace($template,['id'=>18,'sku'=>'','ebay_item_id'=>'SYNTHETIC-EBAY-18']),
        array_replace($template,['id'=>19,'sku'=>'','ebay_item_id'=>'']),
    ];
    $ids = ['FAS-P6331','FAS-P6333','SYNTHETIC-17','SYNTHETIC-EBAY-18','19'];
    $baseline = $builder->buildItems($rows);
    feedPriceCheck($baseline['skipped'] === [], 'Baseline row skipped');
    feedPriceCheck(array_column($baseline['items'],'id') === $ids && count(array_unique($ids)) === count($rows),'Feed identity mismatch');
    $cases = [
        ['sale'=>null,'override'=>null,'price'=>'100.00 USD','salePrice'=>$active?'80.00 USD':null],
        ['sale'=>75,'override'=>null,'price'=>'100.00 USD','salePrice'=>'75.00 USD'],
        ['sale'=>90,'override'=>null,'price'=>'100.00 USD','salePrice'=>$active?'80.00 USD':'90.00 USD'],
        ['sale'=>75,'override'=>9500,'price'=>'95.00 USD','salePrice'=>null],
        ['sale'=>75,'override'=>'9500','price'=>'95.00 USD','salePrice'=>null],
        ['sale'=>null,'override'=>12500,'price'=>'125.00 USD','salePrice'=>null],
        ['sale'=>75,'override'=>6599,'price'=>'65.99 USD','salePrice'=>null],
    ];
    $count = 0;
    foreach ($cases as $case) {
        $candidate = array_map(static fn(array $row)=>array_replace($row, ['sale_price'=>$case['sale'],'website_override_cents'=>$case['override']]),$rows);
        $input = $candidate;
        $result = $builder->buildItems($candidate);
        feedPriceCheck($result['skipped']===[] && $candidate===$input,'Skipped or mutated source rows');
        feedPriceCheck(array_column($result['items'],'id')===$ids,'Merchant offer IDs changed');
        foreach ($result['items'] as $i=>$item) {
            feedPriceCheck($item['price']===$case['price'],'Feed regular price mismatch for case '.json_encode($case));
            feedPriceCheck($item['sale_price']===$case['salePrice'],'Feed sale price mismatch');
            $canonical = getProductEffectivePrice($candidate[$i]);
            $formatted = number_format($canonical['effective_price'],2,'.','').' USD';
            feedPriceCheck(($item['sale_price']??$item['price'])===$formatted,'Feed does not match website price');
            feedPriceCheck($item['custom_labels'][1]===($case['salePrice']===null?'regular_price':'on_sale'),'Incorrect sale advertising label');
            $expected = $baseline['items'][$i];
            $expected['price']=$case['price']; $expected['sale_price']=$case['salePrice'];
            $expected['custom_labels'][1]=$item['custom_labels'][1];
            feedPriceCheck($item===$expected,'Non-price fields changed, including identity/gallery');
            feedPriceCheck(array_merge([$item['image_link']],$item['additional_image_links'])===
                ['https://example.test/front.jpg','https://example.test/side.jpg','https://example.test/back.jpg'],'Ordered gallery changed');
            $count+=6;
        }
        $count+=2;
    }
    // The repository does not constrain every imported or legacy override.
    // One invalid stored value must not remove unrelated valid offers or
    // advertise a stale base/sale price in place of an invalid override.
    foreach ([0, -1, 100000000, 'invalid', '12.5', '0012'] as $invalid) {
        $bad = array_replace($template, ['id'=>99,'sku'=>'INVALID-99','website_override_cents'=>$invalid]);
        $mixed = $builder->buildItems([$rows[0],$bad,$rows[1]]);
        feedPriceCheck($mixed['items'] === array_slice($baseline['items'],0,2),'Invalid override changed valid neighboring offers');
        feedPriceCheck(count($mixed['skipped'])===1 && $mixed['skipped'][0]['product_id']==='99','Invalid override row not specifically skipped');
        feedPriceCheck($builder->buildItem($bad)===null,'Invalid override directly advertised a price');
        $count+=3;
    }
    echo "PASS $count Merchant price and identity assertions ($argv[3]); no database or network used.\n";
    exit;
}

$root = sys_get_temp_dir().'/fas-merchant-price-'.bin2hex(random_bytes(10));
feedPriceCheck(mkdir($root,0700),'Could not isolate sale config');
$remove = static function(string $dir) use (&$remove): void {
    foreach (new FilesystemIterator($dir) as $entry) $entry->isDir()?$remove($entry->getPathname()):unlink($entry->getPathname());
    rmdir($dir);
};
try {
    foreach (['includes/sale-helper.php','src/utils/Timezone.php'] as $path) {
        $dir = dirname($root.'/'.$path);
        if (!is_dir($dir)) mkdir($dir,0700,true);
        feedPriceCheck(copy(__DIR__.'/../'.$path,$root.'/'.$path),'Fixture copy failed');
    }
    mkdir($root.'/src/config',0700,true);
    foreach ([false,true] as $active) {
        $config=['site'=>['timezone'=>'UTC'],'sale'=>['enabled'=>$active,'type'=>'percentage','value'=>20]];
        file_put_contents($root.'/src/config/config.php','<?php return '.var_export($config,true).';');
        passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' --fixture '.escapeshellarg($root).' '.($active?'active':'disabled'),$code);
        feedPriceCheck($code===0,'Merchant fixture failed');
    }
} finally { $remove($root); }
