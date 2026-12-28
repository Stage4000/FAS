<?php
declare(strict_types=1);
namespace FAS\Payments;

require_once __DIR__.'/PaidOrderNoticeMessage.php';
require_once __DIR__.'/PaidOrderNoticeSchema.php';

/** Dormant receipt contract for a verified paid-order merchant intent; no real sender or recipient. */
final class PaidOrderNoticeDelivery
{
    private \PDO $db;
    private $clock;
    public function __construct(\PDO $db,?callable $clock=null)
    {
        if($db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite'||$db->getAttribute(\PDO::ATTR_ERRMODE)!==\PDO::ERRMODE_EXCEPTION){
            throw new \InvalidArgumentException('Private SQLite with exception mode required.');
        }
        $this->db=$db;$this->clock=$clock??static fn()=>time();
    }
    public static function install(\PDO $db):void
    {
        if($db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite'||$db->getAttribute(\PDO::ATTR_ERRMODE)!==\PDO::ERRMODE_EXCEPTION){
            throw new \InvalidArgumentException('Private SQLite with exception mode required.');
        }
        $db->exec("CREATE TABLE IF NOT EXISTS paid_order_notice_receipts(
            order_id INTEGER PRIMARY KEY,submission_key TEXT NOT NULL UNIQUE,claim_hash TEXT,
            status TEXT NOT NULL CHECK(status IN ('submitting','accepted','not_submitted','unknown','withdrawn')),
            started_at INTEGER NOT NULL,finished_at INTEGER,receipt_hash TEXT
        )");
    }
    private function run(string $sql,array $params=[]):\PDOStatement
    {
        $s=$this->db->prepare($sql);$s->execute($params);return $s;
    }
    private function now():int
    {
        $now=($this->clock)();if(!is_int($now)||$now<1)throw new \RuntimeException('Invalid notice clock.');return $now;
    }
    private function atomic(callable $work):mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try{$result=$work();$this->db->exec('COMMIT');return $result;}
        catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
    }
    private static function current(\PDO $db,int $id,bool $unattempted=false):?array
    {
        if($id<1||!PaidOrderNoticeSchema::ready($db))return null;
        $sql="SELECT i.*,o.payment_method AS current_method,o.payment_status,o.order_status,o.paypal_order_id,o.paypal_transaction_id
            FROM paid_order_notice_intents i JOIN orders o ON o.id=i.order_id WHERE i.order_id=?";
        if($unattempted)$sql.=" AND NOT EXISTS(SELECT 1 FROM paid_order_notice_receipts r WHERE r.order_id=i.order_id)";
        $statement=$db->prepare($sql);$statement->execute([$id]);
        $row=$statement->fetch(\PDO::FETCH_ASSOC);
        if(!$row||$row['status']!=='queued'||$row['payment_status']!=='completed'||$row['order_status']==='cancelled'||
            $row['current_method']!==$row['payment_method']||!is_string($row['paypal_order_id'])||!is_string($row['paypal_transaction_id'])||
            !hash_equals($row['capture_hash'],hash('sha256',json_encode([$row['paypal_order_id'],$row['paypal_transaction_id']],JSON_THROW_ON_ERROR))))return null;
        // Remove raw payment identifiers immediately; never select recipient or address.
        unset($row['paypal_order_id'],$row['paypal_transaction_id'],$row['current_method'],$row['payment_status'],$row['order_status']);
        return $row;
    }
    /** Read-only staff preview of an unattempted, currently eligible saved intent.
     * No claim, queue mutation, recipient, transport, or raw payment/receipt identifiers.
     */
    public static function preview(\PDO $db,int $id):?array
    {
        try{
            $intent=self::current($db,$id,true);
            return $intent===null?null:PaidOrderNoticeMessage::render($intent);
        }catch(\Throwable $e){return null;}
    }
    /** Explicit single intent, no historical scanning or live transport. */
    public function attempt(int $id,callable $adapter):string
    {
        if(!PaidOrderNoticeSchema::ready($this->db))throw new \PDOException('Private notice durable schema unavailable.');
        $intent=self::current($this->db,$id);if($intent===null)return 'inactive';
        // Validate and render the captured immutable snapshot before reserving a
        // transport attempt. Invalid evidence cannot authorize a false message.
        try{$message=PaidOrderNoticeMessage::render($intent);}
        catch(\InvalidArgumentException $e){return 'invalid';}
        $claim=$this->atomic(function()use($id,$intent){
            if(self::current($this->db,$id)!==$intent)return null;
            if($this->run('SELECT 1 FROM paid_order_notice_receipts WHERE order_id=?',[$id])->fetchColumn())return null;
            $key=hash('sha256','paid-order-notice-v1:'.$id.':'.$intent['capture_hash']);
            $hash=hash('sha256',random_bytes(32));
            $this->run("INSERT INTO paid_order_notice_receipts(order_id,submission_key,claim_hash,status,started_at) VALUES(?,?,?,'submitting',?)",
                [$id,$key,$hash,$this->now()]);
            return ['submission_key'=>$key,'claim_hash'=>$hash];
        });
        if($claim===null)return 'held';
        // A local refund or payment-reference change before invocation prevents a notice.
        if(self::current($this->db,$id)!==$intent){
            $this->finish($id,$claim,'withdrawn',null);return 'withdrawn';
        }
        if(!$this->run("SELECT 1 FROM paid_order_notice_receipts WHERE order_id=? AND claim_hash=? AND status='submitting'",
            [$id,$claim['claim_hash']])->fetchColumn())return 'unknown';
        $status='unknown';$receipt=null;
        try{
            $reply=$adapter(['order_id'=>$id,'submission_key'=>$claim['submission_key'],'payment_method'=>$intent['payment_method'],
                'settlement'=>$intent['settlement'],'shipping_state'=>$intent['shipping_state'],'provider'=>$intent['provider'],
                'courier_name'=>$intent['courier_name'],'service_name'=>$intent['service_name'],'quoted_cents'=>$intent['quoted_cents'],'currency'=>$intent['currency'],
                'message'=>$message]);
            if(is_array($reply)&&count($reply)===2&&in_array($reply['status']??null,['accepted','not_submitted'],true)&&
                is_string($reply['receipt']??null)&&$reply['receipt']!==''&&strlen($reply['receipt'])<=256&&
                preg_match('//u',$reply['receipt'])===1&&!preg_match('/[\x00-\x1f\x7f]/',$reply['receipt'])){
                $status=$reply['status'];$receipt=$reply['receipt'];
            }
        }catch(\Throwable $e){/* Possible submission: no raw response or automatic retry. */}
        return $this->finish($id,$claim,$status,$receipt);
    }
    private function finish(int $id,array $claim,string $status,?string $receipt):string
    {
        return $this->atomic(function()use($id,$claim,$status,$receipt){
            if(!PaidOrderNoticeSchema::ready($this->db))return 'unknown';
            $count=$this->run("UPDATE paid_order_notice_receipts SET status=?,claim_hash=NULL,finished_at=?,receipt_hash=?
                WHERE order_id=? AND claim_hash=? AND status='submitting'",
                [$status,$this->now(),$receipt===null?null:hash('sha256',$receipt),$id,$claim['claim_hash']])->rowCount();
            return $count===1?$status:'unknown';
        });
    }
    /** A stale started operation remains unknown; no reclaim/resend. */
    public function holdStale(int $age=900,int $limit=100):int
    {
        if($age<60||$age>86400||$limit<1||$limit>500)throw new \InvalidArgumentException('Invalid notice hold policy.');
        return $this->atomic(function()use($age,$limit){
            if(!PaidOrderNoticeSchema::ready($this->db))throw new \RuntimeException('Private notice receipt schema unavailable.');
            $now=$this->now();
            return $this->run("UPDATE paid_order_notice_receipts SET status='unknown',claim_hash=NULL,finished_at=?
                WHERE order_id IN (SELECT order_id FROM paid_order_notice_receipts WHERE status='submitting' AND started_at<=? ORDER BY order_id LIMIT ?)",
                [$now,$now-$age,$limit])->rowCount();
        });
    }
}
