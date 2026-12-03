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
use FAS\Payments\ApplePayContext;
use FAS\Payments\CheckoutPricing;
use FAS\Payments\CheckoutProblem;
use FAS\Showcase\ShowcaseRewardCode;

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
    $couponModel = new Coupon($db);
    
    $regularCents = null;
    if (ShowcaseRewardCode::matches(strtoupper(trim($code)))) {
        require_once __DIR__ . '/../src/payments/CheckoutPricing.php';
        $items = $input->items ?? null;
        if (!is_array($items)) {
            throw new CheckoutProblem('invalid_cart', 'Review your cart and reapply the reward.', 400);
        }
        $rows = array_map(static fn($item) => $item instanceof \stdClass ? (array)$item : null, $items);
        [, $serverSubtotal, $regularCents] = CheckoutPricing::catalogCart($db, ApplePayContext::cart($rows), 'getProductEffectivePrice');
        if ($serverSubtotal !== ApplePayContext::catalogCents($subtotal)) {
            throw new CheckoutProblem('total_changed', 'An item price changed. Refresh your cart before applying the reward.');
        }
        $subtotal = $serverSubtotal / 100;
        $code = strtoupper(trim($code));
    }
    $result = $couponModel->validateCoupon($code, $subtotal, $regularCents);
    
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
    
} catch (CheckoutProblem $e) {
    http_response_code($e->httpStatus);
    echo json_encode(['valid' => false, 'message' => $e->getMessage()]);
} catch (Exception $e) {
    error_log('Coupon validation error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Internal server error']);
}
