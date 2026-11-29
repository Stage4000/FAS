<?php
declare(strict_types=1);
require __DIR__.'/../../src/manuals/ManualLibrary.php';
require __DIR__.'/../../src/manuals/ViewPages.php';
use FAS\Manuals\ViewPages;

$root = sys_get_temp_dir().'/fas-view-fixture-'.bin2hex(random_bytes(8));
$web = $root.'/web';
$private = $root.'/private';
$sha = hash('sha256', 'synthetic PDF');
$view = $private.'/view-pages/1/'.$sha;
$image = base64_decode('UklGRjAAAABXRUJQVlA4ICQAAACwAgCdASoQABgAPm0skUWkIqGYBABABsS0gAA9kAAA/vshgAA=', true);
$checks = 0;
function check(bool $value, string $label): void {
    global $checks;
    if (!$value) throw new RuntimeException($label);
    $checks++;
}
function rejects(callable $operation, string $label): void {
    try { $operation(); }
    catch (Throwable $e) { check(true, $label); return; }
    check(false, $label);
}
try {
    mkdir($web, 0700, true);
    mkdir($view, 0700, true);
    $page = $view.'/page-0001-1800.webp';
    $path = $view.'/view.json';
    $manifest = [
        'version' => 1, 'complete' => true, 'manual_id' => 1,
        'source_sha256' => $sha, 'total_pages' => 1, 'pages' => [[
            'page' => 1, 'width' => 16, 'height' => 24,
            'bytes' => strlen($image), 'sha256' => hash('sha256', $image),
            'url' => '/should-not-expose.pdf',
        ]],
    ];
    $put = static fn(array $d) => file_put_contents($path, json_encode($d, JSON_THROW_ON_ERROR));
    $open = static fn() => ViewPages::open($private, $web, 1, $sha);
    file_put_contents($page, $image);
    $put($manifest);
    $ready = $open();
    check($ready->browserManifest() === ['complete' => true, 'pages' => [['width' => 16, 'height' => 24]]],
        'only geometry is projected');
    check($ready->pageBytes(1) === $image, 'exact page bytes');
    rejects(static fn() => $ready->pageBytes(2), 'nonexistent page denied');
    rejects(static fn() => ViewPages::open($web, $web, 1, $sha), 'web-root storage denied');
    $put(array_replace($manifest, ['complete' => false]));
    rejects($open, 'incomplete manifest denied');
    $put(array_replace($manifest, ['source_sha256' => str_repeat('0', 64)]));
    rejects($open, 'wrong original denied');
    $put(array_replace($manifest, ['total_pages' => 2]));
    rejects($open, 'partial manifest count denied');
    $put($manifest);
    file_put_contents($page, substr($image, 0, -1).'X');
    rejects(static fn() => $open()->pageBytes(1), 'same-length changed bytes denied');
    file_put_contents($page, "%PDF-1.4 synthetic");
    $different = $manifest;
    $different['pages'][0]['bytes'] = filesize($page);
    $different['pages'][0]['sha256'] = hash_file('sha256', $page);
    $put($different);
    rejects(static fn() => $open()->pageBytes(1), 'PDF bytes rejected even with matching receipt');
    $put($manifest);
    if (DIRECTORY_SEPARATOR === '/') {
        unlink($page);
        file_put_contents($private.'/elsewhere.webp', $image);
        symlink($private.'/elsewhere.webp', $page);
        rejects(static fn() => $open()->pageBytes(1), 'linked assets denied');
    }
    echo $checks." PHP fixture assertions passed.\n";
} finally {
    if (is_dir($root)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            if ($file->isLink() || !$file->isDir()) unlink($file->getPathname());
            else rmdir($file->getPathname());
        }
        rmdir($root);
    }
}
