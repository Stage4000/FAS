<?php
declare(strict_types=1);

// Exact, sessionless public boundary. No runtime binding or provider ships.
require_once __DIR__.'/src/marketing/InventoryAlertHttp.php';
use FAS\Marketing\InventoryAlertHttp;

$entryLevel=ob_get_level(); ob_start();
$fallback=static fn(int $status,string $message):array=>['status'=>$status,'headers'=>[
    'Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'private, no-store','Pragma'=>'no-cache',
    'Referrer-Policy'=>'no-referrer','X-Content-Type-Options'=>'nosniff','X-Frame-Options'=>'DENY',
    'X-Robots-Tag'=>'noindex, nofollow','Content-Security-Policy'=>"default-src 'none'; frame-ancestors 'none'; base-uri 'none'",
],'body'=>json_encode(['message'=>$message],JSON_THROW_ON_ERROR)];
$response=$fallback(404,'Not found.');
try {
    $uri=$_SERVER['REQUEST_URI']??'';
    // Do not normalize percent-encoded, duplicated or alias route spellings.
    $path=is_string($uri)?explode('?',$uri,2)[0]:'';
    $exact=in_array($path,['/inventory-alert/confirm','/inventory-alert/cancel','/api/inventory-alert/request','/api/inventory-alert/confirm','/api/inventory-alert/cancel'],true);
    $bootstrap=getenv('FAS_INVENTORY_ALERT_BOOTSTRAP');
    if($exact&&is_string($bootstrap)&&$bootstrap!=='') {
        if(!in_array($_SERVER['HTTPS']??'', ['on','1'],true)){
            $response=$fallback(403,'A secure connection is required.');
        }else{
            $root=realpath(__DIR__);$private=realpath($bootstrap);
            // Only an operator-supplied canonical private PHP file; no header or request configuration.
            if($root===false||$private===false||$private!==$bootstrap||!is_file($private)||!str_ends_with($private,'.php')||
                $private===$root||str_starts_with($private,$root.DIRECTORY_SEPARATOR))throw new RuntimeException('Invalid private runtime.');
            for($part=$bootstrap;dirname($part)!==$part;$part=dirname($part))if(is_link($part))throw new RuntimeException('Linked runtime.');
            if(session_status()!==PHP_SESSION_NONE||headers_sent())throw new RuntimeException('Unexpected session state.');
            $app=require $private;
            if(session_status()!==PHP_SESSION_NONE||headers_sent()||ob_get_level()!==$entryLevel+1||ob_get_length()!==0)throw new RuntimeException('Invalid runtime response.');
            if($app!==null){
                if(!$app instanceof InventoryAlertHttp)throw new RuntimeException('Invalid private application.');
                $body=file_get_contents('php://input',false,null,0,4097);
                if($body===false)throw new RuntimeException('Request unavailable.');
                $response=$app->dispatch($path,$_SERVER,$body);
            }
        }
    }
}catch(Throwable $error){
    $response=$fallback(503,'The request is temporarily unavailable.');
}finally{
    if(session_status()===PHP_SESSION_ACTIVE)session_abort();
    while(ob_get_level()>$entryLevel)ob_end_clean();
}
header_remove();http_response_code($response['status']);
// Globals apply to both standalone landing HTML and JSON, without inherited cookies or cache state.
header('Cache-Control: private, no-store');header('Pragma: no-cache');header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');header('X-Frame-Options: DENY');header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
foreach($response['headers'] as $name=>$value)header($name.': '.$value);
echo $response['body'];
