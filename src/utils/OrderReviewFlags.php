<?php
declare(strict_types=1);
namespace FAS\Utils;

require_once __DIR__.'/../shipping/ShippingOrder.php';
require_once __DIR__.'/../payments/PaidOrderNoticeReview.php';

use FAS\Shipping\ShippingOrder;
use FAS\Payments\PaidOrderNoticeReview;

/** Shared read-only evidence for the order list and staff dashboard. */
final class OrderReviewFlags
{
    public static function serviceAvailable(\PDO $db):bool
    {
        try{
            if(!ShippingOrder::installed($db)||$db->query("SELECT 1 FROM sqlite_temp_master WHERE name='order_shipping'")->fetchColumn()!==false)return false;
            $info=$db->query('PRAGMA main.table_info(order_shipping)')->fetchAll(\PDO::FETCH_ASSOC);
            $required=['order_id','provider','courier_name','service_name','quoted_cents','currency','origin_json','packages_json'];
            $keys=array_values(array_filter($info,static fn($row)=>(int)$row['pk']>0));
            return !array_diff($required,array_column($info,'name'))
                &&count($keys)===1&&$keys[0]['name']==='order_id'&&(int)$keys[0]['pk']===1;
        }catch(\Throwable $e){return false;}
    }

    /** All clauses are static trusted SQL; no request input is interpolated. */
    public static function conditions(\PDO $db):array
    {
        $shipping=self::serviceAvailable($db);
        $notice=PaidOrderNoticeReview::available($db);
        return [
            'shipping_available'=>$shipping,
            'notice_available'=>$notice,
            'paid_pending'=>"payment_status = 'completed' AND order_status = 'pending'",
            'missing_service'=>$shipping
                ? "payment_status = 'completed' AND order_status IN ('pending','paid','processing','shipped')
                    AND NOT EXISTS (SELECT 1 FROM order_shipping WHERE order_id = orders.id)"
                : '1=0',
            'no_order_tracking'=>"payment_status = 'completed' AND order_status IN ('processing','shipped')
                AND COALESCE(TRIM(tracking_number, ' ' || char(9) || char(10) || char(11) || char(13)), '') = ''",
            'notice_status'=>PaidOrderNoticeReview::statusSql($notice),
            'notice_review'=>PaidOrderNoticeReview::reviewSql($notice),
        ];
    }

    /** Null means the underlying evidence is unavailable, not no orders. */
    public static function summary(\PDO $db):array
    {
        $unknown=['paid_pending'=>null,'missing_service'=>null,'no_order_tracking'=>null,'notice_review'=>null];
        try{
            $flags=self::conditions($db);$parts=[];
            foreach(array_keys($unknown) as $key)$parts[]='COALESCE(SUM(CASE WHEN '.$flags[$key].' THEN 1 ELSE 0 END),0) AS '.$key;
            $row=$db->query('SELECT '.implode(', ',$parts).' FROM orders')->fetch(\PDO::FETCH_ASSOC);
            if(!$row)return $unknown;
            $counts=array_map(static fn($number)=>(int)$number,$row);
            if(!$flags['shipping_available'])$counts['missing_service']=null;
            if(!$flags['notice_available'])$counts['notice_review']=null;
            return $counts;
        }catch(\Throwable $e){return $unknown;}
    }
}
