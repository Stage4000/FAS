<?php
declare(strict_types=1);
namespace FAS\Payments;

require_once __DIR__ . '/PayPalOrderVerifier.php';
require_once __DIR__ . '/PaidOrderNoticeQueue.php';
require_once __DIR__ . '/../models/Order.php';
require_once __DIR__ . '/../models/Coupon.php';

use FAS\Models\Order;
use FAS\Models\Coupon;
use PDO;
use RuntimeException;
use Throwable;

/** Common local settlement path for a provider-confirmed standard PayPal capture. */
final class PayPalCaptureFinalizer
{
    public const REVIEW_MARKER = '[PAYPAL REVIEW REQUIRED]';
    public const REVIEW_MESSAGE = 'Payment was captured, but this order needs inventory review. Do not pay again; contact support.';

    public static function completedState(array $order, string $paypalId, string $captureId): string
    {
        if (($order['payment_method'] ?? '') !== 'paypal'
            || !hash_equals((string)($order['paypal_order_id'] ?? ''), $paypalId)
            || ($captureId !== '' && !hash_equals((string)($order['paypal_transaction_id'] ?? ''), $captureId))) {
            throw new CheckoutProblem('reference_mismatch', 'This order has a different payment reference. Contact support.');
        }
        return strpos((string)($order['notes'] ?? ''), self::REVIEW_MARKER) !== false ? 'review' : 'already_completed';
    }

    /**
     * Provider lookup happens outside the writer lock; all binding, amount and
     * shipping checks are repeated against the current local order under lock.
     * A stock conflict records captured payment without any stock/coupon deduction.
     */
    public static function finalize(PDO $db, int $orderId, string $paypalId, array $provider, string $claimedCapture, bool $preparePaidNotice=false): array
    {
        $orders = new Order($db);
        $db->beginTransaction();
        try {
            $claim = $db->prepare('UPDATE orders SET id=id WHERE id=?');
            $claim->execute([$orderId]);
            $order = $orders->getById($orderId);
            if (!$order || ($order['payment_method'] ?? '') !== 'paypal') {
                throw new CheckoutProblem('verification_failed', 'The local order changed and needs payment review. Do not pay again.');
            }
            $captureId = PayPalOrderVerifier::capture($order, $paypalId, $provider, $claimedCapture);
            if (($order['payment_status'] ?? '') === 'completed') {
                $state = self::completedState($order, $paypalId, $captureId);
                $db->commit();
                return ['state'=>$state, 'order_number'=>$order['order_number'], 'inventory_issues'=>[]];
            }
            if (!in_array($order['payment_status'] ?? '', ['pending', 'failed'], true)
                || (!empty($order['paypal_order_id']) && !hash_equals((string)$order['paypal_order_id'], $paypalId))) {
                throw new CheckoutProblem('reference_mismatch', 'This order has a different payment reference or prior settlement. Contact support.');
            }
            $duplicate = $db->prepare('SELECT id FROM orders WHERE (paypal_order_id=? OR paypal_transaction_id=?) AND id<>? LIMIT 1');
            $duplicate->execute([$paypalId, $captureId, $orderId]);
            if ($duplicate->fetchColumn()) {
                throw new CheckoutProblem('duplicate_payment', 'This payment is already linked to another order. Contact support.');
            }

            $items = $orders->getItems($orderId);
            $issues = [];
            $quantities = [];
            if (!$items) $issues[] = 'No saved order items';
            if (($order['order_status'] ?? '') !== 'pending') $issues[] = 'Fulfillment status changed before settlement';
            foreach ($items as $item) {
                $id = filter_var($item['product_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
                $qty = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
                if ($id === false || $qty === false || $qty > PHP_INT_MAX - ($quantities[$id] ?? 0)) {
                    $issues[] = 'Invalid saved order item';
                    continue;
                }
                $quantities[$id] = ($quantities[$id] ?? 0) + $qty;
            }
            $select = $db->prepare('SELECT id, quantity, is_active FROM products WHERE id=?');
            foreach ($quantities as $id=>$qty) {
                $select->execute([$id]);
                $product = $select->fetch(PDO::FETCH_ASSOC);
                if (!$product || empty($product['is_active']) || (int)$product['quantity'] < $qty) {
                    $issues[] = 'Product #' . $id . ' unavailable for total quantity ' . $qty;
                }
            }
            $state = $issues ? 'review' : 'completed';
            $changes = [
                'payment_status'=>'completed', 'order_status'=>$issues ? 'pending' : 'processing',
                'paypal_order_id'=>$paypalId, 'paypal_transaction_id'=>$captureId,
            ];
            if ($issues) {
                $changes['notes'] = (string)($order['notes'] ?? '') . "\n" . self::REVIEW_MARKER
                    . ' Payment captured; inventory changed. Do not fulfill until reconciled. Capture: ' . $captureId;
            } else {
                $deduct = $db->prepare("UPDATE products SET quantity=quantity-? WHERE id=? AND quantity>=? AND is_active=1");
                foreach ($quantities as $id=>$qty) {
                    $deduct->execute([$qty, $id, $qty]);
                    if ($deduct->rowCount() !== 1) throw new RuntimeException('Inventory update failed under checkout lock');
                }
                if (!empty($order['discount_code']) && $order['discount_code']!=='FAS-SHOWCASE-REWARD' && !(new Coupon($db))->incrementUsage($order['discount_code'])) {
                    throw new RuntimeException('Coupon usage update failed under checkout lock');
                }
            }
            if (($order['discount_code']??null)==='FAS-SHOWCASE-REWARD'
                || $db->query("SELECT 1 FROM main.sqlite_master WHERE name='showcase_reward_reservations'")->fetchColumn()) {
                require_once __DIR__.'/ShowcaseRewardReservations.php';
                ShowcaseRewardReservations::consume($db,$order,$captureId,(bool)$issues);
            }
            if (!$orders->update($orderId, $changes)) throw new RuntimeException('Unable to record captured payment');
            if ($preparePaidNotice && PaidOrderNoticeQueue::recordFresh($db,$orderId,$state==='review'?'review':'paid')==='unavailable') {
                error_log('Paid order notice intent unavailable; no notification was attempted.');
            }
            $db->commit();
            return ['state'=>$state, 'order_number'=>$order['order_number'], 'inventory_issues'=>$issues];
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }
}
