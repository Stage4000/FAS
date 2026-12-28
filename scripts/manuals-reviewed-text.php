<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../src/manuals/view-http.php';

// Installs an independently reviewed raster-text receipt. This does not run OCR,
// approve text, publish an entry or enable either public-release flag.
try {
    $id = manualsViewPositive($argv[1] ?? null);
    $input = $argv[2] ?? '';
    $expectedCurrentSha = null;
    if (count($argv) === 4 && preg_match('/^--expected-current-sha=([a-f0-9]{64})$/D', $argv[3], $matches) === 1) {
        $expectedCurrentSha = $matches[1];
    }
    if (!$id || !in_array(count($argv), [3,4], true) ||
        (count($argv) === 4 && $expectedCurrentSha === null) || !is_file($input) || is_link($input)) {
        throw new RuntimeException('Usage: php scripts/manuals-reviewed-text.php ID REVIEWED_JSON [--expected-current-sha=SHA256]');
    }
    $handle = fopen($input, 'rb');
    if (!$handle) throw new RuntimeException('Cannot read reviewed input');
    try {
        $stat = fstat($handle);
        if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] < 1 ||
            $stat['size'] > \FAS\Manuals\ReviewedViewText::MAX_BUNDLE_BYTES) throw new RuntimeException('Invalid input size');
        $raw = stream_get_contents($handle, \FAS\Manuals\ReviewedViewText::MAX_BUNDLE_BYTES + 1);
        if (!is_string($raw) || strlen($raw) !== $stat['size']) throw new RuntimeException('Input changed');
    } finally { fclose($handle); }
    $config = manualsConfig();
    $repo = new \FAS\Manuals\ManualLibrary(manualsDatabase(), static fn() => true);
    $manual = $repo->getAdmin($id, 1);
    $sha = $manual['file']['sha256'] ?? '';
    $web = dirname(__DIR__);
    $view = \FAS\Manuals\ViewPages::open($config['storage_path'] ?? '', $web, $id, $sha);
    $view->validateReviewedText($raw);
    $dir = realpath($config['storage_path']).'/view-pages/'.$id.'/'.$sha;
    // Serialize installs for this set; only the final receipt activates a sidecar.
    $lock = fopen($dir.'/.reviewed-text-install.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Another text installation is running');
    try {
        $manifestPath = $dir.'/view.json';
        $manifestBytes = file_get_contents($manifestPath);
        if (!is_string($manifestBytes) || strlen($manifestBytes) > \FAS\Manuals\ViewPages::MAX_MANIFEST_BYTES) throw new RuntimeException('Invalid view receipt');
        $manifest = json_decode($manifestBytes, true, 12, JSON_THROW_ON_ERROR);
        // Reopen after acquiring the lock, then validate every actual page image.
        $view = \FAS\Manuals\ViewPages::open($config['storage_path'], $web, $id, $sha);
        $view->validateReviewedText($raw);
        foreach (range(1, count($manifest['pages'])) as $page) $view->pageBytes($page);
        $textSha = hash('sha256', $raw);
        $target = $dir.'/reviewed-text.json';
        // A reviewed replacement is conditional on the actual active revision
        // observed when preparing the review, not simply the current lock owner.
        $activeSha = null;
        if (array_key_exists('reviewed_text_sha256', $manifest)) {
            $activeSha = $manifest['reviewed_text_sha256'];
            if (!is_string($activeSha) || preg_match('/^[a-f0-9]{64}$/D', $activeSha) !== 1) {
                throw new RuntimeException('Invalid active reviewed text receipt');
            }
            $view->reviewedText();
        }
        if ($expectedCurrentSha !== null && $expectedCurrentSha !== $activeSha) {
            throw new RuntimeException('Active reviewed text changed; reconcile and review the current revision');
        }
        if ($activeSha === $textSha) {
            echo json_encode(['manual_id'=>$id,'sha256'=>$textSha,'unchanged'=>true], JSON_THROW_ON_ERROR)."\n";
            exit;
        }
        if ($activeSha !== null && $expectedCurrentSha === null) {
            throw new RuntimeException('Replacing active reviewed text requires --expected-current-sha for the reviewed revision');
        }
        $token = gmdate('Ymd\THis\Z').'-'.bin2hex(random_bytes(6));
        $backup = $dir.'/.text-backup-'.$token;
        if (!mkdir($backup, 0700)) throw new RuntimeException('Cannot create rollback directory');
        if (!copy($manifestPath, $backup.'/view.json')) throw new RuntimeException('Cannot back up view receipt');
        if (file_exists($target)) {
            if (is_link($target) || !is_file($target) || !copy($target, $backup.'/reviewed-text.json')) throw new RuntimeException('Cannot back up previous text');
        }
        $manifest['reviewed_text_sha256'] = $textSha;
        $next = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n";
        $temps = [$dir.'/.text-'.$token, $dir.'/.receipt-'.$token];
        try {
            foreach ([$raw, $next] as $i=>$bytes) {
                $out = fopen($temps[$i], 'xb');
                if (!$out) throw new RuntimeException('Cannot stage text installation');
                try { if (fwrite($out, $bytes) !== strlen($bytes) || !fflush($out)) throw new RuntimeException('Incomplete staged write'); }
                finally { fclose($out); }
                chmod($temps[$i], 0600);
            }
            if (file_get_contents($manifestPath) !== $manifestBytes) throw new RuntimeException('View receipt changed during install');
            if ($activeSha !== null) $view->reviewedText();
            if (!rename($temps[0], $target) || !rename($temps[1], $manifestPath)) throw new RuntimeException('Cannot activate text receipt; restore the private rollback copy');
        } finally { foreach ($temps as $temp) if (is_file($temp)) unlink($temp); }
        \FAS\Manuals\ViewPages::open($config['storage_path'], $web, $id, $sha)->reviewedText();
        echo json_encode(['manual_id'=>$id,'sha256'=>$textSha,'unchanged'=>false,'backup'=>basename($backup)], JSON_THROW_ON_ERROR)."\n";
    } finally { flock($lock, LOCK_UN); fclose($lock); }
} catch (Throwable $error) {
    fwrite(STDERR, 'Reviewed text installation failed: '.$error->getMessage()."\n");
    exit(1);
}
