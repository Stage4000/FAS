<?php
declare(strict_types=1);
namespace FAS\Utils;
require_once __DIR__.'/ProductContent.php';
require_once __DIR__.'/ProductCondition.php';
require_once __DIR__.'/ProductIdentifierOutput.php';
require_once __DIR__.'/Seo.php';

/** Review warnings, not automatic publication rules or fitment claims. */
final class ProductContentQuality
{
    public static function definitions(): array
    {
        $labels = [
            'content_review'=>['Content not reviewed','No reviewed storefront description has been published.'],
            'source_changed'=>['Source changed','Identity, condition, description, category or photos changed after the last review.'],
            'content_draft'=>['Unpublished edits','A draft differs from the published description or search text.'],
            'placeholder_mpn'=>['Placeholder identifier','A value such as N/A or unknown is not a part number. It is omitted from feed/schema.'],
            'unsupported_mpn'=>['Source identifier omitted','The source value is omitted from feed/schema by the existing 1–70-character MPN guard. Verify the complete manufacturer-assigned identifier for the actual item. Do not truncate a list, select a component number, or guess.'],
            'identifier_output_hold'=>['Conflicting identifiers withheld','Brand and part number are withheld from storefront, feed and schema because the reviewed identity does not match. Imported source inventory is unchanged; verify the exact current item and SKU before changing the review.'],
            'identifier_reviewed_override'=>['Reviewed output identifiers','Storefront, feed and schema use owner-confirmed identifiers for this exact product ID and SKU. Imported manufacturer/model remain unchanged here for source provenance. See docs/identifier-output-holds.md.'],
            'marketplace_copy'=>['Marketplace copy','Review inherited marketplace instructions before using them on this website.'],
            'policy_copy_review'=>['Shipping / return wording review','Current listing notes mention a marketplace calculator, customer-provided shipping label or restocking charges. Review the actual item and confirm website-specific terms in the editor; this is not an automatic fee or policy decision.'],
            'duplicate_opening'=>['Repeated opening','Another listing starts with the same description. Verify the actual item.'],
            'description_relevance'=>['Check description identity','The description opening shares few meaningful words with the product title. This is a review hint.'],
            'editorial_unavailable'=>['Editorial evidence unavailable','The saved editorial record could not be checked. Review this item before claiming readiness; its published content and imported source were not changed.'],
            'fitment_review'=>['Verify model / part number','The source model field may be a part number. Vehicle compatibility has not been verified separately.'],
        ];
        $result = [];
        foreach ($labels as $key=>[$label,$note]) {
            $result[$key] = ['label'=>$label,'note'=>$note,'icon'=>'fa-clipboard-check','class'=>'warning'];
        }
        return $result;
    }

    /** Null means existing published evidence could not be assessed, not blank source copy. */
    public static function description(array $product, ?array $review): ?string
    {
        if (!$review || $review['published_json'] === null) {
            return (string)($product['description'] ?? '');
        }
        try {
            return ProductContent::validate(ProductContent::decode($review['published_json']), true)['description'];
        } catch (\InvalidArgumentException | \JsonException | \RuntimeException $e) {
            return null;
        }
    }

    private static function draftReadable(array $review): bool
    {
        try {
            ProductContent::validate(ProductContent::decode($review['draft_json']), false);
            return true;
        } catch (\InvalidArgumentException | \JsonException | \RuntimeException $e) {
            return false;
        }
    }

    private static function opening(string $text): string
    {
        return mb_strtolower(Seo::metaDescription(Seo::cleanProductSeoDescription($text)),'UTF-8');
    }

    public static function openings(array $products, array $reviews): array
    {
        $counts = [];
        foreach ($products as $product) {
            $description = self::description($product,$reviews[(int)$product['id']] ?? null);
            if ($description === null) continue;
            $opening = self::opening($description);
            if (mb_strlen($opening) >= 50) $counts[$opening] = ($counts[$opening] ?? 0) + 1;
        }
        return $counts;
    }

    private static function hasCurrentReviewedFitment(array $product, ?array $review): bool
    {
        // Match the public evidence boundary, not the presence of a model,
        // a private draft, a condition-only review or a previously valid claim.
        if (!$review || $review['published_json'] === null
            || trim((string)($product['sku'] ?? '')) === ''
            || !hash_equals($review['source_hash'], ProductContent::sourceHash($product))) {
            return false;
        }
        try {
            $content = ProductContent::validate(ProductContent::decode($review['published_json']), true);
        } catch (\InvalidArgumentException | \JsonException | \RuntimeException $e) {
            // A legacy record that cannot validate its evidence never certifies fitment.
            return false;
        }
        return isset($content['verified_fitment'], $content['fitment_evidence']);
    }

    public static function issues(array $product, ?array $review, array $openings): array
    {
        $keys = [];
        $state = ProductContent::state($product,$review);
        if (!$review || $review['published_json'] === null) $keys[]='content_review';
        if ($state === 'Source changed') $keys[]='source_changed';
        if ($review && $review['published_json'] !== null && $review['draft_json'] !== $review['published_json']) $keys[]='content_draft';
        $model = trim((string)($product['model'] ?? ''));
        if ($model !== '' && ProductCondition::identifier($model) === '') $keys[]='placeholder_mpn';
        if ($model !== '' && ProductCondition::identifier($model) !== ''
            && !self::hasCurrentReviewedFitment($product, $review)) $keys[]='fitment_review';
        if (ProductCondition::identifier($model) !== '' && ProductCondition::merchantMpn($model) === '') $keys[]='unsupported_mpn';
        if (ProductIdentifierOutput::isHeld($product)) $keys[]='identifier_output_hold';
        if (ReviewedProductFacts::identifiers($product) !== null) $keys[]='identifier_reviewed_override';
        $description = self::description($product,$review);
        if ($description === null || ($review && !self::draftReadable($review))) $keys[]='editorial_unavailable';
        if ($description === null) return array_intersect_key(self::definitions(),array_flip($keys));
        if (preg_match('/\bebay\b|IMPORTANT BUYER NOTICE|porch pirates?/iu',$description)) $keys[]='marketplace_copy';
        // Review only language that remains in the currently displayed notes.
        // Existing source-only cleanup is preserved; published edits remain intact.
        $visibleDescription = $review && $review['published_json'] !== null
            ? $description : Seo::cleanSourceShippingInstructions($description, ($product['source'] ?? '') === 'ebay');
        if (preg_match('/\b(?:ebay\s+shipping\s+calculator|own\s+shipping\s+label|restocking\s+(?:fee|charge)|[0-9]{1,3}\s*%\s*restocking)\b/iu',$visibleDescription)) {
            $keys[]='policy_copy_review';
        }
        $opening = self::opening($description);
        if (($openings[$opening] ?? 0) > 1) $keys[]='duplicate_opening';
        $words = preg_split('/[^\p{L}\p{N}]+/u',mb_strtolower((string)($product['name'] ?? ''),'UTF-8'),-1,PREG_SPLIT_NO_EMPTY);
        $words = array_values(array_unique(array_filter($words,static fn($word)=>mb_strlen($word)>2 && !in_array($word,['the','and','for','with','from','new','used','low','miles'],true))));
        $matches = array_filter($words,static fn($word)=>mb_strpos($opening,$word)!==false);
        if (count($words)>=3 && count($matches)/count($words)<0.25) $keys[]='description_relevance';
        $definitions=self::definitions();
        return array_intersect_key($definitions,array_flip($keys));
    }
}

