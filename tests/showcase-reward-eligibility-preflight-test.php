<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../src/models/Product.php';
require_once __DIR__.'/../src/payments/CheckoutPricing.php';
require_once __DIR__.'/../src/models/Coupon.php';
require_once __DIR__.'/../src/showcase/ShowcaseRewardPricing.php';
use FAS\Showcase\ShowcaseRewardPricing as RewardPricing;
use FAS\Models\Coupon;
use FAS\Models\Product;
use FAS\Payments\CheckoutPricing;
use FAS\Payments\CheckoutProblem;

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec(file_get_contents(__DIR__.'/fixtures/security-catalog.sql'));
$db->exec("INSERT INTO products(id,name,sku,price,sale_price,quantity,is_active,show_on_website)
    VALUES(2,'Synthetic sale item','SALE-2',100,80,2,1,1)");
$db->exec('CREATE TABLE coupons(code TEXT PRIMARY KEY,discount_type TEXT,discount_value REAL,
    minimum_purchase REAL,max_uses INTEGER,times_used INTEGER,expires_at TEXT,is_active INTEGER)');
$db->exec("INSERT INTO coupons VALUES('GENERIC5','percentage',5,0,NULL,0,NULL,1)");
$products=new Product($db);
$checks=0;
$check=static function(bool $ok,string $reason) use (&$checks): void {
    if (!$ok) throw new RuntimeException($reason);
    $checks++;
};
$regular=getProductEffectivePrice($products->getById(1,true));
$sale=getProductEffectivePrice($products->getById(2,true));
$check($regular['on_sale']===false && (float)$regular['effective_price']===100.0,'Fixture regular price');
$check($sale['on_sale']===true && (float)$sale['effective_price']===80.0,'Fixture individual sale');
$generic=(new Coupon($db))->validateCoupon('GENERIC5',180);
$check($generic['valid'] && (float)$generic['discount']===9.0,'Generic coupon correctly covers ordinary full subtotal');
$data=['items'=>[['product_id'=>1,'quantity'=>1,'unit_price'=>100],['product_id'=>2,'quantity'=>1,'unit_price'=>80]],
    'subtotal'=>180,'shipping_cost'=>9,'tax_amount'=>0,'discount_code'=>'GENERIC5','discount_amount'=>9,'total_amount'=>180];
$actual=CheckoutPricing::calculate($data,[1=>1,2=>1],$products,900);
$check((float)$actual['discount_amount']===9.0 && (float)$actual['total_amount']===180.0,'Classic checkout uses generic coupon total');
$check((float)$actual['items'][1]['unit_price']===80.0,'Sale line keeps its effective unit price before generic discount');
// Correct owner-approved future reward includes sale lines, numerically the
// same whole-subtotal math but never confers a real reward entitlement.
$check(RewardPricing::discountCents(18000,false)===900,'Approved effective mixed price including sale item');
$check(RewardPricing::discountCents(8000,false)===400,'Sale-only item eligible in pricing rule');
$check(RewardPricing::discountCents(2300,false)===115,'Site-wide/individual best effective mixed amount');
$check(RewardPricing::discountCents(1999,false)===100&&RewardPricing::discountCents(10,false)===1&&RewardPricing::discountCents(9,false)===0,'Exact cents rounded half-up after authoritative subtotal');
$check(RewardPricing::discountCents(9999999999,false)===500000000,'Bounded maximum integer cents');
foreach([[18000,true],[0,false],[-1,false],[10000000000,false]] as [$subtotal,$stack]){
    try{RewardPricing::discountCents($subtotal,$stack);throw new RuntimeException('Unexpected dormant reward pricing acceptance.');}
    catch(InvalidArgumentException $e){$check(true,'Stacking or invalid cents rejected');}
}
$reward=$data;
// An altered amount excluding sale lines must never be accepted merely because
// it was submitted as a regular generic coupon. This is not the reward policy.
$reward['discount_amount']=5;
$reward['total_amount']=184;
try {
    CheckoutPricing::calculate($reward,[1=>1,2=>1],$products,900);
    throw new RuntimeException('Generic coupon unexpectedly accepted forged partial discount.');
} catch (CheckoutProblem $problem) {
    $check($problem->reason==='total_changed','Submitted alternate amount cannot override authoritative full effective coupon pricing');
}
$check((int)$db->query('SELECT COUNT(*) FROM orders')->fetchColumn()===0 &&
       (int)$db->query("SELECT times_used FROM coupons WHERE code='GENERIC5'")->fetchColumn()===0,
       'Pricing evidence performs no order or redemption');
echo "PASS $checks source-only actual classic mixed-cart and corrected dormant reward pricing checks; no issuance or redemption.\n";
