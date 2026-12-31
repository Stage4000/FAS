<?php
declare(strict_types=1);
require_once __DIR__.'/../src/translation/ListingTranslation.php';
use FAS\Translation\{ListingTranslation,TranslationSettings,TranslationLanguage};

function translationCheck(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
    echo "PASS $message\n";
}
function translationThrows(callable $fn,string $message): void {
    try { $fn(); } catch (Throwable $e) { translationCheck(true,$message); return; }
    throw new RuntimeException($message);
}
$dir=sys_get_temp_dir().'/fas-translation-test-'.bin2hex(random_bytes(8));
putenv('FAS_TRANSLATION_PRIVATE_DIR='.$dir);
$input=['provider'=>'google','enabled'=>'1','api_key'=>'synthetic_test_translation_key_abc123','daily_limit'=>'10000','monthly_limit'=>'100000'];
$key=$input['api_key'];
$calls=0;
$provider=static function(array $provided,string $lang,array $strings) use (&$calls,$key): array {
    $calls++;
    if ($provided['api_key']!==$key || $lang!=='es') throw new RuntimeException('Unexpected fixture request');
    return array_map(static fn(string $value): string=>'ES '.$value,$strings);
};
$client=new ListingTranslation($provider);
try {
    $settings=TranslationSettings::storefront();
    translationCheck($settings['api_key']==='' && !is_dir($dir),'Absent private settings stay dormant without writing storage');
    translationCheck(TranslationLanguage::choose($settings,['lang'=>'es'],[])==='en'
        && TranslationLanguage::suggest($settings,[],['HTTP_ACCEPT_LANGUAGE'=>'fr'])==='en'
        && $client->listing($settings,'es','Fixture title','Fixture notes')===null && $calls===0,
        'No key means no language selection, detection or provider requests');
    translationThrows(fn()=>TranslationSettings::save([...$input,'api_key'=>'bad key']), 'Invalid keys are rejected');
    TranslationSettings::save(array_diff_key($input,['enabled'=>true]));
    translationCheck(!TranslationSettings::enabled(TranslationSettings::read()),'Saving credentials does not enable provider');
    TranslationSettings::save($input);
    $settings=TranslationSettings::read();
    translationCheck($settings['api_key']===$key && !$settings['auto_detect'],'Explicit saved key does not turn on detection');
    translationCheck((fileperms($dir.'/settings.json')&0077)===0,'Settings stay owner-only');
    translationCheck(TranslationLanguage::choose($settings,['lang'=>['es']],[])==='en'
        && TranslationLanguage::choose($settings,['lang'=>'xx'],[])==='en'
        && TranslationLanguage::choose($settings,[],['HTTP_ACCEPT_LANGUAGE'=>'es'])==='en',
        'Malformed, unsupported and unsolicited language requests remain English');
    TranslationSettings::save([...$input,'api_key'=>'','auto_detect'=>'1']);
    $settings=TranslationSettings::read();
    translationCheck($settings['api_key']===$key && $settings['auto_detect'],'Blank key retains secret and detection is explicitly configured');
    translationCheck(TranslationLanguage::suggest($settings,[],['HTTP_ACCEPT_LANGUAGE'=>'fr;q=0.2, es-MX;q=0.8'])==='es'
        && TranslationLanguage::suggest($settings,[],['HTTP_ACCEPT_LANGUAGE'=>'zh-Hant, en;q=0.5'])==='en'
        && TranslationLanguage::suggest($settings,['lang'=>'en'],['HTTP_ACCEPT_LANGUAGE'=>'es'])==='en'
        && TranslationLanguage::choose($settings,[],['HTTP_ACCEPT_LANGUAGE'=>'es'])==='en',
        'Browser preference may preselect but does not select a billable translation; English wins');
    translationCheck($client->listing($settings,'en','Fixture title','Fixture notes')===null && $calls===0 && !file_exists($dir.'/catalog.sqlite'),
        'English never opens billing storage or invokes the provider');
    $translated=$client->listing($settings,'es','Fixture title','Fixture notes');
    translationCheck($translated===['title'=>'ES Fixture title','notes'=>'ES Fixture notes'] && $calls===1,'A supported explicit translation passes only the public title and notes');
    translationCheck($client->listing($settings,'es','Fixture title','Fixture notes')===$translated && $calls===1,'Exact repeated text is served from the local cache');
    translationCheck($client->listing($settings,'es','Fixture title','New eBay notes')['notes']==='ES New eBay notes' && $calls===2,'Changed listing text invalidates its cache key');
    $db=new PDO('sqlite:'.$dir.'/catalog.sqlite');
    $used=(int)$db->query('SELECT SUM(characters) FROM reservations')->fetchColumn();
    translationCheck($used===mb_strlen('Fixture titleFixture notesFixture titleNew eBay notes'),'Only uncached input characters are reserved');
    translationCheck((fileperms($dir.'/catalog.sqlite')&0077)===0,'Cache and ledger stay owner-only');
    translationCheck($client->listing($settings,'es','Oversize',str_repeat('x',12001))===null && $calls===2,'Oversize content never causes a provider request');
    translationCheck($client->listing($settings,'es','Quota',str_repeat('x',10000))===null && $calls===2,'Daily character allowance is enforced before network calls');
    $monthly=$db->prepare('INSERT INTO reservations(day,characters) VALUES(?,?) ON CONFLICT(day) DO UPDATE SET characters=excluded.characters');
    $monthly->execute([gmdate('Y-m-01'),100000]);
    translationCheck($client->listing($settings,'es','Month quota','New')===null && $calls===2,'Monthly character allowance is enforced');
    $db->exec('DELETE FROM reservations');
    $failureCalls=0;
    $failure=new ListingTranslation(static function() use (&$failureCalls): ?array {$failureCalls++;return null;});
    translationCheck($failure->listing($settings,'es','Uncached failure','Notes')===null && $failureCalls===1,'Provider failure preserves English fallback');
    translationCheck($failure->listing($settings,'es','Another uncached failure','Notes')===null && $failureCalls===1,'Provider failure activates a bounded retry cooldown');
    translationCheck((int)$db->query('SELECT SUM(characters) FROM reservations')->fetchColumn()>0,'Failed requests remain conservatively counted');
    translationCheck($client->listing($settings,'es','Fixture title','Fixture notes')===$translated && $calls===2,'Cache hits still work during provider cooldown');
    unset($db);
    // Exercise the real selector partial using an escaped path and a supported language.
    $canonicalPath='/product/1/synthetic-test-part'; $requestedTranslationLanguage='es'; $selectedTranslationLanguage='es';
    $translatedListing=$translated; $translationProvider='google';
    ob_start();
    require __DIR__.'/../includes/product-translation.php';
    $body=ob_get_clean();
    translationCheck(str_contains($body,'name="lang"') && str_contains($body,'powered by Google')
        && str_contains($body,'?lang=en') && !str_contains($body,$key),'Selector provides original English and never reveals the key');
    TranslationSettings::save([],true);
    $settings=TranslationSettings::read();
    translationCheck($settings['api_key']==='' && !$settings['auto_detect']
        && $client->listing($settings,'es','Fixture title','Fixture notes')===null,'Removing key disables even previously cached translations');
    putenv('FAS_TRANSLATION_PRIVATE_DIR='.__DIR__.'/not-a-public-translation-directory');
    translationThrows(fn()=>TranslationSettings::save($input),'Storage inside the source/web tree is rejected before creation');
    translationCheck(!is_dir(__DIR__.'/not-a-public-translation-directory'),'Unsafe path validation creates nothing');
} finally {
    putenv('FAS_TRANSLATION_PRIVATE_DIR');
    foreach (['settings.json','settings.lock','catalog.sqlite','catalog.sqlite-journal','catalog.sqlite-wal','catalog.sqlite-shm'] as $file) {
        if (is_file($dir.'/'.$file)) unlink($dir.'/'.$file);
    }
    if (is_dir($dir)) rmdir($dir);
}
