<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function checkCheckoutSale(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

if (($argv[1] ?? '') === '--fixture') {
    require $argv[2] . '/src/payments/CheckoutPricing.php';
    $case = json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);
    $product = new \FAS\Models\Product($case['itemSale'], $case['overrideCents'] ?? null);
    $price = (float)$case['price'];
    $makeInput = static fn (float $unit): array => [
        'items' => [['product_id' => 1, 'quantity' => 2, 'unit_price' => $unit]],
        'subtotal' => $unit * 2, 'tax_amount' => 0, 'discount_amount' => 0,
        'total_amount' => $unit * 2 + 9,
    ];
    $result = \FAS\Payments\CheckoutPricing::calculate($makeInput($price), [1 => 2], $product, 900);
    checkCheckoutSale((float)$result['total_amount'] === $price * 2 + 9, 'Total differs from the displayed catalog price.');
    foreach ([$price - 0.01, $price + 0.01] as $stale) {
        try {
            \FAS\Payments\CheckoutPricing::calculate($makeInput($stale), [1 => 2], $product, 900);
            throw new RuntimeException('Changed browser price was accepted.');
        } catch (\FAS\Payments\CheckoutProblem $e) {
            checkCheckoutSale($e->reason === 'total_changed', 'Expected existing total_changed guard.');
        }
    }
    exit;
}

$root = sys_get_temp_dir() . '/fas-sale-pricing-' . bin2hex(random_bytes(10));
checkCheckoutSale(mkdir($root, 0700), 'Could not create private fixture directory.');
$remove = static function (string $dir) use (&$remove): void {
    foreach (new FilesystemIterator($dir) as $f) {
        $f->isDir() ? $remove($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
};
try {
    $paths = ['src/payments/CheckoutPricing.php', 'src/payments/ApplePayContext.php',
        'src/utils/Timezone.php', 'includes/sale-helper.php'];
    foreach ($paths as $path) {
        $dir = dirname($root . '/' . $path);
        if (!is_dir($dir)) mkdir($dir, 0700, true);
        checkCheckoutSale(copy(__DIR__ . '/../' . $path, $root . '/' . $path), 'Fixture copy failed.');
    }
    mkdir($root . '/src/config', 0700, true);
    $stub = <<<'PHP'
<?php
namespace FAS\Models;
final class Product
{
    public function __construct(private ?float $sale, private ?int $override) {}
    public function getById(int $id, bool $fresh): array
    {
        return ['id'=>$id, 'name'=>'Synthetic part', 'price'=>100, 'sale_price'=>$this->sale,
            'website_override_cents'=>$this->override, 'is_active'=>1, 'show_on_website'=>1, 'quantity'=>10];
    }
}
PHP;
    file_put_contents($root . '/product.php', $stub);
    $cases = [
        ['type'=>'percentage', 'value'=>20, 'active'=>true, 'itemSale'=>null, 'price'=>80.0],
        ['type'=>'percentage', 'value'=>20, 'active'=>true, 'itemSale'=>70.0, 'price'=>70.0],
        ['type'=>'fixed', 'value'=>15, 'active'=>true, 'itemSale'=>90.0, 'price'=>85.0],
        ['type'=>'fixed', 'value'=>15, 'active'=>false, 'itemSale'=>90.0, 'price'=>90.0],
        ['type'=>'percentage', 'value'=>20, 'active'=>true, 'itemSale'=>70.0, 'overrideCents'=>9500, 'price'=>95.0],
    ];
    foreach ($cases as $case) {
        $config = ['site'=>['timezone'=>'UTC'], 'sale'=>[
            'enabled'=>true, 'type'=>$case['type'], 'value'=>$case['value'],
            'ends_at'=>$case['active'] ? null : '2020-01-01 00:00:00',
        ]];
        file_put_contents($root . '/src/config/config.php', '<?php return ' . var_export($config, true) . ';');
        $command = escapeshellarg(PHP_BINARY) . ' -d ' . escapeshellarg('auto_prepend_file=' . $root . '/product.php')
            . ' ' . escapeshellarg(__FILE__) . ' --fixture ' . escapeshellarg($root)
            . ' ' . escapeshellarg(json_encode($case, JSON_THROW_ON_ERROR));
        passthru($command, $exit);
        checkCheckoutSale($exit === 0, 'Site-wide sale fixture failed: ' . $case['type']);
    }
    echo "PASS: active percentage, fixed, better individual, expired sale, and explicit override; stale totals still rejected.\n";
} finally {
    $remove($root);
}
