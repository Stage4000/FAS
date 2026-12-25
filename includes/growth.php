<?php
declare(strict_types=1);
require_once __DIR__.'/security.php';
require_once __DIR__.'/../src/marketing/Growth.php';
function fas_growth(): \FAS\Marketing\Growth {
    static $growth;
    if($growth)return $growth;
    require_once __DIR__.'/../src/config/Database.php';
    require_once __DIR__.'/product-merchandising.php';
    $config=require __DIR__.'/../src/config/config.php';
    return $growth=\FAS\Marketing\Growth::open(\FAS\Config\Database::getInstance()->getConnection(),$config['site']??[],static function(array $p): ?array {
        $priceInfo=fasProductDisplayPrice($p);
        if($priceInfo===null)return null;
        $identifiers=\FAS\Utils\ProductIdentifierOutput::forProduct($p,(string)($p['manufacturer']??''),(string)($p['model']??''));
        return ['price'=>$priceInfo['effective_price'],
            'free_shipping'=>\FAS\Utils\ShippingRules::productQualifiesForFreeShipping($p),
            'image'=>fasProductImagePath($p['image_url']??null),'image_alt'=>\FAS\Utils\ProductAltText::forProductImage($p),
            'manufacturer'=>$identifiers['brand'],'source'=>(string)($p['source']??'')];
    });
}
