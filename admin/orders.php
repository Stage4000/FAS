<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../src/config/Database.php';
require_once __DIR__ . '/../src/utils/Timezone.php';
require_once __DIR__ . '/../src/models/Order.php';
require_once __DIR__ . '/../src/shipping/ShippingOrder.php';
require_once __DIR__ . '/../src/payments/PaidOrderNoticeReview.php';
require_once __DIR__ . '/../src/utils/OrderReviewFlags.php';

$auth = new AdminAuth();
$auth->requireLogin();

use FAS\Config\Database;
use FAS\Models\Order;
use FAS\Utils\Timezone;

$db = Database::getInstance()->getConnection();
$orderModel = new Order($db);

// Load site configuration
$configFile = __DIR__ . '/../src/config/config.php';
if (!file_exists($configFile)) {
    $configFile = __DIR__ . '/../src/config/config.example.php';
}
$config = require $configFile;
$siteUrl = $config['site']['url'] ?? 'https://yoursite.com';

// Get filter parameters
$status = $_GET['status'] ?? 'all';
if (!is_string($status)) $status = 'all';
$search = $_GET['search'] ?? '';
if (!is_string($search)) $search = '';
$review = $_GET['review'] ?? 'all';
if (!is_string($review) || !in_array($review, ['all','missing_service','no_order_tracking','notice_review'], true)) $review = 'all';

// These read-only flags report only stored evidence, never carrier handoff or email delivery.
$reviewFlags = \FAS\Utils\OrderReviewFlags::conditions($db);
$serviceStorageAvailable = $reviewFlags['shipping_available'];
$noticeStorageAvailable = $reviewFlags['notice_available'];
$noticeStatus = $reviewFlags['notice_status'];
$noticeReview = $reviewFlags['notice_review'];
$missingService = $reviewFlags['missing_service'];
$missingTracking = $reviewFlags['no_order_tracking'];
$paidPending = $reviewFlags['paid_pending'];

// Build query - only select columns needed for list view
$sql = "SELECT id, order_number, customer_name, customer_email, created_at, 
        total_amount, payment_status, order_status,
        CASE WHEN {$missingService} THEN 1 ELSE 0 END AS missing_saved_service,
        CASE WHEN {$missingTracking} THEN 1 ELSE 0 END AS no_order_tracking,
        {$noticeStatus} AS merchant_notice_status
        FROM orders WHERE 1=1";
$params = [];

if ($status === 'paid_pending') {
    $sql .= " AND ({$paidPending})";
} elseif ($status !== 'all') {
    $sql .= " AND order_status = ?";
    $params[] = $status;
}

if ($review === 'missing_service') {
    $sql .= " AND ({$missingService})";
} elseif ($review === 'no_order_tracking') {
    $sql .= " AND ({$missingTracking})";
} elseif ($review === 'notice_review') {
    $sql .= " AND ({$noticeReview})";
}

if (!empty($search)) {
    $sql .= " AND (order_number LIKE ? OR customer_email LIKE ? OR customer_name LIKE ?)";
    $searchTerm = "%{$search}%";
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
}

$sql .= " ORDER BY created_at DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get order statistics
$statsQuery = "SELECT 
    COUNT(*) as total_orders,
    SUM(CASE WHEN order_status = 'pending' THEN 1 ELSE 0 END) as pending_orders,
    SUM(CASE WHEN {$paidPending} THEN 1 ELSE 0 END) as paid_pending_orders,
    SUM(CASE WHEN order_status = 'processing' THEN 1 ELSE 0 END) as processing_orders,
    SUM(CASE WHEN order_status = 'completed' THEN 1 ELSE 0 END) as completed_orders,
    SUM(CASE WHEN order_status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_orders,
    SUM(total_amount) as total_revenue
FROM orders";
$stats = $db->query($statsQuery)->fetch(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Orders - Admin Panel</title>
    <link rel="shortcut icon" href="../gallery/favicons/favicon.png">
    <link rel="manifest" href="/admin/manifest.json">
    <!-- PWA Meta Tags -->
    <meta name="theme-color" content="#db0335">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="FAS Admin">
    <link rel="apple-touch-icon" href="/gallery/favicons/favicon-180x180.png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://unpkg.com/aos@2.3.1/dist/aos.css" rel="stylesheet">
    <link rel="stylesheet" href="css/admin-style.css">
</head>
<body class="bg-light">
    <?php include __DIR__ . '/includes/nav.php'; ?>
    
    <div class="admin-hero" data-aos="fade-down">
    <h1 class="display-6 fw-bold"><i class="fas fa-shopping-cart me-2"></i>Orders Management</h1>
</div>
    
    <!-- Statistics Cards -->
    <div class="row mb-4">
        <div class="col-md-3" data-aos="fade-up" data-aos-delay="100">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h6 class="text-muted">Total Orders</h6>
                    <h3 class="mb-0"><?php echo $stats['total_orders'] ?? 0; ?></h3>
                </div>
            </div>
        </div>
        <div class="col-md-3" data-aos="fade-up" data-aos-delay="200">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h6 class="text-muted">Pending</h6>
                    <h3 class="mb-0 text-warning"><?php echo $stats['pending_orders'] ?? 0; ?></h3>
                    <a class="small d-inline-block mt-2" href="orders.php?status=paid_pending">
                        <?php echo (int)($stats['paid_pending_orders'] ?? 0); ?> paid; fulfillment pending
                    </a>
                </div>
            </div>
        </div>
        <div class="col-md-3" data-aos="fade-up" data-aos-delay="300">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h6 class="text-muted">Processing</h6>
                    <h3 class="mb-0 text-info"><?php echo $stats['processing_orders'] ?? 0; ?></h3>
                </div>
            </div>
        </div>
        <div class="col-md-3" data-aos="fade-up" data-aos-delay="400">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h6 class="text-muted">Total Revenue</h6>
                    <h3 class="mb-0 text-success">$<?php echo number_format($stats['total_revenue'] ?? 0, 2); ?></h3>
                </div>
            </div>
        </div>
    </div>
    
    <!-- PayPal REST webhook configuration -->
    <div class="alert alert-info mb-4">
        <h5><i class="fas fa-info-circle me-2" aria-hidden="true"></i>PayPal REST webhook</h5>
        <p class="mb-2">Checkout uses signed REST payment notifications for the configured PayPal app and environment. Do not register this URL as a legacy IPN listener.</p>
        <p class="mb-2">Listener: <code class="text-break"><?php echo htmlspecialchars(rtrim($siteUrl, '/') . '/api/paypal-webhook.php', ENT_QUOTES, 'UTF-8'); ?></code></p>
        <ol class="mb-2">
            <li>Ask your technical administrator to check the configured app and listener from the checkout host using <code>php scripts/paypal-webhook-setup.php check</code>. This does not register or change a subscription.</li>
            <li>If configuration is needed, the administrator can use <code>php scripts/paypal-webhook-setup.php setup</code> only after the change is authorized. It registers or verifies the REST subscription and saves the app-specific webhook ID.</li>
            <li>Verify a signed event delivery separately before relying on automated order updates. A readiness probe rejecting unsigned requests is not proof of successful payment delivery.</li>
        </ol>
        <p class="mb-0 small">Expected notifications: capture completed, denied, and refunded. Opening this page does not contact PayPal or change payment settings.</p>
    </div>

    <!-- Filters -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body">
            <form method="GET" class="row g-3">
                <div class="col-md-3">
                    <label class="form-label" for="order-status-filter">Filter by Status</label>
                    <select id="order-status-filter" name="status" class="form-select" onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()">
                        <option value="all" <?php echo $status === 'all' ? 'selected' : ''; ?>>All Orders</option>
                        <option value="pending" <?php echo $status === 'pending' ? 'selected' : ''; ?>>Pending</option>
                        <option value="paid_pending" <?php echo $status === 'paid_pending' ? 'selected' : ''; ?>>Paid — fulfillment pending</option>
                        <option value="processing" <?php echo $status === 'processing' ? 'selected' : ''; ?>>Processing</option>
                        <option value="completed" <?php echo $status === 'completed' ? 'selected' : ''; ?>>Completed</option>
                        <option value="cancelled" <?php echo $status === 'cancelled' ? 'selected' : ''; ?>>Cancelled</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="order-review-filter">Review flags</label>
                    <select id="order-review-filter" name="review" class="form-select" onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()">
                        <option value="all" <?php echo $review === 'all' ? 'selected' : ''; ?>>All review flags</option>
                        <option value="missing_service" <?php echo $review === 'missing_service' ? 'selected' : ''; ?> <?php echo !$serviceStorageAvailable ? 'disabled' : ''; ?>>No saved checkout service</option>
                        <option value="no_order_tracking" <?php echo $review === 'no_order_tracking' ? 'selected' : ''; ?>>No order tracking number recorded</option>
                        <option value="notice_review" <?php echo $review === 'notice_review' ? 'selected' : ''; ?> <?php echo !$noticeStorageAvailable ? 'disabled' : ''; ?>>Merchant paid-order notice review</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="order-search">Search</label>
                    <input id="order-search" type="text" name="search" class="form-control" placeholder="Order number, email, or customer name" value="<?php echo htmlspecialchars($search); ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label">&nbsp;</label>
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="fas fa-search me-1"></i>Search
                    </button>
                </div>
            </form>
        </div>
    </div>
    
    <?php if ($status === 'paid_pending'): ?>
        <div class="alert alert-warning" role="status">
            <strong>Paid — fulfillment pending.</strong>
            These orders have a recorded completed payment and pending fulfillment. Review the order details before shipping.
        </div>
    <?php endif; ?>

    <?php if (!$serviceStorageAvailable): ?>
        <div class="alert alert-secondary" role="status">Checkout service storage is unavailable. Missing saved services cannot be determined or filtered until storage is initialized.</div>
    <?php endif; ?>
    <?php if (!$noticeStorageAvailable): ?>
        <p class="small text-muted" role="status">Merchant paid-order notice receipt storage is unavailable. No notification failure or delivery determination is made.</p>
    <?php endif; ?>
    <p class="small text-muted mb-3">Review flags describe stored order records. An order tracking number is not proof of carrier handoff, and an empty number does not establish that no label or shipment exists. <a href="shipping-operations.php">Review carrier tracking and shipping notifications.</a></p>

    <!-- Orders Table -->
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead>
                        <tr>
                            <th>Order #</th>
                            <th>Customer</th>
                            <th>Date</th>
                            <th>Total</th>
                            <th>Payment</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($orders)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-4">
                                    <i class="fas fa-inbox fa-3x text-muted mb-3"></i>
                                    <p class="text-muted"><?php echo $review === 'missing_service' && !$serviceStorageAvailable ? 'No service records evaluated' : ($review === 'notice_review' && !$noticeStorageAvailable ? 'No merchant notice records evaluated' : 'No orders found'); ?></p>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($orders as $order): ?>
                                <tr>
                                    <td>
                                        <strong><?php echo htmlspecialchars($order['order_number']); ?></strong>
                                    </td>
                                    <td>
                                        <div><?php echo htmlspecialchars($order['customer_name'] ?? 'N/A'); ?></div>
                                        <small class="text-muted"><?php echo htmlspecialchars($order['customer_email']); ?></small>
                                    </td>
                                    <td>
                                        <?php 
                                        $date = null;
                                        echo Timezone::timestampElement($order['created_at'], 'date');
                                        ?>
                                        <br>
                                        <small class="text-muted"><?php echo Timezone::timestampElement($order['created_at'], 'time'); ?></small>
                                    </td>
                                    <td><strong>$<?php echo number_format($order['total_amount'], 2); ?></strong></td>
                                    <td>
                                        <?php
                                        $badgeClass = match($order['payment_status']) {
                                            'completed' => 'success',
                                            'pending' => 'warning',
                                            'failed' => 'danger',
                                            default => 'secondary'
                                        };
                                        ?>
                                        <span class="badge bg-<?php echo $badgeClass; ?>">
                                            <?php echo htmlspecialchars(ucfirst((string)$order['payment_status']), ENT_QUOTES, 'UTF-8'); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php
                                        $statusBadgeClass = match($order['order_status']) {
                                            'completed' => 'success',
                                            'processing' => 'info',
                                            'pending' => 'warning',
                                            'cancelled' => 'danger',
                                            default => 'secondary'
                                        };
                                        ?>
                                        <span class="badge bg-<?php echo $statusBadgeClass; ?>">
                                            <?php echo htmlspecialchars(ucfirst((string)$order['order_status']), ENT_QUOTES, 'UTF-8'); ?>
                                        </span>
                                        <?php if ($order['payment_status'] === 'completed' && $order['order_status'] === 'pending'): ?>
                                            <small class="d-block fw-semibold mt-1">Paid — fulfillment pending</small>
                                        <?php endif; ?>
                                        <?php if (!empty($order['missing_saved_service'])): ?>
                                            <small class="d-block fw-semibold mt-1">No saved checkout service</small>
                                        <?php endif; ?>
                                        <?php if (!empty($order['no_order_tracking'])): ?>
                                            <small class="d-block fw-semibold mt-1">No order tracking number recorded</small>
                                        <?php endif; ?>
                                        <?php if ($noticeLabel = \FAS\Payments\PaidOrderNoticeReview::label($order['merchant_notice_status'])): ?>
                                            <small class="d-block fw-semibold mt-1"><?php echo htmlspecialchars($noticeLabel, ENT_QUOTES, 'UTF-8'); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a href="order-details.php?id=<?php echo $order['id']; ?>" class="btn btn-sm btn-outline-primary">
                                            <i class="fas fa-eye me-1"></i>View
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    
    <?php include __DIR__ . '/includes/footer.php'; ?>
    
    <script src="https://unpkg.com/aos@2.3.1/dist/aos.js"></script>
    <script>
        AOS.init();
    </script>
</body>
</html>
