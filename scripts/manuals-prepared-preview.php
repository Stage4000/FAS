<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../src/manuals/bootstrap.php';
require_once __DIR__.'/../src/manuals/ManualPreparedPreview.php';
try {
    $id = filter_var($argv[1]??null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if (!$id || count($argv)!==3) throw new RuntimeException('Usage: php scripts/manuals-prepared-preview.php ID REVIEWED_PDF');
    $repo = new \FAS\Manuals\ManualLibrary(manualsDatabase(), static function(){return true;});
    $manual = $repo->getAdmin($id, 1);
    if (!$manual) throw new RuntimeException('The manual does not exist.');
    $store = new \FAS\Manuals\ManualPreparedPreview(manualsConfig()['storage_path']??'', dirname(__DIR__));
    $receipt = $store->install($manual['file'], $argv[2]);
    echo json_encode(['manual_id'=>$id]+$receipt, JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $e) { fwrite(STDERR, 'Private preview installation failed: '.$e->getMessage()."\n"); exit(1); }
