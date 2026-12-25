<?php
/**
 * Product Validation API
 * Checks if a product exists and is active
 */

require_once __DIR__ . '/../includes/security.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    fas_security_guard('product_check', false, false);
}

header('Content-Type: application/json');
header('Cache-Control: private, no-store');

require_once __DIR__ . '/../src/config/Database.php';
require_once __DIR__ . '/../src/models/Product.php';
require_once __DIR__ . '/../includes/sale-helper.php';

use FAS\Config\Database;
use FAS\Models\Product;

// Only accept GET requests
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// Get product ID from query string
$productId = $_GET['id'] ?? null;

if (!$productId) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing product ID']);
    exit;
}

try {
    $db = Database::getInstance()->getConnection();
    $productModel = new Product($db);
    
    // Check if product exists (including inactive products)
    $product = $productModel->getById($productId, true);
    
    if (!$product) {
        echo json_encode([
            'exists' => false,
            'active' => false
        ]);
        exit;
    }
    
    $active = (bool)$product['is_active'] && (bool)$product['show_on_website'] && (int)$product['quantity'] > 0;
    try {
        $price = getProductEffectivePrice($product);
    } catch (\RuntimeException $error) {
        // The explicit website-override branch validates before returning.
        // A known unavailable price is not a transport failure or sold-out stock.
        if (!isset($product['website_override_cents'])) {
            throw $error;
        }
        echo json_encode([
            'exists' => true,
            'active' => $active,
            'unit_price_cents' => null,
            'price_available' => false
        ]);
        exit;
    }
    echo json_encode([
        'exists' => true,
        'active' => $active,
        'unit_price_cents' => (int)round($price['effective_price'] * 100)
    ]);
    
} catch (Exception $e) {
    error_log('Product check API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Internal server error']);
}
