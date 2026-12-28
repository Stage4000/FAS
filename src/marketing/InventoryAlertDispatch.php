<?php
declare(strict_types=1);
namespace FAS\Marketing;

require_once __DIR__.'/InventoryAlertDelivery.php';

/** Dormant bounded private worker contract, with no scheduler or real transport bound. */
final class InventoryAlertDispatch
{
    private \PDO $db;
    private InventoryAlertDelivery $delivery;
    private $clock;
    private $transport;
    private bool $configured;
    public function __construct(\PDO $db,int $confirmationTtl,int $activeTtl,?callable $clock=null,?InventoryAlertMessage $message=null,?callable $transport=null)
    {
        $this->db=$db;$this->clock=$clock??static fn()=>time();
        $this->delivery=new InventoryAlertDelivery($db,$confirmationTtl,$activeTtl,$this->clock,$message);$this->transport=$transport;$this->configured=$message!==null&&$transport!==null;
    }
    private function now():int
    {
        $now=($this->clock)();if(!is_int($now)||$now<1)throw new \RuntimeException('Invalid dispatch clock.');return $now;
    }
    private function statement(string $sql,array $args):\PDOStatement
    {
        $stmt=$this->db->prepare($sql);$stmt->execute($args);return $stmt;
    }

    /** Private recipient only at the actual durable submitting claim, never in public data or batch receipts. */
    private function submit(array $payload):array
    {
        $nothing=static fn()=>['status'=>'not_submitted','receipt'=>'local-private-precondition-not-met'];
        $id=$payload['request_id']??null;$candidate=$payload['candidate_id']??null;$key=$payload['submission_key']??null;$message=$payload['message']??null;
        if(!is_int($id)||$id<1||!is_int($candidate)||$candidate<1||!is_string($key)||preg_match('/^[a-f0-9]{64}$/D',$key)!==1
            ||!is_array($message)||array_keys($message)!==['subject','text']||!is_string($message['subject'])||!is_string($message['text'])
            ||strlen($message['subject'])>128||strlen($message['text'])>4096||preg_match('/[\x00-\x1f\x7f]/',$message['subject'])){
            return $nothing();
        }
        try{
            $row=$this->statement("SELECT r.email,r.scope_hash,r.verified_at,r.verified_recipient_hash FROM inventory_alert_requests r
                JOIN inventory_alert_deliveries d ON d.request_id=r.id WHERE r.id=? AND r.status='active' AND r.verified_at IS NOT NULL
                AND r.active_expires>? AND r.consent_version=? AND r.scope_hash=d.scope_hash
                AND d.candidate_id=? AND d.submission_key=? AND d.status='submitting' AND d.claim_hash IS NOT NULL AND d.started_at IS NOT NULL",
                [$id,$this->now(),InventoryAlertRequests::CONSENT_VERSION,$candidate,$key])->fetch(\PDO::FETCH_ASSOC);
            if(!$row||!is_string($row['scope_hash'])||preg_match('/^[a-f0-9]{64}$/D',$row['scope_hash'])!==1
                ||!is_int($row['verified_at'])||$row['verified_at']<1||
                !hash_equals($key,hash('sha256','inventory-alert-v1:'.$id.':'.$row['scope_hash'].':'.$row['verified_at']))){
                return $nothing();
            }
            $recipient=InventoryAlertRequests::normalizeRecipient($row['email']);
            if($recipient!==$row['email']||!is_string($row['verified_recipient_hash'])||
                !hash_equals($row['verified_recipient_hash'],InventoryAlertRequests::recipientProof($id,$row['scope_hash'],$row['verified_at'],$recipient)))return $nothing();
        }catch(\Throwable $e){return $nothing();}
        // The provider call is outside any writer transaction. A later revocation
        // cannot retract an invocation that has already started.
        // Exceptions from the actual injected adapter stay ambiguous to Delivery.
        return ($this->transport)([
            'recipient'=>$recipient,'message'=>$message,'submission_key'=>$key,'request_id'=>$id,'candidate_id'=>$candidate,
        ]);
    }

    /**
     * Cursor-based finite active scan; no historical leads/newsletter rows.
     * Returns aggregate counts and an internal continuation cursor only.
     */
    public function runBatch(callable $discover,callable $readCurrent,int $afterId=0,int $limit=20):array
    {
        if($afterId<0||$limit<1||$limit>100)throw new \InvalidArgumentException('Invalid private dispatch bound.');
        if(!$this->configured)return ['status'=>'unavailable','processed'=>0,'counts'=>[],'next_after_id'=>null];
        $ids=$this->statement("SELECT r.id FROM inventory_alert_requests r LEFT JOIN inventory_alert_deliveries d ON d.request_id=r.id
            WHERE r.id>? AND r.status='active' AND r.verified_at IS NOT NULL AND r.verified_recipient_hash IS NOT NULL AND r.active_expires>? AND r.consent_version=?
              AND (d.request_id IS NULL OR (d.status='withdrawn' AND d.started_at IS NULL)) ORDER BY r.id LIMIT ?",
            [$afterId,$this->now(),InventoryAlertRequests::CONSENT_VERSION,$limit+1])->fetchAll(\PDO::FETCH_COLUMN);
        $more=count($ids)>$limit;if($more)array_pop($ids);
        $counts=[];$last=null;
        foreach($ids as $value){
            $id=(int)$value;if($id<1)throw new \RuntimeException('Invalid private dispatch identity.');
            $last=$id;
            try{$status=$this->delivery->attempt($id,$discover,$readCurrent,fn(array $payload)=>$this->submit($payload));}
            catch(\Throwable $e){$status='unavailable';}
            $counts[$status]=($counts[$status]??0)+1;
        }
        return ['status'=>'checked','processed'=>count($ids),'counts'=>$counts,'next_after_id'=>$more?$last:null];
    }
}
