<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../src/config/Database.php';
require_once __DIR__ . '/../src/models/Product.php';
require_once __DIR__ . '/../src/models/Warehouse.php';
require_once __DIR__ . '/../src/utils/ShippingRules.php';
require_once __DIR__ . '/../src/utils/CSRF.php';
require_once __DIR__ . '/../src/utils/ProductEditor.php';
require_once __DIR__ . '/../src/utils/ImmutableProductUpload.php';
require_once __DIR__ . '/../src/utils/WebsitePrice.php';

$auth = new AdminAuth();
$auth->requireLogin();

// Validate every POST before product writes or upload filesystem operations.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !\FAS\Utils\CSRF::validateToken($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    header('Cache-Control: private, no-store');
    $csrfError = 'Invalid security token. Refresh the page and try again.';
    if (isset($_POST['ajax_remove_image'])
        || in_array($_POST['action'] ?? '', ['toggle_visibility', 'toggle_free_shipping'], true)) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => $csrfError]);
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo $csrfError;
    }
    exit;
}

use FAS\Config\Database;
use FAS\Models\Product;
use FAS\Models\Warehouse;
use FAS\Utils\ShippingRules;
use FAS\Utils\ProductEditor;
use FAS\Utils\ProductSyncOwnership;
use FAS\Utils\WebsitePrice;

// Configuration constants
define('MAX_ADDITIONAL_IMAGES', 10);

$db = Database::getInstance()->getConnection();
$productModel = new Product($db);
$warehouseModel = new Warehouse($db);
$freeShippingSettings = ShippingRules::getFreeShippingSettings();
// Include every imported catalog condition without silently normalizing its label.
$catalogConditionNames = ProductEditor::catalogConditions($db);

$success = '';
$error = '';
$action = $_GET['action'] ?? 'list';
$productId = $_GET['id'] ?? null;

// AJAX endpoint for immediate image removal
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_remove_image'])) {
    header('Content-Type: application/json');

    $productIdToUpdate = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $imagePathToRemove = $_POST['image_path'] ?? null;

    if ($productIdToUpdate && is_string($imagePathToRemove) && $imagePathToRemove !== ''
        && is_string($_POST['edit_snapshot'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $_POST['edit_snapshot'])) {
        try {
            $updateSuccess = $productModel->removeAdditionalImage($productIdToUpdate, $imagePathToRemove, __DIR__ . '/..', $_POST['edit_snapshot'], $updatedSnapshot);
            echo json_encode($updateSuccess ? ['success' => true, 'edit_snapshot' => $updatedSnapshot]
                : ['success' => false, 'error' => 'Image could not be removed. Refresh the product and try again.']);
        } catch (\FAS\Utils\ProductSyncConflict $e) {
            http_response_code(409);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            echo json_encode(['success' => false, 'error' => 'Image could not be removed. Try again later.']);
        }
    } else {
        echo json_encode(['success' => false, 'error' => 'Missing parameters']);
    }
    exit;
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        switch ($_POST['action']) {
            case 'website_price':
                $action = 'edit';
                $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
                try {
                    if (!$productId || ($_POST['confirm_website_price'] ?? '') !== '1') throw new DomainException('Confirm the price change before saving.');
                    WebsitePrice::save($db, (int)$productId, is_string($_POST['price_snapshot'] ?? null) ? $_POST['price_snapshot'] : '',
                        (int)($_SESSION['admin_id'] ?? 0), is_string($_POST['price_action'] ?? null) ? $_POST['price_action'] : '',
                        $_POST['website_amount'] ?? null, $_POST['website_currency'] ?? null);
                    $success = 'Price source saved. The website uses it now; existing orders are unchanged.';
                } catch (DomainException $e) {
                    http_response_code(409); $error = $e->getMessage();
                } catch (Throwable $e) {
                    http_response_code(503); $error = 'Price save could not be confirmed. Reload and check before retrying.';
                    error_log('Website price save failed: '.$e->getMessage());
                }
                break;
            case 'create':
            case 'update':
                // Load the POST target before handling any editable imported values.
                $currentProduct = null;
                if ($_POST['action'] === 'update') {
                    $editId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    $currentProduct = $editId ? $productModel->getById($editId, true) : null;
                    if (!$currentProduct) {
                        $error = 'Product not found; no changes saved.';
                        break;
                    }
                    $action = 'edit';
                    $productId = $editId;
                    try {
                        if (!ProductSyncOwnership::installed($db)) {
                            throw new RuntimeException('Website edit protection needs its maintenance setup before saving.');
                        }
                        if (!is_string($_POST['edit_snapshot'] ?? null)
                            || !hash_equals(ProductSyncOwnership::snapshot($db, $currentProduct), $_POST['edit_snapshot'])) {
                            throw new DomainException('This product changed since you opened it. Copy your text below, then reload before saving.');
                        }
                    } catch (DomainException $e) {
                        http_response_code(409); $error = $e->getMessage(); break;
                    } catch (Throwable $e) {
                        http_response_code(503); $error = 'Website edit protection is unavailable. No changes saved; try again after maintenance.'; break;
                    }

                }
                try {
                    ProductEditor::fields($_POST, $currentProduct, [], $catalogConditionNames);
                } catch (\InvalidArgumentException $e) {
                    $error = $e->getMessage();
                    break;
                }
                // Handle image upload
                $imageUrl = $_POST['image_url'] ?? '';
                $additionalImages = [];

                if (isset($_FILES['image_file']) && ($_FILES['image_file']['error'] ?? UPLOAD_ERR_PARTIAL) === UPLOAD_ERR_OK) {
                    try {
                        $upload = \FAS\Utils\ImmutableProductUpload::receive($_FILES['image_file']['tmp_name'], __DIR__ . '/..');
                        $imageUrl = $upload['path'];
                    } catch (\Throwable $exception) {
                        $error = 'Unable to store image. Use a valid image within 20 MiB and 20 megapixels.';
                    }
                }

                if (isset($_FILES['image_file']) && !in_array($_FILES['image_file']['error'] ?? UPLOAD_ERR_PARTIAL, [UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE], true)) {
                    $error = 'The primary image upload failed. Check the server upload limit and try again.';
                }

                // Handle multiple additional images
                if (isset($_FILES['additional_images']) && isset($_FILES['additional_images']['name'])) {
                    $fileCount = is_array($_FILES['additional_images']['name']) ? count($_FILES['additional_images']['name']) : 0;
                    for ($i = 0; $i < $fileCount && $i < MAX_ADDITIONAL_IMAGES; $i++) {
                        if (empty($_FILES['additional_images']['name'][$i])) continue;
                        if (($_FILES['additional_images']['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                            try {
                                $upload = \FAS\Utils\ImmutableProductUpload::receive($_FILES['additional_images']['tmp_name'][$i], __DIR__ . '/..');
                                $additionalImages[] = $upload['path'];
                            } catch (\Throwable $exception) {
                                $error = 'Unable to store an additional image. Use valid images within 20 MiB and 20 megapixels.';
                            }
                        } elseif (($_FILES['additional_images']['error'][$i] ?? UPLOAD_ERR_PARTIAL) !== UPLOAD_ERR_NO_FILE) {
                            $error = 'An additional image upload failed. Check the server upload limit and try again.';
                        }
                    }
                }

                try {
                    $preservedFields = ProductEditor::fields($_POST, $currentProduct, $additionalImages, $catalogConditionNames);
                } catch (\InvalidArgumentException $e) {
                    $error = $e->getMessage();
                }

                if (empty($error)) {
                    // Validate required fields for shipping calculator
                    if (empty($_POST['weight']) || floatval($_POST['weight']) <= 0) {
                        $error = 'Weight is required for accurate shipping calculations';
                    } elseif (empty($_POST['length']) || floatval($_POST['length']) <= 0) {
                        $error = 'Length is required for accurate shipping calculations';
                    } elseif (empty($_POST['width']) || floatval($_POST['width']) <= 0) {
                        $error = 'Width is required for accurate shipping calculations';
                    } elseif (empty($_POST['height']) || floatval($_POST['height']) <= 0) {
                        $error = 'Height is required for accurate shipping calculations';
                    }
                }

                if (empty($error)) {
                    $productData = [
                        'name' => $_POST['name'] ?? '',
                        'sku' => $_POST['sku'] ?? '',
                        'description' => $_POST['description'] ?? '',
                        'price' => floatval($_POST['price'] ?? 0),
                        'sale_price' => !empty($_POST['sale_price']) ? floatval($_POST['sale_price']) : null,
                        'quantity' => intval($_POST['quantity'] ?? 1),
                        'category' => $_POST['category'] ?? '',
                        'manufacturer' => $_POST['manufacturer'] ?? '',
                        'model' => $_POST['model'] ?? '',
                        'weight' => !empty($_POST['weight']) ? floatval($_POST['weight']) : null,
                        'length' => !empty($_POST['length']) ? floatval($_POST['length']) : null,
                        'width' => !empty($_POST['width']) ? floatval($_POST['width']) : null,
                        'height' => !empty($_POST['height']) ? floatval($_POST['height']) : null,
                        'warehouse_id' => !empty($_POST['warehouse_id']) ? intval($_POST['warehouse_id']) : null,
                        'image_url' => $imageUrl,
                        'source' => $_POST['source'] ?? 'manual',
                        'show_on_website' => isset($_POST['show_on_website']) ? 1 : 0,
                        'free_shipping' => isset($_POST['free_shipping']) ? 1 : 0
                    ];

                    $productData = array_merge($productData, $preservedFields);

                    if ($_POST['action'] === 'create') {
                        $result = $productModel->create($productData);
                        if ($result) {
                            $success = 'Product created successfully';
                            $action = 'list';
                        } else {
                            $error = 'Failed to create product';
                        }
                    } else {
                        try {
                            $release = $_POST['release_ebay_fields'] ?? [];
                            if (!is_array($release) || ($release && ($_POST['confirm_release_ebay'] ?? '') !== '1')) {
                                throw new InvalidArgumentException('Confirm that selected fields should follow eBay again.');
                            }
                            $result = ProductSyncOwnership::save($db, (int)$editId, $productData,
                                $_POST['edit_snapshot'], (int)($_SESSION['admin_id'] ?? 0),
                                function ($id, $data) use ($productModel) { return $productModel->update($id, $data); }, $release);
                        } catch (\FAS\Utils\ProductSyncConflict | DomainException $e) {
                            http_response_code(409); $error = $e->getMessage().' Copy your text below, then reload.'; $result = false;
                        } catch (InvalidArgumentException $e) {
                            http_response_code(422); $error = $e->getMessage(); $result = false;
                        } catch (Throwable $e) {
                            http_response_code(503); $error = 'Save could not be confirmed. Reload and check before trying again.'; $result = false;
                            error_log('Product ownership save failed: '.$e->getMessage());
                        }
                        if ($result) {
                            $success = 'Product updated successfully';
                            $action = 'list';
                        } else {
                            if (!$error) $error = 'Failed to update product';
                        }
                    }
                }
                break;

            case 'bulk_update':
                $selectedProductIds = $_POST['selected_products'] ?? [];
                if (!is_array($selectedProductIds)) {
                    $selectedProductIds = [];
                }
                $selectedProductIds = array_values(array_unique(array_filter(array_map('intval', $selectedProductIds), function ($id) {
                    return $id > 0;
                })));

                $bulkAction = $_POST['bulk_action'] ?? '';
                $bulkUpdates = [];
                $onlyMissingShipping = false;

                if (empty($selectedProductIds)) {
                    $error = 'Select at least one product before applying a bulk action';
                } else {
                    switch ($bulkAction) {
                        case 'show':
                            $bulkUpdates['show_on_website'] = 1;
                            break;

                        case 'hide':
                            $bulkUpdates['show_on_website'] = 0;
                            break;

                        case 'enable_free_shipping':
                            $bulkUpdates['free_shipping'] = 1;
                            break;

                        case 'disable_free_shipping':
                            $bulkUpdates['free_shipping'] = 0;
                            break;

                        case 'assign_category':
                            $bulkCategory = trim((string)($_POST['bulk_category'] ?? ''));
                            $allowedCategories = ['motorcycle', 'atv', 'boat', 'automotive', 'gifts', 'other'];
                            if (!in_array($bulkCategory, $allowedCategories, true)) {
                                $error = 'Select a valid category to assign';
                            } else {
                                $bulkUpdates['category'] = $bulkCategory;
                            }
                            break;

                        case 'update_fitment':
                            $bulkManufacturer = trim((string)($_POST['bulk_manufacturer'] ?? ''));
                            $bulkModel = trim((string)($_POST['bulk_model'] ?? ''));
                            if ($bulkManufacturer !== '') {
                                $bulkUpdates['manufacturer'] = $bulkManufacturer;
                            }
                            if ($bulkModel !== '') {
                                $bulkUpdates['model'] = $bulkModel;
                            }
                            if (empty($bulkUpdates)) {
                                $error = 'Enter a manufacturer and/or model to update';
                            }
                            break;

                        case 'fix_shipping':
                            foreach (['weight', 'length', 'width', 'height'] as $shippingField) {
                                $postedValue = $_POST['bulk_' . $shippingField] ?? '';
                                if ($postedValue === '') {
                                    continue;
                                }
                                $numericValue = (float)$postedValue;
                                if ($numericValue <= 0) {
                                    $error = ucfirst($shippingField) . ' must be greater than zero';
                                    break;
                                }
                                $bulkUpdates[$shippingField] = $numericValue;
                            }
                            if (empty($bulkUpdates) && empty($error)) {
                                $error = 'Enter at least one shipping value to apply';
                            }
                            $onlyMissingShipping = isset($_POST['only_missing_shipping']);
                            break;

                        default:
                            $error = 'Select a valid bulk action';
                            break;
                    }
                }

                if (empty($error)) {
                    $updatedCount = $productModel->bulkUpdateProducts($selectedProductIds, $bulkUpdates, $onlyMissingShipping);
                    $selectedCount = count($selectedProductIds);
                    if ($updatedCount > 0) {
                        $success = "Bulk action applied to {$updatedCount} of {$selectedCount} selected products";
                    } else {
                        $success = "No selected products needed changes";
                    }
                }

                $action = 'list';
                break;

            case 'toggle_visibility':
                $productId = intval($_POST['product_id']);
                $result = $productModel->toggleWebsiteVisibility($productId);
                if ($result) {
                    echo json_encode(['success' => true]);
                } else {
                    echo json_encode(['success' => false, 'error' => 'Failed to toggle visibility']);
                }
                exit;

            case 'toggle_free_shipping':
                $productId = intval($_POST['product_id']);
                $result = $productModel->toggleFreeShipping($productId);
                if ($result) {
                    $updatedProduct = $productModel->getById($productId, true);
                    echo json_encode([
                        'success' => true,
                        'free_shipping' => !empty($updatedProduct['free_shipping']),
                        'qualifies_for_free_shipping' => $updatedProduct
                            ? ShippingRules::productQualifiesForFreeShipping($updatedProduct, $freeShippingSettings)
                            : false
                    ]);
                } else {
                    echo json_encode(['success' => false, 'error' => 'Failed to toggle free shipping']);
                }
                exit;

            case 'delete':
                $productId = intval($_POST['product_id']);
                $result = $productModel->delete($productId);
                if ($result) {
                    $success = 'Product deleted successfully';
                } else {
                    $error = 'Failed to delete product';
                }
                $action = 'list';
                break;
        }
    }
}

// Get product data for edit
$product = null;
if ($action === 'edit' && $productId) {
    $product = $productModel->getById($productId, true); // true = include inactive
}
$ownershipReady = false;
$ownershipStates = ['name' => false, 'description' => false];
$editSnapshot = '';
if ($product) {
    try {
        $ownershipReady = ProductSyncOwnership::installed($db);
        if ($ownershipReady) {
            $ownershipStates = ProductSyncOwnership::states($db, (int)$product['id']);
            $editSnapshot = ProductSyncOwnership::snapshot($db, $product);
        }
    } catch (Throwable $e) { $ownershipReady = false; }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $error) {
        // Keep the original token stale: another click cannot bypass conflict review.
        $editSnapshot = is_string($_POST['edit_snapshot'] ?? null) ? $_POST['edit_snapshot'] : '';
        foreach (['name', 'description'] as $field) {
            if (is_string($_POST[$field] ?? null) && strlen($_POST[$field]) <= 100000) $product[$field] = $_POST[$field];
        }
    }
}


// Get products list
$page = isset($_GET['page']) ? intval($_GET['page']) : 1;
$perPage = 20;
$search = $_GET['search'] ?? '';
$sourceFilter = $_GET['source'] ?? '';
$visibilityFilter = $_GET['visibility'] ?? '';
if (!in_array($visibilityFilter, ['', 'visible', 'hidden'], true)) {
    $visibilityFilter = '';
}
$products = [];
$totalProducts = 0;

if ($action === 'list') {
    $products = $productModel->getAllProducts($page, $perPage, $search, $sourceFilter, $visibilityFilter);
    $totalProducts = $productModel->getCountAll($search, $sourceFilter, $visibilityFilter);
    $totalPages = ceil($totalProducts / $perPage);
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Products - Admin Panel</title>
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

    <?php if ($action === 'list'): ?>
        <!-- Product List View -->
        <div class="admin-hero d-flex flex-column flex-lg-row justify-content-between align-items-start align-items-lg-center gap-3">
            <h1 class="mb-4">
                <i class="fas fa-box me-2"></i>Products
            </h1>
<div class="btn-toolbar mb-2 mb-md-0 gap-2">
<a href="product-quality.php" class="btn btn-outline-primary">
<i class="fas fa-clipboard-check me-1"></i> Product Quality
</a>
        <a href="stale-inventory.php" class="btn btn-outline-danger stale-inventory-cta">
<i class="fas fa-fire me-1"></i> Stale Inventory
</a>
<a href="?action=create" class="btn btn-primary">
<i class="fas fa-plus-circle me-1"></i> Add Product
</a>
            </div>
        </div>

        <?php if ($success): ?>
            <div class="alert alert-success alert-dismissible fade show">
                <i class="fas fa-check-circle me-2"></i><?php echo htmlspecialchars($success); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible fade show">
                <i class="fas fa-exclamation-triangle me-2"></i><?php echo htmlspecialchars($error); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <!-- Search and Filter -->
        <div class="card mb-3">
            <div class="card-body">
                <form method="GET" class="row g-3">
                    <div class="col-md-4">
                        <input type="text" class="form-control" name="search" placeholder="Search products..." value="<?php echo htmlspecialchars($search); ?>">
                    </div>
                    <div class="col-md-3">
                        <select class="form-select" name="source">
                            <option value="">All Sources</option>
                            <option value="ebay" <?php echo $sourceFilter === 'ebay' ? 'selected' : ''; ?>>eBay Products</option>
                            <option value="manual" <?php echo $sourceFilter === 'manual' ? 'selected' : ''; ?>>Manual Products</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <select class="form-select" name="visibility">
                            <option value="" <?php echo $visibilityFilter === '' ? 'selected' : ''; ?>>All Visibility</option>
                            <option value="visible" <?php echo $visibilityFilter === 'visible' ? 'selected' : ''; ?>>Visible Products</option>
                            <option value="hidden" <?php echo $visibilityFilter === 'hidden' ? 'selected' : ''; ?>>Hidden Products</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary w-100">Search</button>
                    </div>
                </form>
            </div>
        </div>

        <form method="POST" id="bulkProductsForm" class="mb-0">
            <?php echo \FAS\Utils\CSRF::tokenField(); ?>
            <input type="hidden" name="action" value="bulk_update">

            <!-- Bulk Product Actions -->
            <div class="card mb-3 border-0 shadow-sm">
                <div class="card-body">
                    <div class="d-flex flex-column flex-xl-row justify-content-between align-items-xl-end gap-3">
                        <div>
                            <h2 class="h5 mb-1">
                                <i class="fas fa-layer-group text-primary me-2"></i>Bulk Product Actions
                            </h2>
                            <p class="text-muted mb-0 small">
                                Select products below, then update visibility, free shipping, category, source manufacturer / model values, or missing shipping data.
                            </p>
                        </div>
                        <div class="d-flex flex-column flex-lg-row gap-2 flex-grow-1 justify-content-xl-end">
                            <select class="form-select" name="bulk_action" id="bulkActionSelect" style="max-width: 260px;">
                                <option value="">Choose bulk action</option>
                                <option value="show">Show on website</option>
                                <option value="hide">Hide from website</option>
                                <option value="enable_free_shipping">Enable free shipping</option>
                                <option value="disable_free_shipping">Disable free shipping</option>
                                <option value="assign_category">Assign category</option>
                                <option value="update_fitment">Update source manufacturer / model</option>
                                <option value="fix_shipping">Fix missing shipping data</option>
                            </select>
                            <button type="submit" class="btn btn-primary" id="bulkApplyButton" disabled>
                                <i class="fas fa-check me-1"></i>Apply to Selected
                            </button>
                        </div>
                    </div>

                    <div class="row g-3 mt-2 d-none bulk-action-fields" data-bulk-fields="assign_category">
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Website Category</label>
                            <select class="form-select" name="bulk_category">
                                <option value="">Select category</option>
                                <option value="motorcycle">Motorcycle Parts</option>
                                <option value="atv">ATV/UTV Parts</option>
                                <option value="boat">Boat Parts</option>
                                <option value="automotive">Automotive Parts</option>
                                <option value="gifts">Gifts</option>
                                <option value="other">Other</option>
                            </select>
                        </div>
                    </div>

                    <div class="row g-3 mt-2 d-none bulk-action-fields" data-bulk-fields="update_fitment">
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Manufacturer</label>
                            <input type="text" class="form-control" name="bulk_manufacturer" placeholder="Leave blank to keep existing">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Source model / part number</label>
                            <input type="text" class="form-control" name="bulk_model" placeholder="Leave blank to keep existing">
                        </div>
                    </div>

                    <div class="row g-3 mt-2 d-none bulk-action-fields" data-bulk-fields="fix_shipping">
                        <div class="col-12"><p class="small text-muted mb-0">Enter the measured packed parcel for one unit, including the box and packing material. Apply one set of values only to products that truly ship in the same package.</p></div>
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold">Weight</label>
                            <input type="number" class="form-control" name="bulk_weight" min="0" step="0.01" placeholder="lb">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold">Length</label>
                            <input type="number" class="form-control" name="bulk_length" min="0" step="0.01" placeholder="in">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold">Width</label>
                            <input type="number" class="form-control" name="bulk_width" min="0" step="0.01" placeholder="in">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold">Height</label>
                            <input type="number" class="form-control" name="bulk_height" min="0" step="0.01" placeholder="in">
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="only_missing_shipping" id="onlyMissingShipping" checked>
                                <label class="form-check-label small" for="onlyMissingShipping">
                                    Only fill blank or zero shipping fields
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="small text-muted mt-3" id="bulkSelectionSummary">
                        0 products selected.
                    </div>
                </div>
            </div>

        <!-- Products Table -->
        <div class="card">
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th style="width: 42px;">
                                    <input class="form-check-input" type="checkbox" id="selectAllProducts" aria-label="Select all products on this page">
                                </th>
                                <th>Image</th>
                                <th>Name</th>
                                <th>SKU</th>
                                <th>Price</th>
                                <th>Stock</th>
                                <th>Source</th>
                                <th>Visible</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($products)): ?>
                                <tr>
                                    <td colspan="9" class="text-center text-muted py-4">
                                        No products found. <a href="?action=create">Add your first product</a>
                                    </td>
                                </tr>
                            <?php else: ?>
                            <?php foreach ($products as $prod): ?>
                                <?php
                                $manualFreeShipping = !empty($prod['free_shipping']);
                                $qualifiesForFreeShipping = ShippingRules::productQualifiesForFreeShipping($prod, $freeShippingSettings);
                                ?>
                                <tr>
                                                    <td>
                                                        <input class="form-check-input product-select" type="checkbox" name="selected_products[]" value="<?php echo $prod['id']; ?>" aria-label="Select <?php echo htmlspecialchars($prod['name']); ?>">
                                                    </td>
                                                    <td>
                                                        <?php if ($prod['image_url']): ?>
                                                            <?php
                                                            // Check if URL is external (starts with http:// or https://)
                                                            $imgSrc = (strpos($prod['image_url'], 'http://') === 0 || strpos($prod['image_url'], 'https://') === 0)
                                                                ? $prod['image_url']
                                                                : '../' . $prod['image_url'];
                                                            ?>
                                                            <img src="<?php echo htmlspecialchars($imgSrc); ?>" alt="" style="width: 50px; height: 50px; object-fit: cover;">
                                                        <?php else: ?>
                                                            <div style="width: 50px; height: 50px; background: #eee; display: flex; align-items: center; justify-content: center;">
                                                                <i class="bi bi-image text-muted"></i>
                                                            </div>
                                                        <?php endif; ?>
                                                    </td>
                                    <td>
                                        <?php echo htmlspecialchars($prod['name']); ?>
                                        <div class="small mt-1 free-shipping-status" <?php echo $qualifiesForFreeShipping ? '' : 'style="display: none;"'; ?>>
                                            <span class="badge bg-success"><i class="fas fa-truck-fast me-1"></i>Continental US free shipping</span>
                                        </div>
                                    </td>
                                                    <td><?php echo htmlspecialchars($prod['sku'] ?? '-'); ?></td>
                                                    <td>$<?php echo number_format($prod['price'], 2); ?></td>
                                                    <td><?php echo $prod['quantity']; ?></td>
                                                    <td>
                                                        <?php if ($prod['source'] === 'ebay'): ?>
                                                            <?php
                                                            $ebayCategory = $productModel->getEbayStoreCategoryPath($prod);
                                                            ?>
                                                            <span class="badge bg-primary"
                                                                  <?php if ($ebayCategory): ?>
                                                                  title="<?php echo htmlspecialchars($ebayCategory); ?>"
                                                                  data-bs-toggle="tooltip"
                                                                  data-bs-placement="top"
                                                                  <?php endif; ?>>
                                                                eBay
                                                            </span>
                                                        <?php else: ?>
                                                            <span class="badge bg-success">Manual</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <div class="form-check form-switch">
                                                            <input class="form-check-input visibility-toggle" type="checkbox"
                                                                   data-product-id="<?php echo $prod['id']; ?>"
                                                                   <?php echo $prod['show_on_website'] ? 'checked' : ''; ?>>
                                                        </div>
                                                    </td>
                                <td>
                                    <div class="btn-group btn-group-sm">
                                        <a href="?action=edit&id=<?php echo $prod['id']; ?>" class="btn btn-outline-primary" title="Edit product">
                                            <i class="fas fa-edit"></i>
                                        </a>
                                        <button type="button"
                                                class="btn <?php echo $manualFreeShipping ? 'btn-success' : 'btn-outline-success'; ?> free-shipping-toggle"
                                                data-product-id="<?php echo $prod['id']; ?>"
                                                data-enabled="<?php echo $manualFreeShipping ? '1' : '0'; ?>"
                                                title="<?php echo $manualFreeShipping ? 'Disable free shipping' : 'Enable free shipping'; ?>"
                                                aria-label="<?php echo $manualFreeShipping ? 'Disable free shipping' : 'Enable free shipping'; ?>">
                                            <i class="fas fa-truck-fast"></i>
                                        </button>
                                                            <button type="button" class="btn btn-outline-danger delete-product"
                                                                    data-product-id="<?php echo $prod['id']; ?>"
                                                                    data-product-name="<?php echo htmlspecialchars($prod['name']); ?>" title="Delete product">
                                                                <i class="fas fa-trash"></i>
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Pagination -->
                            <?php if ($totalPages > 1): ?>
                                <nav>
                                    <ul class="pagination justify-content-center">
                                        <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                            <li class="page-item <?php echo $i === $page ? 'active' : ''; ?>">
                                                <a class="page-link" href="?page=<?php echo $i; ?>&search=<?php echo urlencode($search); ?>&source=<?php echo urlencode($sourceFilter); ?>&visibility=<?php echo urlencode($visibilityFilter); ?>">
                                                    <?php echo $i; ?>
                                                </a>
                                            </li>
                                        <?php endfor; ?>
                                    </ul>
                                </nav>
                            <?php endif; ?>
                    </div>
        </form>

    <?php elseif ($action === 'create' || $action === 'edit'): ?>
    <!-- Product Form -->
    <div class="admin-hero d-flex flex-column flex-lg-row justify-content-between align-items-start align-items-lg-center gap-3">
                <h1 class="mb-4">
                    <i class="fas fa-box me-2"></i><?php echo $action === 'create' ? 'Add' : 'Edit'; ?> Product
                </h1>
                <a href="?action=list" class="btn btn-outline-secondary">
                    <i class="bi bi-arrow-left me-1"></i> Back to List
                </a>
            </div>

            <?php if ($success): ?><div class="alert alert-success" role="status"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
            <?php if ($error): ?>
                <div class="alert alert-danger alert-dismissible fade show">
                    <i class="fas fa-exclamation-triangle me-2"></i><?php echo htmlspecialchars($error); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php $priceOwnedControls=false;
            if ($product && !empty($product['ebay_item_id'])):
                try { $priceOwnedControls=WebsitePrice::installed($db); }
                catch (Throwable $e) { $priceOwnedControls=true; } // Partial schema: no generic price mutation.
                require __DIR__.'/website-price-form.php';
            endif; ?>
            <div class="card">
                <div class="card-body">
                    <form method="POST" enctype="multipart/form-data">
                        <?php echo \FAS\Utils\CSRF::tokenField(); ?>
                        <input type="hidden" name="action" value="<?php echo $action === 'create' ? 'create' : 'update'; ?>">
                        <?php if ($product): ?>
                            <input type="hidden" name="product_id" value="<?php echo $product['id']; ?>">
                            <input type="hidden" name="edit_snapshot" value="<?= htmlspecialchars($editSnapshot, ENT_QUOTES, 'UTF-8') ?>">
                            <div class="alert <?= $ownershipReady ? 'alert-info' : 'alert-warning' ?>">
                                <?php if ($ownershipReady): ?>
                                    Names and descriptions already present when protection was enabled are retained; this does not mean they were manually edited. Later changes are protected too. Stock follows eBay. Use the separate price controls for a website price override.
                                    Published text in <a href="product-content.php?id=<?= (int)$product['id'] ?>">Content review</a> remains separate and takes priority on the storefront.
                                <?php else: ?>
                                    Website edit protection is unavailable. Saving is disabled until maintenance is complete.
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($product && $ownershipReady && ($ownershipStates['name'] || $ownershipStates['description'])): ?>
                        <details class="mb-3 border rounded p-3">
                            <summary>Use eBay text again</summary>
                            <p>The next successful eBay import will replace the selected fields. Do not edit those fields while releasing them. Reviewed storefront content is not withdrawn.</p>
                            <?php foreach (['name' => 'Product name', 'description' => 'Description'] as $field => $label): if (!$ownershipStates[$field]) continue; ?>
                                <label class="d-block py-2"><input type="checkbox" name="release_ebay_fields[]" value="<?= $field ?>"> <?= $label ?></label>
                            <?php endforeach; ?>
                            <label class="d-block py-2"><input type="checkbox" name="confirm_release_ebay" value="1"> I want the selected fields to follow eBay again.</label>
                        </details>
                        <?php endif; ?>
                        <div class="row">
                            <div class="col-md-5">
                                <div class="mb-3">
                                    <label class="form-label">Product Name *</label>
                                    <input type="text" class="form-control" name="name" required
                                           value="<?php echo $product ? htmlspecialchars($product['name']) : ''; ?>">
                                    <?php if ($product && $ownershipReady): ?><div class="form-text">Current source: <?= $ownershipStates['name'] ? 'Website text (protected)' : (!empty($product['ebay_item_id']) ? 'eBay import' : 'Website product') ?></div><?php endif; ?>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Description</label>
                                    <textarea class="form-control" name="description" rows="4"><?php echo $product ? htmlspecialchars($product['description']) : ''; ?></textarea>
                                    <?php if ($product && $ownershipReady): ?><div class="form-text">Current source: <?= $ownershipStates['description'] ? 'Website text (protected)' : (!empty($product['ebay_item_id']) ? 'eBay import' : 'Website product') ?></div><?php endif; ?>
                                </div>

                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label class="form-label">Price *</label>
                                            <div class="input-group">
                                                <span class="input-group-text">$</span>
                                                <input type="number" class="form-control" name="price" step="0.01" required <?= $priceOwnedControls ? 'readonly' : '' ?>
                                                       value="<?php echo $product ? $product['price'] : ''; ?>">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="mb-3">
                                            <label class="form-label">Sale Price</label>
                                            <div class="input-group">
                                                <span class="input-group-text">$</span>
                                                <input type="number" class="form-control" name="sale_price" step="0.01" <?= $priceOwnedControls ? 'readonly' : '' ?>
                                                       value="<?php echo $product && $product['sale_price'] ? $product['sale_price'] : ''; ?>">
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="alert alert-info small mb-3" role="note">
                                    Enter the measured packed parcel for one unit, including its box and packing material. Direct carrier rates currently assume one parcel per unit.
                                </div>
                                <div class="row">
                                    <div class="col-md-4">
                                        <div class="mb-3">
                                            <label class="form-label">SKU</label>
                                            <input type="text" class="form-control" name="sku"
                                                   value="<?php echo $product ? htmlspecialchars($product['sku']) : ''; ?>">
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="mb-3">
                                            <label class="form-label">Quantity</label>
                                            <input type="number" class="form-control" name="quantity"
                                                   value="<?php echo $product ? $product['quantity'] : '1'; ?>">
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="mb-3">
                                            <label class="form-label">Weight (lbs) <span class="text-danger">*</span></label>
                                            <input type="number" class="form-control" name="weight" step="0.01"
                                                   value="<?php echo $product && $product['weight'] ? $product['weight'] : ''; ?>" required>
                                            <small class="text-muted">Packed parcel weight</small>
                                        </div>
                                    </div>
                                </div>

                                <div class="row">
                                    <div class="col-md-4">
                                        <div class="mb-3">
                                            <label class="form-label">Length (inches) <span class="text-danger">*</span></label>
                                            <input type="number" class="form-control" name="length" step="0.01"
                                                   value="<?php echo $product && $product['length'] ? $product['length'] : ''; ?>"
                                                   placeholder="Package length" required>
                                            <small class="text-muted">Packed parcel length</small>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="mb-3">
                                            <label class="form-label">Width (inches) <span class="text-danger">*</span></label>
                                            <input type="number" class="form-control" name="width" step="0.01"
                                                   value="<?php echo $product && $product['width'] ? $product['width'] : ''; ?>"
                                                   placeholder="Package width" required>
                                            <small class="text-muted">Packed parcel width</small>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="mb-3">
                                            <label class="form-label">Height (inches) <span class="text-danger">*</span></label>
                                            <input type="number" class="form-control" name="height" step="0.01"
                                                   value="<?php echo $product && $product['height'] ? $product['height'] : ''; ?>"
                                                   placeholder="Package height" required>
                                            <small class="text-muted">Packed parcel height</small>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-3">
                                <div class="mb-3">
                                    <label class="form-label">Website Category (Legacy)</label>
                                    <select class="form-select" name="category">
                                        <option value="">Select Category</option>
                                        <option value="motorcycle" <?php echo $product && strcasecmp(trim((string)$product['category']), 'motorcycle') === 0 ? 'selected' : ''; ?>>Motorcycle Parts</option>
                                        <option value="atv" <?php echo $product && strcasecmp(trim((string)$product['category']), 'atv') === 0 ? 'selected' : ''; ?>>ATV/UTV Parts</option>
                                        <option value="boat" <?php echo $product && strcasecmp(trim((string)$product['category']), 'boat') === 0 ? 'selected' : ''; ?>>Boat Parts</option>
                                        <option value="automotive" <?php echo $product && strcasecmp(trim((string)$product['category']), 'automotive') === 0 ? 'selected' : ''; ?>>Automotive Parts</option>
                                        <option value="gifts" <?php echo $product && strcasecmp(trim((string)$product['category']), 'gifts') === 0 ? 'selected' : ''; ?>>Gifts</option>
                                        <option value="other" <?php echo $product && strcasecmp(trim((string)$product['category']), 'other') === 0 ? 'selected' : ''; ?>>Other</option>
                                    </select>
                                    <small class="text-muted">For manual products only. eBay products use store categories below.</small>
                                </div>

                                <?php if ($product && $product['source'] === 'ebay'): ?>
                                    <?php $ebayCategories = $productModel->getEbayStoreCategoryArray($product); ?>
                                    <?php if (!empty($ebayCategories)): ?>
                                        <div class="alert alert-info mb-3">
                                            <strong><i class="fas fa-store"></i> eBay Store Categories (3-tier):</strong><br>
                                            <div class="mt-2">
                                                <?php if (isset($ebayCategories[1])): ?>
                                                    <div class="mb-1">
                                                        <span class="badge bg-primary">Level 1:</span>
                                                        <span class="badge bg-secondary"><?php echo htmlspecialchars($ebayCategories[1]); ?></span>
                                                    </div>
                                                <?php endif; ?>
                                                <?php if (isset($ebayCategories[2])): ?>
                                                    <div class="mb-1">
                                                        <span class="badge bg-primary">Level 2:</span>
                                                        <span class="badge bg-secondary"><?php echo htmlspecialchars($ebayCategories[2]); ?></span>
                                                    </div>
                                                <?php endif; ?>
                                                <?php if (isset($ebayCategories[3])): ?>
                                                    <div class="mb-1">
                                                        <span class="badge bg-primary">Level 3:</span>
                                                        <span class="badge bg-secondary"><?php echo htmlspecialchars($ebayCategories[3]); ?></span>
                                                    </div>
                                                <?php endif; ?>
                                                <small class="text-muted d-block mt-2"><em>Automatically synced from eBay store during product sync</em></small>
                                            </div>
                                        </div>
                                    <?php else: ?>
                                        <div class="alert alert-warning mb-3">
                                            <small><i class="fas fa-exclamation-triangle"></i> No eBay store categories found. Run sync to update.</small>
                                        </div>
                                    <?php endif; ?>
                                <?php endif; ?>

                                <div class="mb-3">
                                    <label class="form-label">Manufacturer</label>
                                    <input type="text" class="form-control" name="manufacturer"
                                           value="<?php echo $product ? htmlspecialchars($product['manufacturer']) : ''; ?>">
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Source model / part number</label>
                                    <p class="form-text mt-0">Source identifier only; do not infer vehicle compatibility from it.</p>
                                    <input type="text" class="form-control" name="model"
                                           value="<?php echo $product ? htmlspecialchars($product['model']) : ''; ?>">
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Condition</label>
                                    <select class="form-select" name="condition_name">
                                        <?php echo ProductEditor::renderConditionOptions($product ?: null, $catalogConditionNames); ?>
                                    </select>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Warehouse Location</label>
                                    <select class="form-select" name="warehouse_id">
                                        <option value="">Default Warehouse</option>
                                        <?php
                                        $warehouses = $warehouseModel->getAll();
                                        foreach ($warehouses as $wh):
                                        ?>
                                            <option value="<?php echo $wh['id']; ?>"
                                                <?php echo $product && $product['warehouse_id'] == $wh['id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($wh['name']); ?> (<?php echo htmlspecialchars($wh['code']); ?>)
                                                <?php if ($wh['is_default']): ?> - Default<?php endif; ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <small class="text-muted">Used to calculate shipping costs from the warehouse location</small>
                                </div>

                                <?php if (!$product || $product['source'] === 'manual'): ?>
                                    <input type="hidden" name="source" value="manual">
                                <?php else: ?>
                                    <input type="hidden" name="source" value="<?php echo $product['source']; ?>">
                                <?php endif; ?>

                            <div class="mb-3">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="show_on_website" id="show_on_website"
                                           <?php echo (!$product || $product['show_on_website']) ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="show_on_website">
                                        Show on Website
                                    </label>
                                </div>
                            </div>
                            <div class="mb-3">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="free_shipping" id="free_shipping" aria-describedby="free-shipping-policy-help"
                                           <?php echo ($product && !empty($product['free_shipping'])) ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="free_shipping">
                                        Mark eligible for product-level free shipping
                                    </label>
                                    <div class="form-text" id="free-shipping-policy-help">When free shipping and product-level flags are enabled, this overrides size and weight rules for eligible addresses in the 48 contiguous states and Washington, DC. Alaska, Hawaii, territories, and military postal regions are excluded.<?php if (empty($freeShippingSettings['enabled'])): ?> Free shipping is currently disabled in shipping settings; this checkbox does not currently grant free shipping.<?php elseif (empty($freeShippingSettings['product_flags_enabled'])): ?> Product-level flags are currently disabled in shipping settings; this checkbox does not currently grant free shipping.<?php endif; ?></div>
                                </div>
                            </div>
                            <?php $savedReturnPolicy = $product ? \FAS\Utils\ReviewedProductFacts::returnPolicy($product) : 'standard'; ?>
                            <div class="border rounded p-3 mb-3" id="current-return-policy" data-policy="<?php echo htmlspecialchars($savedReturnPolicy); ?>">
                                <h3 class="h6 mb-2"><?php echo $product ? 'Current storefront return terms (saved listing)' : 'Default storefront return terms'; ?></h3>
                                <?php if ($savedReturnPolicy === 'final_sale'): ?>
                                    <p class="small mb-1"><strong>Final sale.</strong> Returns are not accepted for this item.</p>
                                <?php elseif ($savedReturnPolicy === 'review_required'): ?>
                                    <p class="small mb-1"><strong>Review required.</strong> Confirm this item’s return terms before ordering.</p>
                                <?php else: ?>
                                    <p class="small mb-1"><strong>Standard return policy.</strong> Eligible orders may be returned within 30 days.</p>
                                <?php endif; ?>
                                <p class="form-text mb-0">Read-only here. Reviewed return terms depend on the exact saved listing ID and SKU; changing a reviewed SKU requires review.</p>
                            </div>
                        </div>

                            <div class="col-md-4">
                                <div class="mb-3">
                                    <label class="form-label">Product Images</label>

                                    <?php if ($product && $product['image_url']): ?>
                                        <div class="mb-2">
                                            <?php
                                            // Check if URL is external (starts with http:// or https://)
                                            $imgSrc = (strpos($product['image_url'], 'http://') === 0 || strpos($product['image_url'], 'https://') === 0)
                                                ? $product['image_url']
                                                : '../' . $product['image_url'];
                                            ?>
                                            <img src="<?php echo htmlspecialchars($imgSrc); ?>"
                                                 alt="Current product image"
                                                 style="max-width: 200px; max-height: 200px; object-fit: cover;"
                                                 class="border rounded">
                                            <div class="small text-muted mt-1">Main image</div>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($product && !empty($product['images'])): ?>
                                        <?php
                                        $additionalImages = is_string($product['images']) ? json_decode($product['images'], true) : $product['images'];
                                        if ($additionalImages && is_array($additionalImages) && count($additionalImages) > 0):
                                        ?>
                                            <div class="mb-2">
                                                <div class="small fw-bold mb-1">Additional images (<?php echo count($additionalImages); ?>):</div>
                                                <div class="d-flex flex-wrap gap-2">
                                                    <?php foreach ($additionalImages as $idx => $img): ?>
                                                        <?php
                                                        $imgSrc = (strpos($img, 'http://') === 0 || strpos($img, 'https://') === 0)
                                                            ? $img
                                                            : '../' . $img;
                                                        ?>
                                                        <div class="position-relative image-hover-container" style="width: 80px; height: 80px;">
                                                            <img src="<?php echo htmlspecialchars($imgSrc); ?>"
                                                                 alt=""
                                                                 style="width: 100%; height: 100%; object-fit: cover;"
                                                                 class="border rounded">
                                                            <button type="button"
                                                                    class="btn btn-danger btn-sm position-absolute top-0 end-0 m-1 image-delete-btn"
                                                                    style="display: none; padding: 0.25rem 0.4rem; z-index: 10;"
                                                                    data-image-index="<?php echo $idx; ?>"
                                                                    data-image-url="<?php echo htmlspecialchars($img); ?>">
                                                                <i class="fas fa-trash-alt" style="font-size: 0.75rem;"></i>
                                                            </button>
                                                            <input type="hidden" name="existing_images[]" value="<?php echo htmlspecialchars($img); ?>" class="existing-image-input">
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                    <?php endif; ?>

                                    <div class="mb-2">
                                        <label class="form-label small">Main Image (Upload File)</label>
                                        <input type="file" class="form-control" name="image_file" accept="image/jpeg,image/jpg,image/png,image/gif,image/webp">
                                        <small class="text-muted">Upload main product image (JPEG, PNG, GIF, or WebP)</small>
                                    </div>

                                    <div class="text-muted text-center my-2">OR</div>

                                    <div class="mb-3">
                                        <label class="form-label small">Main Image (URL)</label>
                                        <input type="text" class="form-control" name="image_url"
                                               value="<?php echo $product ? htmlspecialchars($product['image_url']) : ''; ?>"
                                               placeholder="https://example.com/image.jpg or gallery/uploads/image.png">
                                        <small class="text-muted">Enter a full URL or relative path to an image</small>
                                    </div>

                                    <hr class="my-3">

                                    <div>
                                        <label class="form-label small">Additional Images (Multiple)</label>
                                        <input type="file" class="form-control" name="additional_images[]" multiple accept="image/jpeg,image/jpg,image/png,image/gif,image/webp" id="additionalImagesInput">
                                        <small class="text-muted">Upload up to <?php echo MAX_ADDITIONAL_IMAGES; ?> additional product images. Select multiple files at once.</small>

                                        <!-- Preview container for newly selected images -->
                                        <div id="imagePreviewContainer" class="d-flex flex-wrap gap-2 mt-3" style="display: none !important;"></div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex justify-content-between">
                            <a href="?action=list" class="btn btn-secondary">Cancel</a>
                            <button type="submit" class="btn btn-primary" <?= $product && !$ownershipReady ? 'disabled' : '' ?>>
                                <i class="bi bi-save me-1"></i> <?php echo $action === 'create' ? 'Create' : 'Update'; ?> Product
                            </button>
                        </div>
                    </form>
                </div>
            </div>
    <?php endif; ?>

    <!-- Delete Confirmation Modal -->
    <div class="modal fade" id="deleteModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Confirm Delete</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    Are you sure you want to delete "<span id="productName"></span>"?
                </div>
                <div class="modal-footer">
                    <form method="POST" action="products.php" id="deleteForm">
                        <?php echo \FAS\Utils\CSRF::tokenField(); ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="product_id" id="deleteProductId">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger">Delete</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Image Remove Confirmation Modal -->
    <div class="modal fade" id="imgRemoveModal" tabindex="-1">
        <div class="modal-dialog modal-sm">
            <div class="modal-content">
                <div class="modal-header bg-danger text-white">
                    <h6 class="modal-title">Remove Image</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body text-center">
                    <i class="fas fa-exclamation-triangle text-warning fs-1 mb-3"></i>
                    <p class="mb-0">Remove this product image?</p>
                </div>
                <div class="modal-footer justify-content-center">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Keep It</button>
                    <button type="button" class="btn btn-danger btn-sm" id="confirmImgRemove">Yes, Remove</button>
                </div>
            </div>
        </div>
    </div>

    <?php include __DIR__ . '/includes/footer.php'; ?>

<script>
function initProducts() {
// Bulk product actions
const bulkProductsForm = document.getElementById('bulkProductsForm');
const bulkActionSelect = document.getElementById('bulkActionSelect');
const bulkApplyButton = document.getElementById('bulkApplyButton');
const bulkSelectionSummary = document.getElementById('bulkSelectionSummary');
const selectAllProducts = document.getElementById('selectAllProducts');

function getSelectedProductCheckboxes() {
    return Array.from(document.querySelectorAll('.product-select:checked'));
}

function updateBulkActionUi() {
    const selectedCount = getSelectedProductCheckboxes().length;
    const action = bulkActionSelect ? bulkActionSelect.value : '';
    const productCheckboxes = Array.from(document.querySelectorAll('.product-select'));

    if (bulkSelectionSummary) {
        bulkSelectionSummary.textContent = selectedCount === 1 ? '1 product selected.' : `${selectedCount} products selected.`;
    }

    if (bulkApplyButton) {
        bulkApplyButton.disabled = selectedCount === 0 || action === '';
    }

    if (selectAllProducts) {
        selectAllProducts.checked = productCheckboxes.length > 0 && selectedCount === productCheckboxes.length;
        selectAllProducts.indeterminate = selectedCount > 0 && selectedCount < productCheckboxes.length;
    }

    document.querySelectorAll('.bulk-action-fields').forEach(group => {
        group.classList.toggle('d-none', group.dataset.bulkFields !== action);
    });
}

if (selectAllProducts) {
    selectAllProducts.addEventListener('change', function() {
        document.querySelectorAll('.product-select').forEach(checkbox => {
            checkbox.checked = this.checked;
        });
        updateBulkActionUi();
    });
}

document.querySelectorAll('.product-select').forEach(checkbox => {
    checkbox.addEventListener('change', updateBulkActionUi);
});

if (bulkActionSelect) {
    bulkActionSelect.addEventListener('change', updateBulkActionUi);
}

if (bulkProductsForm) {
    bulkProductsForm.addEventListener('submit', function(event) {
        const selectedCount = getSelectedProductCheckboxes().length;
        const action = bulkActionSelect ? bulkActionSelect.value : '';

        if (selectedCount === 0 || action === '') {
            event.preventDefault();
            alert('Select products and choose a bulk action first.');
            return;
        }

        const destructiveActions = {
            hide: 'Hide selected products from the website?',
            disable_free_shipping: 'Disable product-level free shipping for selected products?'
        };

        if (destructiveActions[action] && !confirm(destructiveActions[action])) {
            event.preventDefault();
        }
    });
}

updateBulkActionUi();

// Visibility toggle
document.querySelectorAll('.visibility-toggle').forEach(toggle => {
            toggle.addEventListener('change', async function() {
                const productId = this.dataset.productId;
                const formData = new FormData();
                formData.append('action', 'toggle_visibility');
                formData.append('product_id', productId);
                formData.append('csrf_token', document.querySelector('input[name="csrf_token"]')?.value || '');

                try {
                    const response = await fetch('', {
                        method: 'POST',
                        body: formData
                    });
                    const result = await response.json();

                    if (!result.success) {
                        alert('Failed to update visibility');
                        this.checked = !this.checked;
                    }
                } catch (error) {
                    alert('Error updating visibility');
                    this.checked = !this.checked;
                }
            });
        });

        // Product-level free shipping toggle
        document.querySelectorAll('.free-shipping-toggle').forEach(button => {
            button.addEventListener('click', async function() {
                const productId = this.dataset.productId;
                const originalEnabled = this.dataset.enabled === '1';
                const formData = new FormData();
                formData.append('action', 'toggle_free_shipping');
                formData.append('product_id', productId);
                formData.append('csrf_token', document.querySelector('input[name="csrf_token"]')?.value || '');

                this.disabled = true;

                try {
                    const response = await fetch('', {
                        method: 'POST',
                        body: formData
                    });
                    const result = await response.json();

                    if (!result.success) {
                        throw new Error(result.error || 'Failed to update free shipping');
                    }

                    const enabled = result.free_shipping === true || result.free_shipping === 1 || result.free_shipping === '1';
                    const qualifies = result.qualifies_for_free_shipping === true || result.qualifies_for_free_shipping === 1 || result.qualifies_for_free_shipping === '1';
                    this.dataset.enabled = enabled ? '1' : '0';
                    this.classList.toggle('btn-success', enabled);
                    this.classList.toggle('btn-outline-success', !enabled);
                this.title = enabled ? 'Disable free shipping' : 'Enable free shipping';
                    this.setAttribute('aria-label', this.title);

                    const status = this.closest('tr')?.querySelector('.free-shipping-status');
                    if (status) {
                        status.style.display = qualifies ? '' : 'none';
                    }
                } catch (error) {
                    alert(error.message || 'Error updating free shipping');
                    this.dataset.enabled = originalEnabled ? '1' : '0';
                    this.classList.toggle('btn-success', originalEnabled);
                    this.classList.toggle('btn-outline-success', !originalEnabled);
                } finally {
                    this.disabled = false;
                }
            });
        });

        // Delete confirmation
        document.querySelectorAll('.delete-product').forEach(button => {
            button.addEventListener('click', function() {
                const productId = this.dataset.productId;
                const productName = this.dataset.productName;

                document.getElementById('productName').textContent = productName;
                document.getElementById('deleteProductId').value = productId;

                const modal = new bootstrap.Modal(document.getElementById('deleteModal'));
                modal.show();
            });
        });

        // Enhanced Image Management with Modal Confirmation
        let targetImgElement = null;
        const imgRemovalDialog = new bootstrap.Modal(document.getElementById('imgRemoveModal'));

        // Setup existing image deletion with modal
        document.querySelectorAll('.image-hover-container').forEach(wrapper => {
            const trashIcon = wrapper.querySelector('.image-delete-btn');

            wrapper.addEventListener('mouseenter', () => {
                if (trashIcon) trashIcon.style.display = 'block';
            });

            wrapper.addEventListener('mouseleave', () => {
                if (trashIcon) trashIcon.style.display = 'none';
            });

            if (trashIcon) {
                trashIcon.addEventListener('click', () => {
                    targetImgElement = wrapper;
                    imgRemovalDialog.show();
                });
            }
        });

        // Confirm image removal - now with immediate deletion via AJAX
        document.getElementById('confirmImgRemove').addEventListener('click', async () => {
            if (targetImgElement) {
                const deleteBtn = targetImgElement.querySelector('.image-delete-btn');
                const imagePath = deleteBtn ? deleteBtn.dataset.imageUrl : null;
                const prodId = document.querySelector('form input[name="product_id"]')?.value;

                // If editing an existing product, delete immediately via AJAX
                if (prodId && imagePath) {
                    try {
                        const response = await fetch('products.php', {
                            method: 'POST',
                            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                            body: new URLSearchParams({
                                ajax_remove_image: '1',
                                product_id: prodId,
                                image_path: imagePath,
                                edit_snapshot: document.querySelector('input[name="edit_snapshot"]')?.value || '',
                                csrf_token: document.querySelector('input[name="csrf_token"]')?.value || ''
                            })
                        });

                        const result = await response.json();

                        if (result.success) {
                            document.querySelector('input[name="edit_snapshot"]').value = result.edit_snapshot;
                            targetImgElement.remove();
                        } else {
                            alert('Failed to remove image: ' + (result.error || 'Unknown error'));
                        }
                    } catch (err) {
                        alert('Error communicating with server');
                    }
                } else {
                    // For new products or fallback, just remove from DOM
                    const formField = targetImgElement.querySelector('.existing-image-input');
                    if (formField) formField.remove();
                    targetImgElement.remove();
                }

                targetImgElement = null;
            }
            imgRemovalDialog.hide();
        });

        // Multi-file accumulation system for new uploads
        const uploadField = document.getElementById('additionalImagesInput');
        const previewZone = document.getElementById('imagePreviewContainer');

        if (uploadField && previewZone) {
            let gatheredFiles = [];

            uploadField.addEventListener('change', (evt) => {
                const newBatch = Array.from(evt.target.files);

                // Accumulate instead of replace
                gatheredFiles.push(...newBatch);
                refreshInputField(); // Update the actual input with accumulated files
                renderPreviews();
                previewZone.style.display = gatheredFiles.length > 0 ? 'flex' : 'none';
            });

            function renderPreviews() {
                previewZone.innerHTML = '';

                gatheredFiles.forEach((fileObj, position) => {
                    const loader = new FileReader();

                    loader.onload = (readEvt) => {
                        const box = document.createElement('div');
                        box.className = 'position-relative image-hover-container';
                        box.style.cssText = 'width: 80px; height: 80px;';

                        const thumbnail = document.createElement('img');
                        thumbnail.src = readEvt.target.result;
                        thumbnail.alt = fileObj.name;
                        thumbnail.style.cssText = 'width: 100%; height: 100%; object-fit: cover;';
                        thumbnail.className = 'border rounded';

                        const removeIcon = document.createElement('button');
                        removeIcon.type = 'button';
                        removeIcon.className = 'btn btn-danger btn-sm position-absolute top-0 end-0 m-1';
                        removeIcon.style.cssText = 'display: none; padding: 0.25rem 0.4rem; z-index: 10;';
                        removeIcon.innerHTML = '<i class="fas fa-trash-alt" style="font-size: 0.75rem;"></i>';
                        removeIcon.dataset.pos = position;

                        box.addEventListener('mouseenter', () => removeIcon.style.display = 'block');
                        box.addEventListener('mouseleave', () => removeIcon.style.display = 'none');

                        removeIcon.addEventListener('click', function() {
                            const idx = parseInt(this.dataset.pos);
                            gatheredFiles.splice(idx, 1);
                            refreshInputField();
                            renderPreviews();

                            if (gatheredFiles.length === 0) {
                                previewZone.style.display = 'none';
                            }
                        });

                        box.appendChild(thumbnail);
                        box.appendChild(removeIcon);
                        previewZone.appendChild(box);
                    };

                    loader.readAsDataURL(fileObj);
                });
            }

            function refreshInputField() {
                const transfer = new DataTransfer();
                gatheredFiles.forEach(f => transfer.items.add(f));
                uploadField.files = transfer.files;
            }
        }
    
}
initProducts();
document.addEventListener('admin:updated', initProducts);
</script>
</body>
</html>

