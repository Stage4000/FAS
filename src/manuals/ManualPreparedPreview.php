<?php
declare(strict_types=1);
namespace FAS\Manuals;
require_once __DIR__.'/ManualLibrary.php';

/** Optional, operator-reviewed PDFs for private previews. Originals remain immutable. */
final class ManualPreparedPreview
{
    private $root;
    private $storage;
    public function __construct(string $root, string $documentRoot)
    {
        $this->storage = new ManualStorage($root, $documentRoot);
        $this->root = realpath($root);
    }
    private static function record(array $file): array
    {
        if (!is_string($file['key']??null) || !preg_match('/\A[a-f0-9]{48}\.pdf\z/D', $file['key'])
            || !is_int($file['bytes']??null) || $file['bytes']<1 || $file['bytes']>ManualStorage::MAX_BYTES
            || !is_string($file['sha256']??null) || !preg_match('/\A[a-f0-9]{64}\z/D', $file['sha256'])) throw new \RuntimeException('Invalid private preview identity.');
        return ['key'=>$file['key'], 'bytes'=>$file['bytes'], 'sha256'=>$file['sha256']];
    }
    private function manifest(array $original): string { return $this->root.DIRECTORY_SEPARATOR.$original['key'].'.'.$original['sha256'].'.preview.json'; }
    public function readerFile(array $original): array
    {
        $original = self::record($original);
        $path = $this->manifest($original);
        clearstatcache(true, $path);
        if (!file_exists($path) && !is_link($path)) return $original;
        $before = lstat($path);
        if (!$before || is_link($path) || ($before['mode']&0170000)!==0100000 || $before['size']<1 || $before['size']>4096) throw new \RuntimeException('The private preview record is unavailable.');
        $input = fopen($path, 'rb');
        if (!$input) throw new \RuntimeException('The private preview record is unavailable.');
        try {
            $stat = fstat($input);
            if (!$stat || $stat['dev']!==$before['dev'] || $stat['ino']!==$before['ino']) throw new \RuntimeException('The private preview record changed.');
            $raw = stream_get_contents($input, 4097);
        } finally { fclose($input); }
        if (!is_string($raw) || strlen($raw)!==$before['size']) throw new \RuntimeException('The private preview record is incomplete.');
        $record = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($record) || ($record['version']??null)!==1 || ($record['original']??null)!==$original || !is_array($record['preview']??null)) throw new \RuntimeException('The private preview does not match this original.');
        return self::record($record['preview']);
    }
    /** CLI only. Repeating the same reviewed input reuses its existing immutable copy. */
    public function install(array $original, string $preparedPath): array
    {
        if (PHP_SAPI!=='cli') throw new \RuntimeException('Private preview installation is CLI-only.');
        $original = self::record($original);
        fclose($this->storage->openVerified($original));
        if (is_link($preparedPath) || !is_file($preparedPath)) throw new \RuntimeException('Choose a reviewed local PDF.');
        $path = $this->manifest($original);
        $lockPath = $path.'.lock';
        if (is_link($lockPath)) throw new \RuntimeException('The private preview lock is unavailable.');
        $lock = fopen($lockPath, 'c+b');
        if (!$lock) throw new \RuntimeException('The private preview lock is unavailable.');
        $temporary = null;
        try {
            if (!flock($lock, LOCK_EX)) throw new \RuntimeException('The private preview could not be locked.');
            $existing = $this->readerFile($original);
            if ($existing!==$original) {
                fclose($this->storage->openVerified($existing));
                if (!hash_equals($existing['sha256'], hash_file('sha256', $preparedPath))) throw new \RuntimeException('A different private preview is already registered; preserve it for review.');
                return ['status'=>'reused', 'original'=>$original, 'preview'=>$existing];
            }
            $bytes = filesize($preparedPath);
            $free = disk_free_space($this->root);
            if (!$bytes || $free===false || $free<$bytes+1073741824) throw new \RuntimeException('Private preview storage needs its full copy plus a 1 GiB filesystem reserve.');
            // An interrupted/uncertain import is retained, never used to replace an original.
            $preview = $this->storage->importLocal($preparedPath);
            $temporary = tempnam($this->root, 'preview-record-');
            if (!$temporary) throw new \RuntimeException('The private preview record could not be staged.');
            $json = json_encode(['version'=>1, 'original'=>$original, 'preview'=>$preview], JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
            if (file_put_contents($temporary, $json)!==strlen($json) || file_exists($path) || is_link($path) || !rename($temporary, $path)) throw new \RuntimeException('The private preview record could not be installed; its PDF copy was preserved.');
            $temporary = null;
            if ($this->readerFile($original)!==$preview) throw new \RuntimeException('The private preview record could not be verified.');
            return ['status'=>'installed', 'original'=>$original, 'preview'=>$preview];
        } finally {
            if ($temporary!==null && is_file($temporary)) unlink($temporary);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
