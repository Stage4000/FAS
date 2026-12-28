<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../src/marketing/InventoryAlertMessage.php';
use FAS\Marketing\InventoryAlertMessage as Message;
$checks=0;
function check(bool $ok,string $reason):void{global $checks;if(!$ok)throw new RuntimeException($reason);$checks++;}
function rejects(callable $f,string $reason):void{try{$f();}catch(InvalidArgumentException $e){check(true,$reason);return;}throw new RuntimeException($reason);}
$message=new Message('https://fixture.example.invalid');
$scope=['manufacturer'=>'Fixture Make','search'=>' MPN-1234 '];
$confirm=str_repeat('a',64);$cancel=str_repeat('b',64);
$v=$message->verification($scope,$confirm,$cancel);$a=$message->available($scope);
check($v['subject']==='Confirm your one-time inventory alert'&&$a['subject']==='New inventory matched your one-time alert','Exact separate verification and availability subjects');
foreach([$v,$a] as $m){
    check(array_keys($m)===['subject','text']&&strlen($m['text'])<2000&&!str_contains($m['text'],'@'),'Bounded plain text without recipient or additional header');
    check(str_contains($m['text'],'https://fixture.example.invalid/products?manufacturer=fixture%20make&search=mpn1234'),'Canonical exact same-origin catalog destination');
}
check(str_contains($v['text'],'/inventory-alert/confirm#'.$confirm)&&str_contains($v['text'],'/inventory-alert/cancel#'.$cancel),'Distinct capabilities remain in fragments only');
check(str_contains($v['text'],'explicitly confirm')&&str_contains($v['text'],'explicitly cancel'),'No automatic link processing instruction');
check(str_contains($v['text'],'does not subscribe you to marketing'),'Verification purpose cannot become promotional opt-in');
check(!str_contains($a['text'],$confirm)&&!str_contains($a['text'],$cancel)&&str_contains($a['text'],'Availability and price can change'),'One-time notice does not disclose capabilities or guarantee stock');
foreach([
    'http://fixture.example.invalid','https://fixture.example.invalid/','https://fixture.example.invalid?x=1','https://fixture.example.invalid#x',
    'https://fixture.example.invalid/path','https://user@fixture.example.invalid','https://fixture.example.invalid:443','https://FIXTURE.example.invalid',
    'https://fixture.example.invalid.','https://127.0.0.1','https://other invalid','https://singlehost',
] as $origin)rejects(fn()=>new Message($origin),'Unsafe or noncanonical origin cannot authorize rendered links');
foreach([['bad',$cancel],[$confirm,$confirm],[$confirm."\n",$cancel],[$confirm,str_repeat('C',64)]] as [$c,$x]){
    rejects(fn()=>$message->verification($scope,$c,$x),'Malformed or overlapping capability fails closed');
}
rejects(fn()=>$message->available($scope+['url'=>'https://hostile.invalid']),'No submitted URL used in outbound message');
$trusted=['selected'=>['1'],'labels'=>['other'],'paths'=>[['1'],['2']]];
$scoped=$message->available($scope+['category_scope'=>$trusted]);
check(str_contains($scoped['text'],'https://fixture.example.invalid/products?manufacturer=fixture%20make&search=mpn1234&cat1=1'),'Category narrowing retained in actual canonical notice link');
echo "PASS $checks dormant one-time message checks; no real recipient, route or provider.\n";
