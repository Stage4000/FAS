<?php
/**
 * Order Processing API
 * Creates order and deducts inventory when payment is completed
 */

require_once __DIR__ . '/../includes/security.php';
header('Content-Type: application/json');

require_once __DIR__ . '/../src/utils/Timezone.php';
\FAS\Utils\Timezone::apply();

require_once __DIR__ . '/../src/config/Database.php';
require_once __DIR__ . '/../src/models/Order.php';
require_once __DIR__ . '/../src/models/Product.php';
require_once __DIR__ . '/../src/integrations/PayPalAPI.php';
require_once __DIR__ . '/../src/utils/ErrorMonitor.php';
require_once __DIR__ . '/../src/shipping/ShippingOrder.php';
require_once __DIR__ . '/../src/payments/CheckoutPricing.php';
require_once __DIR__ . '/../src/payments/PayPalOrderVerifier.php';
require_once __DIR__ . '/../src/payments/PayPalCaptureFinalizer.php';
require_once __DIR__ . '/../src/payments/PaidOrderNoticePolicy.php';

use FAS\Config\Database;
use FAS\Models\Order;
use FAS\Models\Product;
use FAS\Integrations\PayPalAPI;
use FAS\Utils\ErrorMonitor;
use FAS\Shipping\ShippingOrder;
use FAS\Payments\CheckoutProblem;
use FAS\Payments\CheckoutPricing;
use FAS\Payments\PayPalOrderVerifier;
use FAS\Payments\PayPalCaptureFinalizer;

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// Get request data
$input = json_decode(fas_security_body(), true);

if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON data']);
    exit;
}

$action = $input['action'] ?? '';
if ($action === 'create_order') fas_security_guard('payment_create');
elseif ($action === 'complete_order') fas_security_guard('payment_recovery', true);
require_once __DIR__ . '/../includes/checkout-diagnostics.php';
if (in_array($action, ['create_order', 'complete_order'], true)) \FAS\CheckoutDiagnostics\Trace::start('process_order', $action);

try {
    $db = Database::getInstance()->getConnection();
    $orderModel = new Order($db);
    $productModel = new Product($db);
    
    switch ($action) {
        case 'create_order':
            createOrder($input, $orderModel, $productModel);
            break;
        
        case 'complete_order':
            completeOrder($input, $orderModel, $productModel);
            break;
        
        default:
            http_response_code(400);
            echo json_encode(['error' => 'Invalid action']);
    }
    
} catch (CheckoutProblem $e) {
    \FAS\CheckoutDiagnostics\Trace::issue($e->reason);
    http_response_code($e->httpStatus);
    if ($e->reason === 'payment_pending') header('Retry-After: 30');
    echo json_encode(['error' => $e->getMessage(), 'code' => $e->reason]);
} catch (Exception $e) {
    \FAS\CheckoutDiagnostics\Trace::issue('exception');
    error_log('Order API Error: ' . $e->getMessage());
    try {
        if (!isset($db)) {
            $db = Database::getInstance()->getConnection();
        }
        $monitor = new ErrorMonitor($db);
        $monitor->recordThrowable(ErrorMonitor::AREA_CHECKOUT, $e, [
            'source' => 'api/process-order.php',
            'severity' => 'error',
            'metadata' => [
                'action' => $action ?? null,
                'customer_email' => $input['customer_email'] ?? null,
                'items_count' => isset($input['items']) && is_array($input['items']) ? count($input['items']) : null,
            ],
        ]);
    } catch (Throwable $monitorError) {
        error_log('Order API error monitor write failed: ' . $monitorError->getMessage());
    }
    http_response_code(500);
    echo json_encode(['error' => 'Internal server error', 'message' => $e->getMessage()]);
}

/**
 * Create order in database (called when customer initiates checkout) with improved validation
 */
function createOrder($input, $orderModel, $productModel)
{
    \FAS\CheckoutDiagnostics\Trace::mark('validate_shipping_quote');
    [$shippingKey, $shippingQuote, $selectedRate] = ShippingOrder::selected($input);
    // Validate required fields
    $required = ['customer_email', 'items', 'subtotal', 'total_amount'];
    foreach ($required as $field) {
        if (!isset($input[$field])) {
            http_response_code(400);
            echo json_encode(['error' => "Missing required field: {$field}"]);
            exit;
        }
    }
    
    // Validate email format
    if (!filter_var($input['customer_email'], FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid email address']);
        exit;
    }
    
    $store=static function(?array $reward=null) use ($input,$orderModel,$productModel,$shippingQuote,$selectedRate,$shippingKey):array {
        $db = $productModel->getDb();
        if ($reward!==null) $db->beginTransaction();
        try {
            if ($reward!==null) $db->exec('UPDATE main.orders SET id=id WHERE 0');
            \FAS\CheckoutDiagnostics\Trace::mark('price_cart');
            $priced=CheckoutPricing::calculate($input,$shippingQuote['cart'],$productModel,
                \FAS\Payments\ApplePayContext::catalogCents($selectedRate['total_charge']),$reward);

            // Generate order number
            $orderNumber = $orderModel->generateOrderNumber();

            // Create order
            $orderData = [
                'order_number' => $orderNumber,
                'customer_email' => $input['customer_email'],
                'customer_name' => $input['customer_name'] ?? null,
                'customer_phone' => $input['customer_phone'] ?? null,
                'billing_address' => $input['billing_address'] ?? null,
                'shipping_address' => $input['shipping_address'] ?? null,
                'subtotal' => $priced['subtotal'],
                'shipping_cost' => $priced['shipping_cost'],
                'tax_amount' => $priced['tax_amount'],
                'discount_code' => $priced['discount_code'],
                'discount_amount' => $priced['discount_amount'],
                'total_amount' => $priced['total_amount'],
                'payment_method' => 'paypal',
                'payment_status' => 'pending',
                'paypal_order_id' => null,
                'order_status' => 'pending',
                'notes' => $input['notes'] ?? null
            ];

            $orderItems = $priced['items'];
            \FAS\CheckoutDiagnostics\Trace::mark('persist_order');
            if ($reward===null) $db->beginTransaction();


            $orderId = $orderModel->create($orderData);
            if (!$orderId || !$orderModel->addItems($orderId, $orderItems)) {
                throw new RuntimeException('Failed to create order.');
            }
            ShippingOrder::record($db, (int)$orderId, $shippingKey, $shippingQuote, $selectedRate);
            if ($reward!==null) \FAS\Payments\ShowcaseRewardReservations::reserve($db,(int)$orderId,$reward);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }

        return [$orderId,$orderNumber];
    };
    if (is_string($input['discount_code']??null) && CheckoutPricing::rewardCode($input['discount_code'])) {
        require_once __DIR__.'/../src/payments/ShowcaseRewardCheckout.php';
        $config=require __DIR__.'/../src/config/config.php';
        [$orderId,$orderNumber]=\FAS\Payments\ShowcaseRewardCheckout::withConfigured($productModel->getDb(),
            $config['showcase_reward_checkout']??null,strtoupper(trim($input['discount_code'])),$input['customer_email'],$store);
    } else {
        [$orderId,$orderNumber]=$store();
    }

    echo json_encode([
        'success' => true,
        'order_id' => $orderId,
        'order_number' => $orderNumber
    ]);
    \FAS\CheckoutDiagnostics\Trace::mark('order_created', $orderId);
}

/**
 * Complete order and deduct inventory (called after payment is confirmed) with improved validation
 */
function completeOrder($input, $orderModel, $productModel)
{
    $paypalOrderId = PayPalOrderVerifier::id($input['paypal_order_id'] ?? null);
    $paypalTransactionId = $input['paypal_transaction_id'] ?? '';
    $orderId = $input['order_id'] ?? null;
    \FAS\CheckoutDiagnostics\Trace::mark('verify_order_binding', $orderId);
    if ($paypalTransactionId !== '' && (!is_string($paypalTransactionId)
        || !preg_match('/^[A-Z0-9]{6,64}$/D', $paypalTransactionId))) {
        throw new CheckoutProblem('invalid_reference', 'Invalid payment reference.', 400);
    }
    if ($orderId !== null && (!filter_var($orderId, FILTER_VALIDATE_INT)
        || (int)$orderId < 1)) {
        throw new CheckoutProblem('invalid_reference', 'Invalid order reference.', 400);
    }
    
    // Find order: prefer lookup by our DB order ID (reliable), fall back to PayPal order ID
    $order = null;
    if ($orderId) {
        $order = $orderModel->getById($orderId);
    }
    if (!$order) {
        $order = $orderModel->getByPayPalOrderId($paypalOrderId);
    }
    
    if (!$order) {
        http_response_code(404);
        echo json_encode(['error' => 'Order not found']);
        exit;
    }
    
    // Wallet orders must only be completed by the server-verified Apple Pay path.
    if (($order['payment_method'] ?? '') !== 'paypal') {
        http_response_code(409);
        echo json_encode(['error' => 'Apple Pay orders use the dedicated payment endpoint.']);
        exit;
    }

    // Check if already completed to prevent duplicate inventory deduction
    if ($order['payment_status'] === 'completed') {
        if (PayPalCaptureFinalizer::completedState($order, $paypalOrderId, $paypalTransactionId) === 'review') {
            throw new CheckoutProblem('payment_review', PayPalCaptureFinalizer::REVIEW_MESSAGE);
        }
        echo json_encode([
            'success' => true,
            'message' => 'Order already completed',
            'order_number' => $order['order_number']
        ]);
        exit;
    }
    if (!empty($order['paypal_order_id']) && !hash_equals((string)$order['paypal_order_id'], $paypalOrderId)) {
        throw new CheckoutProblem('reference_mismatch', 'This order has a different payment reference. Contact support.');
    }

    // PayPal may have captured a browser payment even when the browser lost its
    // response. A read-only provider lookup makes the same operation recoverable.
    \FAS\CheckoutDiagnostics\Trace::mark('verify_paypal_capture');
    try {
        $providerResult = (new PayPalAPI())->getOrderDetails($paypalOrderId);
    } catch (Throwable $e) {
        \FAS\CheckoutDiagnostics\Trace::issue('provider_error');
        error_log('PayPal order verification unavailable: ' . $e->getMessage());
        throw new CheckoutProblem('payment_unavailable', 'Payment confirmation is temporarily unavailable. Retry this same payment.', 503);
    }
    if (($providerResult['success'] ?? false) !== true || !is_array($providerResult['data'] ?? null)) {
        error_log('PayPal order lookup did not return an order for local order ' . $order['id']);
        throw new CheckoutProblem('payment_unavailable', 'Payment confirmation is temporarily unavailable. Retry this same payment.', 503);
    }
    \FAS\CheckoutDiagnostics\Trace::mark('finalize_inventory');
    $db = $productModel->getDb();
    try {
        $result = PayPalCaptureFinalizer::finalize(
            $db, (int)$order['id'], $paypalOrderId, $providerResult['data'], $paypalTransactionId,
            \FAS\Payments\PaidOrderNoticePolicy::prepare($db)
        );
        if ($result['state'] === 'review') {
            if ($result['inventory_issues']) {
                try {
                    (new ErrorMonitor($db))->record(ErrorMonitor::AREA_CHECKOUT, 'Order completion blocked by inventory availability.', [
                        'source'=>'api/process-order.php', 'severity'=>'warning',
                        'order_id'=>$order['id'], 'paypal_order_id'=>$paypalOrderId,
                        'metadata'=>['order_number'=>$result['order_number'], 'inventory_issues'=>$result['inventory_issues']],
                    ]);
                } catch (Throwable $monitorError) {
                    error_log('Inventory conflict error monitor write failed: ' . $monitorError->getMessage());
                }
            }
            throw new CheckoutProblem('payment_review', PayPalCaptureFinalizer::REVIEW_MESSAGE);
        }
        echo json_encode([
            'success'=>true,
            'order_number'=>$result['order_number'],
            'message'=>$result['state'] === 'already_completed' ? 'Order already completed' : 'Order completed and inventory updated',
        ]);
        \FAS\CheckoutDiagnostics\Trace::mark('order_finalized');

    } catch (CheckoutProblem $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    } catch (Exception $e) {
        // Rollback on any error
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Order completion failed for order #' . $order['order_number'] . ': ' . $e->getMessage());
        try {
            $monitor = new ErrorMonitor($db);
            $monitor->recordThrowable(ErrorMonitor::AREA_CHECKOUT, $e, [
                'source' => 'api/process-order.php',
                'severity' => 'critical',
                'order_id' => $order['id'] ?? null,
                'paypal_order_id' => $paypalOrderId ?? null,
                'metadata' => [
                    'order_number' => $order['order_number'] ?? null,
                    'action' => 'complete_order',
                ],
            ]);
        } catch (Throwable $monitorError) {
            error_log('Order completion error monitor write failed: ' . $monitorError->getMessage());
        }
        http_response_code(500);
        echo json_encode([
            'error' => 'Failed to complete order',
            'message' => $e->getMessage()
        ]);
        exit;
    }
}
