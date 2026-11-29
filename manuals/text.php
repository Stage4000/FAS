<?php
declare(strict_types=1);
require_once __DIR__.'/../src/manuals/view-http.php';
manualsViewNoStore();
$method = manualsViewMethod();
try {
    $id = manualsViewPositive($_GET['id'] ?? null);
    if ($id === null) throw new OutOfBoundsException('Manual not found');
    // Publication, both release flags and exact original/raster binding are rechecked for every request.
    [, $view] = manualsPublishedView($id);
    $text = $view->reviewedText();
    $actions = (int)array_key_exists('page', $_GET) + (int)array_key_exists('q', $_GET) + (int)array_key_exists('outline', $_GET);
    if ($actions !== 1) throw new InvalidArgumentException('Choose one text operation');
    if (array_key_exists('page', $_GET)) {
        $page = manualsViewPositive($_GET['page'], \FAS\Manuals\ViewPages::MAX_PAGES);
        if ($page === null) throw new OutOfBoundsException('Page not found');
        $data = ['page' => $page, 'text' => $text->page($page)];
    } elseif (array_key_exists('q', $_GET)) {
        if (!is_string($_GET['q'])) throw new InvalidArgumentException('Invalid search');
        $data = $text->search($_GET['q']);
    } else {
        if ($_GET['outline'] !== '1') throw new InvalidArgumentException('Invalid outline');
        $data = ['outline' => $text->outline()];
    }
    $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    if (strlen($json) > 262144) throw new UnexpectedValueException('Text response too large');
} catch (Throwable $error) {
    http_response_code(404);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
if ($method === 'GET') echo $json;
