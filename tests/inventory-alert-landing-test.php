<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../src/marketing/InventoryAlertLanding.php';
use FAS\Marketing\InventoryAlertLanding as Landing;
$checks=0;
function check(bool $ok,string $reason):void{global $checks;if(!$ok)throw new RuntimeException($reason);$checks++;}
foreach (['confirm'=>'Confirm one-time alert','cancel'=>'Cancel one-time alert'] as $operation=>$label) {
    $r=Landing::response($operation);
    check($r['status']===200&&$r['headers']['Cache-Control']==='private, no-store','Private noncacheable page');
    check($r['headers']['Referrer-Policy']==='no-referrer'&&$r['headers']['X-Frame-Options']==='DENY'&&$r['headers']['X-Robots-Tag']==='noindex, nofollow','No referrer and framing');
    check(str_contains($r['headers']['Content-Security-Policy'],"connect-src 'self'")&&str_contains($r['headers']['Content-Security-Policy'],"form-action 'none'")&&!str_contains($r['headers']['Content-Security-Policy'],'unsafe-inline'),'Same-origin fixed CSP without inline code');
    check(str_contains($r['body'],'data-inventory-alert-operation="'.$operation.'"')&&str_contains($r['body'], 'disabled>'.$label.'<'),'Explicit initially disabled native button for exact action');
    check(str_contains($r['body'],'role="status"')&&str_contains($r['body'],'aria-live="polite"')&&str_contains($r['body'],'<noscript>'),'Accessible status and truthful no-JS fallback');
    check(str_contains($r['body'],'Opening this page does not complete your request.')&&!str_contains($r['body'],'token=')&&!str_contains($r['body'],'https:'),'No raw capability, external URL, or auto-activation markup');
}
try{Landing::response('invalid" onclick="alert(1)');throw new RuntimeException('Unknown action accepted');}
catch(InvalidArgumentException $e){check(true,'Unsupported action rejected before HTML');}
echo "PASS $checks dormant landing response checks; no production route or sender.\n";
