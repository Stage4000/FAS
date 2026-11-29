<?php
declare(strict_types=1);
require_once __DIR__.'/../src/manuals/view-http.php';
manualsViewNoStore();
$method = manualsViewMethod();
try {
    $id = manualsViewPositive($_GET['id'] ?? null);
    $page = manualsViewPositive($_GET['page'] ?? null, \FAS\Manuals\ViewPages::MAX_PAGES);
    if ($id === null || $page === null || ($_GET['size'] ?? null) !== '1800') {
        throw new OutOfBoundsException('Page not found');
    }
    [, $view] = manualsPublishedView($id);
    $bytes = $view->pageBytes($page);
} catch (Throwable $error) {
    http_response_code(404);
    exit;
}
header('Content-Type: image/webp');
if ($method === 'GET') echo $bytes;
