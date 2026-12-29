<?php
declare(strict_types=1);
namespace FAS\Payments;

require_once __DIR__.'/ApplePayContext.php';
require_once __DIR__.'/../showcase/ShowcaseRewardPricing.php';

/** Private commerce receipt, never a coupon-table entry. No automatic release.
 * All writes run under the same commerce writer lock as the associated order. */
final class ShowcaseRewardReservations
{
    public const MARKER='FAS-SHOWCASE-REWARD';
    private const SCHEMA="CREATE TABLE showcase_reward_reservations (
        issuance_id TEXT PRIMARY KEY NOT NULL CHECK(length(issuance_id)=32),
        order_id INTEGER UNIQUE NOT NULL REFERENCES orders(id),
        order_digest TEXT NOT NULL CHECK(length(order_digest)=64),
        reserved_at INTEGER NOT NULL,
        expires_at INTEGER NOT NULL CHECK(expires_at>reserved_at),
        state TEXT NOT NULL CHECK(state IN ('reserved','needs_review','consumed','consumed_review')),
        capture_digest TEXT UNIQUE CHECK(capture_digest IS NULL OR length(capture_digest)=64),
        settled_at INTEGER,
        CHECK((state IN ('reserved','needs_review') AND capture_digest IS NULL AND settled_at IS NULL)
          OR (state IN ('consumed','consumed_review') AND capture_digest IS NOT NULL AND settled_at IS NOT NULL)))";

    public static function initialize(\PDO $db):void
    {
        $db->beginTransaction();
        try {
            $db->exec('UPDATE main.orders SET id=id WHERE 0');
            if (!$db->query("SELECT 1 FROM main.sqlite_master WHERE name='showcase_reward_reservations'")->fetchColumn()) {
                $db->exec(preg_replace('/^CREATE TABLE /','CREATE TABLE main.',self::SCHEMA));
            }
            self::schema($db);$db->commit();
        } catch (\Throwable $e) {if($db->inTransaction())$db->rollBack();throw $e;}
    }
    private static function schema(\PDO $db):void
    {
        if ($db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite') self::unavailable();
        $rows=$db->query("SELECT sql FROM main.sqlite_master WHERE name='showcase_reward_reservations' AND type='table'")->fetchAll(\PDO::FETCH_COLUMN);
        if ($rows!==[self::SCHEMA] || $db->query("SELECT 1 FROM main.sqlite_master WHERE type='trigger' AND tbl_name='showcase_reward_reservations'")->fetchColumn()
            || $db->query("SELECT 1 FROM temp.sqlite_master WHERE name IN ('orders','order_items','showcase_reward_reservations') OR (type='trigger' AND tbl_name IN ('orders','showcase_reward_reservations'))")->fetchColumn()) self::unavailable();
    }
    private static function unavailable():never
    {
        throw new CheckoutProblem('reward_unavailable','This Showcase reward is unavailable. Check the code and verified email or contact support.',409);
    }
    private static function query(\PDO $db,string $sql,array $args):\PDOStatement
    {
        $q=$db->prepare($sql);$q->execute($args);return $q;
    }
    public static function available(\PDO $db,array $auth):void
    {
        self::schema($db);
        if (self::query($db,'SELECT 1 FROM main.showcase_reward_reservations WHERE issuance_id=?',[$auth['issuance_id']])->fetchColumn()) self::unavailable();
    }
    private static function order(\PDO $db,int $id):array
    {
        $row=self::query($db,'SELECT * FROM main.orders WHERE id=?',[$id])->fetch(\PDO::FETCH_ASSOC);
        if (!$row) self::unavailable();
        return $row;
    }
    private static function binding(\PDO $db,array $order):string
    {
        $subtotal=ApplePayContext::catalogCents($order['subtotal']);
        $discount=ApplePayContext::catalogCents($order['discount_amount']);
        $shipping=ApplePayContext::catalogCents($order['shipping_cost']);
        $total=ApplePayContext::catalogCents($order['total_amount']);
        if ($order['discount_code']!==self::MARKER || !in_array($order['payment_method'],['paypal','applepay','googlepay'],true)
            || ApplePayContext::catalogCents($order['tax_amount'])!==0
            || $discount!==\FAS\Showcase\ShowcaseRewardPricing::discountCents($subtotal,false)
            || $total!==$subtotal+$shipping-$discount || $total<1) self::unavailable();
        $items=self::query($db,'SELECT product_id,quantity,unit_price,total_price FROM main.order_items WHERE order_id=? ORDER BY product_id,id',[(int)$order['id']])->fetchAll(\PDO::FETCH_ASSOC);
        $lines=[];$sum=0;
        foreach($items as $item){
            $id=(int)$item['product_id'];$qty=(int)$item['quantity'];$unit=ApplePayContext::catalogCents($item['unit_price']);$line=ApplePayContext::catalogCents($item['total_price']);
            if($id<1 || $qty<1 || isset($lines[$id]) || $line!==$qty*$unit) self::unavailable();
            $lines[$id]=[$qty,$unit,$line];$sum+=$line;
        }
        if(!$lines || $sum!==$subtotal)self::unavailable();
        return hash('sha256',json_encode([(int)$order['id'],$order['order_number'],$order['customer_email'],$order['payment_method'],$subtotal,$shipping,$discount,$total,$lines],JSON_THROW_ON_ERROR));
    }
    public static function reserve(\PDO $db,int $id,array $auth):void
    {
        if (!$db->inTransaction()) throw new \LogicException('Reward reservation requires an order transaction.');
        self::available($db,$auth);
        $order=self::order($db,$id);
        $now=time();
        $email=$order['customer_email'];$at=is_string($email)?strrpos($email,'@'):false;
        if ($at===false || !hash_equals($auth['buyer_digest'],hash('sha256',substr($email,0,$at+1).strtolower(substr($email,$at+1))))) self::unavailable();
        if ($order['payment_status']!=='pending' || $now<$auth['authorized_at'] || $now >= $auth['expires_at']) self::unavailable();
        self::query($db,"INSERT INTO main.showcase_reward_reservations VALUES (?,?,?,?,?,'reserved',NULL,NULL)",
            [$auth['issuance_id'],$id,self::binding($db,$order),$now,$auth['expires_at']]);
    }
    public static function consume(\PDO $db,array $order,string $capture,bool $review):void
    {
        // A missing/mutated marker must not silently turn a reserved order
        // into an ordinary coupon. Invoke only when marker or table exists.
        $marked=($order['discount_code']??null)===self::MARKER;
        if (!$marked) {
            self::schema($db);
            if (self::query($db,'SELECT 1 FROM main.showcase_reward_reservations WHERE order_id=?',[(int)$order['id']])->fetchColumn()) self::unavailable();
            return;
        }
        if (!$db->inTransaction()) throw new \LogicException('Reward settlement requires an order transaction.');
        self::schema($db);$id=(int)$order['id'];
        $row=self::query($db,'SELECT * FROM main.showcase_reward_reservations WHERE order_id=?',[$id])->fetch(\PDO::FETCH_ASSOC);
        if (!$row || !hash_equals($row['order_digest'],self::binding($db,$order)) || $capture==='') self::unavailable();
        $digest=hash('sha256',$capture);
        if (in_array($row['state'],['consumed','consumed_review'],true)) {
            if (!hash_equals($row['capture_digest'],$digest)) self::unavailable();
            return;
        }
        $q=self::query($db,"UPDATE main.showcase_reward_reservations SET state=?,capture_digest=?,settled_at=? WHERE order_id=? AND state IN ('reserved','needs_review')",
            [$review?'consumed_review':'consumed',$digest,time(),$id]);
        if ($q->rowCount()!==1)self::unavailable();
    }
    public static function markReview(\PDO $db,int $id):void
    {
        $order=self::order($db,$id);
        if (($order['discount_code']??null)!==self::MARKER)return;
        if (!$db->inTransaction())throw new \LogicException('Reward review requires an order transaction.');
        self::schema($db);
        $q=self::query($db,"UPDATE main.showcase_reward_reservations SET state='needs_review' WHERE order_id=? AND state IN ('reserved','needs_review')",[$id]);
        if($q->rowCount()!==1)self::unavailable();
    }
    /** CLI-only caller; no capability, customer identity or raw provider reference returned. */
    public static function review(\PDO $db,int $id):array
    {
        self::schema($db);
        $order=self::order($db,$id);
        $row=self::query($db,'SELECT state,reserved_at,expires_at,settled_at,capture_digest FROM main.showcase_reward_reservations WHERE order_id=?',[$id])->fetch(\PDO::FETCH_ASSOC);
        if(!$row || $order['discount_code']!==self::MARKER)self::unavailable();
        return ['order_id'=>$id,'payment_method'=>$order['payment_method'],'payment_status'=>$order['payment_status'],
            'order_status'=>$order['order_status'],'reservation'=>$row,'release'=>'manual_review_only'];
    }
}
