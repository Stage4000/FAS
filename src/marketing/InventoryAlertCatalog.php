<?php
declare(strict_types=1);
namespace FAS\Marketing;

require_once __DIR__.'/InventoryAlertMatch.php';

/** Read-only, dormant server-owned catalog adapter for the exact alert scope. */
final class InventoryAlertCatalog
{
    private const FIELDS='id,sku,source,ebay_item_id,manufacturer,model,quantity,is_active,show_on_website,price,sale_price,website_override_cents';
    private const MAX_CANDIDATES=10000;
    private \PDO $db;
    private $categoryTree;
    public function __construct(\PDO $db,?callable $categoryTree=null)
    {
        if($db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite')throw new \InvalidArgumentException('SQLite catalog required.');
        $this->db=$db;$this->categoryTree=$categoryTree;
    }
    private function category(array $scope):?array
    {
        if(!isset($scope['category_scope']))return null;
        if($this->categoryTree===null)throw new \RuntimeException('Trusted current category tree unavailable.');
        $category=$scope['category_scope'];$tree=($this->categoryTree)();
        if(!is_array($tree))throw new \RuntimeException('Trusted current category tree unavailable.');
        InventoryAlertCategoryScope::assertCurrent($category,$tree);
        return $category;
    }

    private static function withCategoryProof(array $row,?array $category):array
    {
        if($category!==null)$row['_inventory_alert_category_scope']=InventoryAlertCategoryScope::fingerprint($category);
        return $row;
    }

    /** Exact public reviewed manufacturer, compact SKU/reviewed MPN only as a restrictive coarse filter. */
    public function discover(array $input):iterable
    {
        $scope=InventoryAlertMatch::scope($input);
        $brand=\FAS\Utils\ReviewedProductFacts::identifierSql('manufacturer');
        $model=\FAS\Utils\ReviewedProductFacts::identifierSql('model');
        $compact=static fn($col)=>"LOWER(REPLACE(REPLACE(TRIM(".$col.",char(9)||char(10)||char(11)||char(13)||' '),'-',''),' ',''))";
        $sku=$compact('sku');$mpn=$compact($model);
        $category=$this->category($scope);
        $sql='SELECT '.self::FIELDS.($category!==null?',ebay_store_cat1_id,ebay_store_cat2_id,ebay_store_cat3_id':'').' FROM products WHERE is_active=1 AND show_on_website=1 AND quantity>0'
            ." AND LOWER(TRIM($brand))=LOWER(TRIM(?)) AND ($sku=? OR $mpn=?)";
        $params=[$scope['manufacturer'],$scope['search'],$scope['search']];
        if($category!==null){
            $level=count($category['selected']);
            $ids=array_column($category['paths'],$level-1);
            $sql.=' AND ebay_store_cat'.$level.'_id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
            $params=array_merge($params,$ids);
        }
        $sql.=' ORDER BY id ASC LIMIT '.(self::MAX_CANDIDATES+1);
        $stmt=$this->db->prepare($sql);
        if(!$stmt||!$stmt->execute($params))throw new \RuntimeException('Catalog query unavailable.');
        try{
            $seen=0;
            while(($row=$stmt->fetch(\PDO::FETCH_ASSOC))!==false){
                if(++$seen>self::MAX_CANDIDATES)throw new \RuntimeException('Inventory scope exceeds safe candidate limit.');
                yield self::withCategoryProof($row,$category);
            }
            if($stmt->errorCode()!=='00000')throw new \RuntimeException('Catalog query incomplete.');
        }finally{$stmt->closeCursor();}
    }
    /** Never substitute another product for a hidden/sold/missing exact listing. */
    public function readCurrent(int $id,array $scope=[]):?array
    {
        if($id<1||$id>999999999)throw new \InvalidArgumentException('Invalid catalog identity.');
        $category=$scope?$this->category(InventoryAlertMatch::scope($scope)):null;
        $stmt=$this->db->prepare('SELECT '.self::FIELDS.($category!==null?',ebay_store_cat1_id,ebay_store_cat2_id,ebay_store_cat3_id':'').' FROM products WHERE id=? LIMIT 2');
        if(!$stmt||!$stmt->execute([$id]))throw new \RuntimeException('Catalog query unavailable.');
        try{
            $row=$stmt->fetch(\PDO::FETCH_ASSOC);
            if($row===false){
                if($stmt->errorCode()!=='00000')throw new \RuntimeException('Catalog query incomplete.');
                return null;
            }
            if($stmt->fetch(\PDO::FETCH_ASSOC)!==false)throw new \RuntimeException('Duplicate catalog identity.');
            if($stmt->errorCode()!=='00000')throw new \RuntimeException('Catalog query incomplete.');
            return self::withCategoryProof($row,$category);
        }finally{$stmt->closeCursor();}
    }
}
