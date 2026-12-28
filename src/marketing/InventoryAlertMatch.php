<?php
declare(strict_types=1);
namespace FAS\Marketing;

require_once __DIR__.'/../utils/ProductIdentifierOutput.php';
require_once __DIR__.'/../utils/ProductCondition.php';
require_once __DIR__.'/../payments/CheckoutPricing.php';
require_once __DIR__.'/InventoryAlertCategoryScope.php';

/**
 * Dormant matching foundation for an explicit one-time inventory request.
 * No lead enrollment, persistence, recipient data, mail or dispatch.
 * The caller must supply current server-owned catalog rows, not browser data.
 */
final class InventoryAlertMatch
{
    private const MAX_ROWS = 10000;
    private const MAX_MATCHES = 500;

    /** Supported scope is an exact identifier with an explicit make, optionally narrowed by server-derived category ancestry. */
    public static function scope(array $input): array
    {
        // Reject unsupported client category/model/collection/URL/flag fields
        // instead of broadening a requested scope by dropping them.
        if (count($input)<2 || count($input)>3 || array_diff(array_keys($input),['search','manufacturer','category_scope'])) {
            throw new \InvalidArgumentException('Choose a manufacturer and exact part identifier.');
        }
        $manufacturer=self::manufacturer($input['manufacturer']??null);
        $identifier=self::identifier($input['search']??null);
        if ($manufacturer===null || $identifier===null) {
            throw new \InvalidArgumentException('Choose a manufacturer and exact part identifier.');
        }
        $scope=['manufacturer'=>$manufacturer,'search'=>$identifier];
        if(array_key_exists('category_scope',$input)){
            if(!is_array($input['category_scope']))throw new \InvalidArgumentException('Invalid server-derived category scope.');
            $scope['category_scope']=InventoryAlertCategoryScope::canonical($input['category_scope']);
        }
        return $scope;
    }

    /** Rebuild only a supported same-origin storefront URL. */
    public static function catalogPath(array $scope): string
    {
        $scope=self::scope($scope);$query=['manufacturer'=>$scope['manufacturer'],'search'=>$scope['search']];
        if(isset($scope['category_scope']))$query+=InventoryAlertCategoryScope::request($scope['category_scope']);
        return '/products?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
    }

    private static function manufacturer(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $value=trim($value);
        // SQLite's public manufacturer query uses LOWER(TRIM()). Match its
        // ASCII case normalization; do not case-fold other scripts more broadly.
        if ($value==='' || strlen($value)>120 || preg_match('//u',$value)!==1
            || preg_match('/[\x00-\x1f\x7f<>]/',$value) || str_contains($value,'://')
            || \FAS\Utils\ProductCondition::identifier($value)==='') return null;
        return strtolower($value);
    }

    private static function identifier(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value)>255) return null;
        $value=trim($value);
        // Preserve the existing reviewed exact-search rule (#247).
        // Separators other than ASCII space/hyphen must not silently become equal.
        if (strlen($value)>70 || !preg_match('/^[a-z0-9]+(?:[ -]+[a-z0-9]+)*$/iD',$value)
            || \FAS\Utils\ProductCondition::identifier($value)==='') return null;
        $compact=strtolower(str_replace(['-',' '],'',$value));
        return strlen($compact)>=2 ? $compact : null;
    }

    private static function positiveInteger(mixed $value): ?int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,8}$/D',(string)$value)) return null;
        return (int)$value;
    }

    /** Exact eligible listing identity, including a source-SKU drift guard. */
    private static function fingerprint(array $scope,array $row): ?string
    {
        $id=self::positiveInteger($row['id']??null);
        if ($id===null || !in_array($row['is_active']??null,[1,'1'],true)
            || !in_array($row['show_on_website']??null,[1,'1'],true)
            || self::positiveInteger($row['quantity']??null)===null) return null;
        $sku=$row['sku']??null;
        $source=$row['source']??null;
        $external=$row['ebay_item_id']??null;
        if (!is_string($sku) || trim($sku)==='' || strlen($sku)>255 || preg_match('//u',$sku)!==1
            || preg_match('/[\x00-\x1f\x7f]/',$sku)
            || (!is_string($source) || trim($source)==='' || strlen($source)>80 || preg_match('//u',$source)!==1 || preg_match('/[\x00-\x1f\x7f]/',$source))
            || ($external!==null && (!is_string($external) || strlen($external)>255 || preg_match('//u',$external)!==1))) return null;
        $brand=$row['manufacturer']??'';
        $mpn=$row['model']??'';
        if (!is_string($brand) || !is_string($mpn)) return null;
        $display=\FAS\Utils\ProductIdentifierOutput::forProduct($row,$brand,$mpn);
        // A changed source identity on a held item cannot produce an alert.
        if ($display['held'] || self::manufacturer($display['brand'])!==$scope['manufacturer']
            || strlen($display['mpn'])>255 || preg_match('//u',$display['mpn'])!==1 || preg_match('/[\x00-\x1f\x7f]/',$display['mpn'])) return null;
        if (self::identifier($sku)!==$scope['search'] && self::identifier($display['mpn'])!==$scope['search']) return null;
        $categoryIdentity=[];
        if(isset($scope['category_scope'])){
            $category=$scope['category_scope'];
            if(!is_string($row['_inventory_alert_category_scope']??null)
                ||!hash_equals(InventoryAlertCategoryScope::fingerprint($category),$row['_inventory_alert_category_scope'])
                ||!InventoryAlertCategoryScope::includes($category,$row))return null;
            foreach($category['selected'] as $i=>$categoryId)$categoryIdentity[]=(string)$row['ebay_store_cat'.($i+1).'_id'];
        }
        // Price comes from the same authoritative checkout path. Reject malformed
        // raw legacy price values rather than coercing them into a free listing.
        if (!isset($row['website_override_cents'])) {
            $price=$row['price']??null;
            $sale=$row['sale_price']??null;
            if (!is_numeric($price) || !is_finite((float)$price) || (float)$price<=0
                || ($sale!==null && (!is_numeric($sale) || !is_finite((float)$sale) || (float)$sale<0))) return null;
        }
        try {
            $price=\FAS\Payments\CheckoutPricing::effectiveUnitPrice($row);
            if (\FAS\Payments\ApplePayContext::catalogCents($price)<1) return null;
        } catch (\RuntimeException $e) {
            return null;
        }
        // Preserve exact source identity, not merely the normalization used for search.
        $identity=[$scope,$id,$sku,$source,$external,$display['brand'],$display['mpn']];
        if($categoryIdentity)$identity[]=$categoryIdentity;
        return hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR));
    }

    /** At activation/discovery, bind a bounded deterministic map to its exact scope. */
    public static function snapshot(array $scope,iterable $rows): array
    {
        $scope=self::scope($scope);
        $seen=0;$matches=[];
        foreach ($rows as $row) {
            if (++$seen>self::MAX_ROWS) throw new \RuntimeException('Inventory scope exceeds the safe scan limit.');
            if (!is_array($row)) throw new \InvalidArgumentException('Expected server-owned inventory rows.');
            $fingerprint=self::fingerprint($scope,$row);
            if ($fingerprint===null) continue;
            $id=(int)$row['id'];
            if (isset($matches[$id])) throw new \RuntimeException('Duplicate eligible listing identity.');
            $matches[$id]=$fingerprint;
            if (count($matches)>self::MAX_MATCHES) throw new \RuntimeException('Inventory scope is too broad.');
        }
        ksort($matches,SORT_NUMERIC);
        return ['scope_hash'=>hash('sha256',json_encode($scope,JSON_THROW_ON_ERROR)),'matches'=>$matches];
    }

    private static function validateMatches(array $snapshot): void
    {
        if (count($snapshot)>self::MAX_MATCHES) throw new \InvalidArgumentException('Invalid inventory snapshot.');
        foreach($snapshot as $id=>$fingerprint) {
            if (self::positiveInteger($id)===null || !is_string($fingerprint)
                || !preg_match('/^[a-f0-9]{64}$/D',$fingerprint)) throw new \InvalidArgumentException('Invalid inventory snapshot.');
        }
    }

    /** Existing eligible listing IDs do not count as new if their SKU changes. */
    public static function newlyEligible(array $baseline,array $current): array
    {
        foreach([$baseline,$current] as $snapshot){
            if (count($snapshot)!==2 || !is_string($snapshot['scope_hash']??null)
                || !preg_match('/^[a-f0-9]{64}$/D',$snapshot['scope_hash']) || !is_array($snapshot['matches']??null)) {
                throw new \InvalidArgumentException('Invalid inventory snapshot.');
            }
            self::validateMatches($snapshot['matches']);
        }
        if(!hash_equals($baseline['scope_hash'],$current['scope_hash']))throw new \InvalidArgumentException('Inventory snapshot scope changed.');
        $new=array_diff_key($current['matches'],$baseline['matches']);
        ksort($new,SORT_NUMERIC);
        return $new;
    }

    /** Re-evaluate one exact current listing immediately before any future claim. */
    public static function stillEligible(array $scope,int $id,string $expected,array $row): bool
    {
        self::validateMatches([$id=>$expected]);
        if (self::positiveInteger($row['id']??null)!==$id) return false;
        $actual=self::fingerprint(self::scope($scope),$row);
        return $actual!==null && hash_equals($expected,$actual);
    }
}
