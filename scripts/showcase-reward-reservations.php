<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../src/config/Database.php';
require_once __DIR__.'/../src/payments/ShowcaseRewardReservations.php';
use FAS\Payments\ShowcaseRewardReservations;
try {
    if ($argc===2 && $argv[1]==='--initialize') {
        $config=require __DIR__.'/../src/config/config.php';
        $path=$config['database']['path']??null;
        if(!is_string($path)||!is_file($path))throw new RuntimeException();
        ShowcaseRewardReservations::initialize(\FAS\Config\Database::getInstance()->getConnection());
        echo "Private reward reservation storage initialized. No reward enabled or allocated.\n";
    } elseif ($argc===3 && $argv[1]==='--review' && preg_match('/\A[1-9][0-9]{0,8}\z/D',$argv[2])) {
        // No implicit order or private proof connection, write or release.
        $config=require __DIR__.'/../src/config/config.php';
        $path=$config['database']['path']??null;
        if(!is_string($path)||!is_file($path)||!defined('PDO::SQLITE_OPEN_READONLY'))throw new RuntimeException();
        $db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY]);
        echo json_encode(ShowcaseRewardReservations::review($db,(int)$argv[2]),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
    } else {fwrite(STDERR,"Usage: --initialize | --review ORDER_ID\n");exit(2);}
} catch(Throwable $e){fwrite(STDERR,"Private reward operation unavailable. No release or provider request was made.\n");exit(1);}
