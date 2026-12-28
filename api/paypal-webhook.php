<?php
/**
 * PayPal REST webhook handler (not a legacy IPN endpoint)
 * Processes PayPal payment notifications and updates orders with production-ready security
 */

require_once __DIR__ . '/../src/utils/Timezone.php';
\FAS\Utils\Timezone::apply();

require_once __DIR__ . '/../src/config/Database.php';
require_once __DIR__ . '/../src/models/Order.php';
require_once __DIR__ . '/../src/models/Product.php';
require_once __DIR__ . '/../src/integrations/PayPalAPI.php';
require_once __DIR__ . '/../src/payments/PayPalWebhookSetup.php';
require_once __DIR__ . '/../src/payments/PaidOrderNoticePolicy.php';
require_once __DIR__ . '/../src/utils/ErrorMonitor.php';

use FAS\Config\Database;
use FAS\Models\Order;
use FAS\Models\Product;
use FAS\Integrations\PayPalAPI;
use FAS\Payments\PayPalWebhookSetup;
use FAS\Payments\PayPalCaptureFinalizer;
use FAS\Payments\PayPalOrderVerifier;
use FAS\Utils\ErrorMonitor;

function paypalWebhookMonitor(string $message, array $context = []): void
{
    try {
        $db = Database::getInstance()->getConnection();
        $monitor = new ErrorMonitor($db);
        $monitor->record(ErrorMonitor::AREA_PAYPAL, $message, array_merge([
            'source' => 'api/paypal-webhook.php',
            'severity' => 'error',
        ], $context));
    } catch (Throwable $monitorError) {
        error_log('PayPal webhook error monitor write failed: ' . $monitorError->getMessage());
    }
}

// Get webhook data
$rawInput = file_get_contents('php://input');
$webhookData = json_decode($rawInput, true);
$headers = function_exists('getallheaders') ? (array)getallheaders() : [];
$normalizedHeaders = [];
foreach ($headers as $key => $value) {
    $normalizedHeaders[strtolower((string)$key)] = $value;
}

// Setup deliberately sends this unsigned probe to confirm the listener rejects it.
// Keep the HTTP 401, but do not turn a successful readiness check into an alarm.
if (is_array($webhookData) && PayPalWebhookSetup::isReadinessProbe($webhookData, $normalizedHeaders)) {
    http_response_code(401);
    echo json_encode(['error' => 'Webhook signature could not be verified']);
    exit;
}

// Log webhook metadata only (not sensitive payment data)
if ($webhookData && isset($webhookData['event_type'])) {
    $orderId = 'unknown';
    if (isset($webhookData['resource']['id'])) {
        $orderId = substr($webhookData['resource']['id'], 0, 20); // Truncate for safety
    } elseif (isset($webhookData['resource']['supplementary_data']['related_ids']['order_id'])) {
        $orderId = substr($webhookData['resource']['supplementary_data']['related_ids']['order_id'], 0, 20);
    }
    error_log('PayPal Webhook: event=' . $webhookData['event_type'] . ' order=' . $orderId);
}

// Verify it's a valid PayPal webhook
if (!$webhookData || !isset($webhookData['event_type'])) {
    paypalWebhookMonitor('Invalid PayPal webhook payload.', [
        'severity' => 'warning',
        'metadata' => [
            'body_preview' => substr((string)$rawInput, 0, 500),
        ],
    ]);
    http_response_code(400);
    echo json_encode(['error' => 'Invalid webhook data']);
    exit;
}

// Verify webhook signature
$webhookVerified = false;
try {
    $paypalAPI = new PayPalAPI();
    $webhookVerified = $paypalAPI->verifyWebhookSignature($normalizedHeaders, $rawInput);
    if (!$webhookVerified) {
        error_log('PayPal Webhook: Signature verification failed - possible unauthorized request');
        paypalWebhookMonitor('PayPal webhook signature verification failed.', [
            'severity' => 'critical',
            'metadata' => [
                'event_type' => $webhookData['event_type'] ?? null,
                'paypal_transmission_id' => $normalizedHeaders['paypal-transmission-id'] ?? null,
            ],
        ]);
    }
} catch (Exception $e) {
    error_log('PayPal Webhook: Error verifying signature: ' . $e->getMessage());
    paypalWebhookMonitor('PayPal webhook signature verification threw an exception.', [
        'severity' => 'critical',
        'exception' => $e,
        'metadata' => [
            'event_type' => $webhookData['event_type'] ?? null,
        ],
    ]);
}

if (!$webhookVerified) {
    http_response_code(401);
    echo json_encode(['error' => 'Webhook signature could not be verified']);
    exit;
}

$eventType = $webhookData['event_type'];

// Handle different event types
switch ($eventType) {
    case 'PAYMENT.CAPTURE.COMPLETED':
        handlePaymentCompleted($webhookData);
        break;
    
    case 'PAYMENT.CAPTURE.DENIED':
    case 'PAYMENT.CAPTURE.REFUNDED':
        handlePaymentFailed($webhookData);
        break;
    
    default:
        error_log('Unhandled PayPal webhook event: ' . $eventType);
}

http_response_code(200);
echo json_encode(['success' => true]);

/** Read the provider order without making any capture or payment mutation. */
function paypalWebhookOrderDetails(string $paypalOrderId): array
{
    $result = (new PayPalAPI())->getOrderDetails($paypalOrderId);
    if (($result['success'] ?? false) !== true || !is_array($result['data'] ?? null)) {
        throw new RuntimeException('PayPal completed order lookup unavailable');
    }
    return $result['data'];
}

/**
 * Handle completed payment with improved error handling
 */
function handlePaymentCompleted($webhookData)
{
    try {
        require_once __DIR__ . '/../src/payments/PayPalCaptureFinalizer.php';
        $db = Database::getInstance()->getConnection();
        $orderModel = new Order($db);
        
        $resource = $webhookData['resource'];
        // An approval is not a capture. Only completed captures reach this handler.
        $paypalOrderId = $resource['supplementary_data']['related_ids']['order_id']
            ?? null;
        
        if (!$paypalOrderId) {
            error_log('PayPal webhook: No order ID found in webhook data');
            return;
        }
        
        $paypalOrderId = PayPalOrderVerifier::id($paypalOrderId);
        $existingOrder = $orderModel->getByPayPalOrderId($paypalOrderId);
        $provider = null;
        if (!$existingOrder) {
            // Browser-created standard orders do not store the PayPal ID until
            // confirmation. Recover their local identity from the provider's
            // saved purchase unit, never from an unverified webhook field.
            $provider = paypalWebhookOrderDetails($paypalOrderId);
            $units = $provider['purchase_units'] ?? null;
            $unit = is_array($units) && count($units) === 1 ? ($units[0] ?? null) : null;
            $custom = is_array($unit) ? ($unit['custom_id'] ?? null) : null;
            if (is_string($custom) && preg_match('/^FAS-CHECKOUT-([1-9][0-9]*)$/D', $custom, $matches)) {
                $localId = filter_var($matches[1], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
                $found = $localId !== false ? $orderModel->getById($localId) : null;
                if (!$found || ($found['payment_method'] ?? '') !== 'paypal') {
                    throw new RuntimeException('Provider checkout reference has no matching standard PayPal order');
                }
                $existingOrder = $found;
            }
        }

        if ($existingOrder) {
            if (in_array($existingOrder['payment_method'] ?? '', ['googlepay', 'applepay'], true)) {
                // Reconcile using the same verified, atomic path as browser recovery.
                require_once __DIR__ . '/../src/payments/ApplePayFactory.php';
                $query = $db->prepare('SELECT id FROM applepay_attempts WHERE order_id = ?');
                $query->execute([$existingOrder['id']]);
                $attempt = $query->fetchColumn();
                if (!$attempt) throw new RuntimeException('Wallet payment attempt was not found');
                \FAS\Payments\ApplePayFactory::make($existingOrder['payment_method'])->status((string)$attempt, null);
                return;
            }
            $captureId = $resource['id'] ?? null;
            if (!is_string($captureId) || !preg_match('/^[A-Z0-9]{6,64}$/D', $captureId)) {
                throw new RuntimeException('Invalid capture reference in signed webhook');
            }
            if ($existingOrder['payment_status'] === 'completed') {
                PayPalCaptureFinalizer::completedState($existingOrder, $paypalOrderId, $captureId);
                return;
            }
            // Verify the same saved order, amount, shipping address and capture as browser recovery.
            // Fetch outside the SQLite writer lock; no capture/payment mutation occurs here.
            $provider ??= paypalWebhookOrderDetails($paypalOrderId);
            $result = PayPalCaptureFinalizer::finalize($db, (int)$existingOrder['id'], $paypalOrderId, $provider, $captureId,\FAS\Payments\PaidOrderNoticePolicy::prepare($db));
            if ($result['inventory_issues']) {
                paypalWebhookMonitor('PayPal capture requires inventory review; no stock deducted.', [
                    'severity'=>'critical', 'order_id'=>$existingOrder['id'], 'paypal_order_id'=>$paypalOrderId,
                    'metadata'=>['order_number'=>$result['order_number'], 'inventory_issues'=>$result['inventory_issues']],
                ]);
            }
        } else {
            error_log('PayPal webhook: Order not found for PayPal order ID: ' . $paypalOrderId);
            paypalWebhookMonitor('PayPal completion webhook did not match a local order.', [
                'severity' => 'critical',
                'paypal_order_id' => $paypalOrderId,
                'metadata' => [
                    'event_type' => $webhookData['event_type'] ?? null,
                ],
            ]);
        }
    } catch (Throwable $e) {
        error_log('PayPal webhook handlePaymentCompleted error: ' . $e->getMessage());
        paypalWebhookMonitor('PayPal completion webhook handler failed.', [
            'severity' => 'critical',
            'exception' => $e,
            'metadata' => [
                'event_type' => $webhookData['event_type'] ?? null,
            ],
        ]);
        // A transient lookup, transaction or wallet error must remain retryable.
        http_response_code(503);
        header('Retry-After: 30');
        echo json_encode(['error' => 'Payment reconciliation unavailable']);
        exit;
    }
}

/**
 * Handle failed/refunded payment with improved error handling
 */
function handlePaymentFailed($webhookData)
{
    try {
        require_once __DIR__ . '/../src/payments/PayPalCaptureFinalizer.php';
        $db = Database::getInstance()->getConnection();
        $orderModel = new Order($db);
        $productModel = new Product($db);
        
        $resource = $webhookData['resource'];
        $paypalOrderId = $resource['supplementary_data']['related_ids']['order_id'] ?? null;
        
        if (!$paypalOrderId) {
            error_log('PayPal webhook handlePaymentFailed: No order ID found');
            paypalWebhookMonitor('PayPal failed/refunded webhook missing order ID.', [
                'severity' => 'warning',
                'metadata' => [
                    'event_type' => $webhookData['event_type'] ?? null,
                ],
            ]);
            return;
        }
        
        $db->beginTransaction();
        $claim = $db->prepare('UPDATE orders SET id=id WHERE paypal_order_id=?');
        $claim->execute([$paypalOrderId]);
        $existingOrder = $orderModel->getByPayPalOrderId($paypalOrderId);

        if ($existingOrder) {
            // Determine the appropriate status
            $status = $webhookData['event_type'] === 'PAYMENT.CAPTURE.REFUNDED' ? 'refunded' : 'failed';
            
            // Captured review orders never deducted stock. A duplicate refund or late denial
            // must not restore stock or reverse a confirmed capture.
            if ($existingOrder['payment_status'] === 'refunded'
                || ($status === 'failed' && $existingOrder['payment_status'] === 'completed')) {
                $db->commit();
                return;
            }
            $notes = (string)($existingOrder['notes'] ?? '');
            $review = strpos($notes, PayPalCaptureFinalizer::REVIEW_MARKER) !== false
                || strpos($notes, '[APPLE PAY REVIEW REQUIRED]') !== false
                || strpos($notes, '[GOOGLE PAY REVIEW REQUIRED]') !== false;
            $shouldRestoreInventory = $existingOrder['payment_status'] === 'completed' && !$review;
            
            // Update order status
            $orderModel->update($existingOrder['id'], [
                'payment_status' => $status,
                'order_status' => 'cancelled'
            ]);
            
            // Restore product quantities if inventory was previously deducted
            if ($shouldRestoreInventory) {
                $items = $orderModel->getItems($existingOrder['id']);
                foreach ($items as $item) {
                    $product = $productModel->getById($item['product_id'], true);
                    if ($product) {
                        $newQuantity = $product['quantity'] + $item['quantity'];
                        $productModel->update($item['product_id'], ['quantity' => $newQuantity]);
                        error_log("Restored {$item['quantity']} units to product #{$item['product_id']} for order #{$existingOrder['order_number']}");
                    }
                }
            }
            
            $db->commit();
            error_log('PayPal webhook: Order ' . $existingOrder['order_number'] . ' marked as ' . $status);
        } else {
            $db->commit();
            error_log('PayPal webhook handlePaymentFailed: Order not found for PayPal order ID: ' . $paypalOrderId);
            paypalWebhookMonitor('PayPal failed/refunded webhook did not match a local order.', [
                'severity' => 'warning',
                'paypal_order_id' => $paypalOrderId,
                'metadata' => [
                    'event_type' => $webhookData['event_type'] ?? null,
                ],
            ]);
        }
    } catch (Throwable $e) {
        if (isset($db) && $db->inTransaction()) $db->rollBack();
        error_log('PayPal webhook handlePaymentFailed error: ' . $e->getMessage());
        paypalWebhookMonitor('PayPal failed/refunded webhook handler failed.', [
            'severity' => 'critical',
            'exception' => $e,
            'metadata' => [
                'event_type' => $webhookData['event_type'] ?? null,
            ],
        ]);
        http_response_code(503);
        header('Retry-After: 30');
        echo json_encode(['error' => 'Payment reconciliation unavailable']);
        exit;
    }
}
