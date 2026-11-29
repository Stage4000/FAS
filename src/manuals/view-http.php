<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/ViewPages.php';

function manualsViewNoStore(): void
{
    header('Cache-Control: private, no-store, max-age=0');
    header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
    header('X-Content-Type-Options: nosniff');
}

function manualsViewEnabled(array $config): bool
{
    return ($config['public_enabled'] ?? null) === true &&
        ($config['view_pages_enabled'] ?? null) === true;
}

function manualsViewMethod(): string
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit;
    }
    return $method;
}

function manualsViewPositive(mixed $argument, int $limit = PHP_INT_MAX): ?int
{
    if (!is_string($argument) || preg_match('/\A[1-9][0-9]{0,14}\z/D', $argument) !== 1) return null;
    $value = filter_var($argument, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $limit]]);
    return is_int($value) ? $value : null;
}

/** Recheck the authoritative published record for every public WebP or manifest. */
function manualsPublishedView(int $id): array
{
    $config = manualsConfig();
    if (!manualsViewEnabled($config)) throw new OutOfBoundsException('Manual not found');
    $repo = new \FAS\Manuals\ManualLibrary(manualsDatabase(), static fn() => false);
    $manual = $repo->getPublished($id);
    $sha = $manual['file']['sha256'] ?? null;
    if (!is_string($sha) || !is_string($config['storage_path'] ?? null)) {
        throw new OutOfBoundsException('Manual not found');
    }
    $view = \FAS\Manuals\ViewPages::open($config['storage_path'], dirname(__DIR__, 2), $id, $sha);
    return [$manual, $view];
}
