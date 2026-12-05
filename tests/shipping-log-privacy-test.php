<?php
namespace FAS\Integrations {
function curl_init(){return new \stdClass();}
function curl_setopt($c,$k,$v){if($k===CURLOPT_POSTFIELDS && !str_contains($v,'PRIVATE_TEST_MARKER')) throw new \Exception('Request changed'); return true;}
function curl_exec($c){return '{"message":"PRIVATE_TEST_MARKER","courier":"USPS"}';}
function curl_getinfo($c,$k){return $GLOBALS['fake_status'];}
function curl_errno($c){return 0;}
function curl_error($c){return '';}
function curl_close($c){}
}
namespace {
require dirname(__DIR__).'/src/integrations/EasyShipAPI.php';
require dirname(__DIR__).'/src/utils/SyncLogger.php';
$fixtureLog = tempnam(sys_get_temp_dir(), 'fas-shipping-log-test-');
if (!is_string($fixtureLog)) throw new RuntimeException('Test log unavailable');
register_shutdown_function(static fn() => unlink($fixtureLog));
ini_set('error_log', $fixtureLog);
$s=new \FAS\Integrations\EasyShipAPI(['easyship'=>['api_key'=>'fake-token','platform_name'=>'test']]);
$m=new \ReflectionMethod($s,'makeRequest');
foreach([200,422] as $status){
 $GLOBALS['fake_status']=$status;
 $r=$m->invoke($s,'POST','/rates',['destination'=>'PRIVATE_TEST_MARKER']);
 if(($r['courier']??null)!=='USPS') throw new \Exception('Provider result changed');
}
\FAS\Utils\SyncLogger::init();
\FAS\Utils\SyncLogger::logWarning('PRIVATE_TEST_MARKER');
\FAS\Utils\SyncLogger::logError('PRIVATE_TEST_MARKER',new \Exception('PRIVATE_TEST_MARKER'));
\FAS\Utils\SyncLogger::logPhpError(E_WARNING,'PRIVATE_TEST_MARKER','PRIVATE_TEST_MARKER',1);
\FAS\Utils\SyncLogger::finalize();
$log=file_get_contents($fixtureLog);
if(str_contains($log,'PRIVATE_TEST_MARKER') || !str_contains($log,'HTTP 422') || !str_contains($log,'PHP diagnostic severity') || file_exists(dirname(__DIR__).'/log.txt')) throw new \Exception('Logging regression');
echo "PASS: simulated 200 and 422, provider results unchanged, no private markers or storefront log\n";
}