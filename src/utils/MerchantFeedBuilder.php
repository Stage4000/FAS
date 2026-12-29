<?php
/**
 * Google Merchant feed item builder.
 */

namespace FAS\Utils;

use FAS\Models\Product;

require_once __DIR__ . '/Seo.php';
require_once __DIR__ . '/ProductCondition.php';
require_once __DIR__ . '/ProductIdentifierOutput.php';
require_once __DIR__ . '/ProductListingImage.php';
require_once __DIR__ . '/ShippingRules.php';

class MerchantFeedBuilder
{
    // Permanent feed-only identities for explicitly reviewed collisions.
    // Do not derive these from current feed membership or mutable source SKUs.
    // See docs/merchant-feed-validation.md before changing an assigned ID.
    private const PRODUCT_FEED_IDS = [
        6331 => 'FAS-P6331',
        6333 => 'FAS-P6333',
        6563 => 'FAS-P6563',
        6564 => 'FAS-P6564',
    ];

    private $productModel;
    private $baseUrl;
    private $reviewedImages;
    private $reviewedGalleries;

    public function __construct(Product $productModel, array $config = [])
    {
        $this->productModel = $productModel;
        $this->reviewedImages = require __DIR__ . '/merchant-feed-image-pairs.php';
        $this->reviewedGalleries = require __DIR__ . '/merchant-feed-gallery-rules.php';
        $siteUrl = $config['site']['url'] ?? 'https://flipandstrip.com';
        $this->baseUrl = rtrim((string) $siteUrl, '/');
    }

    /**
     * Transform visible product rows into Merchant feed item arrays.
     *
     * @param array<int, array<string, mixed>> $products
     * @return array{items: array<int, array<string, mixed>>, skipped: array<int, array<string, string>>, collisions: array<int, array{feed_id:string, product_ids:array<int,string>}>}
     */
    public function buildItems(array $products)
    {
        $items = [];
        $skipped = [];
        $identityGroups = [];

        foreach ($products as $product) {
            $item = $this->buildItem($product);

            if ($item === null) {
                $skipped[] = [
                    'product_id' => isset($product['id']) ? (string) $product['id'] : 'unknown',
                    'reason' => 'Product could not be normalized into a valid feed item',
                ];
                continue;
            }

            $items[] = $item;
            // Prefix the array key so PHP never converts numeric string IDs
            // into integer keys. Preserve every offer for internal diagnosis.
            $key = 'offer:' . $item['id'];
            if (!isset($identityGroups[$key])) {
                $identityGroups[$key] = ['feed_id' => $item['id'], 'product_ids' => []];
            }
            $identityGroups[$key]['product_ids'][] = (string) $product['id'];
        }

        $collisions = [];
        ksort($identityGroups, SORT_STRING);
        foreach ($identityGroups as $group) {
            if (count($group['product_ids']) < 2) continue;
            sort($group['product_ids'], SORT_STRING);
            $collisions[] = $group;
        }

        return [
            'items' => $items,
            'skipped' => $skipped,
            'collisions' => $collisions,
        ];
    }

    /**
     * @param array<string, mixed> $product
     * @return array<string, mixed>|null
     */
    public function buildItem(array $product)
    {
        $id = $this->resolveProductId($product);
        $title = $this->normalizeText($product['name'] ?? '');
        $link = $this->buildProductUrl($product);

        if ($id === null || $title === '' || $link === null) {
            return null;
        }

        // Publish one primary image followed by up to ten additional images.
        $images = array_slice($this->collectImageUrls($product), 0, 11);
        foreach ($this->reviewedImages[$id] ?? [] as $position => [$source, $replacement]) {
            if (($images[$position] ?? null) === $source && !in_array($replacement, $images, true)) {
                $images[$position] = $replacement;
            }
        }

        // Match the published slots before removing the promoted or undersized views.
        $gallery = $this->reviewedGalleries[$id] ?? [];
        if (isset($gallery['primary'])) {
            [$oldPrimary, $position, $newPrimary] = $gallery['primary'];
            if ($images[0] === $oldPrimary && ($images[$position] ?? null) === $newPrimary) {
                $images[0] = $newPrimary;
                unset($images[$position]);
            }
        }
        foreach ($gallery['omit'] ?? [] as $position => $undersized) {
            if (($images[$position] ?? null) === $undersized) {
                unset($images[$position]);
            }
        }
        $mainImage = $images[0] ?? $this->toAbsoluteUrl('/gallery/default.jpg');
        $additionalImages = array_slice($images, 1);

        $brand = $this->normalizeText($product['manufacturer'] ?? '');
        $mpn = ProductCondition::identifier($product['model'] ?? '');
        $identifiers = ProductIdentifierOutput::forProduct($product, $brand, ProductCondition::merchantMpn($mpn));
        $description = $this->buildDescription($product);
        $productType = $this->resolveProductType($product);
    $priceInfo = $this->resolvePriceInfo($product);
    if ($priceInfo === null) {
        return null;
    }
    $regularPrice = (float)($priceInfo['original_price'] ?? $product['price'] ?? 0);
    $effectivePrice = (float)($priceInfo['effective_price'] ?? $regularPrice);
    $quantity = (int) ($product['quantity'] ?? 0);
    $shippingWeight = $this->resolveShippingWeight($product);
    $freeShippingEligible = ShippingRules::productQualifiesForFreeShipping($product);
    $customLabels = $this->buildCustomLabels($product, $priceInfo, $freeShippingEligible);

    return [
    'id' => $id,
            'title' => $title,
            'description' => $description,
            'link' => $link,
            'image_link' => $mainImage,
            'additional_image_links' => $additionalImages,
            'availability' => $quantity > 0 ? 'in_stock' : 'out_of_stock',
    'price' => number_format($regularPrice, 2, '.', '') . ' USD',
    'sale_price' => $effectivePrice < $regularPrice ? number_format($effectivePrice, 2, '.', '') . ' USD' : null,
    'condition' => $this->normalizeCondition($product['condition_name'] ?? ''),
    'brand' => $identifiers['brand'],
    'mpn' => $identifiers['mpn'],
    'identifier_exists' => ($identifiers['held'] || $identifiers['brand'] !== '' || $identifiers['mpn'] !== '' || $brand !== '' || $mpn !== '') ? 'yes' : 'no',
    'product_type' => $productType,
    'shipping_weight' => $shippingWeight,
    'shipping_label' => $freeShippingEligible ? 'continental_us_free_shipping' : null,
    'custom_labels' => $customLabels,
    ];
    }

    /**
     * @param array<string, mixed> $product
     */
    private function resolveProductId(array $product)
    {
        $productId = (string) ($product['id'] ?? '');
        if (isset(self::PRODUCT_FEED_IDS[$productId])) {
            return self::PRODUCT_FEED_IDS[$productId];
        }

        $candidates = [
            $product['sku'] ?? null,
            $product['ebay_item_id'] ?? null,
            $product['id'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            $value = $this->normalizeText($candidate ?? '');
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $product
     */
    private function buildProductUrl(array $product)
    {
        if (empty($product['id'])) {
            return null;
        }

        return Seo::productUrl($product);
    }

    /**
     * @param array<string, mixed> $product
     * @return array<int, string>
     */
    private function collectImageUrls(array $product)
    {
        $normalized = [];
        $seen = [];
        $sources = [];

        $primary = ProductListingImage::sourcePrimary($product);
        if ($primary !== null) {
            $sources[] = $primary;
        }
        $sources = array_merge($sources, ProductListingImage::sourceGallery($product));

        foreach ($sources as $source) {
            $url = $this->normalizeImageUrl($source);
            if ($url === null || isset($seen[$url])) {
                continue;
            }

            $seen[$url] = true;
            $normalized[] = $url;
        }

        if (empty($normalized)) {
            $normalized[] = $this->toAbsoluteUrl('/gallery/default.jpg');
        }

        return $normalized;
    }

    /**
     * @param mixed $path
     */
    private function normalizeImageUrl($path)
    {
        $value = is_string($path) ? trim($path) : '';
        if ($value === '') {
            return null;
        }

        if (preg_match('#^https://#i', $value)) {
            return $value;
        }

        if (preg_match('#^http://#i', $value)) {
            return 'https://' . substr($value, strlen('http://'));
        }

        if ($value[0] !== '/') {
            $value = '/' . $value;
        }

        return $this->toAbsoluteUrl($value);
    }

    private function toAbsoluteUrl($path)
    {
        return $this->baseUrl . $path;
    }

    /**
     * @param array<string, mixed> $product
     */
    private function buildDescription(array $product)
    {
        $description = Seo::limitText(
            $product['storefront_description'] ?? Seo::cleanProductSeoDescription(Seo::cleanSourceShippingInstructions($product['description'] ?? '', ($product['source'] ?? '') === 'ebay')),
            5000, ''
        );
        if ($description !== '') {
            return $description;
        }

        return $this->normalizeText($product['name'] ?? '');
    }

    /**
     * @param array<string, mixed> $product
     */
    private function resolveProductType(array $product)
    {
        $path = $this->productModel->getEbayStoreCategoryPath($product);
        if (!empty($path)) {
            return $path;
        }

        $category = $this->normalizeText($product['category'] ?? '');
        return $category !== '' ? $category : 'Uncategorized';
    }

    /**
     * @param array<string, mixed> $product
     */
    private function resolvePriceInfo(array $product): ?array
    {
        try {
            return getProductEffectivePrice($product);
        } catch (\RuntimeException $error) {
            // The explicit override branch validates cents before returning.
            // Do not advertise another price for an invalid stored override.
            // The caller records this product as skipped; unrelated failures
            // (including any non-override pricing failure) still propagate.
            if (!isset($product['website_override_cents'])) {
                throw $error;
            }
            return null;
        }
    }

    /**
     * @param array<string, mixed> $product
     * @param array<string, mixed> $priceInfo
     * @return array<int, string>
     */
    private function buildCustomLabels(array $product, array $priceInfo, bool $freeShippingEligible): array
    {
    $labels = [];
    $labels[] = $freeShippingEligible ? 'free_shipping' : 'standard_shipping';
    $labels[] = !empty($priceInfo['on_sale']) ? 'on_sale' : 'regular_price';

    $createdAt = strtotime((string)($product['created_at'] ?? ''));
    if ($createdAt !== false && $createdAt < strtotime('-180 days')) {
    $labels[] = 'stale_inventory';
    } elseif ($createdAt !== false && $createdAt > strtotime('-30 days')) {
    $labels[] = 'recent_arrival';
    }

    $category = strtolower($this->resolveProductType($product));
    if ($category !== '') {
    $labels[] = preg_replace('/[^a-z0-9_]+/', '_', $category) ?: 'uncategorized';
    }

    return array_slice(array_values(array_unique(array_filter($labels))), 0, 5);
    }

    /**
     * @param array<string, mixed> $product
     * @return string|null
     */
    private function resolveShippingWeight(array $product)
    {
        if (!isset($product['weight']) || $product['weight'] === '' || $product['weight'] === null) {
            return null;
        }

        $weight = (float) $product['weight'];
        if ($weight <= 0) {
            return null;
        }

        return number_format($weight, 2, '.', '') . ' lb';
    }

    /**
     * @param mixed $value
     */
    private function normalizeText($value)
    {
        $text = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text);
        return trim((string) $text);
    }

    /**
     * @param mixed $condition
     */
    private function normalizeCondition($condition)
    {
        return ProductCondition::merchant($condition);
    }
}
