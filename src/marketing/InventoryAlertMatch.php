<?php
declare(strict_types=1);
namespace FAS\Marketing;

require_once __DIR__.'/../utils/ProductIdentifierOutput.php';
require_once __DIR__.'/../utils/ProductCondition.php';
require_once __DIR__.'/../payments/CheckoutPricing.php';

/**
 * Dormant matching foundation for an explicit one-time inventory request.
 * No lead enrollment, persistence, recipient data, mail or dispatch.
 * The caller must supply current server-owned catalog rows, not browser data.
 */
final class InventoryAlertMatch
{
    private const MAX_ROWS = 10000;
    private const MAX_MATCHES = 500;

    /** Initial supported scope is an exact identifier with an explicit make. */
    public static function scope(array $input): array
    {
        // Reject unsupported category, model, collection, URL, or flag fields
        // instead of broadening a requested scope by dropping them.
        if (count($input)!==2 || array_diff(array_keys($input),['search','manufacturer'])) {
            throw new \InvalidArgumentException('Choose a manufacturer and exact part identifier.');
        }
        $manufacturer=self::manufacturer($input['manufacturer']??null);
        $identifier=self::identifier($input['search']??null);
        if ($manufacturer===null || $identifier===null) {
            throw new \InvalidArgumentException('Choose a manufacturer and exact part identifier.');
        }
        return ['manufacturer'=>$manufacturer,'search'=>$identifier];
    }

    /** Rebuild only a supported same-origin storefront URL. */
    public static function catalogPath(array $scope): string
    {
        return '/products?'.http_build_query(self::scope($scope),'','&',PHP_QUERY_RFC3986);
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
        return hash('sha256',json_encode([$scope,$id,$sku,$source,$external,$display['brand'],$display['mpn']],JSON_THROW_ON_ERROR));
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
