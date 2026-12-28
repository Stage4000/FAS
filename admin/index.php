<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../src/config/Database.php';
require_once __DIR__ . '/../src/models/Product.php';
require_once __DIR__ . '/../src/utils/Timezone.php';
require_once __DIR__ . '/../src/utils/CSRF.php';
require_once __DIR__ . '/../src/utils/OrderReviewFlags.php';

$auth = new AdminAuth();
$auth->requireLogin();
$securitySummary = null;
try { $securitySummary = fas_security_store()->summary(); } catch (Throwable $e) {}

use FAS\Config\Database;
use FAS\Models\Product;
use FAS\Utils\Timezone;
use FAS\Utils\CSRF;

// Get database connection
$pdo = Database::getInstance()->getConnection();
$orderReviewCounts = \FAS\Utils\OrderReviewFlags::summary($pdo);

// Get product count
$productModel = new Product($pdo);
$activeProducts = $productModel->getCountAll();
$visibleProducts = $productModel->getCount();
$hiddenProducts = max(0, $activeProducts - $visibleProducts);

// Get last sync timestamp
$lastSyncStmt = $pdo->query("SELECT last_sync_timestamp FROM ebay_sync_log WHERE status = 'completed' AND last_sync_timestamp IS NOT NULL ORDER BY last_sync_timestamp DESC LIMIT 1");
$lastSyncRow = $lastSyncStmt->fetch(PDO::FETCH_ASSOC);
// Convert timestamp to an absolute ISO value for browser timezone display.
$lastSyncTimestamp = $lastSyncRow && $lastSyncRow['last_sync_timestamp']
    ? Timezone::toUserIso($lastSyncRow['last_sync_timestamp'])
    : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Panel - Flip and Strip</title>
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
    <style>
        #order-review-dashboard .order-review-action { color:#343a40; border-color:#6c757d; }
        #order-review-dashboard .order-review-action:hover { color:#242629; background:#e9ecef; }
        [data-theme="dark"] #order-review-dashboard .order-review-action { color:#e5e7eb; border-color:#9ca3af; }
        [data-theme="dark"] #order-review-dashboard .order-review-action:hover { color:#fff; background:#3b4250; }
        #order-review-dashboard .order-review-followup { color:#a20b2b; text-decoration:underline; }
        [data-theme="dark"] #order-review-dashboard .order-review-followup { color:#ff9ab2; }
        #order-review-dashboard a:focus-visible { outline:2px solid currentColor; outline-offset:2px; }
    </style>
</head>
<body class="bg-light">
    <?php include __DIR__ . '/includes/nav.php'; ?>
                <div class="admin-hero" data-aos="fade-down">
    <h1 class="display-6 fw-bold"><i class="fas fa-tachometer-alt me-2"></i>Dashboard</h1>
</div>

                <!-- Stats Cards -->
                <a href="security.php" class="card card-body mb-4 text-decoration-none">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <strong><i class="fas fa-shield-halved me-2" aria-hidden="true"></i>Security</strong>
                        <span><?= $securitySummary === null ? 'Storage needs attention' : number_format($securitySummary['login_failed']).' failed logins in 24h · '.number_format($securitySummary['active_blocks']).' active IP blocks' ?></span>
                        <span>Review activity <i class="fas fa-arrow-right ms-1" aria-hidden="true"></i></span>
                    </div>
                </a>
                <div class="row row-cols-1 row-cols-sm-2 row-cols-lg-4 g-3 mb-4">
                    <div class="col" data-aos="fade-up" data-aos-delay="100">
                        <div class="card h-100 border-0 shadow-sm">
                            <div class="card-body">
                                <div class="d-flex align-items-center justify-content-between gap-2">
                                    <div>
                                        <h6 class="text-muted">Total Products</h6>
                                        <h3 class="mb-0" id="dashboard-active-products"><?php echo number_format($activeProducts); ?></h3>
                                    </div>
                                    <div class="text-primary">
                                        <i class="fas fa-box fs-2" aria-hidden="true"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col" data-aos="fade-up" data-aos-delay="200">
                        <div class="card h-100 border-0 shadow-sm">
                            <div class="card-body">
                                <div class="d-flex align-items-center justify-content-between gap-2">
                                    <div>
                                        <h6 class="text-muted">Visible Products</h6>
                                        <h3 class="mb-0 text-success" id="dashboard-visible-products"><?php echo number_format($visibleProducts); ?></h3>
                                    </div>
                                    <div class="text-warning">
                                        <i class="fas fa-eye fs-2" aria-hidden="true"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col" data-aos="fade-up" data-aos-delay="300">
                        <div class="card h-100 border-0 shadow-sm">
                            <div class="card-body">
                                <div class="d-flex align-items-center justify-content-between gap-2">
                                    <div>
                                        <h6 class="text-muted">Hidden Products</h6>
                                        <h3 class="mb-0" id="dashboard-hidden-products"><?php echo number_format($hiddenProducts); ?></h3>
                                    </div>
                                    <div class="text-secondary">
                                        <i class="fas fa-eye-slash fs-2" aria-hidden="true"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col" data-aos="fade-up" data-aos-delay="400">
                        <div class="card h-100 border-0 shadow-sm">
                            <div class="card-body">
                                <div class="d-flex align-items-center justify-content-between gap-2">
                                    <div>
                                        <h6 class="text-muted">Last Sync</h6>
                                        <h6 class="mb-0" id="last-sync-time" data-timestamp="<?php echo htmlspecialchars($lastSyncTimestamp ?? ''); ?>">
                                            <?php echo $lastSyncTimestamp ? 'Loading...' : 'Never'; ?>
                                        </h6>
                                    </div>
                                    <div class="text-info">
                                        <i class="fas fa-sync-alt fs-2" aria-hidden="true"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <section id="order-review-dashboard" class="card border-0 shadow-sm mb-4" aria-labelledby="order-review-heading">
                    <div class="card-header bg-white">
                        <h2 id="order-review-heading" class="h5 mb-0">Orders needing review</h2>
                    </div>
                    <div class="card-body">
                        <p class="text-muted small mb-3">Based on stored order records, not a confirmation of carrier handoff or message delivery.</p>
                        <div class="row row-cols-1 row-cols-sm-2 row-cols-xl-4 g-3">
                            <?php
                            $orderReviewCards = [
                                'paid_pending'=>['Paid, fulfillment pending','orders.php?status=paid_pending','Review paid orders'],
                                'missing_service'=>['Missing saved shipping choice','orders.php?review=missing_service','Review shipping choices'],
                                'no_order_tracking'=>['Order tracking number missing','orders.php?review=no_order_tracking','Review tracking numbers'],
                                'notice_review'=>['Merchant notice needs review','orders.php?review=notice_review','Review notice outcomes'],
                            ];
                            foreach ($orderReviewCards as $key=>[$label,$href,$action]):
                                $count=$orderReviewCounts[$key];
                            ?>
                                <div class="col">
                                    <div class="border rounded h-100 p-3 d-flex flex-column align-items-start">
                                        <h3 class="h6"><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></h3>
                                        <strong class="h3 mb-2" data-order-review-count="<?php echo htmlspecialchars($key, ENT_QUOTES, 'UTF-8'); ?>"><?php echo $count === null ? 'Unavailable' : number_format($count); ?></strong>
                                        <?php if ($count === null): ?>
                                            <p class="small text-muted mb-2">Stored evidence could not be evaluated.</p>
                                        <?php endif; ?>
                                        <a class="btn btn-outline-secondary btn-sm mt-auto order-review-action" href="<?php echo htmlspecialchars($href, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($action, ENT_QUOTES, 'UTF-8'); ?></a>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <p class="small text-muted mt-3 mb-0">A missing tracking number is not proof of no shipment. Use <a href="shipping-operations.php" class="order-review-followup">shipping operations</a> for carrier, label and customer tracking-email follow-ups.</p>
                    </div>
                </section>

                <!-- eBay Sync Section -->
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-header bg-white">
                        <h5 class="mb-0"><i class="fas fa-sync-alt me-2"></i>eBay Synchronization</h5>
                    </div>
                    <div class="card-body">
                        <p>Sync products from your eBay store (moto800) to the website database.</p>
                        <div class="alert alert-info">
                            <i class="bi bi-info-circle me-2"></i>
                            <strong>Before syncing:</strong>
                            <ul class="mb-0 mt-2">
                                <li>Configure your eBay API credentials in <a href="settings.php" class="alert-link">Settings</a></li>
                                <li>Be aware of eBay rate limits (5,000 calls/day). If you hit a rate limit, wait 5-10 minutes before retrying.</li>
                                <li>Date ranges over 120 days are automatically split into multiple 120-day chunks</li>
                            </ul>
                        </div>
                        
                        <div class="row mb-3">
                            <div class="col-md-6 mb-3 mb-md-0">
                                <label for="start-date" class="form-label">Start Date</label>
                                <input type="date" class="form-control" id="start-date" 
                                       value="<?php echo Timezone::toUserDateTime('-120 days', 'Y-m-d'); ?>"
                                       max="<?php echo Timezone::toUserDateTime('now', 'Y-m-d'); ?>">
                                <small class="text-muted">Fetch listings from this date</small>
                            </div>
                            <div class="col-md-6">
                                <label for="end-date" class="form-label">End Date</label>
                                <input type="date" class="form-control" id="end-date" 
                                       value="<?php echo Timezone::toUserDateTime('now', 'Y-m-d'); ?>"
                                       max="<?php echo Timezone::toUserDateTime('now', 'Y-m-d'); ?>">
                                <small class="text-muted">Fetch listings until this date</small>
                            </div>
                        </div>
                        
                        <button class="btn btn-primary" id="sync-ebay-btn">
                            <i class="fas fa-sync-alt me-2"></i>Start eBay Sync
                        </button>
                        <div id="sync-status" class="mt-3" role="status" aria-live="polite"></div>
                    </div>
                </div>

                <!-- Recent Activity -->
                <div class="card border-0 shadow-sm">
                    <div class="card-header bg-white">
                        <h5 class="mb-0"><i class="bi bi-clock-history me-2"></i>Recent Activity</h5>
                    </div>
                    <div class="card-body">
                        <div class="alert alert-secondary">
                            No recent activity
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        // Convert last sync timestamp to local time
        const lastSyncElement = document.getElementById('last-sync-time');
        if (lastSyncElement) {
            const timestamp = lastSyncElement.getAttribute('data-timestamp');
            if (timestamp) {
                try {
                    const date = new Date(timestamp);
                    // Check if date is valid
                    if (isNaN(date.getTime())) {
                        console.error('Invalid date:', timestamp);
                        lastSyncElement.textContent = 'Invalid date';
                    } else {
                        const options = { 
                            month: 'short', 
                            day: 'numeric', 
                            year: 'numeric', 
                            hour: 'numeric', 
                            minute: '2-digit',
                            hour12: true 
                        };
                        lastSyncElement.textContent = window.FASTimezone ? window.FASTimezone.format(timestamp) : date.toLocaleString('en-US', options);
                    }
                } catch (error) {
                    console.error('Error parsing date:', error);
                    lastSyncElement.textContent = 'Error';
                }
            }
        }
        
        // Date range validation
        const startDateInput = document.getElementById('start-date');
        const endDateInput = document.getElementById('end-date');
        const syncToken = <?php echo json_encode(CSRF::getToken()); ?>;

        function safeSyncText(value) {
            const span = document.createElement('span');
            span.textContent = String(value ?? '');
            return span.innerHTML;
        }

        async function refreshDashboardSummary() {
            const response = await fetch('dashboard-summary.php', { credentials: 'same-origin', cache: 'no-store' });
            if (!response.ok) throw new Error('Dashboard totals could not be refreshed.');
            const summary = await response.json();
            document.getElementById('dashboard-active-products').textContent = Number(summary.active_products || 0).toLocaleString();
            document.getElementById('dashboard-visible-products').textContent = Number(summary.visible_products || 0).toLocaleString();
            document.getElementById('dashboard-hidden-products').textContent = Number(summary.hidden_products || 0).toLocaleString();
            const timestamp = summary.last_sync_timestamp;
            lastSyncElement.dataset.timestamp = timestamp || '';
            lastSyncElement.textContent = timestamp
                ? (window.FASTimezone ? window.FASTimezone.format(timestamp) : new Date(timestamp).toLocaleString())
                : 'Never';
        }
        
        function validateDateRange() {
            if (!startDateInput.value || !endDateInput.value) {
                alert('Choose both a start and end date.');
                return false;
            }
            const startDate = new Date(startDateInput.value);
            const endDate = new Date(endDateInput.value);
            const daysDiff = Math.floor((endDate - startDate) / (1000 * 60 * 60 * 24));
            
            if (daysDiff < 0) {
                alert('End date must be after start date');
                return false;
            }
            
            // Note: Date ranges over 120 days are automatically split into 120-day chunks by the API
            if (daysDiff > 120) {
                const chunks = Math.ceil((daysDiff + 1) / 120);
                if (!confirm(`This date range spans ${daysDiff} days and will be automatically split into ${chunks} chunks of 120 days each. Continue?`)) {
                    return false;
                }
            }
            
            return true;
        }
        
        startDateInput.addEventListener('change', validateDateRange);
        endDateInput.addEventListener('change', validateDateRange);
        
        document.getElementById('sync-ebay-btn').addEventListener('click', function() {
            const btn = this;
            const statusDiv = document.getElementById('sync-status');
            
            // Validate date range
            if (!validateDateRange()) {
                return;
            }
            
            const startDate = startDateInput.value;
            const endDate = endDateInput.value;
            
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Syncing...';
            
            statusDiv.innerHTML = '<div class="alert alert-info">Starting eBay synchronization...</div>';
            
            // Call sync API with date parameters
            fetch('../api/ebay-sync.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({ csrf_token: syncToken, start_date: startDate, end_date: endDate })
            })
                .then(response => {
                    if (!response.ok) {
                        return response.json().then(err => {
                            throw new Error(err.message || 'HTTP error ' + response.status);
                        });
                    }
                    return response.json();
                })
                .then(async data => {
                    if (data.success) {
                        let syncDetails = `
                            <div class="alert alert-success">
                                <strong>Sync Completed!</strong><br>
                                Processed: ${safeSyncText(data.processed)}<br>
                                Added: ${safeSyncText(data.added)}<br>
                                Updated: ${safeSyncText(data.updated)}<br>
                                Failed: ${safeSyncText(data.failed)}`;
                        
                        // Show additional info for multi-range syncs
                        if (data.date_ranges_processed) {
                            syncDetails += `<br>Date Ranges: ${safeSyncText(data.date_ranges_processed)}`;
                            if (data.date_ranges_empty > 0) {
                                syncDetails += ` (${safeSyncText(data.date_ranges_empty)} had no items)`;
                            }
                        }
                        
                        if (data.message) {
                            syncDetails += `<br><small class="text-muted">${safeSyncText(data.message)}</small>`;
                        }
                        
                        syncDetails += `</div>`;
                        statusDiv.innerHTML = syncDetails;
                        try {
                            await refreshDashboardSummary();
                        } catch (error) {
                            statusDiv.querySelector('.alert')?.append(document.createTextNode(' Dashboard totals could not be refreshed; revisit this page to see updated counts.'));
                        }
                    } else if (data.error) {
                        statusDiv.innerHTML = `
                            <div class="alert alert-danger">
                                <strong>Sync Failed:</strong><br>
                                ${safeSyncText(data.message || data.error)}
                                ${data.help ? '<br><small>' + safeSyncText(data.help) + '</small>' : ''}
                            </div>
                        `;
                    } else {
                        throw new Error('The sync ended without a result.');
                    }
                })
                .catch(error => {
                    statusDiv.innerHTML = `
                        <div class="alert alert-danger">
                            <strong>Error:</strong> ${safeSyncText(error.message)}<br>
                            <small>Please check your eBay API credentials in <a href="settings.php" class="alert-link">Settings</a>.</small>
                        </div>
                    `;
                })
                .finally(() => {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-sync-alt me-2"></i>Start eBay Sync';
                });
        });
    </script>

    <?php include __DIR__ . '/includes/footer.php'; ?>
</body>
</html>
