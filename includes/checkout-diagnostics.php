<?php
declare(strict_types=1);

namespace FAS\CheckoutDiagnostics;

/**
 * Correlate payment/shipping API execution with the browser's best-effort events.
 * This writes one structured line to the private PHP log, not a new database row.
 * It never reads request bodies, account/session IDs, or arbitrary exception text.
 */
final class Trace
{
    private static ?array $context = null;
    private static float $started;

    public static function start(string $route, string $action): void
    {
        $id = $_SERVER['HTTP_X_FAS_CHECKOUT_TRACE'] ?? '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($id)
            || !preg_match('/^[a-z0-9]{10,24}\.[1-9][0-9]{0,3}$/D', $id)
            || self::$context !== null) {
            return;
        }
        self::$started = microtime(true);
        [$trace, $request] = explode('.', $id, 2);
        self::$context = ['trace_id' => $trace, 'request' => (int)$request, 'route' => $route, 'action' => $action, 'stage' => 'accepted'];
        register_shutdown_function(static function (): void {
            try {
                $row = self::$context;
                $row['status'] = http_response_code() ?: 200;
                $row['elapsed_ms'] = max(0, (int)round((microtime(true) - self::$started) * 1000));
                $fatal = error_get_last();
                if (in_array($fatal['type'] ?? null, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                    $row['fatal'] = true;
                }
                $encoded = json_encode($row);
                if (is_string($encoded)) error_log('[fas-checkout-trace] ' . $encoded);
            } catch (\Throwable $ignored) { /* Never interfere with checkout. */ }
        });
    }

    public static function mark(string $stage, mixed $order = null): void
    {
        if (self::$context === null) return;
        self::$context['stage'] = $stage;
        if ((is_int($order) || is_string($order)) && preg_match('/^[1-9][0-9]{0,11}$/D', (string)$order)) {
            self::$context['order_id'] = (int)$order;
        }
    }

    public static function issue(string $issue): void
    {
        if (self::$context === null) return;
        $known = ['invalid_shipping','shipping_changed','invalid_cart','invalid_coupon','total_changed','unavailable',
            'payment_pending','payment_uncertain','payment_unavailable','payment_review','reference_mismatch',
            'invalid_payment','invalid_order','order_not_found',
            'rate_limited','temporarily_unavailable','disabled','not_found','invalid_request','provider_error',
            'invalid_action','csrf','origin','request_size','invalid_json','content_type','method','inventory_conflict',
            'paid','review','created','pending','abandoned','rejected','exception'];
        self::$context['result'] = in_array($issue, $known, true) ? $issue : 'other';
    }
}
