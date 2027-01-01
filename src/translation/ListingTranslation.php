<?php
declare(strict_types=1);
namespace FAS\Translation;

require_once __DIR__.'/TranslationSettings.php';
require_once __DIR__.'/TranslationLanguage.php';

final class ListingTranslation
{
    private const GOOGLE_ENDPOINT='https://translation.googleapis.com/language/translate/v2';
    private const CLOUDFLARE_ENDPOINT='https://api.cloudflare.com/client/v4/accounts/';
    private const CLOUDFLARE_MODEL='@cf/meta/m2m100-1.2b';
    private const MAX_CHARS=12000;
    private const CACHE_TTL=2592000;

    /** Synthetic tests inject a provider closure; the production URL is fixed. */
    public function __construct(private ?\Closure $provider=null) {}

    /**
     * Only the caller's approved public listing title and notes enter this method.
     * Null means preserve the entire English presentation, including on timeout/quota.
     */
    public function listing(array $settings, string $lang, string $title, string $notes): ?array
    {
        if (!TranslationSettings::enabled($settings) || $lang==='en' || !isset(TranslationLanguage::OPTIONS[$lang])) return null;
        try {
            $settings=TranslationSettings::validate($settings);
            $values=[$title];
            if ($notes!=='') $values[]=$notes;
            $chars=0;
            foreach ($values as $value) {
                if (!mb_check_encoding($value,'UTF-8') || strlen($value)>60000 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value)) return null;
                $length=mb_strlen($value,'UTF-8');
                if ($settings['provider']==='cloudflare' && $length>5000) return null;
                $chars+=$length;
            }
            if ($chars<1 || $chars>self::MAX_CHARS) return null;
            $signature=hash('sha256',json_encode([$settings['provider'],'catalog-en-plain-v2',$lang,$values],JSON_THROW_ON_ERROR));
            $db=$this->cache();
            $now=time();
            $day=gmdate('Y-m-d',$now);
            $month=gmdate('Y-m',$now);
            // A reservation is committed before a provider call. Failures may have
            // been billed, so reservations are never refunded or automatically retried.
            $db->exec('BEGIN IMMEDIATE');
            try {
                $query=$db->prepare('SELECT value FROM translations WHERE signature=? AND expires_at>?');
                $query->execute([$signature,$now]);
                $cached=$query->fetchColumn();
                $query->closeCursor();
                if (is_string($cached)) {
                    $decoded=json_decode($cached,true,8,JSON_THROW_ON_ERROR);
                    if (!$this->validResults($decoded,count($values))) throw new \RuntimeException('Invalid cached translation.');
                    $db->exec('COMMIT');
                    return ['title'=>$decoded[0],'notes'=>$decoded[1] ?? ''];
                }
                $read=$db->prepare('SELECT COALESCE(SUM(characters),0) FROM reservations WHERE day LIKE ?');
                $read->execute([$month.'-%']);
                $usedMonth=(int)$read->fetchColumn();
                $read->closeCursor();
                $read=$db->prepare('SELECT characters FROM reservations WHERE day=?');
                $read->execute([$day]);
                $usedDay=(int)$read->fetchColumn();
                $read->closeCursor();
                $cooldown=(int)$db->query("SELECT value FROM state WHERE name='retry_after'")->fetchColumn();
                if ($cooldown>$now || $usedMonth+$chars>$settings['monthly_limit'] || $usedDay+$chars>$settings['daily_limit']) {
                    $db->exec('COMMIT');
                    return null;
                }
                // An identical concurrent request must not reserve or call twice.
                $clean=$db->prepare('DELETE FROM inflight WHERE expires_at<=?');
                $clean->execute([$now]);
                $pending=$db->prepare('SELECT 1 FROM inflight WHERE signature=?');
                $pending->execute([$signature]);
                if ($pending->fetchColumn()!==false) {
                    $pending->closeCursor();
                    $db->exec('COMMIT');
                    return null;
                }
                $pending->closeCursor();
                $claim=$db->prepare('INSERT INTO inflight(signature,expires_at) VALUES(?,?)');
                $claim->execute([$signature,$now+60]);
                $reserve=$db->prepare('INSERT INTO reservations(day,characters) VALUES(?,?) ON CONFLICT(day) DO UPDATE SET characters=characters+excluded.characters');
                $reserve->execute([$day,$chars]);
                $remove=$db->prepare('DELETE FROM reservations WHERE day<?');
                $remove->execute([gmdate('Y-m-d',strtotime('-90 days',$now))]);
                $db->exec('COMMIT');
            } catch (\Throwable $e) {
                $db->exec('ROLLBACK');
                throw $e;
            }
            $results=null;
            try {
                $results=$this->provider===null
                    ? self::request($settings,$lang,$values)
                    : ($this->provider)($settings,$lang,$values);
            } catch (\Throwable $e) {}
            if (!$this->validResults($results,count($values))) {
                // Brief global backoff avoids retry storms if a key is invalid or the provider fails.
                $stmt=$db->prepare("INSERT INTO state(name,value) VALUES('retry_after',?) ON CONFLICT(name) DO UPDATE SET value=MAX(value,excluded.value)");
                $stmt->execute([$now+300]);
                return null;
            }
            // Cache only public translated strings. No identifiers, IPs, cookies,
            // key values or request URLs are persisted in the cache.
            try {
                $prune=$db->prepare('DELETE FROM translations WHERE expires_at<=?');
                $prune->execute([$now]);
                $db->exec('DELETE FROM translations WHERE signature IN (SELECT signature FROM translations ORDER BY expires_at DESC LIMIT -1 OFFSET 1999)');
                $save=$db->prepare('INSERT OR REPLACE INTO translations(signature,value,expires_at) VALUES(?,?,?)');
                $save->execute([$signature,json_encode($results,JSON_THROW_ON_ERROR),$now+self::CACHE_TTL]);
                $release=$db->prepare('DELETE FROM inflight WHERE signature=?');
                $release->execute([$signature]);
            } catch (\Throwable $e) {
                // The cost has already been reserved; a full cache must not lose the response.
            }
            return ['title'=>$results[0],'notes'=>$results[1] ?? ''];
        } catch (\Throwable $e) {
            // Never record provider payloads, credentials or listing text in logs.
            return null;
        }
    }

    private function cache(): \PDO
    {
        $dir=TranslationSettings::privateDirectory();
        if ($dir===null) throw new \RuntimeException('Private translation storage unavailable.');
        $path=$dir.'/catalog.sqlite';
        foreach ([$path,$path.'-journal',$path.'-wal',$path.'-shm'] as $file) {
            if (is_link($file) || (is_file($file) && DIRECTORY_SEPARATOR==='/' && (fileperms($file)&0077))) {
                throw new \RuntimeException('Private translation storage is not protected.');
            }
        }
        $mask=umask(0077);
        try { $db=new \PDO('sqlite:'.$path,null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]); }
        finally { umask($mask); }
        if (!@chmod($path,0600)) throw new \RuntimeException('Private translation storage is not protected.');
        $db->exec('PRAGMA busy_timeout=100');
        // Bounded main database: 2,048 pages of the standard 4 KiB each.
        $pageSize=(int)$db->query('PRAGMA page_size')->fetchColumn();
        $db->exec('PRAGMA max_page_count='.max(1,intdiv(8388608,max(1,$pageSize))));
        $db->exec('CREATE TABLE IF NOT EXISTS translations(signature TEXT PRIMARY KEY,value TEXT NOT NULL,expires_at INTEGER NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS reservations(day TEXT PRIMARY KEY,characters INTEGER NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS state(name TEXT PRIMARY KEY,value INTEGER NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS inflight(signature TEXT PRIMARY KEY,expires_at INTEGER NOT NULL)');
        return $db;
    }

    private function validResults($values,int $count): bool
    {
        if (!is_array($values) || !array_is_list($values) || count($values)!==$count) return false;
        foreach ($values as $value) {
            if (!is_string($value) || trim($value)==='' || strlen($value)>120000
                || !mb_check_encoding($value,'UTF-8') || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value)) return false;
        }
        return true;
    }

    private static function request(array $settings,string $lang,array $values): ?array
    {
        // Unconfigured or disabled providers cannot reach this dispatch.
        if (!TranslationSettings::enabled($settings)) return null;
        if ($settings['provider']==='cloudflare') {
            // Account ID and bearer token are validated, never visitor input.
            // A bounded request per value preserves the title/note boundary.
            $url=self::CLOUDFLARE_ENDPOINT.$settings['account_id'].'/ai/run/'.self::CLOUDFLARE_MODEL;
            $results=[];
            foreach ($values as $value) {
                $response=self::requestJson($url,['Authorization: Bearer '.$settings['api_key']],
                    ['text'=>$value,'source_lang'=>'en','target_lang'=>$lang]);
                if (($response['success'] ?? null)!==true || !is_string($response['result']['translated_text'] ?? null)) return null;
                $results[]=$response['result']['translated_text'];
            }
            return $results;
        }
        if ($settings['provider']!=='google') return null;
        $response=self::requestJson(self::GOOGLE_ENDPOINT,['x-goog-api-key: '.$settings['api_key']],
            ['q'=>$values,'source'=>'en','target'=>$lang,'format'=>'text','model'=>'nmt']);
        $translations=$response['data']['translations'] ?? null;
        if (!is_array($translations) || !array_is_list($translations)) return null;
        $results=[];
        foreach ($translations as $item) {
            if (!is_array($item) || !is_string($item['translatedText'] ?? null)) return null;
            $results[]=html_entity_decode($item['translatedText'],ENT_QUOTES|ENT_HTML5,'UTF-8');
        }
        return $results;
    }

    private static function requestJson(string $url,array $headers,array $input): ?array
    {
        // Only the two fixed HTTPS endpoints above can call this function.
        $payload=json_encode($input,JSON_THROW_ON_ERROR);
        if (strlen($payload)>95000 || !function_exists('curl_init')) return null;
        $curl=curl_init($url);
        if ($curl===false) return null;
        $body='';
        try {
            curl_setopt_array($curl,[
                CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$payload,
                CURLOPT_HTTPHEADER=>['Content-Type: application/json; charset=utf-8','Accept: application/json',...$headers],
                CURLOPT_CONNECTTIMEOUT=>2, CURLOPT_TIMEOUT=>4,
                CURLOPT_FOLLOWLOCATION=>false, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_VERBOSE=>false,
                CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use (&$body): int {
                    if (strlen($body)+strlen($chunk)>300000) return 0;
                    $body.=$chunk;
                    return strlen($chunk);
                }
            ]);
            if (curl_exec($curl)===false || curl_getinfo($curl,CURLINFO_HTTP_CODE)!==200) return null;
        } finally { curl_close($curl); }
        $response=json_decode($body,true,16,JSON_THROW_ON_ERROR);
        return is_array($response)?$response:null;
    }
}
