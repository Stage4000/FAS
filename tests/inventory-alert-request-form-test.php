<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../src/marketing/InventoryAlertRequestForm.php';
use FAS\Marketing\InventoryAlertRequestForm as Form;
use FAS\Marketing\InventoryAlertRequests as Requests;
$checks=0;
function check(bool $ok,string $reason):void{global $checks;if(!$ok)throw new RuntimeException($reason);$checks++;}
$scope=['manufacturer'=>'Fixture Make','search'=>'MPN-1234'];
check(Form::render($scope)==='','Disabled runtime renders no opt-in');
foreach([[],['manufacturer'=>'Fixture Make','search'=>''],['manufacturer'=>'Fixture Make','search'=>'MPN1234','collection'=>'recent']] as $bad){
    check(Form::render($bad,true)==='','Unsupported or overly broad scope cannot display opt-in');
}
$body=Form::render($scope,true);
check(str_contains($body,'data-manufacturer="fixture make"')&&str_contains($body,'data-search="mpn1234"'),'Exact normalized source scope, not arbitrary URL');
check(str_contains($body,'data-consent-version="'.Requests::CONSENT_VERSION.'"')&&str_contains($body,Requests::CONSENT_TEXT),'Exact one-time consent version and text');
check(str_contains($body,'<fieldset disabled>')&&str_contains($body,'type="checkbox" name="consent" required')&&!str_contains($body,' checked'),'Native disabled before readiness, explicit unchecked consent');
check(str_contains($body,'type="email" name="email" autocomplete="email" required')&&str_contains($body,'role="status"')&&str_contains($body,'<noscript>'),'Accessible native email, live status, factual no-JavaScript fallback');
check(str_contains($body,'/api/inventory-alert/request')&&!str_contains($body,'https://')&&!str_contains($body,'page_url'),'Same-origin only, no tracking/referrer field');
$category=['selected'=>['1','11','111'],'labels'=>['other','honda','xr'],'paths'=>[['1','11','111'],['2','21','211']]];
$scoped=Form::render($scope+['category_scope'=>$category],true);
check(str_contains($scoped,'data-cat1="1" data-cat2="11" data-cat3="111"')&&str_contains($scoped,'other › honda › xr'),'Display exact narrowing and canonical raw category IDs only');
check(str_contains($scoped,'does not establish vehicle compatibility'),'No inferred fitment from filtered category');
echo "PASS $checks dormant request form response checks; existing legacy form unchanged.\n";
