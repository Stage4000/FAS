<?php
declare(strict_types=1);
require_once __DIR__.'/../src/manuals/view-http.php';
manualsViewNoStore();
$method = manualsViewMethod();
try {
    $id = manualsViewPositive($_GET['id'] ?? null);
    if ($id === null) throw new OutOfBoundsException('Manual not found');
    [, $view] = manualsPublishedView($id);
    $json = json_encode($view->browserManifest(), JSON_THROW_ON_ERROR);
    if (strlen($json) > 262144) throw new UnexpectedValueException('View response too large');
} catch (Throwable $error) {
    http_response_code(404);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
if ($method === 'GET') echo $json;
