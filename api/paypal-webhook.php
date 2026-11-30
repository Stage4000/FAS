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
require_once __DIR__ . '/../src/utils/ErrorMonitor.php';

use FAS\Config\Database;
use FAS\Models\Order;
use FAS\Models\Product;
use FAS\Integrations\PayPalAPI;
use FAS\Payments\PayPalWebhookSetup;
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

function paypalWebhookIsRewardOrder(array $order): bool
{
    $code = $order['discount_code'] ?? null;
    if (!is_string($code) || $code === '') {
        return false;
    }
    require_once __DIR__ . '/../src/showcase/ShowcaseRewardCode.php';
    return \FAS\Showcase\ShowcaseRewardCode::matches($code);
}

function paypalWebhookReconcile(PDO $db, array $order): array
{
    require_once __DIR__ . '/../src/payments/ApplePayFactory.php';
    $query = $db->prepare('SELECT id FROM applepay_attempts WHERE order_id = ? AND paypal_order_id = ?');
    $query->execute([$order['id'], $order['paypal_order_id']]);
    $attempt = $query->fetchColumn();
    if (!is_string($attempt) || $attempt === '') {
        throw new RuntimeException('Managed payment attempt was not found');
    }
    return \FAS\Payments\ApplePayFactory::make($order['payment_method'])->status($attempt, null);
}

function paypalWebhookRetryReconciliation(string $message): void
{
    http_response_code(503);
    header('Retry-After: 30');
    echo json_encode(['error' => $message]);
    exit;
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

/**
 * Handle completed payment with improved error handling
 */
function handlePaymentCompleted($webhookData)
{
    $managed = false;
    try {
        $db = Database::getInstance()->getConnection();
        $orderModel = new Order($db);
        $productModel = new Product($db);
        
        $resource = $webhookData['resource'];
        // An approval is not a capture. Only completed captures reach this handler.
        $paypalOrderId = $resource['supplementary_data']['related_ids']['order_id']
            ?? null;
        
        if (!$paypalOrderId) {
            error_log('PayPal webhook: No order ID found in webhook data');
            return;
        }
        
        // Check if order already exists
        $existingOrder = $orderModel->getByPayPalOrderId($paypalOrderId);
        
        if ($existingOrder) {
            $method = $existingOrder['payment_method'] ?? '';
            $rewardPayPal = $method === 'paypal' && paypalWebhookIsRewardOrder($existingOrder);
            $managed = $rewardPayPal || in_array($method, ['googlepay', 'applepay'], true);
            if ($managed) {
                // Reconcile using the same verified, atomic path as browser recovery.
                $result = paypalWebhookReconcile($db, $existingOrder);
                if ($rewardPayPal && !in_array($result['state'] ?? '', ['paid', 'review'], true)) {
                    throw new RuntimeException('Managed capture is not yet confirmed');
                }
                return;
            }
            // Check if already processed to avoid duplicate processing
            if ($existingOrder['payment_status'] === 'completed') {
                error_log('PayPal webhook: Order #' . $existingOrder['order_number'] . ' already completed, skipping');
                return;
            }
            
            // Update existing order status
            $orderModel->update($existingOrder['id'], [
                'payment_status' => 'completed',
                'order_status' => 'processing',
                'paypal_transaction_id' => $resource['id'] ?? null
            ]);
            
            // Deduct inventory for this order only if not already deducted
            // Check if inventory was already deducted (order status would be 'processing' or higher)
            if ($existingOrder['order_status'] === 'pending') {
                $items = $orderModel->getItems($existingOrder['id']);
                foreach ($items as $item) {
                    $product = $productModel->getById($item['product_id'], true);
                    if ($product && $product['quantity'] >= $item['quantity']) {
                        $newQuantity = $product['quantity'] - $item['quantity'];
                        $productModel->update($item['product_id'], ['quantity' => $newQuantity]);
                        error_log("Deducted {$item['quantity']} units from product #{$item['product_id']} for order #{$existingOrder['order_number']}");
                    } else {
                        error_log("Warning: Could not deduct inventory for product #{$item['product_id']} in order #{$existingOrder['order_number']}");
                        paypalWebhookMonitor('PayPal webhook could not deduct inventory.', [
                            'severity' => 'critical',
                            'order_id' => $existingOrder['id'] ?? null,
                            'paypal_order_id' => $paypalOrderId ?? null,
                            'product_id' => $item['product_id'] ?? null,
                            'metadata' => [
                                'order_number' => $existingOrder['order_number'] ?? null,
                                'quantity' => $item['quantity'] ?? null,
                            ],
                        ]);
                    }
                }
            } else {
                error_log('PayPal webhook: Inventory already deducted for order #' . $existingOrder['order_number'] . ', skipping');
            }
            
            error_log('PayPal webhook: Updated existing order #' . $existingOrder['order_number']);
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
    } catch (Exception $e) {
        error_log('PayPal webhook handlePaymentCompleted error: ' . $e->getMessage());
        paypalWebhookMonitor('PayPal completion webhook handler failed.', [
            'severity' => 'critical',
            'exception' => $e,
            'metadata' => [
                'event_type' => $webhookData['event_type'] ?? null,
            ],
        ]);
        if ($managed) {
            paypalWebhookRetryReconciliation($rewardPayPal ? 'Payment reconciliation unavailable' : 'Wallet reconciliation unavailable');
        }
    }
}

/**
 * Handle failed/refunded payment with improved error handling
 */
function handlePaymentFailed($webhookData)
{
    $rewardOrder = false;
    try {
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
        
        $existingOrder = $orderModel->getByPayPalOrderId($paypalOrderId);
        
        if ($existingOrder) {
            $rewardOrder = in_array($existingOrder['payment_method'] ?? '', ['paypal', 'googlepay', 'applepay'], true)
                && paypalWebhookIsRewardOrder($existingOrder);
            if ($rewardOrder) {
                if ($webhookData['event_type'] === 'PAYMENT.CAPTURE.REFUNDED') {
                    // A refund can be partial, and a captured review order may have no stock deduction.
                    paypalWebhookMonitor('Showcase payment refund needs reconciliation.', [
                        'severity' => 'warning',
                        'order_id' => $existingOrder['id'],
                        'paypal_order_id' => $paypalOrderId,
                    ]);
                } else {
                    // Only the verified provider order can resolve this managed attempt.
                    paypalWebhookReconcile($db, $existingOrder);
                }
                return;
            }

            // Determine the appropriate status
            $status = $webhookData['event_type'] === 'PAYMENT.CAPTURE.REFUNDED' ? 'refunded' : 'failed';
            
            // Check if order was already completed (and thus inventory was deducted)
            $shouldRestoreInventory = ($existingOrder['payment_status'] === 'completed');
            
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
            
            error_log('PayPal webhook: Order ' . $existingOrder['order_number'] . ' marked as ' . $status);
        } else {
            error_log('PayPal webhook handlePaymentFailed: Order not found for PayPal order ID: ' . $paypalOrderId);
            paypalWebhookMonitor('PayPal failed/refunded webhook did not match a local order.', [
                'severity' => 'warning',
                'paypal_order_id' => $paypalOrderId,
                'metadata' => [
                    'event_type' => $webhookData['event_type'] ?? null,
                ],
            ]);
        }
    } catch (Exception $e) {
        error_log('PayPal webhook handlePaymentFailed error: ' . $e->getMessage());
        paypalWebhookMonitor('PayPal failed/refunded webhook handler failed.', [
            'severity' => 'critical',
            'exception' => $e,
            'metadata' => [
                'event_type' => $webhookData['event_type'] ?? null,
            ],
        ]);
        if ($rewardOrder) {
            paypalWebhookRetryReconciliation('Payment reconciliation unavailable');
        }
    }
}
