<?php
/**
 * eBay Sync API Endpoint
 * Syncs products from eBay store to local database
 */

require_once __DIR__ . '/../src/config/Database.php';
require_once __DIR__ . '/../src/integrations/EbayAPI.php';
require_once __DIR__ . '/../src/models/Product.php';
require_once __DIR__ . '/../src/utils/SyncLogger.php';
require_once __DIR__ . '/../src/utils/EbaySyncHealth.php';
require_once __DIR__ . '/../src/utils/ErrorMonitor.php';

use FAS\Config\Database;
use FAS\Integrations\EbayAPI;
use FAS\Models\Product;
use FAS\Utils\SyncLogger;
use FAS\Utils\EbaySyncHealth;
use FAS\Utils\ErrorMonitor;

require_once __DIR__ . '/../includes/security.php';
header('Content-Type: application/json');
$adminRequest = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($adminRequest) {
    require_once __DIR__ . '/../admin/auth.php';
    require_once __DIR__ . '/../src/utils/CSRF.php';
    $adminAuth = new AdminAuth();
    if (!$adminAuth->isLoggedIn()) {
        http_response_code(401);
        echo json_encode(['error'=>'Unauthorized','message'=>'Sign in again before starting a sync.']);
        exit;
    }
    if (!\FAS\Utils\CSRF::validateToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        echo json_encode(['error'=>'Invalid security token','message'=>'Reload the admin page and try again.']);
        exit;
    }
    // A long sync must not hold the session lock while other admin requests run.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
} else {
    // Preserve the existing key-based route for integrations outside the admin UI.
    $config = require __DIR__ . '/../src/config/config.php';
    $expectedKey = (string)($config['security']['sync_api_key'] ?? 'fas_sync_key_2026');
    $authKey = $_GET['key'] ?? '';
    if (!is_string($authKey) || !hash_equals($expectedKey, $authKey)) {
        fas_security_guard('sync_auth');
        http_response_code(401);
        echo json_encode(['error'=>'Unauthorized','message'=>'Invalid sync API key provided.']);
        exit;
    }
}
// Use the server logger; never write audit data to the storefront document root.
SyncLogger::init();

// Set up PHP error handler to log all errors
set_error_handler(function($errno, $errstr, $errfile, $errline) {
    SyncLogger::logPhpError($errno, $errstr, $errfile, $errline);
    // Return false to continue with normal error handling
    return false;
});

// Set up exception handler
set_exception_handler(function($exception) {
    SyncLogger::logError('Uncaught exception', $exception);
});

SyncLogger::log("Authentication successful");

// Get date parameters from query string, default to last 120 days
$syncInput = $adminRequest ? $_POST : $_GET;
$startDate = $syncInput['start_date'] ?? date('Y-m-d', strtotime('-120 days'));
$endDate = $syncInput['end_date'] ?? date('Y-m-d');

// Validate date format
if (!is_string($startDate) || !is_string($endDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
    SyncLogger::log("Invalid date format provided");
    http_response_code(400);
    echo json_encode([
        'error' => 'Invalid date format',
        'message' => 'Dates must be in YYYY-MM-DD format'
    ]);
    SyncLogger::finalize();
    exit;
}

$start = new DateTime($startDate);
$end = new DateTime($endDate);

if ($end < $start) {
    SyncLogger::log("End date is before start date");
    http_response_code(400);
    echo json_encode([
        'error' => 'Invalid date range',
        'message' => 'End date must be after start date'
    ]);
    SyncLogger::finalize();
    exit;
}

$interval = $start->diff($end);
$daysDiff = $interval->days;

// Split date range into 120-day chunks if needed
$dateRanges = [];
if ($daysDiff > 120) {
    SyncLogger::log("Date range exceeds 120 days ($daysDiff days). Splitting into multiple 120-day chunks...");
    
    $currentStart = clone $start;
    while ($currentStart < $end) {
        $currentEnd = clone $currentStart;
        $currentEnd->modify('+119 days'); // 119 days to make 120 days inclusive (day 0 to day 119)
        
        if ($currentEnd > $end) {
            $currentEnd = clone $end;
        }
        
        $dateRanges[] = [
            'start' => $currentStart->format('Y-m-d'),
            'end' => $currentEnd->format('Y-m-d')
        ];
        
        // Move to next chunk starting the day after current end
        $currentStart = clone $currentEnd;
        $currentStart->modify('+1 day');
    }
    
    SyncLogger::log("Split into " . count($dateRanges) . " date ranges");
} else {
    SyncLogger::log("Date range validated: $startDate to $endDate ($daysDiff days)");
    $dateRanges[] = [
        'start' => $startDate,
        'end' => $endDate
    ];
}


 try {
 $db = Database::getInstance()->getConnection();
 SyncLogger::log("Database connection established");
 $syncHealth = new EbaySyncHealth($db);
 $syncHealth->ensureTables();
 $errorMonitor = new ErrorMonitor($db);
 $errorMonitor->ensureTables();
    
    // Load config to check credentials
    $configFile = __DIR__ . '/../src/config/config.php';
    $config = require $configFile;
    
    // Validate eBay credentials are configured
 if ($config['ebay']['app_id'] === 'YOUR_EBAY_APP_ID' ||
 strpos($config['ebay']['app_id'], 'YOUR_') === 0) {
 SyncLogger::log("eBay API credentials not configured");
 $syncHealth->recordApiError(null, 'configuration', 'eBay API credentials are not configured.', null, [
 'endpoint' => 'api/ebay-sync.php',
 ]);
 $errorMonitor->record(ErrorMonitor::AREA_EBAY_SYNC, 'eBay API credentials are not configured.', [
 'source' => 'api/ebay-sync.php',
 'severity' => 'critical',
 ]);
 http_response_code(400);
        echo json_encode([
            'error' => 'eBay API credentials not configured',
            'message' => 'Please configure your eBay API credentials in the Settings page before syncing.',
            'help' => 'Visit /admin/ebay-token-guide.php for instructions on obtaining eBay credentials.'
        ]);
        SyncLogger::finalize();
        exit;
    }
    
    SyncLogger::log("eBay API credentials validated");
    
$ebayAPI = new EbayAPI($config, $configFile);
$productModel = new Product($db);
    
    // Start sync log
    $stmt = $db->prepare("INSERT INTO ebay_sync_log (sync_type, status) VALUES ('full_sync', 'running')");
    $stmt->execute();
    $syncLogId = $db->lastInsertId();
    
    SyncLogger::log("Sync log created with ID: $syncLogId");
    
    $totalProcessed = 0;
    $totalAdded = 0;
    $totalUpdated = 0;
    $totalFailed = 0;
    $totalRemoved = 0;
    $emptyRanges = 0;
    
    // Loop through each date range
    foreach ($dateRanges as $rangeIndex => $dateRange) {
        $rangeStartDate = $dateRange['start'];
        $rangeEndDate = $dateRange['end'];
        
        SyncLogger::log("Processing date range " . ($rangeIndex + 1) . "/" . count($dateRanges) . ": $rangeStartDate to $rangeEndDate");
        
        $page = 1;
        
        // Fetch items from eBay for this date range
        do {
            SyncLogger::log("Fetching page $page from eBay store (range " . ($rangeIndex + 1) . ")");
            $result = $ebayAPI->getStoreItems('moto800', $page, 100, $rangeStartDate, $rangeEndDate);
            
            $hasItemsToSync = is_array($result) && !empty($result['items']);
            $hasInactiveItemsToRemove = is_array($result) && !empty($result['inactive_item_ids']);

            if (!$result && method_exists($ebayAPI, 'getLastApiError')) {
                $apiError = $ebayAPI->getLastApiError();
                if ($apiError) {
                    $syncHealth->recordApiError($syncLogId, $apiError['api_call'] ?? 'GetSellerList', $apiError['message'] ?? 'eBay API returned no result', $apiError['code'] ?? null, array_merge($apiError['context'] ?? [], [
                        'start_date' => $rangeStartDate,
                        'end_date' => $rangeEndDate,
                        'page' => $page,
                    ]));
                    $errorMonitor->record(ErrorMonitor::AREA_EBAY_SYNC, $apiError['message'] ?? 'eBay API returned no result', [
                        'source' => 'api/ebay-sync.php',
                        'severity' => $ebayAPI->wasRateLimited() ? 'warning' : 'error',
                        'error_code' => $apiError['code'] ?? null,
                        'metadata' => array_merge($apiError['context'] ?? [], [
                            'start_date' => $rangeStartDate,
                            'end_date' => $rangeEndDate,
                            'page' => $page,
                        ]),
                    ]);
                }
            }

            if (!$result || (!$hasItemsToSync && !$hasInactiveItemsToRemove)) {
                // Log if no results on first page
                if ($page === 1) {
                    // Check if this was due to rate limiting
                    if ($ebayAPI->wasRateLimited()) {
                        error_log('eBay Sync: Rate limit exceeded. Please wait and try again later.');
                        SyncLogger::logError('Rate limit exceeded on first page');
                        
                        $totalWaitTime = $ebayAPI->getTotalRetryWaitTime();
                        
                        // Update sync log with error
                        $stmt = $db->prepare("
                            UPDATE ebay_sync_log 
                            SET status = 'failed', 
                                error_message = 'eBay API rate limit exceeded. Please wait 5-10 minutes before trying again.',
                                completed_at = datetime('now')
                            WHERE id = ?
                        ");
                        $stmt->execute([$syncLogId]);
                        
                        http_response_code(429); // Too Many Requests
                        echo json_encode([
                            'error' => 'Rate limit exceeded',
                            'message' => "eBay API rate limit has been exceeded. The sync tried 3 times with exponential backoff ({$totalWaitTime} seconds total) but the limit persists.",
                            'help' => 'Please wait 5-10 minutes before trying to sync again. eBay limits API calls to prevent abuse.',
                            'next_action' => 'Wait a few minutes and click "Start eBay Sync" again.'
                        ]);
                        SyncLogger::finalize();
                        exit;
                    }
                    
                    // When processing multiple date ranges, empty results in one range shouldn't stop the entire sync
                    if (count($dateRanges) > 1) {
                        SyncLogger::log("No items found in date range " . ($rangeIndex + 1) . "/" . count($dateRanges) . ". Continuing to next range.");
                        $emptyRanges++;
                        break; // Exit the do-while loop for this date range, continue to next range
                    }
                    
                    // Only fail if this is a single date range and we get no results
                    error_log('eBay Sync: No items found. Check eBay credentials and store name.');
                    SyncLogger::logError('No items found on first page');
                    
                    // Update sync log with error
                    $stmt = $db->prepare("
                        UPDATE ebay_sync_log 
                        SET status = 'failed', 
                            error_message = 'No items found. Check eBay API credentials and store name.',
                            completed_at = datetime('now')
                        WHERE id = ?
                    ");
                    $stmt->execute([$syncLogId]);
                    
                    http_response_code(400);
                    echo json_encode([
                        'error' => 'No items found',
                        'message' => 'Unable to fetch items from eBay. This may be due to invalid credentials, incorrect store name, or the store having no items.',
                        'help' => 'Visit /admin/ebay-token-guide.php for help with eBay API configuration.'
                    ]);
                    SyncLogger::finalize();
                    exit;
                }
                SyncLogger::log("No more items found, ending pagination at page $page for this range");
                break;
        }
        
        SyncLogger::log("Retrieved " . count($result['items']) . " items from page $page");
        
        // Process inactive items (sold/ended on eBay) - remove them from active inventory
        if (!empty($result['inactive_item_ids'])) {
                SyncLogger::log("Processing " . count($result['inactive_item_ids']) . " inactive items (sold/ended on eBay)");
                foreach ($result['inactive_item_ids'] as $inactiveItemId) {
                    $removedProduct = null;
                    try {
                        $removedProduct = $productModel->getByEbayId($inactiveItemId);
                        if ($productModel->removeByEbayId($inactiveItemId)) {
                            $totalRemoved++;
                            $syncHealth->recordRemovedSoldItem($syncLogId, $inactiveItemId, $removedProduct ?: null);
                            SyncLogger::log("Removed item from active inventory: $inactiveItemId (sold/ended on eBay)");
                        }
                    } catch (Exception $e) {
                        error_log('Failed to remove item ' . $inactiveItemId . ': ' . $e->getMessage());
                        SyncLogger::logError('Failed to remove item ' . $inactiveItemId, $e);
                    $syncHealth->recordFailedItem($syncLogId, $inactiveItemId, $removedProduct['name'] ?? null, $e->getMessage(), $removedProduct['ebay_url'] ?? null, $removedProduct['id'] ?? null, [
                        'action' => 'remove_inactive_item',
                        'source' => 'manual_api_sync',
                    ]);
                    $errorMonitor->recordThrowable(ErrorMonitor::AREA_EBAY_SYNC, $e, [
                        'source' => 'api/ebay-sync.php',
                        'severity' => 'error',
                        'product_id' => $removedProduct['id'] ?? null,
                        'ebay_item_id' => $inactiveItemId,
                        'metadata' => [
                            'action' => 'remove_inactive_item',
                        ],
                    ]);
                }
            }
        }
        
            foreach ($result['items'] as $item) {
                $existing = null;
                try {
                $existing = $productModel->getByEbayId($item['id']);
                
                if ($existing) {
                    $productModel->syncFromEbay($item, $ebayAPI);
                    $totalUpdated++;
                    SyncLogger::log("Updated item: {$item['id']} - {$item['title']}");
                } else {
                    $productModel->syncFromEbay($item, $ebayAPI);
                    $totalAdded++;
                    SyncLogger::log("Added new item: {$item['id']} - {$item['title']}");
                }
                
                $totalProcessed++;
                } catch (Exception $e) {
                    $totalFailed++;
                    error_log('Failed to sync item ' . $item['id'] . ': ' . $e->getMessage());
                    SyncLogger::logError('Failed to sync item ' . $item['id'], $e);
                    $syncHealth->recordFailedItem($syncLogId, $item['id'] ?? null, $item['title'] ?? null, $e->getMessage(), $item['url'] ?? null, $existing['id'] ?? null, [
                        'action' => 'sync_item',
                        'source' => 'manual_api_sync',
                    ]);
                    $errorMonitor->recordThrowable(ErrorMonitor::AREA_EBAY_SYNC, $e, [
                        'source' => 'api/ebay-sync.php',
                        'severity' => 'error',
                        'product_id' => $existing['id'] ?? null,
                        'ebay_item_id' => $item['id'] ?? null,
                        'metadata' => [
                            'action' => 'sync_item',
                            'title' => $item['title'] ?? null,
                        ],
                    ]);
                    if (method_exists($ebayAPI, 'getLastApiError')) {
                        $apiError = $ebayAPI->getLastApiError();
                        if ($apiError) {
                        $syncHealth->recordApiError($syncLogId, $apiError['api_call'] ?? 'eBay API', $apiError['message'] ?? $e->getMessage(), $apiError['code'] ?? null, array_merge($apiError['context'] ?? [], [
                            'ebay_item_id' => $item['id'] ?? null,
                        ]));
                        $errorMonitor->record(ErrorMonitor::AREA_EBAY_SYNC, $apiError['message'] ?? $e->getMessage(), [
                            'source' => 'api/ebay-sync.php',
                            'severity' => 'error',
                            'error_code' => $apiError['code'] ?? null,
                            'ebay_item_id' => $item['id'] ?? null,
                            'metadata' => $apiError['context'] ?? [],
                        ]);
                    }
                }
                }
            }
        
        $page++;
        
        // Update sync log progress
        $stmt = $db->prepare("
            UPDATE ebay_sync_log 
            SET items_processed = ?, items_added = ?, items_updated = ?, items_failed = ?, items_hidden = ?
            WHERE id = ?
        ");
        $stmt->execute([$totalProcessed, $totalAdded, $totalUpdated, $totalFailed, $totalRemoved, $syncLogId]);
        
        SyncLogger::log("Progress: Processed=$totalProcessed, Added=$totalAdded, Updated=$totalUpdated, Failed=$totalFailed, Removed=$totalRemoved");
        
        // Break after processing all pages
        if ($page > $result['pages']) {
            break;
        }
        
        // Delay between pages to avoid rate limiting
        // eBay Finding API allows 5000 calls per day per app
        sleep(2);
        
    } while (true);
    
    SyncLogger::log("Completed date range " . ($rangeIndex + 1) . "/" . count($dateRanges));
    
    // Add a longer delay between date ranges to respect rate limits
    if ($rangeIndex < count($dateRanges) - 1) {
        SyncLogger::log("Waiting 5 seconds before next date range...");
        sleep(5);
    }
}

// Complete sync log
$stmt = $db->prepare("
    UPDATE ebay_sync_log 
    SET status = 'completed', completed_at = datetime('now'), items_hidden = ?
    WHERE id = ?
");
$stmt->execute([$totalRemoved, $syncLogId]);
$syncHealth->markApiErrorsResolvedForSync($syncLogId);
    
    SyncLogger::log("Sync completed successfully");
    SyncLogger::log("Final stats: Processed=$totalProcessed, Added=$totalAdded, Updated=$totalUpdated, Failed=$totalFailed, Removed=$totalRemoved, EmptyRanges=$emptyRanges");
    
    $response = [
        'success' => true,
        'processed' => $totalProcessed,
        'added' => $totalAdded,
        'updated' => $totalUpdated,
        'failed' => $totalFailed,
        'hidden' => $totalRemoved,
        'removed' => $totalRemoved
    ];
    
    if (count($dateRanges) > 1) {
        $response['date_ranges_processed'] = count($dateRanges);
        $response['date_ranges_empty'] = $emptyRanges;
        
        $messageDetails = [];
        $messageDetails[] = count($dateRanges) . " date ranges processed";
        if ($emptyRanges > 0) {
            $messageDetails[] = $emptyRanges . " ranges had no items";
        }
        $response['message'] = "Successfully completed sync: " . implode(", ", $messageDetails) . ".";
    }
    
    echo json_encode($response);
    
    SyncLogger::finalize();
    
} catch (Exception $e) {
    // Update sync log with error
    if (isset($syncLogId)) {
        if (isset($syncHealth)) {
            $syncHealth->recordApiError($syncLogId, 'sync_exception', $e->getMessage(), null, [
                'endpoint' => 'api/ebay-sync.php',
            ]);
        }
        if (isset($errorMonitor)) {
            $errorMonitor->recordThrowable(ErrorMonitor::AREA_EBAY_SYNC, $e, [
                'source' => 'api/ebay-sync.php',
                'severity' => 'critical',
                'metadata' => [
                    'endpoint' => 'api/ebay-sync.php',
                ],
            ]);
        }

        $stmt = $db->prepare("
            UPDATE ebay_sync_log
            SET status = 'failed', error_message = ?, completed_at = datetime('now')
            WHERE id = ?
        ");
        $stmt->execute([$e->getMessage(), $syncLogId]);
    }
    
    SyncLogger::logError('Sync failed with exception', $e);
    
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
    
    SyncLogger::finalize();
}
