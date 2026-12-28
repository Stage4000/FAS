<?php
declare(strict_types=1);
namespace FAS\Marketing;

require_once __DIR__.'/InventoryAlertDelivery.php';

/** Dormant explicit private retention and uncertain-submission preservation. No scheduler. */
final class InventoryAlertMaintenance
{
    private \PDO $db;
    private InventoryAlertRequests $requests;
    private InventoryAlertDelivery $delivery;
    private int $retention;
    private int $staleAge;
    private $clock;

    public function __construct(\PDO $db,int $confirmationTtl,int $activeTtl,int $closedRetentionSeconds,int $staleAgeSeconds,?callable $clock=null)
    {
        if($closedRetentionSeconds<3600||$closedRetentionSeconds>31536000||$staleAgeSeconds<60||$staleAgeSeconds>86400){
            throw new \InvalidArgumentException('Explicit bounded private retention policy required.');
        }
        $this->db=$db;$this->retention=$closedRetentionSeconds;$this->staleAge=$staleAgeSeconds;$this->clock=$clock??static fn()=>time();
        $this->requests=new InventoryAlertRequests($db,$confirmationTtl,$activeTtl,$this->clock);
        $this->delivery=new InventoryAlertDelivery($db,$confirmationTtl,$activeTtl,$this->clock);
    }
    private function now():int
    {
        $now=($this->clock)();if(!is_int($now)||$now<1)throw new \RuntimeException('Invalid maintenance clock.');return $now;
    }
    private function statement(string $sql,array $args=[]):\PDOStatement
    {
        $s=$this->db->prepare($sql);$s->execute($args);return $s;
    }

    /** Explicit invocation only; unknown and unresolved submissions remain intact. */
    public function maintain(int $limit=100):array
    {
        if($limit<1||$limit>500)throw new \InvalidArgumentException('Invalid maintenance bound.');
        $now=$this->now();
        // Check every required table/column before performing any maintenance.
        $this->statement('SELECT id,status,closed_at,email,scope_json,baseline_json,confirm_hash,cancel_hash,verified_recipient_hash,pending_recipient_hash FROM inventory_alert_requests LIMIT 0');
        $this->statement('SELECT request_id,status,started_at,claim_hash,receipt_hash FROM inventory_alert_deliveries LIMIT 0');
        $this->statement('SELECT request_id,state,receipt_hash FROM inventory_alert_confirmations LIMIT 0');
        $expired=$this->requests->expire($limit);
        $held=$this->delivery->holdStale($this->staleAge,$limit);
        $purged=$this->purge($now-$this->retention,$limit);
        return ['expired'=>$expired,'held_unknown'=>$held,'purged'=>$purged];
    }

    private function purge(int $cutoff,int $limit):int
    {
        if($cutoff<1)return 0;
        $this->db->exec('BEGIN IMMEDIATE');
        try{
            // Only closed rows with complete original scrub and known outcomes.
            // A missing or unknown receipt is not inferred from a provider.
            $ids=$this->statement("SELECT r.id FROM inventory_alert_requests r
                WHERE r.status IN ('cancelled','expired','completed') AND typeof(r.closed_at)='integer' AND r.closed_at>0 AND r.closed_at<=?
                AND (r.status<>'completed' OR EXISTS(SELECT 1 FROM inventory_alert_deliveries d WHERE d.request_id=r.id AND d.status='accepted'))
                AND r.email='' AND r.scope_json='' AND r.baseline_json IS NULL AND r.confirm_hash IS NULL AND r.cancel_hash IS NULL
                AND r.verified_recipient_hash IS NULL AND r.pending_recipient_hash IS NULL
                AND NOT EXISTS(SELECT 1 FROM inventory_alert_deliveries d WHERE d.request_id=r.id AND
                    COALESCE((d.status IN ('accepted','not_submitted') AND d.claim_hash IS NULL
                        AND length(d.receipt_hash)=64 AND d.receipt_hash NOT GLOB '*[^0-9a-f]*')
                    OR (d.status='withdrawn' AND d.started_at IS NULL AND d.claim_hash IS NULL AND d.receipt_hash IS NULL),0)<>1)
                AND NOT EXISTS(SELECT 1 FROM inventory_alert_confirmations v WHERE v.request_id=r.id AND
                    COALESCE((v.state='accepted' AND length(v.receipt_hash)=64 AND v.receipt_hash NOT GLOB '*[^0-9a-f]*')
                    OR (v.state='not_submitted' AND (v.receipt_hash IS NULL OR
                        (length(v.receipt_hash)=64 AND v.receipt_hash NOT GLOB '*[^0-9a-f]*'))),0)<>1)
                ORDER BY r.closed_at,r.id LIMIT ?",[$cutoff,$limit])->fetchAll(\PDO::FETCH_COLUMN);
            $count=0;
            foreach($ids as $value){
                $id=(int)$value;if($id<1)throw new \RuntimeException('Invalid private terminal identity.');
                $this->statement('DELETE FROM inventory_alert_deliveries WHERE request_id=?',[$id]);
                $this->statement('DELETE FROM inventory_alert_confirmations WHERE request_id=?',[$id]);
                if($this->statement('DELETE FROM inventory_alert_requests WHERE id=? AND status IN (\'cancelled\',\'expired\',\'completed\')',[$id])->rowCount()!==1){
                    throw new \RuntimeException('Private terminal retention state changed.');
                }
                $count++;
            }
            $this->db->exec('COMMIT');return $count;
        }catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
    }
}
