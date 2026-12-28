<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../src/config/Database.php';
require_once __DIR__ . '/../src/utils/Timezone.php';
require_once __DIR__ . '/../src/models/Order.php';
require_once __DIR__ . '/../src/shipping/ShippingOrder.php';
require_once __DIR__ . '/../src/payments/PaidOrderNoticeReview.php';
require_once __DIR__ . '/../src/utils/OrderReviewFlags.php';
require_once __DIR__ . '/../src/utils/CSRF.php';

$auth = new AdminAuth();
$auth->requireLogin();

use FAS\Config\Database;
use FAS\Models\Order;
use FAS\Utils\Timezone;
use FAS\Utils\CSRF;

$db = Database::getInstance()->getConnection();
$orderModel = new Order($db);

$orderId = $_GET['id'] ?? null;

if (!$orderId) {
    header('Location: orders.php');
    exit;
}

$order = $orderModel->getById($orderId);
if (!$order) {
    header('Location: orders.php');
    exit;
}

$items = $orderModel->getItems($orderId);
$serviceStorageAvailable = \FAS\Utils\OrderReviewFlags::serviceAvailable($db);
$shippingSelection = $serviceStorageAvailable ? \FAS\Shipping\ShippingOrder::find($db, (int)$orderId) : null;
$merchantNoticeLabel = \FAS\Payments\PaidOrderNoticeReview::label(\FAS\Payments\PaidOrderNoticeReview::statusForOrder($db,(int)$orderId));
$merchantNoticePreview = \FAS\Payments\PaidOrderNoticeReview::previewForOrder($db,(int)$orderId);
$shippingAddress = json_decode($order['shipping_address'] ?? '', true);
$billingAddress = json_decode($order['billing_address'] ?? '', true);

// Handle status updates
$success = '';
$error = '';
$knownOrderStatuses = ['pending', 'paid', 'processing', 'shipped', 'delivered', 'completed', 'cancelled'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])
    && !CSRF::validateToken($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    $error = 'Your session expired. Refresh the page and try again.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    switch ($_POST['action']) {
        case 'update_status':
            $newStatus = $_POST['order_status'] ?? null;
            if (!is_string($newStatus) || !in_array($newStatus, $knownOrderStatuses, true)) {
                http_response_code(422);
                $error = 'Choose a valid order status.';
                break;
            }
            $result = $orderModel->update($orderId, ['order_status' => $newStatus]);
            if ($result) {
                $success = 'Order status updated successfully';
                $order['order_status'] = $newStatus;
            } else {
                $error = 'Failed to update order status';
            }
            break;
        
        case 'update_tracking':
            $trackingInput = $_POST['tracking_number'] ?? '';
            $trackingNumber = is_string($trackingInput) ? trim($trackingInput) : '';
            if (!is_string($trackingInput) || ($trackingNumber !== '' && preg_match('/\A[A-Za-z0-9][A-Za-z0-9 -]{0,99}\z/', $trackingNumber) !== 1)) {
                $error = 'Enter a tracking number using letters, numbers, spaces or hyphens.';
                break;
            }
            $result = $orderModel->update($orderId, ['tracking_number' => $trackingNumber]);
            if ($result) {
                $success = 'Tracking information updated successfully';
                $order['tracking_number'] = $trackingNumber;
            } else {
                $error = 'Failed to update tracking information';
            }
            break;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order Details - Admin Panel</title>
    <link rel="shortcut icon" href="../gallery/favicons/favicon.png">
    <link rel="manifest" href="/admin/manifest.json">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="css/admin-style.css">
</head>
<body class="bg-light">
    <?php include __DIR__ . '/includes/nav.php'; ?>
    
    <div class="admin-hero d-flex flex-column flex-lg-row justify-content-between align-items-start align-items-lg-center gap-3">
        <h1>
            <i class="fas fa-shopping-cart me-2"></i>Order Details
        </h1>
        <a href="orders.php" class="btn btn-outline-secondary">
            <i class="fas fa-arrow-left me-1"></i>Back to Orders
        </a>
    </div>
    
    <?php if ($success): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <?php echo htmlspecialchars($success); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    
    <?php if ($error): ?>
        <div class="alert alert-danger alert-dismissible fade show">
            <?php echo htmlspecialchars($error); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    
    <?php if ($order['payment_status'] === 'completed' && $order['order_status'] === 'pending'): ?>
        <div class="alert alert-warning" role="status">
            <strong>Paid — fulfillment pending.</strong>
            Payment is recorded as completed. Review the payment reference, inventory and any order notes before changing fulfillment status or arranging shipment.
            Reconcile the existing payment before requesting another.
        </div>
    <?php endif; ?>

    <?php if ($merchantNoticeLabel !== null): ?>
        <div class="alert alert-secondary" role="status"><?php echo htmlspecialchars($merchantNoticeLabel, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <?php if ($merchantNoticePreview !== null): ?>
        <details class="card border-0 shadow-sm mb-4" id="merchant-notice-preview">
            <summary class="card-header fw-semibold">Preview saved merchant notice</summary>
            <div class="card-body">
                <p class="text-muted small">Read-only preview of the saved capture evidence. It does not send, queue or confirm delivery of a notice.</p>
                <p class="mb-1"><strong>Subject</strong></p>
                <p class="text-break"><?php echo htmlspecialchars($merchantNoticePreview['subject'], ENT_QUOTES, 'UTF-8'); ?></p>
                <p class="mb-1"><strong>Message</strong></p>
                <div class="text-break"><?php echo nl2br(htmlspecialchars($merchantNoticePreview['text'], ENT_QUOTES, 'UTF-8')); ?></div>
            </div>
        </details>
    <?php endif; ?>

    <div class="row">
        <!-- Order Information -->
        <div class="col-lg-8">
            <!-- Order Header -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <h5 class="mb-3">Order #<?php echo htmlspecialchars($order['order_number']); ?></h5>
                            <p class="mb-1">
                                <strong>Date:</strong> 
                                <?php echo Timezone::timestampElement($order['created_at']); ?>
                            </p>
                            <p class="mb-1">
                                <strong>Payment Method:</strong> 
                                <?php echo htmlspecialchars(ucfirst((string)($order['payment_method'] ?? 'paypal')), ENT_QUOTES, 'UTF-8'); ?>
                            </p>
                            <?php if ($order['paypal_transaction_id']): ?>
                                <p class="mb-1">
                                    <strong>Transaction ID:</strong> 
                                    <code><?php echo htmlspecialchars($order['paypal_transaction_id']); ?></code>
                                </p>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-6 text-md-end">
                            <?php
                            $statusBadgeClass = match($order['order_status']) {
                                'completed' => 'success',
                                'processing' => 'info',
                                'pending' => 'warning',
                                'cancelled' => 'danger',
                                default => 'secondary'
                            };
                            $paymentBadgeClass = match($order['payment_status']) {
                                'completed' => 'success',
                                'pending' => 'warning',
                                'failed' => 'danger',
                                default => 'secondary'
                            };
                            ?>
                            <div class="mb-2">
                                <span class="badge bg-<?php echo $statusBadgeClass; ?> fs-6">
                                    <?php echo htmlspecialchars(ucfirst((string)$order['order_status']), ENT_QUOTES, 'UTF-8'); ?>
                                </span>
                            </div>
                            <div>
                                <span class="badge bg-<?php echo $paymentBadgeClass; ?> fs-6">
                                    Payment: <?php echo htmlspecialchars(ucfirst((string)$order['payment_status']), ENT_QUOTES, 'UTF-8'); ?>
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- Order Items -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-body">
                    <h5 class="mb-3">Order Items</h5>
                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Product</th>
                                    <th>SKU</th>
                                    <th>Quantity</th>
                                    <th>Price</th>
                                    <th>Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($items as $item): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($item['product_name']); ?></td>
                                        <td><?php echo htmlspecialchars($item['product_sku'] ?? 'N/A'); ?></td>
                                        <td><?php echo $item['quantity']; ?></td>
                                        <td>$<?php echo number_format($item['unit_price'], 2); ?></td>
                                        <td>$<?php echo number_format($item['total_price'], 2); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td colspan="4" class="text-end"><strong>Subtotal:</strong></td>
                                    <td><strong>$<?php echo number_format($order['subtotal'], 2); ?></strong></td>
                                </tr>
                                <tr>
                                    <td colspan="4" class="text-end">Shipping:</td>
                                    <td>$<?php echo number_format($order['shipping_cost'], 2); ?></td>
                                </tr>
                                <tr>
                                    <td colspan="4" class="text-end">Tax:</td>
                                    <td>$<?php echo number_format($order['tax_amount'], 2); ?></td>
                                </tr>
                                <tr class="table-active">
                                    <td colspan="4" class="text-end"><strong>Total:</strong></td>
                                    <td><strong class="text-danger">$<?php echo number_format($order['total_amount'], 2); ?></strong></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>
            
            <!-- Customer Information -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-body">
                    <h5 class="mb-3">Customer Information</h5>
                    <div class="row">
                        <div class="col-md-6">
                            <p class="mb-1"><strong>Name:</strong> <?php echo htmlspecialchars($order['customer_name'] ?? 'N/A'); ?></p>
                            <p class="mb-1"><strong>Email:</strong> <a href="mailto:<?php echo htmlspecialchars($order['customer_email']); ?>"><?php echo htmlspecialchars($order['customer_email']); ?></a></p>
                            <?php if ($order['customer_phone']): ?>
                                <p class="mb-1"><strong>Phone:</strong> <?php echo htmlspecialchars($order['customer_phone']); ?></p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- Shipping Address -->
            <?php if ($shippingAddress): ?>
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-body">
                        <h5 class="mb-3">Shipping Address</h5>
                        <address>
                            <?php echo htmlspecialchars($shippingAddress['address1'] ?? ''); ?><br>
                            <?php if (!empty($shippingAddress['address2'])): ?>
                                <?php echo htmlspecialchars($shippingAddress['address2']); ?><br>
                            <?php endif; ?>
                            <?php echo htmlspecialchars($shippingAddress['city'] ?? ''); ?>, 
                            <?php echo htmlspecialchars($shippingAddress['state'] ?? ''); ?> 
                            <?php echo htmlspecialchars($shippingAddress['zip'] ?? ''); ?><br>
                            <?php echo htmlspecialchars($shippingAddress['country'] ?? ''); ?>
                        </address>
                    </div>
                </div>
            <?php endif; ?>
            <?php if ($shippingSelection): ?>
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-body">
                        <h5 class="mb-3">Selected Shipping</h5>
                        <div class="row g-3">
                            <div class="col-sm-6">
                                <div class="text-muted small">Carrier and service</div>
                                <strong><?php echo htmlspecialchars($shippingSelection['courier_name'] . ' — ' . $shippingSelection['service_name']); ?></strong>
                            </div>
                            <div class="col-sm-6">
                                <div class="text-muted small">Quoted shipping</div>
                                <strong>$<?php echo number_format($shippingSelection['quoted_cents'] / 100, 2); ?></strong>
                            </div>
                            <?php if (in_array($shippingSelection['provider'], ['usps', 'ups'], true)): ?>
                                <div class="col-sm-6">
                                    <div class="text-muted small">Carrier estimate</div>
                                    <strong>$<?php echo number_format(($shippingSelection['carrier_quote_cents'] ?? $shippingSelection['quoted_cents']) / 100, 2); ?></strong>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($shippingSelection['packages'])): ?>
                                <div class="col-12">
                                    <div class="text-muted small mb-1">Quoted parcels</div>
                                    <div class="d-flex flex-wrap gap-2">
                                        <?php foreach ($shippingSelection['packages'] as $index => $parcel): ?>
                                            <span class="badge text-bg-light border fw-normal">
                                                #<?php echo $index + 1; ?>:
                                                <?php echo htmlspecialchars((string)$parcel['weight']); ?> lb,
                                                <?php echo htmlspecialchars((string)$parcel['length']); ?> ×
                                                <?php echo htmlspecialchars((string)$parcel['width']); ?> ×
                                                <?php echo htmlspecialchars((string)$parcel['height']); ?> in
                                            </span>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                        <?php if (in_array($shippingSelection['provider'], ['usps', 'ups'], true)): ?>
                            <a class="btn btn-outline-primary mt-3" href="shipping-label.php?id=<?php echo (int)$orderId; ?>">
                                <i class="fas fa-box me-1"></i>Review shipping labels
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php else: ?>
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-body">
                        <h5 class="mb-2">Selected Shipping</h5>
                        <?php if ($serviceStorageAvailable): ?>
                         <p class="text-muted mb-0">No checkout service was saved for this order. The shipping charge and any tracking number do not tell you which service the buyer selected.</p>
                         <?php else: ?>
                         <p class="text-muted mb-0">Checkout service storage is unavailable. Missing saved services cannot be determined until storage is initialized.</p>
                         <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
            
            <!-- Order Notes -->
            <?php if ($order['notes']): ?>
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-body">
                        <h5 class="mb-3">Order Notes</h5>
                        <p><?php echo nl2br(htmlspecialchars($order['notes'])); ?></p>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        
        <!-- Sidebar Actions -->
        <div class="col-lg-4">
            <!-- Update Status -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-body">
                    <h5 class="mb-3">Update Status</h5>
                    <form method="POST">
                        <?php echo CSRF::tokenField(); ?>
                        <input type="hidden" name="action" value="update_status">
                        <div class="mb-3">
                            <label class="form-label">Order Status</label>
                            <select name="order_status" class="form-select" required>
                                <?php if (!in_array($order['order_status'], ['pending', 'processing', 'completed', 'cancelled'], true)): ?>
                                    <?php if (in_array($order['order_status'], $knownOrderStatuses, true)): ?>
                                        <option value="<?php echo htmlspecialchars($order['order_status'], ENT_QUOTES, 'UTF-8'); ?>" selected>
                                            <?php echo htmlspecialchars(ucfirst($order['order_status']), ENT_QUOTES, 'UTF-8'); ?> (current status)
                                        </option>
                                    <?php else: ?>
                                        <option value="" selected disabled>Choose a valid status</option>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <option value="pending" <?php echo $order['order_status'] === 'pending' ? 'selected' : ''; ?>>Pending</option>
                                <option value="processing" <?php echo $order['order_status'] === 'processing' ? 'selected' : ''; ?>>Processing</option>
                                <option value="completed" <?php echo $order['order_status'] === 'completed' ? 'selected' : ''; ?>>Completed</option>
                                <option value="cancelled" <?php echo $order['order_status'] === 'cancelled' ? 'selected' : ''; ?>>Cancelled</option>
                            </select>
                        </div>
                        <button type="submit" class="btn btn-primary w-100">
                            <i class="fas fa-save me-1"></i>Update Status
                        </button>
                    </form>
                </div>
            </div>
            
            <!-- Tracking Information -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-body">
                    <h5 class="mb-3">Tracking Information</h5>
                    <form method="POST">
                        <?php echo CSRF::tokenField(); ?>
                        <input type="hidden" name="action" value="update_tracking">
                        <div class="mb-3">
                            <label class="form-label">Tracking Number</label>
                            <input type="text" name="tracking_number" class="form-control" 
                                   value="<?php echo htmlspecialchars($order['tracking_number'] ?? ''); ?>"
                                   placeholder="Enter tracking number">
                        </div>
                        <button type="submit" class="btn btn-primary w-100">
                            <i class="fas fa-shipping-fast me-1"></i>Update Tracking
                        </button>
                    </form>
                    <p class="small text-muted mt-3 mb-0">Saving tracking does not buy a label, confirm carrier handoff, or change the order status.</p>
                     <?php if ($order['payment_status'] === 'completed' && in_array($order['order_status'], ['processing','shipped'], true)
                         && trim((string)($order['tracking_number'] ?? ''), " \t\n\r\v") === ''): ?>
                         <p class="small fw-semibold mt-2 mb-0">No order tracking number recorded. This does not establish that no label or shipment exists. <a href="shipping-operations.php">Review carrier tracking.</a></p>
                     <?php endif; ?>
                    <?php if (!empty($order['shipped_at'])): ?>
                        <p class="small text-muted mt-2 mb-0">Legacy tracking timestamp: <?php echo Timezone::timestampElement($order['shipped_at']); ?>. This is not proof of shipment.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    
    <?php include __DIR__ . '/includes/footer.php'; ?>
</body>
</html>
