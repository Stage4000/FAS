<?php
/**
 * Send bounded eBay sync diagnostics to the configured PHP error log.
 * Do not serialize provider payloads, exception messages, paths or traces.
 */
namespace FAS\Utils;

class SyncLogger
{
    private static $isEnabled = false;

    public static function init()
    {
        self::$isEnabled = true;
        error_log('eBay Sync: session started');
    }

    public static function log($message, $context = '') {}
    public static function logRequest($url, $method = 'GET') {}
    public static function logResponse($response, $httpCode = null) {}

    public static function logWarning($message)
    {
        if (self::$isEnabled) {
            error_log('eBay Sync: warning');
        }
    }

    public static function logError($message, $exception = null)
    {
        if (self::$isEnabled) {
            error_log('eBay Sync: operation failed');
        }
    }

    public static function logPhpError($errno, $errstr, $errfile, $errline)
    {
        if (self::$isEnabled && in_array($errno, [E_ERROR, E_WARNING, E_USER_ERROR, E_USER_WARNING], true)) {
            error_log(sprintf('eBay Sync: PHP diagnostic severity %d', $errno));
        }
    }

    public static function finalize()
    {
        if (self::$isEnabled) {
            error_log('eBay Sync: session ended');
            self::$isEnabled = false;
        }
    }
}
