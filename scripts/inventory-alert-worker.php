<?php
declare(strict_types=1);
// A request to the public document root never loads the actual worker binding.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../src/marketing/InventoryAlertWorker.php';

function fasInventoryAlertWorkerRun(array $argv):int
{
    $out=['status'=>'unavailable'];$level=ob_get_level();ob_start();
    set_error_handler(static function(){throw new ErrorException('Private inventory worker unavailable.');});
    try{
        $action=$argv[1]??null;$after=0;
        if($action==='dispatch'&&count($argv)===4&&preg_match('/^--after=(0|[1-9][0-9]{0,15})$/D',$argv[2],$m)
            &&preg_match('/^--limit=([1-9][0-9]{0,2})$/D',$argv[3],$n)){$after=(int)$m[1];$limit=(int)$n[1];if($limit>100)throw new RuntimeException('Bounds.');}
        elseif($action==='maintain'&&count($argv)===3&&preg_match('/^--limit=([1-9][0-9]{0,2})$/D',$argv[2],$n)){$limit=(int)$n[1];if($limit>500)throw new RuntimeException('Bounds.');}
        else throw new RuntimeException('Explicit private action and bounds required.');
        $path=getenv('FAS_INVENTORY_ALERT_WORKER_BOOTSTRAP');
        $root=realpath(dirname(__DIR__));$file=is_string($path)&&$path!==''?realpath($path):false;
        if($root===false||$file===false||$file!==$path||!is_file($file)||!str_ends_with($file,'.php')||
            str_starts_with($file,$root.DIRECTORY_SEPARATOR))throw new RuntimeException('Invalid private worker binding.');
        for($part=$file;dirname($part)!==$part;$part=dirname($part))if(is_link($part))throw new RuntimeException('Linked binding.');
        $worker=require $file;
        if(!$worker instanceof FAS\Marketing\InventoryAlertWorker||ob_get_level()!==$level+1||ob_get_length()!==0)
            throw new RuntimeException('Invalid private worker binding.');
        $out=$action==='dispatch'?$worker->dispatch($after,$limit):$worker->maintain($limit);
    }catch(Throwable $error){$out=['status'=>'unavailable'];}
    finally{restore_error_handler();while(ob_get_level()>$level)ob_end_clean();}
    echo json_encode($out,JSON_THROW_ON_ERROR)."\n";
    return in_array($out['status']??null,['checked','maintained'],true)?0:1;
}
exit(fasInventoryAlertWorkerRun($argv));
