<?php
declare(strict_types=1);
namespace FAS\Payments;
require_once __DIR__.'/PaidOrderNoticeSchema.php';

/** Operator-only default-off intent preparation; never selects a recipient or sends. */
final class PaidOrderNoticePolicy
{
    public static function prepare(\PDO $db):bool
    {
        if(getenv('FAS_PAID_ORDER_NOTICE_PREPARE')!=='1')return false;
        // Explicit private setup and review readiness are prerequisites. Don't
        // opportunistically create or repair either table during payment.
        if(!PaidOrderNoticeSchema::ready($db)){
            error_log('Merchant paid-order notice preparation unavailable; no notification attempted.');
            return false;
        }
        return true;
    }
}
