<?php
declare(strict_types=1);
namespace FAS\Marketing;

require_once __DIR__.'/../utils/CatalogCategoryGroups.php';
use FAS\Utils\CatalogCategoryGroups;

/** Derive an exact, finite category narrowing from a server-owned source taxonomy. */
final class InventoryAlertCategoryScope
{
    private static function id(mixed $value):string
    {
        if((!is_int($value)&&!is_string($value))||!preg_match('/^[1-9][0-9]{0,17}$/D',(string)$value)){
            throw new \InvalidArgumentException('Invalid category identity.');
        }
        return (string)$value;
    }

    private static function name(mixed $value):string
    {
        if(!is_string($value)||trim($value)===''||strlen($value)>255||preg_match('//u',$value)!==1
            ||preg_match('/[\x00-\x1f\x7f]/',$value))throw new \InvalidArgumentException('Unavailable category name.');
        // Match public sibling grouping, not a lossy slug or name-only lookup.
        return strtolower(trim($value));
    }

    private static function index(array $nodes,array $parents,array $labels,array &$index,int &$seen):void
    {
        if(count($parents)>=3&&$nodes)throw new \InvalidArgumentException('Unsupported category depth.');
        foreach($nodes as $node){
            if(++$seen>10000||!is_array($node)||!isset($node['id'],$node['name'])||!is_array($node['children']??[])){
                throw new \InvalidArgumentException('Invalid or oversized source category tree.');
            }
            $id=self::id($node['id']);$name=self::name($node['name']);
            if(isset($index[$id]))throw new \InvalidArgumentException('Ambiguous source category identity.');
            $path=[...$parents,$id];$titles=[...$labels,$name];
            $index[$id]=['path'=>$path,'labels'=>$titles];
            self::index($node['children']??[],$path,$titles,$index,$seen);
        }
    }

    /** Only server-derived alias groups; contradictory/unknown paths never use a permissive fallback. */
    public static function resolve(array $requested,array $rawTree):array
    {
        if(!$requested||array_diff(array_keys($requested),['cat1','cat2','cat3']))throw new \InvalidArgumentException('Category selection required.');
        $request=[null,null,null];$level=-1;
        foreach(['cat1','cat2','cat3'] as $i=>$key){
            if(array_key_exists($key,$requested)){
                $request[$i]=self::id($requested[$key]);$level=$i;
            }
        }
        $index=[];$seen=0;self::index($rawTree,[],[],$index,$seen);
        if($level<0||!isset($index[$request[$level]])||count($index[$request[$level]]['path'])!==$level+1){
            throw new \InvalidArgumentException('Unknown source category.');
        }
        $selection=CatalogCategoryGroups::selection(CatalogCategoryGroups::groupSiblings($rawTree),$request);
        $chosen=[];$aliases=[];
        for($i=0;$i<=$level;$i++){
            $group=$selection['scope'][$i];
            if(!is_array($group)||!$group||count($group)>500)throw new \InvalidArgumentException('Unverified category group.');
            $aliases[$i]=array_map([self::class,'id'],$group);$chosen[$i]=self::id($selection['selected'][$i]);
            if($request[$i]!==null&&!in_array($request[$i],$aliases[$i],true))throw new \InvalidArgumentException('Contradictory category ancestry.');
        }
        $paths=[];$labels=null;
        foreach($aliases[$level] as $id){
            $source=$index[$id]??null;
            if(!$source||count($source['path'])!==$level+1)throw new \InvalidArgumentException('Unverified source ancestry.');
            foreach($source['path'] as $i=>$parent){
                if(!in_array($parent,$aliases[$i],true))throw new \InvalidArgumentException('Conflicting source ancestry.');
            }
            if($labels!==null&&$labels!==$source['labels'])throw new \InvalidArgumentException('Unequal category labels.');
            $labels=$source['labels'];$paths[]=$source['path'];
        }
        return self::canonical(['selected'=>$chosen,'labels'=>$labels,'paths'=>$paths]);
    }

    /** Deterministic immutable snapshot; independently re-resolve against current taxonomy before use. */
    public static function canonical(array $value):array
    {
        if(count($value)!==3||array_diff(array_keys($value),['selected','labels','paths'])
            ||!is_array($value['selected']??null)||!is_array($value['labels']??null)||!is_array($value['paths']??null)
            ||!array_is_list($value['selected'])||!array_is_list($value['labels'])||!array_is_list($value['paths'])){
            throw new \InvalidArgumentException('Invalid category scope.');
        }
        $depth=count($value['selected']);
        if($depth<1||$depth>3||count($value['labels'])!==$depth||!$value['paths']||count($value['paths'])>500){
            throw new \InvalidArgumentException('Invalid category scope depth.');
        }
        $selected=array_map([self::class,'id'],$value['selected']);$labels=array_map([self::class,'name'],$value['labels']);
        $paths=[];$identities=[];
        foreach($value['paths'] as $path){
            if(!is_array($path)||!array_is_list($path)||count($path)!==$depth)throw new \InvalidArgumentException('Invalid category ancestry.');
            $ids=array_map([self::class,'id'],$path);$key=implode(':',$ids);
            if(isset($paths[$key])||isset($identities[$ids[$depth-1]]))throw new \InvalidArgumentException('Duplicate category ancestry.');
            $paths[$key]=$ids;$identities[$ids[$depth-1]]=true;
        }
        foreach($selected as $i=>$id){
            if(!in_array($id,array_column($paths,$i),true))throw new \InvalidArgumentException('Selected category is outside scoped paths.');
        }
        ksort($paths,SORT_STRING);
        return ['selected'=>$selected,'labels'=>$labels,'paths'=>array_values($paths)];
    }

    public static function request(array $category):array
    {
        $category=self::canonical($category);$result=[];
        foreach($category['selected'] as $i=>$id)$result['cat'.($i+1)]=$id;
        return $result;
    }

    /** Any change in selected source aliases, names or ancestry fails closed, never broadens an existing request. */
    public static function assertCurrent(array $category,array $rawTree):void
    {
        if(self::canonical($category)!==self::resolve(self::request($category),$rawTree)){
            throw new \RuntimeException('Category scope changed; fresh explicit request required.');
        }
    }

    public static function fingerprint(array $category):string
    {
        return hash('sha256',json_encode(self::canonical($category),JSON_THROW_ON_ERROR));
    }

    /** Full exact source ancestry, not merely an alias at the deepest level. */
    public static function includes(array $category,array $row):bool
    {
        $category=self::canonical($category);$rowPath=[];
        try{
            foreach($category['selected'] as $i=>$id)$rowPath[]=self::id($row['ebay_store_cat'.($i+1).'_id']??null);
        }catch(\InvalidArgumentException $e){return false;}
        return in_array($rowPath,$category['paths'],true);
    }
}
