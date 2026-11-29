<?php
require_once __DIR__.'/manuals-common.php';
try{$manual=$manualsRepo->getAdmin(manualsId(),(int)$admin['id']);if(!$manual){http_response_code(404);exit('Manual not found.');}$file=$manual['file'];if(($_GET['preview']??null)==='1'){require_once __DIR__.'/../src/manuals/ManualPreparedPreview.php';$file=(new \FAS\Manuals\ManualPreparedPreview(manualsConfig()['storage_path']??'',dirname(__DIR__)))->readerFile($file);}manualsStream($file,$manual['draft']['title']);}
catch(Throwable $e){error_log('Private PDF unavailable: '.$e->getMessage());http_response_code(503);exit('The PDF is temporarily unavailable.');}
