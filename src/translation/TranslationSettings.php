<?php
declare(strict_types=1);
namespace FAS\Translation;

/** The administrator owns a separate, private settings file; no web-visible config. */
final class TranslationSettings
{
    public const DEFAULT_DAILY = 100000;
    public const DEFAULT_MONTHLY = 1000000;

    public static function defaults(): array
    {
        return ['api_key'=>'','auto_detect'=>false,'daily_limit'=>self::DEFAULT_DAILY,'monthly_limit'=>self::DEFAULT_MONTHLY];
    }

    private static function normal(string $path): string
    {
        return rtrim(str_replace('\\','/',$path),'/');
    }

    /** Never accept a path inside the repository or document root. */
    public static function privateDirectory(bool $create = false): ?string
    {
        $override = getenv('FAS_TRANSLATION_PRIVATE_DIR');
        $dir = $override !== false && $override !== '' ? $override : dirname(__DIR__,3).'/fas-private/translation';
        if (!preg_match('~^(?:[A-Za-z]:[\\\\/]|/)~',$dir) || str_contains($dir,"\0") || is_link($dir)) {
            throw new \RuntimeException('Invalid private translation directory.');
        }
        // Resolve its existing ancestor before creating anything.
        $ancestor = $dir;
        while (!file_exists($ancestor)) {
            if (is_link($ancestor) || dirname($ancestor)===$ancestor || in_array(basename($ancestor),['.','..'],true)) {
                throw new \RuntimeException('Invalid private translation directory.');
            }
            $ancestor=dirname($ancestor);
        }
        $resolved=realpath($ancestor);
        if ($resolved===false || !is_dir($resolved)) throw new \RuntimeException('Invalid private translation directory.');
        $candidate=self::normal($resolved).substr(self::normal($dir),strlen(self::normal($ancestor)));
        foreach ([dirname(__DIR__,2),$_SERVER['DOCUMENT_ROOT'] ?? ''] as $root) {
            if ($root!=='' && ($realRoot=realpath($root))!==false) {
                $root=self::normal($realRoot);
                if ($candidate===$root || str_starts_with($candidate,$root.'/')) {
                    throw new \RuntimeException('Translation settings must be outside the web root.');
                }
            }
        }
        if (!is_dir($dir)) {
            if (!$create) return null;
            if (!@mkdir($dir,0700,true) && !is_dir($dir)) throw new \RuntimeException('Private translation directory is not writable.');
        }
        $actual=realpath($dir);
        if ($actual===false || self::normal($actual)!==$candidate || is_link($dir)
            || (DIRECTORY_SEPARATOR==='/' && (fileperms($actual)&0077))) {
            throw new \RuntimeException('Private translation directory must be owner-only.');
        }
        return $actual;
    }

    public static function validate(array $settings): array
    {
        $key=$settings['api_key'] ?? null;
        $auto=$settings['auto_detect'] ?? null;
        $daily=$settings['daily_limit'] ?? null;
        $monthly=$settings['monthly_limit'] ?? null;
        if (!is_string($key) || ($key!=='' && !preg_match('/\A[A-Za-z0-9_-]{20,200}\z/D',$key))
            || !is_bool($auto) || !is_int($daily) || $daily<10000 || $daily>500000
            || !is_int($monthly) || $monthly<100000 || $monthly>10000000 || $daily>$monthly) {
            throw new \InvalidArgumentException('Check the API key and translation limits.');
        }
        return ['api_key'=>$key,'auto_detect'=>$key!=='' && $auto,'daily_limit'=>$daily,'monthly_limit'=>$monthly];
    }

    public static function read(): array
    {
        $dir=self::privateDirectory();
        if ($dir===null) return self::defaults();
        $path=$dir.'/settings.json';
        if (is_link($path)) throw new \RuntimeException('Invalid translation settings file.');
        if (!is_file($path)) return self::defaults();
        if ((DIRECTORY_SEPARATOR==='/' && (fileperms($path)&0077)) || filesize($path)>4096) {
            throw new \RuntimeException('Translation settings file is not protected.');
        }
        $raw=@file_get_contents($path);
        if (!is_string($raw)) throw new \RuntimeException('Translation settings unavailable.');
        $decoded=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) throw new \RuntimeException('Invalid translation settings.');
        return self::validate($decoded);
    }

    /** Public requests fail closed for absent or unreadable keys. */
    public static function storefront(): array
    {
        try { return self::read(); }
        catch (\Throwable $e) { return self::defaults(); }
    }

    /** Serialises changes; blank means retain, removal is an explicit action. */
    public static function save(array $input, bool $clear = false): void
    {
        $dir=self::privateDirectory(true);
        if ($dir===null) throw new \RuntimeException('Translation settings unavailable.');
        $lockPath=$dir.'/settings.lock';
        $path=$dir.'/settings.json';
        if (is_link($lockPath) || is_link($path)) throw new \RuntimeException('Invalid translation settings file.');
        $oldMask=umask(0077);
        $lock=null;
        $temporary=null;
        try {
            $lock=@fopen($lockPath,'c');
            if ($lock===false || !@chmod($lockPath,0600) || !flock($lock,LOCK_EX)) {
                throw new \RuntimeException('Translation settings are not writable.');
            }
            $current=self::read();
            if ($clear) {
                $current['api_key']='';
                $current['auto_detect']=false;
            } else {
                $key=$input['api_key'] ?? '';
                $daily=$input['daily_limit'] ?? null;
                $monthly=$input['monthly_limit'] ?? null;
                if (!is_string($key) || !is_string($daily) || !is_string($monthly)
                    || !preg_match('/\A[0-9]{1,8}\z/D',$daily) || !preg_match('/\A[0-9]{1,8}\z/D',$monthly)
                    || (isset($input['auto_detect']) && $input['auto_detect']!=='1')) {
                    throw new \InvalidArgumentException('Check the translation settings.');
                }
                $key=trim($key);
                if ($key!=='') $current['api_key']=$key;
                $current['auto_detect']=($input['auto_detect'] ?? '')==='1';
                $current['daily_limit']=(int)$daily;
                $current['monthly_limit']=(int)$monthly;
                if ($current['api_key']==='' && $current['auto_detect']) {
                    throw new \InvalidArgumentException('Save an API key before enabling language detection.');
                }
            }
            $content=json_encode(self::validate($current), JSON_THROW_ON_ERROR)."\n";
            $temporary=$dir.'/settings.'.bin2hex(random_bytes(8)).'.tmp';
            $handle=@fopen($temporary,'x');
            if ($handle===false) throw new \RuntimeException('Translation settings are not writable.');
            try {
                if (fwrite($handle,$content)!==strlen($content) || !fflush($handle)) {
                    throw new \RuntimeException('Translation settings could not be saved.');
                }
            } finally { fclose($handle); }
            if (!@chmod($temporary,0600) || !@rename($temporary,$path)) {
                throw new \RuntimeException('Translation settings could not be saved.');
            }
            clearstatcache(true,$path);
        } finally {
            if ($temporary!==null && is_file($temporary)) @unlink($temporary);
            if (is_resource($lock)) { flock($lock,LOCK_UN); fclose($lock); }
            umask($oldMask);
        }
    }
}
