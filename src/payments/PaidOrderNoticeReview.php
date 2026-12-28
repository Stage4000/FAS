<?php
declare(strict_types=1);
namespace FAS\Payments;

require_once __DIR__.'/PaidOrderNoticeDelivery.php';

/** Read-only merchant notice evidence for existing admin order screens. */
final class PaidOrderNoticeReview
{
    public static function available(\PDO $db):bool
    {
        try{
            $intents=$db->query('SELECT order_id,status FROM paid_order_notice_intents LIMIT 0');
            $receipts=$db->query('SELECT order_id,status FROM paid_order_notice_receipts LIMIT 0');
            if($intents===false||$receipts===false)return false;
            foreach(['paid_order_notice_intents','paid_order_notice_receipts'] as $table){
                $columns=$db->query('PRAGMA table_info('.$table.')')->fetchAll(\PDO::FETCH_ASSOC);
                $primary=array_values(array_filter($columns,static fn($column)=>(int)$column['pk']>0));
                if(count($primary)!==1||$primary[0]['name']!=='order_id'||(int)$primary[0]['pk']!==1)return false;
            }
            return true;
        }catch(\Throwable $e){return false;}
    }
    /** Static expression, never incorporates user input or exposes private receipt identifiers. */
    public static function statusSql(bool $available):string
    {
        if(!$available)return 'NULL';
        return "(CASE WHEN orders.payment_status IN ('completed','refunded') AND EXISTS(SELECT 1 FROM paid_order_notice_intents i WHERE i.order_id=orders.id AND i.status='queued')
            THEN COALESCE((SELECT r.status FROM paid_order_notice_receipts r WHERE r.order_id=orders.id),'queued') ELSE NULL END)";
    }
    public static function reviewSql(bool $available):string
    {
        return $available?self::statusSql(true)." IN ('unknown','not_submitted')":'1=0';
    }
    public static function statusForOrder(\PDO $db,int $id):?string
    {
        if($id<1||!self::available($db))return null;
        try{
            $s=$db->prepare('SELECT '.self::statusSql(true).' FROM orders WHERE id=?');$s->execute([$id]);$status=$s->fetchColumn();
            return is_string($status)?$status:null;
        }catch(\Throwable $e){return null;}
    }
    /** Only a valid, uniquely identified queued intent with no receipt may be previewed. */
    public static function previewForOrder(\PDO $db,int $id):?array
    {
        return self::available($db)?PaidOrderNoticeDelivery::preview($db,$id):null;
    }
    public static function label(mixed $status):?string
    {
        return match($status){
            'queued'=>'Merchant paid-order notice queued',
            'submitting'=>'Merchant paid-order notice submission pending; do not resend',
            'accepted'=>'Merchant paid-order notice submission accepted; delivery unconfirmed',
            'not_submitted'=>'Merchant paid-order notice not submitted — review',
            'unknown'=>'Merchant paid-order notice outcome unknown — review; do not resend',
            'withdrawn'=>'Merchant paid-order notice withdrawn before submission',
            default=>null,
        };
    }
}
