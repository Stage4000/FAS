<?php

require_once __DIR__ . '/sale-helper.php';
require_once __DIR__ . '/../src/utils/Analytics.php';
require_once __DIR__ . '/../src/utils/ProductAltText.php';
require_once __DIR__ . '/../src/utils/ShippingRules.php';
require_once __DIR__ . '/../src/utils/Seo.php';
require_once __DIR__ . '/../src/utils/ResponsiveImage.php';
require_once __DIR__ . '/../src/utils/ProductListingImage.php';

use FAS\Models\Product;
use FAS\Utils\Analytics;
use FAS\Utils\ProductAltText;
use FAS\Utils\ShippingRules;
use FAS\Utils\Seo;

function fasProductImagePath(?string $path): string
{
    $path = trim((string)$path);
    if ($path === '') {
        return '/gallery/default.jpg';
    }

    if (preg_match('#^https?://#i', $path)) {
        return $path;
    }

    return '/' . ltrim($path, '/');
}

function fasProductCategoryLabel(array $product): string
{
    return (string)($product['ebay_store_cat3_name']
        ?? $product['ebay_store_cat2_name']
        ?? $product['ebay_store_cat1_name']
        ?? $product['category']
        ?? '');
}

function fasProductCardUrl(array $product): string
{
    if (class_exists(Seo::class)) {
        $path = parse_url(Seo::productUrl($product), PHP_URL_PATH);
        if ($path) {
            return $path;
        }
    }

    return '/product/' . (int)($product['id'] ?? 0);
}

/** A malformed explicit stored override is unavailable, never a stale sale. */
function fasProductDisplayPrice(array $product): ?array
{
    try {
        return getProductEffectivePrice($product);
    } catch (\RuntimeException $error) {
        if (!isset($product['website_override_cents'])) {
            throw $error;
        }
        return null;
    }
}

function fasProductCard(array $product, string $columnClass = 'col-lg-3 col-md-6 col-sm-12', int $delay = 0): string
{
    $displayIdentifiers = \FAS\Utils\ProductIdentifierOutput::forProduct($product, (string)($product['manufacturer'] ?? ''), (string)($product['model'] ?? ''));
    $imageUrl = \FAS\Utils\ProductListingImage::forProduct($product);
    $imageAltText = ProductAltText::forProductImage($product);
    $priceInfo = fasProductDisplayPrice($product);
    $category = fasProductCategoryLabel($product);
    $productFreeShipping = ShippingRules::productQualifiesForFreeShipping($product);
    $stock = isset($product['quantity']) ? (int)$product['quantity'] : 999;
    $productUrl = fasProductCardUrl($product);

    ob_start();
    ?>
    <div class="<?php echo htmlspecialchars($columnClass); ?>" data-aos="fade-up" data-aos-delay="<?php echo (int)$delay; ?>">
        <div class="card product-card h-100">
            <a href="<?php echo htmlspecialchars($productUrl); ?>" class="text-decoration-none">
                <div class="position-relative">
<img <?php echo \FAS\Utils\ResponsiveImage::attributes($imageUrl, '(min-width: 992px) 33vw, (min-width: 768px) 50vw, 100vw', 0, null, (string)($product['id'] ?? '')); ?>
class="card-img-top product-image"
alt="<?php echo htmlspecialchars($imageAltText); ?>"
loading="lazy"
decoding="async">
                    <?php if (!empty($product['condition_name'])): ?>
                        <span class="badge bg-info text-dark product-badge"><?php echo htmlspecialchars($product['condition_name']); ?></span>
                    <?php endif; ?>
            <?php if (!empty($priceInfo['on_sale'])): ?>
                <span class="badge bg-danger product-badge" style="top: <?php echo !empty($product['condition_name']) ? '50px' : '10px'; ?>;"><?php echo htmlspecialchars($priceInfo['sale_label']); ?></span>
            <?php endif; ?>
            <?php if ($productFreeShipping): ?>
                <span class="badge bg-success product-badge" style="top: <?php echo !empty($product['condition_name']) && !empty($priceInfo['on_sale']) ? '90px' : (!empty($product['condition_name']) || !empty($priceInfo['on_sale']) ? '50px' : '10px'); ?>;">
                    <i class="fas fa-truck-fast me-1"></i>Free Ship*
                </span>
            <?php endif; ?>
            <?php if (isset($product['show_on_website']) && (int)$product['show_on_website'] === 0): ?>
                <span class="badge bg-warning text-dark position-absolute top-0 end-0 m-2">Hidden</span>
            <?php endif; ?>
        </div>
            </a>
            <div class="card-body d-flex flex-column">
                <a href="<?php echo htmlspecialchars($productUrl); ?>" class="text-decoration-none text-dark">
                    <h3 class="h6 card-title text-truncate mb-2"><?php echo htmlspecialchars($product['name'] ?? 'Product'); ?></h3>
                </a>
                <?php if ($category !== ''): ?>
                    <div class="small text-muted mb-2"><?php echo htmlspecialchars($category); ?></div>
                <?php endif; ?>
                <div class="mt-auto">
                    <div class="mb-2">
                        <?php if ($priceInfo === null): ?>
                            <span class="product-price">Price unavailable</span>
                        <?php elseif (!empty($priceInfo['on_sale'])): ?>
                            <span class="product-price text-danger fw-bold">$<?php echo number_format($priceInfo['effective_price'], 2); ?></span>
                            <small class="text-muted text-decoration-line-through ms-1">$<?php echo number_format($priceInfo['original_price'], 2); ?></small>
                        <?php else: ?>
                            <span class="product-price fw-bold">$<?php echo number_format($priceInfo['original_price'], 2); ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($product['sku'])): ?>
                        <small class="text-muted d-block mb-2">SKU: <?php echo htmlspecialchars($product['sku']); ?></small>
                    <?php endif; ?>
                    <button class="btn btn-danger w-100 add-to-cart" <?php echo $priceInfo !== null && $stock>0?'':'disabled'; ?>
                            data-id="<?php echo (int)($product['id'] ?? 0); ?>"
                            data-name="<?php echo htmlspecialchars($product['name'] ?? ''); ?>"
                            <?php if ($priceInfo !== null): ?>data-price="<?php echo htmlspecialchars((string)$priceInfo['effective_price']); ?>"<?php endif; ?>
                            data-image="<?php echo htmlspecialchars($imageUrl); ?>"
                            data-image-alt="<?php echo htmlspecialchars($imageAltText); ?>"
                            data-sku="<?php echo htmlspecialchars($product['sku'] ?? ''); ?>"
                            data-category="<?php echo htmlspecialchars($category); ?>"
                            data-manufacturer="<?php echo htmlspecialchars($displayIdentifiers['brand']); ?>"
                            data-source="<?php echo htmlspecialchars($product['source'] ?? ''); ?>"
                            data-condition="<?php echo htmlspecialchars($product['condition_name'] ?? ''); ?>"
                            data-weight="<?php echo !empty($product['weight']) ? (float)$product['weight'] : 1.0; ?>"
                            data-length="<?php echo !empty($product['length']) ? (float)$product['length'] : 10.0; ?>"
                            data-width="<?php echo !empty($product['width']) ? (float)$product['width'] : 10.0; ?>"
                            data-height="<?php echo !empty($product['height']) ? (float)$product['height'] : 10.0; ?>"
                            data-free-shipping="<?php echo $productFreeShipping ? '1' : '0'; ?>"
                            data-stock="<?php echo $stock; ?>">
                        <i class="fas fa-cart-plus"></i> <?php echo $priceInfo === null?'Unavailable':($stock>0?'Add to Cart':'Out of stock'); ?>
                    </button>
                </div>
            </div>
        </div>
    </div>
    <?php
    return (string)ob_get_clean();
}

function fasAnalyticsRankedProducts(\PDO $db, Product $productModel, int $limit = 8, array $excludeIds = [], int $days = 30): array
{
    $excludeIds = array_values(array_unique(array_filter(array_map('intval', $excludeIds))));
    $products = [];

    try {
        $analytics = new Analytics($db);
        $rankedIds = array_values(array_diff($analytics->getRankedProductIds($days, $limit * 3), $excludeIds));
        $products = $productModel->getVisibleByIds($rankedIds, $limit);
    } catch (Throwable $e) {
        error_log('Merchandising analytics ranking failed: ' . $e->getMessage());
    }

    if (count($products) < $limit) {
        $fallbackExclude = array_merge($excludeIds, array_column($products, 'id'));
        $products = array_merge($products, $productModel->getRecentVisible($limit - count($products), $fallbackExclude));
    }

    return array_slice($products, 0, $limit);
}

function fasBestSellingProducts(\PDO $db, Product $productModel, int $limit = 8, array $excludeIds = [], int $days = 90): array
{
    $excludeIds = array_values(array_unique(array_filter(array_map('intval', $excludeIds))));
    $products = [];

    try {
        $products = $productModel->getBestSellingVisible($limit, $days, $excludeIds);
    } catch (Throwable $e) {
        error_log('Merchandising best-seller lookup failed: ' . $e->getMessage());
    }

    if (count($products) < $limit) {
        $fallbackExclude = array_merge($excludeIds, array_column($products, 'id'));
        $products = array_merge($products, fasAnalyticsRankedProducts($db, $productModel, $limit - count($products), $fallbackExclude, 30));
    }

    return array_slice($products, 0, $limit);
}

/** Known source identifiers are not a guarantee of vehicle fitment. */
function fasRelatedSourceIdentifiers(array $product): array
{
    $identifiers = \FAS\Utils\ProductIdentifierOutput::forProduct(
        $product, (string)($product['manufacturer'] ?? ''), (string)($product['model'] ?? '')
    );
    $normalize = static function (string $value): string {
        $value = strtolower(trim($value));
        return in_array($value, ['', 'n/a', 'na', 'unknown', 'none', 'not applicable', 'does not apply'], true) ? '' : $value;
    };
    return [$normalize($identifiers['brand']), $normalize($identifiers['mpn'])];
}

function fasRelatedMerchandisingProducts(\PDO $db, Product $productModel, array $product, int $limit = 4): array
{
    if ($limit <= 0) {
        return [];
    }
    $currentId = (int)($product['id'] ?? 0);
    [$manufacturer, $model] = fasRelatedSourceIdentifiers($product);
    $manufacturerSql = \FAS\Utils\ReviewedProductFacts::identifierSql('manufacturer');
    $modelSql = \FAS\Utils\ReviewedProductFacts::identifierSql('model');
    $tiers = [];
    // Look up exact source identity across the active catalog, not only a
    // small recency/popularity sample. A held identifier cannot claim a match.
    if ($manufacturer !== '' && $model !== '') {
        $tiers[] = [
            "LOWER(TRIM({$manufacturerSql})) = ? AND LOWER(TRIM({$modelSql})) = ?",
            [$manufacturer, $model],
            static function (array $candidate) use ($manufacturer, $model): bool {
                return fasRelatedSourceIdentifiers($candidate) === [$manufacturer, $model];
            },
        ];
    }
    // Match complete category ancestry by stored identifiers, deepest first.
    $categoryConditions = [];
    $categoryParams = [];
    $categoryTiers = [];
    foreach ([1, 2, 3] as $level) {
        $id = filter_var($product['ebay_store_cat'.$level.'_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($id === false) {
            break;
        }
        $categoryConditions[] = 'ebay_store_cat'.$level.'_id = ?';
        $categoryParams[] = $id;
        $categoryTiers[] = [implode(' AND ', $categoryConditions), $categoryParams, null];
    }
    $tiers = array_merge($tiers, array_reverse($categoryTiers));
    if ($manufacturer !== '') {
        $tiers[] = [
            "LOWER(TRIM({$manufacturerSql})) = ?", [$manufacturer],
            static function (array $candidate) use ($manufacturer): bool {
                return fasRelatedSourceIdentifiers($candidate)[0] === $manufacturer;
            },
        ];
    }
    // A broader remainder is explicitly other available stock, not a
    // compatibility claim or a shopper co-view claim.
    $tiers[] = ['1 = 1', [], null];
    $selected = [];
    $selectedIds = [];
    foreach ($tiers as [$predicate, $params, $match]) {
        $exclude = array_merge([$currentId], array_column($selected, 'id'));
        $excludeSql = implode(',', array_fill(0, count($exclude), '?'));
        // Keep the fallback memory bounded even for a large catalog; skip
        // malformed explicit prices without hiding a later valid match.
        $batchSize = 50;
        for ($offset = 0; ; $offset += $batchSize) {
            $statement = $db->prepare("SELECT * FROM products
                WHERE is_active = 1 AND show_on_website = 1 AND quantity > 0
                AND id NOT IN ({$excludeSql}) AND ({$predicate})
                ORDER BY created_at DESC, id ASC LIMIT {$batchSize} OFFSET {$offset}");
            $statement->execute(array_merge($exclude, $params));
            $read = 0;
            try {
                while ($candidate = $statement->fetch(\PDO::FETCH_ASSOC)) {
                    $read++;
                    $candidateId = (int)$candidate['id'];
                    if (isset($selectedIds[$candidateId]) || (int)($candidate['quantity'] ?? 0) <= 0
                        || ($match !== null && !$match($candidate))
                        || fasProductDisplayPrice($candidate) === null) {
                        continue;
                    }
                    $selected[] = $candidate;
                    $selectedIds[$candidateId] = true;
                    if (count($selected) >= $limit) {
                        return $selected;
                    }
                }
            } finally {
                $statement->closeCursor();
            }
            if ($read < $batchSize) {
                break;
            }
        }
    }
    return $selected;
}
