<?php
declare(strict_types=1);
// Direct HTTP access never loads private configuration or worker files.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../src/payments/PaidOrderNoticeWorker.php';

function fasPaidNoticeWorkerRun(array $argv):int
{
    $fallback=['status'=>'unavailable'];$level=ob_get_level();ob_start();
    try{
        if(count($argv)!==4||!preg_match('/^--after=(0|[1-9][0-9]{0,15})$/D',$argv[1],$after)||!preg_match('/^--limit=([1-9][0-9]{0,2})$/D',$argv[2],$limit)||
            !preg_match('/^--hold-age=([1-9][0-9]{1,4})$/D',$argv[3],$age))throw new RuntimeException('Explicit worker bounds required.');
        $bootstrap=getenv('FAS_PAID_ORDER_NOTICE_WORKER_BOOTSTRAP');
        if(!is_string($bootstrap)||$bootstrap==='')throw new RuntimeException('Worker not configured.');
        $root=realpath(dirname(__DIR__));$private=realpath($bootstrap);
        if($root===false||$private===false||$private!==$bootstrap||!is_file($private)||!str_ends_with($private,'.php')||str_starts_with($private,$root.DIRECTORY_SEPARATOR))throw new RuntimeException('Invalid private worker binding.');
        for($part=$bootstrap;dirname($part)!==$part;$part=dirname($part))if(is_link($part))throw new RuntimeException('Linked binding.');
        $worker=require $private;
        if(!$worker instanceof FAS\Payments\PaidOrderNoticeWorker||ob_get_level()!==$level+1||ob_get_length()!==0)throw new RuntimeException('Invalid worker binding.');
        $result=$worker->batch((int)$after[1],(int)$limit[1],(int)$age[1]);
    }catch(Throwable $error){$result=$fallback;}
    finally{while(ob_get_level()>$level)ob_end_clean();}
    echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
    return ($result['status']??null)==='processed'?0:1;
}
exit(fasPaidNoticeWorkerRun($argv));
