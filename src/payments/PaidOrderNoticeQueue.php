<?php
declare(strict_types=1);
namespace FAS\Payments;

require_once __DIR__.'/ApplePayContext.php';
require_once __DIR__.'/PaidOrderNoticeSchema.php';

/**
 * Dormant one-time merchant paid-order intent. No recipients, sender, provider
 * transport, historical scan, customer data export or activation.
 */
final class PaidOrderNoticeQueue
{
    /** Explicit additive order-only setup; never enroll historical orders. */
    public static function install(\PDO $db):void
    {
        if($db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite'||$db->getAttribute(\PDO::ATTR_ERRMODE)!==\PDO::ERRMODE_EXCEPTION){
            throw new \InvalidArgumentException('Order SQLite with exception mode required.');
        }
        $db->exec("CREATE TABLE IF NOT EXISTS paid_order_notice_intents(
            order_id INTEGER PRIMARY KEY,capture_hash TEXT NOT NULL UNIQUE,
            payment_method TEXT NOT NULL,settlement TEXT NOT NULL CHECK(settlement IN ('paid','review')),
            shipping_state TEXT NOT NULL CHECK(shipping_state IN ('saved','missing','unavailable','inconsistent')),
            provider TEXT,courier_name TEXT,service_name TEXT,quoted_cents INTEGER,currency TEXT,
            status TEXT NOT NULL CHECK(status='queued'),created_at INTEGER NOT NULL
        )");
    }
    private static function run(\PDO $db,string $sql,array $params=[]):\PDOStatement
    {
        $s=$db->prepare($sql);$s->execute($params);return $s;
    }
    private static function label(mixed $value):bool
    {
        return is_string($value)&&trim($value)!==''&&strlen($value)<=255&&preg_match('//u',$value)===1&&!preg_match('/[\x00-\x1f\x7f]/',$value);
    }
    private static function shipping(\PDO $db,array $order):array
    {
        // Distinguish unavailable schema, absent saved service, and malformed or
        // divergent quoted amount; never infer from price/tracking/current config.
        $blank=static fn($state)=>[$state,null,null,null,null,null];
        try{
            if(!self::run($db,"SELECT 1 FROM sqlite_master WHERE type='table' AND name='order_shipping'")->fetchColumn())return $blank('unavailable');
            $row=self::run($db,'SELECT provider,courier_name,service_name,quoted_cents,currency FROM order_shipping WHERE order_id=?',[$order['id']])->fetch(\PDO::FETCH_ASSOC);
            if(!$row)return $blank('missing');
            $cents=$row['quoted_cents'];
            if(!in_array($row['provider'],['free','easyship','usps','ups'],true)||!self::label($row['courier_name'])||
                !self::label($row['service_name'])||$row['currency']!=='USD'||
                (!is_int($cents)&&!is_string($cents))||!preg_match('/^(0|[1-9][0-9]{0,9})$/D',(string)$cents)||
                (int)$cents!==ApplePayContext::catalogCents($order['shipping_cost'])||($row['provider']==='free'&&(int)$cents!==0)){
                return $blank('inconsistent');
            }
            return ['saved',$row['provider'],$row['courier_name'],$row['service_name'],(int)$cents,$row['currency']];
        }catch(\Throwable $e){return $blank('unavailable');}
    }

    /**
     * Called only in a newly verified capture transition under its existing
     * writer transaction, when an explicit test/integration flag is enabled.
     * The optional intent insert cannot be a provider call or a second payment.
     * A local savepoint isolates recoverable notice storage failure.
     */
    public static function recordFresh(\PDO $db,int $orderId,string $settlement):string
    {
        if(!$db->inTransaction()||$orderId<1||!in_array($settlement,['paid','review'],true)||!PaidOrderNoticeSchema::intentReady($db))return 'unavailable';
        $savepoint=false;
        try{
            $db->exec('SAVEPOINT paid_order_notice_intent');$savepoint=true;
            $order=self::run($db,'SELECT id,payment_method,payment_status,order_status,paypal_order_id,paypal_transaction_id,shipping_cost
                FROM orders WHERE id=?',[$orderId])->fetch(\PDO::FETCH_ASSOC);
            if(!$order||$order['payment_status']!=='completed'||!in_array($order['payment_method'],['paypal','applepay','googlepay'],true)||
                ($settlement==='review'?$order['order_status']!=='pending':$order['order_status']!=='processing')||
                !is_string($order['paypal_order_id'])||!preg_match('/^[A-Z0-9]{6,32}$/D',$order['paypal_order_id'])||
                !is_string($order['paypal_transaction_id'])||!preg_match('/^[A-Z0-9]{6,64}$/D',$order['paypal_transaction_id'])){
                throw new \RuntimeException('Unverified local capture state.');
            }
            // Hash provider identifiers instead of storing raw payment references.
            $hash=hash('sha256',json_encode([$order['paypal_order_id'],$order['paypal_transaction_id']],JSON_THROW_ON_ERROR));
            $existing=self::run($db,'SELECT order_id,capture_hash FROM paid_order_notice_intents WHERE order_id=? OR capture_hash=?',[$orderId,$hash])->fetch(\PDO::FETCH_ASSOC);
            if($existing){
                if((int)$existing['order_id']!==$orderId||!hash_equals($existing['capture_hash'],$hash))throw new \RuntimeException('Conflicting notice intent.');
                $db->exec('RELEASE SAVEPOINT paid_order_notice_intent');return 'duplicate';
            }
            [$state,$provider,$courier,$service,$cents,$currency]=self::shipping($db,$order);
            self::run($db,"INSERT INTO paid_order_notice_intents(order_id,capture_hash,payment_method,settlement,shipping_state,
                provider,courier_name,service_name,quoted_cents,currency,status,created_at)
                VALUES(?,?,?,?,?,?,?,?,?,?,'queued',?)",[$orderId,$hash,$order['payment_method'],$settlement,$state,$provider,$courier,$service,$cents,$currency,time()]);
            $db->exec('RELEASE SAVEPOINT paid_order_notice_intent');return 'queued';
        }catch(\Throwable $e){
            if($savepoint&&$db->inTransaction()){
                try{$db->exec('ROLLBACK TO SAVEPOINT paid_order_notice_intent');$db->exec('RELEASE SAVEPOINT paid_order_notice_intent');}catch(\Throwable $ignored){}
            }
            return 'unavailable';
        }
    }
}
