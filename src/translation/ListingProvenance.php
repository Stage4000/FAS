<?php
declare(strict_types=1);
namespace FAS\Translation;

require_once __DIR__.'/../utils/ProductSyncOwnership.php';

use FAS\Utils\ProductSyncOwnership;

/**
 * Only native eBay import title and source description are eligible.
 * A released ownership record can still contain website text until a later
 * sync. No positive eBay provenance is inferred from that record alone.
 */
final class ListingProvenance
{
    public static function eligible(\PDO $db,array $product,bool $editorialReadSucceeded): bool
    {
        if (!$editorialReadSucceeded || ($product['source'] ?? null)!=='ebay'
            || (int)($product['show_on_website'] ?? 0)!==1
            || (int)($product['is_active'] ?? 0)!==1
            || array_key_exists('storefront_description',$product)
            || !is_string($product['name'] ?? null)
            || !is_string($product['description'] ?? null)) return false;
        $item=(string)($product['ebay_item_id'] ?? '');
        $id=filter_var($product['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($id===false || !preg_match('/\\A[0-9]{1,20}\\z/D',$item)) return false;
        try {
            if (!ProductSyncOwnership::installed($db)) return false;
            $query=$db->prepare('SELECT 1 FROM product_sync_ownership WHERE product_id=? LIMIT 1');
            $query->execute([$id]);
            // Only fresh imported rows with no local ownership history qualify.
            return $query->fetchColumn()===false;
        } catch (\Throwable $e) { return false; }
    }
}
