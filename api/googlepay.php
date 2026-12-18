<?php
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
require_once __DIR__ . '/../src/payments/ApplePayContext.php';
require_once __DIR__ . '/../includes/security.php';
use FAS\Payments\ApplePayContext;
use FAS\Payments\ApplePayFactory;
require_once __DIR__ . '/../src/payments/GooglePayContext.php';
use FAS\Payments\GooglePayContext;
use FAS\Payments\CheckoutProblem;
require_once __DIR__ . '/../includes/checkout-diagnostics.php';

$id = '';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        throw new CheckoutProblem('method', 'POST is required.', 405);
    }
    // Coarse flood protection includes malformed references; recovery survives storage outages.
    $limit = fas_security_check(['payment_recovery'=>fas_security_ip()['ip']], true);
    if (!$limit['allowed']) {
        fas_security_headers($limit);
        throw new CheckoutProblem('rate_limited', fas_security_message($limit), 429);
    }
    if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        throw new CheckoutProblem('content_type', 'JSON is required.', 415);
    }
    // CSRF is the primary protection. Reject explicitly cross-origin browser requests as well.
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && $origin !== 'https://' . ($_SERVER['HTTP_HOST'] ?? '')) {
        throw new CheckoutProblem('origin', 'Use checkout on this site.', 403);
    }
    $raw = file_get_contents('php://input', false, null, 0, 65537);
    if ($raw === false || strlen($raw) > 65536) {
        throw new CheckoutProblem('request_size', 'Checkout request is too large.', 413);
    }
    $input = json_decode($raw, true);
    if (!is_array($input)) {
        throw new CheckoutProblem('invalid_json', 'Invalid checkout request.', 400);
    }
    ApplePayContext::startSession();
    ApplePayContext::requireCsrf((string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    $action = $input['action'] ?? '';
    if (!in_array($action, ['create', 'capture', 'status', 'abandon'], true)) {
        throw new CheckoutProblem('invalid_action', 'Invalid payment action.', 400);
    }
    \FAS\CheckoutDiagnostics\Trace::start('google_pay', $action);
    // A kill switch stops new charges, but must not prevent read-only reconciliation.
    if (in_array($action, ['create', 'capture'], true) && !GooglePayContext::allowed()) {
        throw new CheckoutProblem('disabled', 'Google Pay is not available for this checkout.', 403);
    }
    $id = ApplePayContext::text($input['attempt_id'] ?? '', 32);
    $owner = ApplePayContext::owner();
    require_once __DIR__ . '/../src/payments/ApplePayFactory.php';
    $service = ApplePayFactory::make('googlepay');
    $service->setSecurityGate(static function (string $kind, string $attempt): void {
        $recovery = $kind === 'recovery';
        $limit = fas_security_check($recovery ? ['payment_attempt'=>$attempt] : ['payment_create'=>fas_security_ip()['ip']], $recovery);
        if (!$limit['allowed']) {
            fas_security_headers($limit);
            throw new CheckoutProblem($limit['status']===429?'rate_limited':'temporarily_unavailable', fas_security_message($limit), $limit['status']);
        }
    });
    \FAS\CheckoutDiagnostics\Trace::mark('wallet_service');
    if ($action === 'create') {
        $quoteKey = is_string($input['shipping_quote'] ?? null) ? $input['shipping_quote'] : '';
        $quote = $_SESSION['fas_applepay_quotes'][$quoteKey] ?? null;
        $result = $service->create($id, $owner, $input, is_array($quote) ? $quote : null);
    } elseif ($action === 'capture') {
        // Persist the attempt and let PHP finish recording a capture if the browser disconnects.
        ignore_user_abort(true);
        $result = $service->capture($id, $owner);
    } elseif ($action === 'abandon') {
        $result = $service->abandon($id, $owner);
    } else {
        $result = $service->status($id, $owner);
    }
    \FAS\CheckoutDiagnostics\Trace::mark('wallet_result', $result['order_id'] ?? null);
    \FAS\CheckoutDiagnostics\Trace::issue((string)($result['state'] ?? 'other'));
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (CheckoutProblem $e) {
    \FAS\CheckoutDiagnostics\Trace::issue($e->reason);
    if ($e->httpStatus === 429) {
        $hasRetry = false;
        foreach (headers_list() as $header) if (stripos($header, 'Retry-After:') === 0) $hasRetry = true;
        if (!$hasRetry) header('Retry-After: 3600'); // Existing per-session hourly attempt cap.
    }
    http_response_code($e->httpStatus);
    echo json_encode(['ok' => false, 'code' => $e->reason, 'error' => $e->getMessage(), 'attempt_id' => $id]);
} catch (Throwable $e) {
    \FAS\CheckoutDiagnostics\Trace::issue($e instanceof \FAS\Payments\PayPalFailure ? 'provider_error' : 'exception');
    // No raw wallet tokens, billing data, credentials or customer details in the error response/log.
    $safeId = preg_replace('/[^a-f0-9]/', '', $id);
    error_log('Google Pay failure attempt=' . $safeId . ' type=' . get_class($e)
        . ($e instanceof \FAS\Payments\PayPalFailure ? ' ' . $e->getMessage() : ''));
    http_response_code(502);
    echo json_encode(['ok' => false, 'code' => 'payment_uncertain', 'attempt_id' => $safeId,
        'error' => 'Payment status could not be confirmed. Use Check payment status; do not make another payment.']);
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}
