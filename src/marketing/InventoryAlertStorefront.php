<?php
declare(strict_types=1);
namespace FAS\Marketing;

require_once __DIR__.'/InventoryAlertRequestForm.php';

/** Read-only visibility decision. The private writer is never loaded by catalog GET/AJAX. */
final class InventoryAlertStorefront
{
    public static function approved(string $checkoutRoot,array $server):bool
    {
        // This independent operator flag is set only after the real endpoint and
        // sender acceptance. Neither a client header nor a database row enables it.
        if(getenv('FAS_INVENTORY_ALERT_STOREFRONT')!=='1'||!in_array($server['HTTPS']??'', ['on','1'],true))return false;
        $bootstrap=getenv('FAS_INVENTORY_ALERT_BOOTSTRAP');
        if(!is_string($bootstrap)||$bootstrap==='')return false;
        $root=realpath($checkoutRoot);$path=realpath($bootstrap);
        if($root===false||$path===false||$bootstrap!==$path||!is_file($path)||!str_ends_with($path,'.php')||$path===$root||str_starts_with($path,$root.DIRECTORY_SEPARATOR))return false;
        for($part=$bootstrap;dirname($part)!==$part;$part=dirname($part))if(is_link($part))return false;
        return true;
    }

    /** All additional narrowing must be represented exactly, otherwise preserve legacy capture. */
    public static function scope(array $query,array $taxonomy,int $count,bool $includeHidden):?array
    {
        if($count!==0||$includeHidden)return null;
        // AJAX include_sidebar and default pagination are presentation only.
        // Do not silently drop homepage/collection/model/hidden or arbitrary fields.
        $allowed=['manufacturer','search','page','include_sidebar','cat1','cat2','cat3'];
        $extra=array_diff(array_keys($query),$allowed);
        if($extra)return null;
        foreach($query as $key=>$value)if(!is_string($value))return null;
        if(isset($query['page'])&&!in_array($query['page'],['','1'],true))return null;
        if(isset($query['include_sidebar'])&&!in_array($query['include_sidebar'],['','0','1'],true))return null;
        $input=['manufacturer'=>$query['manufacturer']??null,'search'=>$query['search']??null];
        $categories=[];
        foreach(['cat1','cat2','cat3'] as $key)if(isset($query[$key])&&$query[$key]!=='')$categories[$key]=$query[$key];
        try{
            if($categories)$input['category_scope']=InventoryAlertCategoryScope::resolve($categories,$taxonomy);
            return InventoryAlertMatch::scope($input);
        }catch(\Throwable $e){return null;}
    }

    public static function render(array $query,array $taxonomy,int $count,bool $includeHidden,bool $approved):string
    {
        if(!$approved)return '';
        $scope=self::scope($query,$taxonomy,$count,$includeHidden);
        return $scope===null?'':InventoryAlertRequestForm::render($scope,true);
    }
}
