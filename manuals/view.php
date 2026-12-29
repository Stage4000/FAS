<?php
require_once __DIR__.'/../src/manuals/view-http.php';
manualsViewNoStore();

try {
    $id=manualsViewPositive($_GET['id']??null);
    if($id===null) throw new OutOfBoundsException('Manual not found');
    [$manual,$view]=manualsPublishedView($id);
    $manualTextReady=false;$manualOutlineReady=false;
    try{$text=$view->reviewedText();$manualTextReady=$text->hasText();$manualOutlineReady=$text->hasOutline();}catch(Throwable $error){}
}catch(Throwable $e){http_response_code(404);exit('Manual not found.');}
$manualMetadata=$manual['metadata'];$manualViewId=(int)$manual['id'];$manualBackUrl='/manuals/';$manualPreview=false;
$pageTitle=$manualMetadata['title'];$pageDescription=$manualMetadata['description'];$canonicalUrl='/manuals/view.php?id='.$manual['id'];
$extraHeadMeta='<link rel="stylesheet" href="/public/css/manuals.css?v=20261228-branded-cover1">';
include __DIR__.'/../includes/header.php';include __DIR__.'/../includes/manual-reader.php';include __DIR__.'/../includes/footer.php';
