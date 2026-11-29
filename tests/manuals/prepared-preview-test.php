<?php
declare(strict_types=1);
require_once __DIR__.'/../../src/manuals/ManualPreparedPreview.php';
use FAS\Manuals\ManualStorage;
use FAS\Manuals\ManualPreparedPreview;
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'fas-preview-test-'.bin2hex(random_bytes(8));
mkdir($root);mkdir($root.'/private');mkdir($root.'/web');
function check($ok,$label){if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
function rejects(callable $action,$label){try{$action();}catch(Throwable $e){check(true,$label);return;}check(false,$label);}
try{
    file_put_contents($root.'/source.pdf',"%PDF-1.7\noriginal fixture\n%%EOF\n");
    file_put_contents($root.'/prepared.pdf',"%PDF-1.7\nindexed fixture\n%%EOF\n");
    file_put_contents($root.'/different.pdf',"%PDF-1.7\ndifferent fixture\n%%EOF\n");
    $storage=new ManualStorage($root.'/private',$root.'/web');
    $original=$storage->importLocal($root.'/source.pdf');
    $store=new ManualPreparedPreview($root.'/private',$root.'/web');
    check($store->readerFile($original)===$original,'missing optional preview keeps original');
    $receipt=$store->install($original,$root.'/prepared.pdf');
    $preview=$receipt['preview'];
    check($receipt['status']==='installed' && $store->readerFile($original)===$preview,'reviewed preview is source-bound');
    fclose($storage->openVerified($preview));
    check(hash_file('sha256',$root.'/private/'.$original['key'])===$original['sha256'],'original bytes are preserved');
    $repeat=$store->install($original,$root.'/prepared.pdf');
    check($repeat['status']==='reused' && count(glob($root.'/private/*.pdf'))===2,'exact retry creates no extra PDF');
    rejects(fn()=>$store->install($original,$root.'/different.pdf'),'different replacement is refused');
    $duplicate=$storage->importLocal($root.'/source.pdf');
    check($duplicate['sha256']===$original['sha256'] && $duplicate['key']!==$original['key'],'identical uploads retain independent storage identities');
    check($store->readerFile($duplicate)===$duplicate,'first preview does not block an identical second upload');
    $duplicateReceipt=$store->install($duplicate,$root.'/prepared.pdf');
    check($duplicateReceipt['preview']['key']!==$preview['key'] && $store->readerFile($duplicate)===$duplicateReceipt['preview'] && $store->readerFile($original)===$preview,'identical originals can have independent private previews');
    $manifest=$root.'/private/'.$original['key'].'.'.$original['sha256'].'.preview.json';
    $saved=file_get_contents($manifest);
    $wrong=$original;$wrong['key']=str_repeat('a',48).'.pdf';
    $wrongManifest=json_decode($saved,true,16,JSON_THROW_ON_ERROR);$wrongManifest['original']=$wrong;
    file_put_contents($manifest,json_encode($wrongManifest,JSON_THROW_ON_ERROR));
    rejects(fn()=>$store->readerFile($original),'mismatched manifest original identity is refused');
    file_put_contents($manifest,'{}');rejects(fn()=>$store->readerFile($original),'incomplete manifest fails closed');
    file_put_contents($manifest,$saved);
    file_put_contents($root.'/private/'.$preview['key'],"%PDF-1.7\nchanged\n");
    rejects(fn()=>$storage->openVerified($store->readerFile($original)),'corrupt preview is rejected before streaming');
    $manualMetadata=['manufacturer'=>'Test','years'=>'','title'=>'Test','model'=>'','language'=>''];
    $manualFileUrl='/admin/manuals-file.php?id=6&preview=1';$manualDownloadUrl='/admin/manuals-file.php?id=6';$manualBackUrl='/admin/manuals-edit.php?id=6';$manualFileBytes=100;$manualPreview=true;
    function manualsH($value){return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    ob_start();include __DIR__.'/../../includes/manual-reader.php';$html=ob_get_clean();
    check(strpos($html,'data-pdf-url="/admin/manuals-file.php?id=6&amp;preview=1"')!==false,'reader requests the optional preview');
    check(substr_count($html,'href="/admin/manuals-file.php?id=6"')===2,'download and no-script fallback retain the original');
    check(strpos(file_get_contents(__DIR__.'/../../manuals/file.php'),'ManualPreparedPreview')===false,'public PDF route does not select private previews');
}finally{
    foreach(glob($root.'/private/*') as $path)unlink($path);
    foreach(glob($root.'/*.pdf') as $path)unlink($path);
    rmdir($root.'/private');rmdir($root.'/web');rmdir($root);
}
