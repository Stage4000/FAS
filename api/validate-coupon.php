<?php
/**
 * Coupon Validation API
 * Validates coupon codes and calculates discounts
 */

require_once __DIR__ . '/../includes/security.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    fas_security_guard('coupon', false, false);
    fas_security_body(65536);
}

header('Content-Type: application/json');

require_once __DIR__ . '/../src/utils/Timezone.php';
\FAS\Utils\Timezone::apply();

require_once __DIR__ . '/../src/config/Database.php';
require_once __DIR__ . '/../src/models/Coupon.php';

use FAS\Config\Database;
use FAS\Models\Coupon;

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// Get request data
$input = json_decode(fas_security_body(65536));

if (!$input instanceof \stdClass) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON data']);
    exit;
}

$code = $input->code ?? '';
$subtotal = $input->subtotal ?? 0;

if (!is_string($code) || $code === '') {
    http_response_code(400);
    echo json_encode(['error' => 'Coupon code is required']);
    exit;
}

if (!is_numeric($subtotal) || !is_finite((float)$subtotal) || (float)$subtotal <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid subtotal']);
    exit;
}

try {
    $db = Database::getInstance()->getConnection();
    if (str_starts_with(strtoupper(trim($code)),'FAS-SHOWCASE-')) {
        header('Cache-Control: private, no-store');
        require_once __DIR__.'/../src/payments/ShowcaseRewardCheckout.php';
        require_once __DIR__.'/../src/models/Product.php';
        $key=strtoupper(trim($code));
        $config=require __DIR__.'/../src/config/config.php';
        $reward=\FAS\Payments\ShowcaseRewardCheckout::withConfigured($db,$config['showcase_reward_checkout']??null,
            $key,is_string($input->email??null)?$input->email:'',static function(array $auth) use ($db,$input,$subtotal) {
                \FAS\Payments\ShowcaseRewardReservations::available($db,$auth);
                $cart=\FAS\Payments\ApplePayContext::cart(json_decode(json_encode($input->items??null),true)??[]);
                $quote=\FAS\Showcase\ShowcaseRewardPricing::quoteEffectiveMerchandise(new \FAS\Models\Product($db),$cart);
                if($quote['merchandise_subtotal_cents']!==\FAS\Payments\ApplePayContext::catalogCents($subtotal))
                    throw new \FAS\Payments\CheckoutProblem('total_changed','Your cart changed. Refresh it and try again.',409);
                return $quote;
            });
        echo json_encode(['valid'=>true,'code'=>$key,'discount_type'=>'percentage','discount_value'=>5,
            'discount_amount'=>$reward['discount_cents']/100,'description'=>'Showcase reward']);
        exit;
    }
    $couponModel = new Coupon($db);
    
    $result = $couponModel->validateCoupon($code, $subtotal);
    
    if (!$result['valid']) {
        http_response_code(400);
        echo json_encode([
            'valid' => false,
            'message' => $result['message']
        ]);
        exit;
    }
    
    echo json_encode([
        'valid' => true,
        'code' => $result['coupon']['code'],
        'discount_type' => $result['coupon']['discount_type'],
        'discount_value' => $result['coupon']['discount_value'],
        'discount_amount' => $result['discount'],
        'description' => $result['coupon']['description']
    ]);
    
} catch (\FAS\Payments\CheckoutProblem $e) {
    http_response_code($e->httpStatus);
    echo json_encode(['valid'=>false,'message'=>$e->getMessage()]);
} catch (Exception $e) {
    error_log('Coupon validation error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Internal server error']);
}
