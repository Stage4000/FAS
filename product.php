<?php
require_once __DIR__ . '/src/config/Database.php';
require_once __DIR__ . '/src/models/Product.php';
require_once __DIR__ . '/src/utils/ProductAltText.php';
require_once __DIR__ . '/src/utils/ProductListingImage.php';
require_once __DIR__ . '/src/utils/Seo.php';
require_once __DIR__ . '/src/utils/ProductContent.php';
require_once __DIR__ . '/src/utils/ShippingRules.php';
require_once __DIR__ . '/includes/ebay-seller-rating.php';
require_once __DIR__ . '/includes/sale-helper.php';
require_once __DIR__ . '/includes/product-merchandising.php';
require_once __DIR__ . '/includes/storefront-access.php';
require_once __DIR__ . '/includes/storefront-not-found.php';
require_once __DIR__ . '/src/translation/ListingTranslation.php';
require_once __DIR__ . '/src/translation/ListingProvenance.php';

use FAS\Config\Database;
use FAS\Models\Product;
use FAS\Utils\ProductAltText;
use FAS\Utils\Seo;
use FAS\Utils\ShippingRules;

// Get product ID
$productId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

if (!$productId) {
    fasStorefrontNotFound();
}

// Initialize database and product model
$db = Database::getInstance()->getConnection();
$productModel = new Product($db);
$sellerRating = fasGetCachedSellerRating();

// Get product from database
$product = $productModel->getById($productId);

if (!$product) {
    fasStorefrontNotFound();
}

if ((int)($product['show_on_website'] ?? 0) !== 1) {
    if (!fasCanViewHiddenProducts()) {
        fasStorefrontNotFound();
    }
    $robotsMeta = 'noindex, nofollow';
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: private, no-store');
}
$productInStock = (int)($product['quantity'] ?? 0) > 0;
$translationEditorialReadSucceeded = false;
try {
    $product = \FAS\Utils\ProductContent::applyPublished($db, [$product], true)[0];
    $translationEditorialReadSucceeded = true;
} catch (Throwable $e) {
    error_log('Product editorial content unavailable: '.$e->getMessage());
    http_response_code(503);
    header('Retry-After: 60');
    exit('This product is temporarily unavailable. Please try again shortly.');
}

// Display-only values; keep the imported product array and provenance untouched.
$displayIdentifiers = \FAS\Utils\ProductIdentifierOutput::forProduct($product, (string)($product['manufacturer'] ?? ''), (string)($product['model'] ?? ''));
$productReturnPolicy = \FAS\Utils\ReviewedProductFacts::returnPolicy($product);

$productFreeShipping = ShippingRules::productQualifiesForFreeShipping($product);
$relatedProducts = fasRelatedMerchandisingProducts($db, $productModel, $product, 3);

// Read only actual string references from the stored gallery list.
$images = \FAS\Utils\ProductListingImage::sourceGallery($product);

// Normalize image paths to ensure they start with / for local images
function normalizeImagePath($path) {
    if (empty($path)) {
        return $path;
    }
    if (is_string($path)) {
        $path = trim($path);
        if ($path === '') return '';
    }
    // If it's an external URL, return as-is
    if (preg_match('#^https?://#i', $path)) {
        return $path;
    }
    // If it's a local path without leading /, add it
    if (strpos($path, '/') !== 0) {
        return '/' . $path;
    }
    return $path;
}

// Normalize all image paths
$images = array_map('normalizeImagePath', $images);
$productImageAltText = ProductAltText::forProductImage($product);

// Use main image or first from images array
$mainImage = normalizeImagePath(\FAS\Utils\ProductListingImage::sourcePrimary($product));
if (empty($mainImage) && !empty($images)) {
    $mainImage = $images[0];
}

// If we have a main image but it's not in the images array, add it
if ($mainImage && !in_array($mainImage, $images)) {
    array_unshift($images, $mainImage);
}

// Select the displayed hero, not the first stored photo; duplicate URLs select once.
$activeImageIndex = array_search($mainImage, $images, true);

// Structured data uses supplied photos, before the display-only fallback.
$schemaImages = $images;

// Fallback to default if no images
if (empty($mainImage)) {
    $mainImage = '/gallery/default.jpg';
}

// Set meta tags for social media sharing
$pageTitle = htmlspecialchars($product['name']);

// Create a description from product details
$descriptionParts = [];
if (!empty($product['description'])) {
    // Truncate description to ~150 characters for meta description
    $desc = strip_tags($product['description']);
    $originalLength = strlen($desc);
    $desc = substr($desc, 0, 150);
    if ($originalLength > 150) {
        $desc .= '...';
    }
    $descriptionParts[] = $desc;
} else {
    $descriptionParts[] = $product['name'];
}

// Compute effective price (applies site-wide sale or individual sale_price)
$priceInfo = fasProductDisplayPrice($product);
$priceAvailable = $priceInfo !== null;
$productPurchasable = $productInStock && $priceAvailable;

// Never publish a fallback price when the stored website price is unavailable.
if ($priceAvailable) {
    $descriptionParts[] = 'Price: $' . number_format($priceInfo['effective_price'], 2);
}

// Add condition if available
if (!empty($product['condition_name'])) {
    $descriptionParts[] = 'Condition: ' . $product['condition_name'];
}

$pageDescription = htmlspecialchars(implode(' | ', $descriptionParts));

// Set Open Graph image - convert to absolute URL if it's a local path
$ogImage = $mainImage;
if (strpos($ogImage, 'http://') !== 0 && strpos($ogImage, 'https://') !== 0) {
    // Use SERVER_NAME instead of HTTP_HOST to prevent host header injection
    $host = $_SERVER['SERVER_NAME'] ?? 'flipandstrip.com';
    $ogImage = 'https://' . $host . $ogImage;
}

// Set OG type to product
$ogType = 'product';

// Include header with the meta tags
$productName = Seo::cleanText($product['name'] ?? 'Product');
$storefrontDescription = $product['storefront_description'] ?? Seo::sourceStorefrontDescription($product);
$productDescription = Seo::cleanText($storefrontDescription !== '' ? $storefrontDescription : $productName);
$productCategoryPath = $productModel->getEbayStoreCategoryPath($product);

$canonicalUrl = Seo::productUrl($product);
$canonicalPath = parse_url($canonicalUrl, PHP_URL_PATH) ?: '';
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($requestPath !== $canonicalPath && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) && !headers_sent()) {
    header('Location: ' . $canonicalUrl, true, 301);
    exit;
}

$metaDetails = [];
if (!empty($product['condition_name'])) {
    $metaDetails[] = Seo::cleanText($product['condition_name']);
}
if (!empty($displayIdentifiers['brand'])) {
    $metaDetails[] = Seo::cleanText($displayIdentifiers['brand']);
}
if ($productCategoryPath) {
    $metaDetails[] = Seo::cleanText($productCategoryPath);
}

$pageTitle = $productName;
$seoProductDescription = Seo::cleanProductSeoDescription($productDescription);
if ($seoProductDescription === '') {
    $seoProductDescription = $productName;
}
$metaTitle = Seo::metaTitle(!empty($product['seo_title']) ? $product['seo_title'] : $productName . ' | Flip and Strip');
$metaDescription = !empty($product['seo_description'])
    ? Seo::metaDescription($product['seo_description'])
    : (isset($product['storefront_description'])
        ? Seo::metaDescription($productDescription)
        : Seo::productMetaDescription($productName, $productDescription, $priceAvailable ? (float) $priceInfo['effective_price'] : null, $metaDetails));
$ogTitle = $metaTitle;
$ogDescription = $metaDescription;
$ogImage = Seo::absoluteUrl(preg_replace_callback('#^https?:#i', static fn($m) => strtolower($m[0]), $mainImage));
$structuredData = [
    Seo::breadcrumbSchema([
        ['name' => 'Home', 'url' => '/'],
        ['name' => 'Products', 'url' => '/products'],
        ['name' => $productName, 'url' => $canonicalUrl],
    ]),
    Seo::productSchema($product, $schemaImages, $priceInfo, $canonicalUrl, $seoProductDescription, $productCategoryPath),
];

// Public listing translation is display-only, after the canonical redirect and
// visibility checks. Never pass unpublished products or account/session data.
$translationSettings = (int)($product['show_on_website'] ?? 0) === 1
    ? \FAS\Translation\TranslationSettings::storefront()
    : \FAS\Translation\TranslationSettings::defaults();
$translationAvailable = \FAS\Translation\TranslationSettings::enabled($translationSettings)
    && \FAS\Translation\ListingProvenance::eligible($db,$product,$translationEditorialReadSucceeded);
$translationProvider = $translationAvailable ? $translationSettings['provider'] : '';
$requestedTranslationLanguage = 'en';
$selectedTranslationLanguage = 'en';
$translatedListing = null;
$translatedContentLanguage = '';
if ($translationAvailable) {
    $requestedTranslationLanguage = \FAS\Translation\TranslationLanguage::choose($translationSettings,$_GET,$_SERVER);
    $selectedTranslationLanguage = \FAS\Translation\TranslationLanguage::suggest($translationSettings,$_GET,$_SERVER);
    header('Cache-Control: private, no-store');
    if ($translationSettings['auto_detect']) header('Vary: Accept-Language',false);
    // Keep English canonical metadata and schema. Translated variants are
    // convenience views, not independently indexed or treated as new products.
    if ($requestedTranslationLanguage !== 'en') {
        $robotsMeta = 'noindex, follow';
        header('X-Robots-Tag: noindex, follow');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $translatedListing = (new \FAS\Translation\ListingTranslation())->listing(
                $translationSettings,$requestedTranslationLanguage,(string)$product['name'],(string)$storefrontDescription);
            if ($translatedListing !== null) $translatedContentLanguage = $requestedTranslationLanguage.'-x-mtfrom-en';
        }
    }
}
unset($translationSettings);

require_once __DIR__ . '/includes/header.php';
?>

<div class="container my-5">
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="/">Home</a></li>
            <li class="breadcrumb-item"><a href="/products">Products</a></li>
            <li class="breadcrumb-item active"><?php echo htmlspecialchars($product['name']); ?></li>
        </ol>
    </nav>
    <div class="product-layout">
        <section class="product-overview" aria-label="Product overview">
            <?php if ($translationAvailable): require __DIR__ . '/includes/product-translation.php'; endif; ?>
            <?php if ($translatedListing!==null): ?>
                <h1 class="mb-3" lang="<?= htmlspecialchars($translatedContentLanguage,ENT_QUOTES,'UTF-8') ?>"><?= htmlspecialchars($translatedListing['title'],ENT_QUOTES,'UTF-8') ?></h1>
                <?php if ($translationProvider==='google') require __DIR__ . '/includes/google-translation-attribution.php'; ?>
            <?php else: ?>
                <h1 class="mb-3"><?php echo htmlspecialchars($product['name']); ?></h1>
            <?php endif; ?>

            <div class="mb-2">
                <?php if (!empty($priceInfo['on_sale'])): ?>
                    <span class="badge bg-danger me-2"><?php echo htmlspecialchars($priceInfo['sale_label']); ?></span>
                <?php endif; ?>
                        <span class="badge <?= $productInStock ? 'bg-success' : 'bg-secondary' ?> me-2"><?= $productInStock ? 'In Stock' : 'Out of stock' ?></span>
                        <?php if (!empty($product['condition_name'])): ?>
                            <span class="badge bg-secondary"><?php echo htmlspecialchars($product['condition_name']); ?></span>
                        <?php endif; ?>
                        <?php if ($priceAvailable && $productFreeShipping): ?>
                            <span class="badge bg-success ms-2"><i class="fas fa-truck-fast me-1"></i>Free shipping · Lower 48 + DC</span>
                        <?php endif; ?>
                    </div>

            <div class="mb-4">
                <?php if (!$priceAvailable): ?>
                    <span class="product-price h2 fw-bold">Price unavailable</span>
                <?php elseif ($priceInfo['on_sale']): ?>
                    <span class="product-price display-4 fw-bold text-danger">$<?php echo number_format($priceInfo['effective_price'], 2); ?></span>
                    <small class="text-muted text-decoration-line-through ms-2 fs-5">$<?php echo number_format($priceInfo['original_price'], 2); ?></small>
                <?php else: ?>
                    <span class="product-price display-4 fw-bold text-danger">$<?php echo number_format($priceInfo['effective_price'], 2); ?></span>
                <?php endif; ?>
            </div>

                    <div class="mb-4">
                        <strong>SKU:</strong> <?php echo htmlspecialchars($product['sku']); ?>
                    </div>

                    <?php if ($priceAvailable && $productFreeShipping): ?>
                        <div class="alert alert-success border-0 shadow-sm small mb-4">
                            <i class="fas fa-truck-fast me-2"></i>
                            This item qualifies for free shipping to eligible addresses in the 48 contiguous states and Washington, DC. Enter your address at checkout to see the $0 option.
                        </div>
                    <?php endif; ?>

        </section>
        <section class="product-gallery" aria-label="Product photos">
            <div class="card border-0 shadow-sm">
                <div class="card-body p-0">
                    <?php
                    // Check if image is external or local
                    $isExternal = (bool)preg_match('#^https?://#i', $mainImage);
                    $hasMainImage = !empty($mainImage) && (
                        $isExternal ||
                        file_exists(__DIR__ . $mainImage)
                    );
                    ?>
                    <?php if ($hasMainImage): ?>
                            <a id="product-image-original" href="<?php echo htmlspecialchars($mainImage); ?>" target="_blank" rel="noopener" aria-label="Open full-size product photo">
                            <img <?php echo \FAS\Utils\ResponsiveImage::attributes($mainImage, '(min-width: 1400px) 636px, (min-width: 992px) 50vw, 100vw', 0, null, (string)($product['id'] ?? '')); ?>
                                 class="img-fluid product-detail-img w-100"
                                 id="main-product-image"
                                 alt="<?php echo htmlspecialchars($productImageAltText); ?>"
                                 loading="eager"
                                 fetchpriority="high"
                                 decoding="async"
                                 >
                            </a>
                    <?php else: ?>
                        <div class="bg-light p-5 text-center">
                            <i class="bi bi-image display-1 text-muted"></i>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Thumbnail Gallery -->
            <?php if (!empty($images) && count($images) > 1): ?>
                <div class="product-thumbnails mt-3 d-flex gap-2 p-2" aria-label="Choose a product photo">
                    <?php foreach ($images as $index => $image): ?>
                        <?php
                        // Check if image is external or local
                        $isExternal = (bool)preg_match('#^https?://#i', $image);
                        $hasImage = !empty($image) && (
                            $isExternal ||
                            file_exists(__DIR__ . $image)
                        );
                        ?>
                        <?php if ($hasImage): ?>
                            <button type="button" class="product-thumbnail <?= $index === $activeImageIndex ? 'active' : '' ?>"
                                aria-label="View product photo <?= $index + 1 ?>" aria-pressed="<?= $index === $activeImageIndex ? 'true' : 'false' ?>"
                                data-image-attributes="<?= htmlspecialchars(\FAS\Utils\ResponsiveImage::attributes($image, '(min-width: 1400px) 636px, (min-width: 992px) 50vw, 100vw', 0, null, (string)($product['id'] ?? '')), ENT_QUOTES, 'UTF-8') ?>"
                                data-full="<?= htmlspecialchars($image, ENT_QUOTES, 'UTF-8') ?>">
                                <img <?= \FAS\Utils\ResponsiveImage::attributes($image, '80px', 320, null, (string)($product['id'] ?? '')) ?>
                                     alt="<?= htmlspecialchars(ProductAltText::forProductImage($product, $index)); ?>"
                                     loading="lazy" decoding="async">
                            </button>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

        </section>
        <section class="product-purchase-column" aria-label="Purchase options">
            <div class="mb-4">
                <?php if (!$productInStock): ?>
                    <p class="alert alert-secondary" role="status"><strong>Out of stock.</strong> This listing is available for reference. <a href="/products" class="alert-link">Browse current inventory</a> for another part.</p>
                <?php endif; ?>
                <?php if (!$priceAvailable): ?>
                    <p class="alert alert-warning" role="status">This item’s price is temporarily unavailable. You can review the listing or <a href="/products" class="alert-link">browse current inventory</a>.</p>
                <?php endif; ?>
                <label for="quantity-input" class="form-label fw-bold">Quantity:</label>
                <div class="input-group quantity-selector">
                    <button class="btn btn-outline-danger quantity-btn" type="button" id="decrease-qty" aria-label="Decrease quantity" <?php echo $productPurchasable ? '' : 'disabled'; ?>>-</button>
                    <input type="number" class="form-control text-center quantity-input" value="1" min="1" max="<?php echo max(1, (int)($product['quantity'] ?? 0)); ?>" id="quantity-input" <?php echo $productPurchasable ? '' : 'disabled'; ?>>
                    <button class="btn btn-outline-danger quantity-btn" type="button" id="increase-qty" aria-label="Increase quantity" <?php echo $productPurchasable ? '' : 'disabled'; ?>>+</button>
                </div>
            </div>

                        <div class="d-grid gap-2 mb-4 product-action-stack">
                             <?php if (!$priceAvailable): ?>
                                 <button type="button" class="btn btn-outline-danger btn-lg product-detail-add-to-cart" disabled><i class="bi bi-cart-plus"></i> Add to Cart</button>
                                 <button type="button" class="btn btn-danger btn-lg product-buy-now" disabled><i class="fas fa-bolt"></i> Buy Now</button>
                             <?php else: ?>
                            <button class="btn btn-outline-danger btn-lg add-to-cart product-detail-add-to-cart"
                        <?php echo $productPurchasable ? '' : 'disabled'; ?>
                        data-id="<?php echo $product['id']; ?>"
                        data-name="<?php echo htmlspecialchars($product['name']); ?>"
                        data-price="<?php echo $priceInfo['effective_price']; ?>"
                        data-image="<?php echo htmlspecialchars($mainImage); ?>"
                        data-image-alt="<?php echo htmlspecialchars($productImageAltText); ?>"
                                data-sku="<?php echo htmlspecialchars($product['sku']); ?>"
data-category="<?php echo htmlspecialchars($product['ebay_store_cat3_name'] ?? $product['ebay_store_cat2_name'] ?? $product['ebay_store_cat1_name'] ?? $product['category'] ?? ''); ?>"
data-manufacturer="<?php echo htmlspecialchars($displayIdentifiers['brand'] ?? ''); ?>"
data-source="<?php echo htmlspecialchars($product['source'] ?? ''); ?>"
data-condition="<?php echo htmlspecialchars($product['condition_name'] ?? ''); ?>"
data-weight="<?php echo !empty($product['weight']) ? floatval($product['weight']) : 1.0; ?>"
                        data-length="<?php echo !empty($product['length']) ? floatval($product['length']) : 10.0; ?>"
                        data-width="<?php echo !empty($product['width']) ? floatval($product['width']) : 10.0; ?>"
                        data-height="<?php echo !empty($product['height']) ? floatval($product['height']) : 10.0; ?>"
                        data-free-shipping="<?php echo $productFreeShipping ? '1' : '0'; ?>"
                        data-stock="<?php echo max(0, (int)($product['quantity'] ?? 0)); ?>">
                    <i class="bi bi-cart-plus"></i> Add to Cart
                </button>
                            <button type="button" class="btn btn-danger btn-lg product-buy-now" data-buy-now-source=".product-detail-add-to-cart" <?php echo $productPurchasable ? '' : 'disabled'; ?>>
                    <i class="fas fa-bolt"></i> Buy Now
                </button>
                            <?php if ($productInStock): ?>
                                <small class="text-muted text-center">Buy Now skips the cart and keeps any existing cart items unchanged. Shipping is confirmed before PayPal opens.</small>
                            <?php endif; ?>
                             <?php endif; ?>
                <a href="/cart" class="btn btn-dark btn-lg">
                    <i class="bi bi-cart3"></i> View Cart
                </a>
                <button class="btn btn-secondary btn-lg" id="share-button" aria-label="Share product link">
                    <i class="fas fa-share-alt"></i> Share
                </button>
            </div>
            <?php if ($priceAvailable): ?>

            <div class="card border-0 shadow-sm mb-4 shipping-estimator-card">
                <div class="card-body">
                    <div class="d-flex align-items-start gap-3 mb-3">
                        <div class="text-danger fs-4">
                            <i class="fas fa-truck-fast"></i>
                        </div>
                        <div>
                            <h2 class="h6 fw-bold mb-1">Estimate Shipping Before Checkout</h2>
                            <p class="small text-muted mb-0">Enter your city, state, and ZIP to estimate shipping and check whether your address qualifies for free shipping.</p>
                        </div>
                    </div>
                        <form class="row g-2" data-shipping-estimator data-address-autofill data-estimate-mode="product" data-product-source=".product-detail-add-to-cart" data-quantity-source="#quantity-input" data-result-target="#product-shipping-estimate-result">
                        <div class="col-12">
                            <label class="form-label small fw-semibold" for="product-estimate-city">City</label>
                            <input type="text" class="form-control form-control-sm" id="product-estimate-city" name="city" placeholder="Portland" autocomplete="address-level2">
                        </div>
                        <div class="col-5">
                            <label class="form-label small fw-semibold" for="product-estimate-state">State</label>
                            <select class="form-select form-select-sm" name="state" id="product-estimate-state" autocomplete="address-level1" required>
                                <?php require __DIR__ . '/includes/us-state-options.php'; ?>
                            </select>
                        </div>
                        <div class="col-7">
                            <label class="form-label small fw-semibold" for="product-estimate-zip">ZIP Code</label>
                            <input type="text" class="form-control form-control-sm" id="product-estimate-zip" name="zip" inputmode="numeric" placeholder="97035" autocomplete="postal-code">
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn btn-outline-danger btn-sm w-100">
                                <i class="fas fa-calculator me-1"></i>Estimate Shipping
                            </button>
                        </div>
                    </form>
                    <div id="product-shipping-estimate-result" class="mt-3" role="status" aria-live="polite"></div>
                </div>
            </div>

            <?php endif; ?>
                <?php if (!empty($product['reviewed_facts'])): ?>
                <div class="card border-0 shadow-sm mb-4" data-theme-card id="reviewed-listing-facts">
                    <div class="card-body">
                        <?php $facts = $product['reviewed_facts']; ?>
                        <?php if (!empty($facts['verified_fitment'])): ?>
                            <h2 class="h6 mb-2">Verified fitment</h2>
                            <p class="small mb-2"><?= nl2br(htmlspecialchars($facts['verified_fitment'], ENT_QUOTES, 'UTF-8')) ?></p>
                            <p class="small text-muted mb-3">Based on reviewed evidence for this item. Check your exact vehicle model, year and part reference before ordering.</p>
                        <?php endif; ?>
                        <?php if (!empty($facts['included_components']) || !empty($facts['missing_components']) || !empty($facts['visible_damage'])): ?>
                            <h2 class="h6 mb-2">Reviewed item notes</h2>
                            <dl class="small mb-0">
                                <?php foreach (['included_components'=>'Included components','missing_components'=>'Missing components','visible_damage'=>'Damage / observed condition'] as $field=>$label): ?>
                                    <?php if (!empty($facts[$field])): ?>
                                        <dt><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></dt>
                                        <dd><?= nl2br(htmlspecialchars($facts[$field], ENT_QUOTES, 'UTF-8')) ?></dd>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </dl>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
                <div class="card border-0 shadow-sm mb-4" data-theme-card>
                    <div class="card-body">
                        <h2 class="h6 mb-3"><i class="fas fa-shield-alt text-danger me-2"></i>Buy With Confidence</h2>
                        <div class="row g-3 small">
                            <div class="col-sm-6">
                                <div class="fw-semibold">Actual Item Photographed</div>
                                <div class="text-muted">Photos represent the part you are reviewing.</div>
                            </div>
                            <div class="col-sm-6">
                                <div class="fw-semibold">Condition as Listed</div>
                                <div class="text-muted">Review this item's condition, photos, and description before ordering.</div>
                            </div>
                            <div class="col-sm-6">
                                <div class="fw-semibold">Secure Payment</div>
                                <div class="text-muted">Checkout runs through PayPal for buyer protection.</div>
                            </div>
                        <div class="col-sm-6">
                            <div class="fw-semibold">Shipping Support</div>
                            <div class="text-muted">Rates are calculated at checkout before payment.</div>
                            <a href="/contact#shipping-returns" class="d-inline-block mt-1">Shipping and return help</a>
                        </div>
                        <div class="col-sm-6">
                            <?php if ($productReturnPolicy === 'final_sale'): ?>
                            <div class="fw-semibold">Final Sale</div>
                            <div class="text-muted">Returns are not accepted for this item.</div>
                            <?php elseif ($productReturnPolicy === 'review_required'): ?>
                            <div class="fw-semibold">Return Policy</div>
                            <div class="text-muted">Contact us to confirm this item's return terms before ordering.</div>
                            <?php else: ?>
                            <div class="fw-semibold">30-Day Return Policy</div>
                            <div class="text-muted">Eligible orders may be returned within 30 days.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                        <?php if (!empty($displayIdentifiers['brand']) || !empty($displayIdentifiers['mpn']) || !empty($product['sku']) || !empty($productCategoryPath)): ?>
                            <div class="alert alert-warning py-2 px-3 mt-3 mb-0 small">
                                <i class="fas fa-wrench me-1"></i>
                                The source model / part number does not confirm vehicle compatibility. Check the complete item notes, photos and manufacturer reference before purchase. Contact us if you need help matching this part.
                            </div>
                        <?php endif; ?>
                        <?php if ($productInStock && (int)($product['show_on_website'] ?? 0) === 1): ?>
                            <a class="btn btn-outline-secondary mt-3 w-100" href="/contact?part=<?php echo (int)$product['id']; ?>">Ask about this part</a>
                        <?php endif; ?>
                    </div>
                </div>

                <?php echo fasRenderSellerRatingBlock($sellerRating, 'product'); ?>

        </section>
        <section class="product-details" aria-label="Product details">
                    <div class="card border-0 mb-4" data-theme-card>
                <div class="card-body">
                    <h2 class="h6 mb-3">Part Facts</h2>
                    <table class="table table-sm table-borderless mb-0" data-theme-table>
                        <?php
                        // Display eBay store category hierarchy if available
                        $ebayCategory = $productModel->getEbayStoreCategoryPath($product);
                        if (!empty($ebayCategory)):
                        ?>
                        <tr>
                            <td class="text-muted" style="white-space: nowrap;">Category:</td>
                            <td style="word-break: break-word;"><?php echo htmlspecialchars($ebayCategory); ?></td>
                        </tr>
                        <?php endif; ?>
                        <?php if (!empty($displayIdentifiers['brand'])): ?>
                        <tr>
                            <td class="text-muted" style="white-space: nowrap;">Manufacturer:</td>
                            <td style="word-break: break-word;"><?php echo htmlspecialchars($displayIdentifiers['brand']); ?></td>
                        </tr>
                        <?php endif; ?>
                        <?php if (!empty($displayIdentifiers['mpn'])): ?>
                        <tr>
                            <td class="text-muted" style="white-space: nowrap;">Model / part number:</td>
                            <td style="word-break: break-word;"><?php echo htmlspecialchars($displayIdentifiers['mpn']); ?></td>
                        </tr>
                        <?php endif; ?>
                        <?php if (!empty($product['condition_name'])): ?>
                        <tr>
                            <td class="text-muted" style="white-space: nowrap;">Condition:</td>
                            <td style="word-break: break-word;"><?php echo htmlspecialchars($product['condition_name']); ?></td>
                        </tr>
                        <?php endif; ?>
                        <?php if (!empty($product['weight'])): ?>
                        <tr>
                            <td class="text-muted" style="white-space: nowrap;">Weight:</td>
                            <td style="word-break: break-word;"><?php echo number_format($product['weight'], 2); ?> lbs</td>
                        </tr>
                        <?php endif; ?>
                    </table>
                </div>
            </div>


            <!-- Product Details / Listing Notes -->
            <div class="card border-0 shadow-sm mb-4" data-theme-card>
                <div class="card-body p-4">
                    <h2 class="h3 mb-2">Product Details &amp; Notes</h2>
                    <p class="text-muted small mb-4">Review the part facts, condition, photos and details before ordering. Contact us if you need help confirming fitment.</p>
                    <?php
                    // Description should already be sanitized on import (HTML stripped, br tags converted to newlines)
                    // Display as plain text with proper escaping and preserve line breaks
                    $description = $storefrontDescription;
                    if ($translatedListing !== null && $translatedListing['notes'] !== '') {
                        echo '<p lang="'.htmlspecialchars($translatedContentLanguage,ENT_QUOTES,'UTF-8').'">'.nl2br(htmlspecialchars($translatedListing['notes'],ENT_QUOTES,'UTF-8')).'</p>';
                        if ($translationProvider==='google') require __DIR__ . '/includes/google-translation-attribution.php';
                    } elseif (!empty($description)) {
                        echo '<p>' . nl2br(htmlspecialchars($description)) . '</p>';
                    } else {
                        echo '<p class="text-muted">No description available.</p>';
                    }
                    ?>
                </div>
            </div>
        </section>
    </div>
</div>

<?php if (!empty($relatedProducts)): ?>
<section class="mt-5 px-3 px-md-4 px-xl-5">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end gap-2 mb-4">
            <div>
                <p class="text-danger text-uppercase fw-semibold small mb-1">Related Inventory</p>
                <h2 class="h3 mb-0">Other available parts</h2>
                <p class="small text-muted mb-0 mt-2">Suggestions use listed identifiers or catalog categories when available, not confirmed vehicle fitment.</p>
            </div>
            <a href="/products" class="btn btn-outline-danger">Browse All Parts</a>
        </div>
        <div class="row g-4">
            <?php foreach ($relatedProducts as $index => $relatedProduct): ?>
            <?php echo fasProductCard($relatedProduct, 'col-lg-4 col-md-6 col-sm-12', min($index * 75, 300)); ?>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($priceAvailable): ?>
<script>
window.FAS_PRODUCT_DATA = {
    product_id: <?php echo json_encode((string) $product['id']); ?>,
    product_name: <?php echo json_encode((string) $product['name']); ?>,
    product_sku: <?php echo json_encode((string) ($product['sku'] ?? '')); ?>,
    category: <?php echo json_encode((string) ($product['ebay_store_cat3_name'] ?? $product['ebay_store_cat2_name'] ?? $product['ebay_store_cat1_name'] ?? $product['category'] ?? '')); ?>,
    manufacturer: <?php echo json_encode((string) ($displayIdentifiers['brand'] ?? '')); ?>,
    product_source: <?php echo json_encode((string) ($product['source'] ?? '')); ?>,
    product_price: <?php echo json_encode((float) $priceInfo['effective_price']); ?>,
    event_value: <?php echo json_encode((float) $priceInfo['effective_price']); ?>
};
</script>
<?php endif; ?>

<script>
const productThumbnails = document.querySelector('.product-thumbnails');
productThumbnails?.addEventListener('focusin', (event) => {
    if (event.target.matches('.product-thumbnail:focus-visible')) {
        event.target.scrollIntoView({ block: 'nearest', inline: 'center', behavior: 'instant' });
    }
});

// Quantity controls
document.getElementById('decrease-qty').addEventListener('click', function() {
    const input = document.getElementById('quantity-input');
    const currentValue = parseInt(input.value);
    if (currentValue > 1) {
        input.value = currentValue - 1;
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }
});

document.getElementById('increase-qty').addEventListener('click', function() {
    const input = document.getElementById('quantity-input');
    const currentValue = parseInt(input.value) || 1;
    const maxValue = parseInt(input.getAttribute('max')) || 999;
    if (currentValue < maxValue) {
        input.value = currentValue + 1;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        // Remove tooltip if it exists
        const tooltip = bootstrap.Tooltip.getInstance(this);
        if (tooltip) {
            tooltip.dispose();
        }
    } else {
        // Show tooltip when max is reached
        if (!this.hasAttribute('data-bs-toggle')) {
            this.setAttribute('data-bs-toggle', 'tooltip');
            this.setAttribute('data-bs-placement', 'top');
            this.setAttribute('title', 'Maximum available quantity reached');
            const tooltip = new bootstrap.Tooltip(this);
            tooltip.show();

            // Hide and remove tooltip after 3 seconds
            setTimeout(() => {
                tooltip.hide();
                setTimeout(() => {
                    tooltip.dispose();
                    this.removeAttribute('data-bs-toggle');
                    this.removeAttribute('data-bs-placement');
                    this.removeAttribute('title');
                }, 300);
            }, 3000);
        }
    }
});

// Product purchase actions
function getProductDataFromButton(button) {
    return {
        id: button.dataset.id,
        name: button.dataset.name,
        price: parseFloat(button.dataset.price),
        image: button.dataset.image,
        image_alt: button.dataset.imageAlt || button.dataset.name,
        sku: button.dataset.sku,
        category: button.dataset.category || '',
        manufacturer: button.dataset.manufacturer || '',
        source: button.dataset.source || '',
        weight: parseFloat(button.dataset.weight) || 1.0,
        length: parseFloat(button.dataset.length) || 10.0,
        width: parseFloat(button.dataset.width) || 10.0,
        height: parseFloat(button.dataset.height) || 10.0,
        free_shipping: button.dataset.freeShipping === '1',
        stock: Math.max(0, parseInt(button.dataset.stock, 10) || 0)
    };
}

function getSelectedQuantity(stockLimit) {
    const quantityInput = document.getElementById('quantity-input');
    const requestedQuantity = Math.max(1, parseInt(quantityInput ? quantityInput.value : 1, 10) || 1);
    return Math.min(requestedQuantity, stockLimit);
}

const addToCartButton = document.querySelector('.product-detail-add-to-cart');
if (addToCartButton) {
    addToCartButton.addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();

        if (this.disabled || !this.hasAttribute('data-price')) return;
        const productData = getProductDataFromButton(this);
        if (productData.stock <= 0 || !Number.isFinite(productData.price)) return;
        const quantity = getSelectedQuantity(productData.stock);

        for (let i = 0; i < quantity; i++) {
            window.cart.addItem(productData);
        }

        if (window.animateAddToCart) {
            window.animateAddToCart(this);
        }
    });
}

const buyNowButton = document.querySelector('.product-buy-now');
if (buyNowButton) {
    buyNowButton.addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();

        if (this.disabled) return;
        const sourceSelector = this.dataset.buyNowSource || '.product-detail-add-to-cart';
        const sourceButton = document.querySelector(sourceSelector);
        if (!sourceButton) {
            showNotification('Unable to start checkout. Please try adding the item to your cart.', 'danger');
            return;
        }

        if (sourceButton.disabled || !sourceButton.hasAttribute('data-price')) return;
        const productData = getProductDataFromButton(sourceButton);
        if (productData.stock <= 0 || !Number.isFinite(productData.price)) return;
        const quantity = getSelectedQuantity(productData.stock);
        const buyNowItem = Object.assign({}, productData, { quantity });
        let shippingEstimate = null;
        if (window.fasShippingEstimator && typeof window.fasShippingEstimator.getLatestEstimate === 'function') {
            const latestEstimate = window.fasShippingEstimator.getLatestEstimate();
            const latestItem = latestEstimate && Array.isArray(latestEstimate.items) ? latestEstimate.items[0] : null;
            if (latestEstimate && latestEstimate.mode === 'product' && latestItem && String(latestItem.product_id || latestItem.id) === String(productData.id)) {
                shippingEstimate = latestEstimate;
            }
        }
        const payload = {
        item: buyNowItem,
        shipping_estimate: shippingEstimate,
        created_at: Date.now(),
        expires_at: Date.now() + (2 * 60 * 60 * 1000)
        };

        try {
            localStorage.setItem('flipandstrip_buy_now', JSON.stringify(payload));
        } catch (error) {
            showNotification('Unable to start Buy Now checkout in this browser. Please use Add to Cart instead.', 'warning');
            return;
        }

        if (window.fasAnalytics && typeof window.fasAnalytics.track === 'function') {
        window.fasAnalytics.track('buy_now_clicked', Object.assign({}, window.FAS_PRODUCT_DATA || {}, {
                checkout_mode: 'buy_now',
                quantity,
                cart_items_count: quantity,
                cart_unique_items: 1,
                cart_value: Number(productData.price || 0) * quantity,
                event_value: Number(productData.price || 0) * quantity,
                has_shipping_estimate: !!shippingEstimate,
                shipping_estimate_state: shippingEstimate?.address?.state || null
            }), { immediate: true });
        }

        window.location.href = '/checkout?buy_now=1';
    });
}

/**
 * Display a notification message to the user
 * @param {string} message - The message to display
 * @param {string} type - Bootstrap alert type: 'success', 'danger', 'warning', or 'info'
 * Uses window.showToast() if available, otherwise creates a Bootstrap alert
 */
function showNotification(message, type) {
    // Ensure message is a string
    const safeMessage = String(message || '');

    // Validate type parameter against allowlist
    const validTypes = ['success', 'danger', 'warning', 'info'];
    const safeType = validTypes.includes(type) ? type : 'info';

    if (window.showToast) {
        window.showToast(safeMessage, safeType);
    } else {
        // Fallback notification if showToast doesn't exist
        const notification = document.createElement('div');
        notification.className = `alert alert-${safeType} position-fixed top-0 start-50 translate-middle-x mt-3`;
        notification.style.zIndex = '9999';
        notification.textContent = safeMessage;
        document.body.appendChild(notification);

        setTimeout(() => {
            notification.remove();
        }, 3000);
    }
}

// Share button functionality
const shareButton = document.getElementById('share-button');
if (shareButton) {
    shareButton.addEventListener('click', function handleShareClick() {
        const currentUrl = window.location.href;

        // Use modern Clipboard API if available
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(currentUrl).then(function() {
                showNotification('Product link copied to clipboard!', 'success');
            }).catch(function(err) {
                console.error('Failed to copy URL:', err);
                showNotification('Failed to copy link. Please try again.', 'danger');
            });
        } else {
            // Fallback for browsers without Clipboard API support (primarily older mobile browsers)
            const textarea = document.createElement('textarea');
            textarea.value = currentUrl;
            textarea.style.position = 'fixed';
            textarea.style.opacity = '0';
            textarea.setAttribute('aria-hidden', 'true');
            textarea.setAttribute('tabindex', '-1');
            document.body.appendChild(textarea);
            textarea.select();
            // Mobile browser compatibility: some mobile browsers don't fully support select()
            textarea.setSelectionRange(0, textarea.value.length);

            try {
                // Note: document.execCommand is deprecated but required for older browsers without Clipboard API
                if (!document.execCommand('copy')) {
                    throw new Error('Clipboard copy was not accepted');
                }
                showNotification('Product link copied to clipboard!', 'success');
            } catch (err) {
                console.error('Failed to copy URL:', err);
                showNotification('Failed to copy link. Please try again.', 'danger');
            } finally {
                // Clean up temporary textarea
                textarea.remove();
            }
        }
    });
}
</script>

<script src="/public/js/shipping-estimator.js?v=<?php echo filemtime(__DIR__ . '/public/js/shipping-estimator.js'); ?>"></script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
