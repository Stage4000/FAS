<?php
declare(strict_types=1);
require __DIR__.'/../../src/manuals/ReviewedViewText.php';
use FAS\Manuals\ReviewedViewText;
$checks=0;
function check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function images(int $n):array{return array_map(static fn($p)=>['width'=>16,'height'=>24,'bytes'=>58,'sha256'=>hash('sha256','synthetic raster '.$p)],range(1,$n));}
function bundle(array $images):array{return ['version'=>1,'manual_id'=>7,'source_sha256'=>str_repeat('a',64),'image_set_sha256'=>ReviewedViewText::pageSetHash($images),'approval'=>'reviewed-raster-ocr-v1','approval_reference'=>'synthetic visible pixels reviewed for test','pages'=>array_map(static fn($i)=>['page'=>$i+1,'image_sha256'=>$images[$i]['sha256'],'ocr_approved'=>true,'text'=>'ordinary text'],array_keys($images)),'outline'=>[]];}
function readBundle(array $b,array $i):ReviewedViewText{return ReviewedViewText::fromJson(json_encode($b,JSON_THROW_ON_ERROR),7,str_repeat('a',64),$i);}
function refused(callable $call,string $label):void{try{$call();}catch(Throwable $error){check(true,$label);return;}throw new RuntimeException('Accepted '.$label);}
$i=images(3);$b=bundle($i);
$b['pages'][0]['text']="Torque\u{00a0}specification\nvalue 25 N·m. Straße.";
$b['pages'][1]=['page'=>2,'image_sha256'=>$i[1]['sha256'],'ocr_approved'=>false,'text'=>null,'native_pdf_text'=>'OFF_CROP_HIDDEN_MARKER'];
$b['pages'][2]['text']='<script>literal plain text only</script>';
$b['outline']=[['approved'=>true,'page'=>3,'title'=>'Reviewed section','url'=>'https://example.invalid/private-pdf']];
$text=readBundle($b,$i);
check($text->hasText()&&$text->hasOutline(),'explicit reviewed capabilities available');
check($text->search("TORQUE specification\tvalue")['matches'][0]['page']===1,'split-line/NBSP phrase maps to original page');
check($text->search('STRASSE')['matches'][0]['page']===1,'Unicode case fold matches literal text');
check($text->page(2)===''&&$text->search('OFF_CROP_HIDDEN_MARKER')['matches']===[],'unapproved scan/native metadata never leaves server');
check($text->page(3)===$b['pages'][2]['text'],'plain text preserved without HTML interpretation');
check($text->outline()===[['page'=>3,'title'=>'Reviewed section']],'outline exposes only bounded numeric destination and label');
foreach(['source_sha256','image_set_sha256','approval','approval_reference'] as $field){$bad=$b;$bad[$field]=$field==='approval_reference'?'':'wrong';refused(static fn()=>readBundle($bad,$i),'stale/missing '.$field);}
$bad=$b;$bad['pages'][1]['text']='scan was not approved';refused(static fn()=>readBundle($bad,$i),'text on unapproved scan');
$bad=$b;$bad['pages'][0]['image_sha256']=str_repeat('f',64);refused(static fn()=>readBundle($bad,$i),'wrong rendered image identity');
$bad=$b;$bad['pages'][0]['ocr_approved']='true';refused(static fn()=>readBundle($bad,$i),'coerced page approval');
$bad=$b;$bad['pages'][0]['text']=str_repeat('x',32769);refused(static fn()=>readBundle($bad,$i),'oversized page');
$bad=$b;$bad['pages'][0]['text']="bad\0control";refused(static fn()=>readBundle($bad,$i),'control character text');
$bad=$b;$bad['outline'][0]['page']=4;refused(static fn()=>readBundle($bad,$i),'outside-book section');
$bad=$b;$bad['outline'][0]['approved']=false;refused(static fn()=>readBundle($bad,$i),'unapproved section');
refused(static fn()=>$text->page(0),'nonpositive page');
refused(static fn()=>$text->search('  '),'blank query');
refused(static fn()=>$text->search(str_repeat('x',101)),'query length bound');
$many=images(51);$mb=bundle($many);$hits=readBundle($mb,$many)->search('ordinary');
check(count($hits['matches'])===50&&$hits['truncated']===true,'bounded 50-page search result detects further matches');
array_pop($many);$mb=bundle($many);check(readBundle($mb,$many)->search('ordinary')['truncated']===false,'exactly fifty results not falsely truncated');
check($text->search('.*')['matches']===[],'search is literal rather than regex');
echo "$checks reviewed text policy/search checks passed\n";

require __DIR__.'/../../src/manuals/MachineViewSearch.php';
use FAS\Manuals\MachineViewSearch;
$images=images(3);$source=str_repeat('a',64);$manifest=str_repeat('b',64);
$machine=['version'=>1,'state'=>'unreviewed-machine-navigation','manual_id'=>7,
    'source_sha256'=>$source,'view_manifest_sha256'=>$manifest,'image_set_sha256'=>ReviewedViewText::pageSetHash($images),
    'pages'=>array_map(static fn($i)=>['page'=>$i+1,'image_sha256'=>$images[$i]['sha256'],'candidate_text'=>null],array_keys($images))];
$machine['pages'][0]['candidate_text']="Synthetic\u{00a0}phrase\nStraße";
$machine['pages'][2]['candidate_text']='<script>synthetic phrase</script>';
$load=static fn($b)=>MachineViewSearch::fromJson(json_encode($b,JSON_THROW_ON_ERROR),7,$source,$manifest,$images);
$search=$load($machine);
check($search->hasText(),'machine matches available');
check($search->search('SYNTHETIC PHRASE')===['pages'=>[1,3],'truncated'=>false],'only page destinations, no OCR text returned');
check($search->search('STRASSE')['pages']===[1],'unicode folding');
check($search->search('nomatch')['pages']===[],'no matches');
foreach(['state','source_sha256','view_manifest_sha256','image_set_sha256'] as $key){$bad=$machine;$bad[$key]='wrong';refused(fn()=>$load($bad),'machine binding '.$key);}
$bad=$machine;$bad['pages'][0]['image_sha256']=str_repeat('f',64);refused(fn()=>$load($bad),'machine wrong raster');
$bad=$machine;$bad['pages'][0]['candidate_text']=str_repeat('x',32769);refused(fn()=>$load($bad),'machine text bound');
$bad=$machine;$bad['pages'][0]['candidate_text']="bad\0data";refused(fn()=>$load($bad),'machine control bytes');
refused(fn()=>$search->search([]),'machine array query');
refused(fn()=>$search->search('x'),'machine short query');
refused(fn()=>$search->search(str_repeat('x',101)),'machine long query');
echo "$checks total reviewed and machine text policy/search checks passed\n";
