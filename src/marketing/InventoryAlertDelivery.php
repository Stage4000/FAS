<?php
declare(strict_types=1);
namespace FAS\Marketing;

require_once __DIR__.'/InventoryAlertRequests.php';
require_once __DIR__.'/InventoryAlertMessage.php';

/** Dormant one-time receipt preflight. No recipient, sender, provider or scheduler. */
final class InventoryAlertDelivery
{
    private \PDO $db;
    private InventoryAlertRequests $requests;
    private $clock;
    private ?InventoryAlertMessage $message;

    public function __construct(\PDO $db,int $confirmationTtl,int $activeTtl,?callable $clock=null,?InventoryAlertMessage $message=null)
    {
        $this->db=$db;$this->clock=$clock??static fn()=>time();$this->message=$message;
        $this->requests=new InventoryAlertRequests($db,$confirmationTtl,$activeTtl,$this->clock);
    }

    /** Explicit private migration after the request migration. */
    public static function install(\PDO $db):void
    {
        if($db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite'||$db->getAttribute(\PDO::ATTR_ERRMODE)!==\PDO::ERRMODE_EXCEPTION){
            throw new \InvalidArgumentException('Private SQLite with exception mode required.');
        }
        $db->exec("CREATE TABLE IF NOT EXISTS inventory_alert_deliveries(
            request_id INTEGER PRIMARY KEY,candidate_id INTEGER NOT NULL,fingerprint TEXT NOT NULL,scope_hash TEXT NOT NULL,
            submission_key TEXT NOT NULL UNIQUE,claim_hash TEXT,
            status TEXT NOT NULL CHECK (status IN ('reserved','submitting','withdrawn','accepted','not_submitted','unknown')),
            reserved_at INTEGER NOT NULL,started_at INTEGER,finished_at INTEGER,receipt_hash TEXT
        )");
    }
    private function run(string $sql,array $params=[]):\PDOStatement
    {
        $stmt=$this->db->prepare($sql);$stmt->execute($params);return $stmt;
    }
    private function now():int
    {
        $now=($this->clock)();
        if(!is_int($now)||$now<1)throw new \RuntimeException('Invalid delivery clock.');
        return $now;
    }
    private function atomic(callable $work):mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try{$result=$work();$this->db->exec('COMMIT');return $result;}
        catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
    }
    private function sameRequest(array $active):bool
    {
        return $this->requests->active($active['id'])===$active;
    }

    /** One receipt reservation per current verified request; only a locally withdrawn never-called attempt can be replaced. */
    private function reserve(array $active,int $candidate,string $fingerprint):?array
    {
        return $this->atomic(function()use($active,$candidate,$fingerprint){
            if(!$this->sameRequest($active))return null;
            $id=$active['id'];$scopeHash=$active['baseline']['scope_hash'];
            $prior=$this->run('SELECT status,started_at FROM inventory_alert_deliveries WHERE request_id=?',[$id])->fetch(\PDO::FETCH_ASSOC);
            if($prior&&($prior['status']!=='withdrawn'||$prior['started_at']!==null))return null;
            $claimHash=hash('sha256',random_bytes(32));
            $key=hash('sha256','inventory-alert-v1:'.$id.':'.$scopeHash.':'.$active['verified_at']);
            if($prior){
                if($this->run("UPDATE inventory_alert_deliveries SET candidate_id=?,fingerprint=?,claim_hash=?,status='reserved',reserved_at=?,
                    finished_at=NULL,receipt_hash=NULL WHERE request_id=? AND status='withdrawn' AND started_at IS NULL AND submission_key=?",
                    [$candidate,$fingerprint,$claimHash,$this->now(),$id,$key])->rowCount()!==1)return null;
            }else{
                $this->run("INSERT INTO inventory_alert_deliveries(request_id,candidate_id,fingerprint,scope_hash,submission_key,claim_hash,status,reserved_at)
                VALUES(?,?,?,?,?,?,'reserved',?)",[$id,$candidate,$fingerprint,$scopeHash,$key,$claimHash,$this->now()]);
            }
            return ['request_id'=>$id,'candidate_id'=>$candidate,'submission_key'=>$key,'claim_hash'=>$claimHash];
        });
    }
    /** This in-process path is invoked only when no adapter has been called. */
    private function withdraw(array $claim):void
    {
        $this->atomic(fn()=>$this->run("UPDATE inventory_alert_deliveries SET status='withdrawn',claim_hash=NULL,started_at=NULL,finished_at=?
            WHERE request_id=? AND claim_hash=? AND status IN ('reserved','submitting')",
            [$this->now(),$claim['request_id'],$claim['claim_hash']]));
    }
    private function current(array $active,int $candidate,string $fingerprint,callable $readCurrent):bool
    {
        if(!$this->sameRequest($active))return false;
        $row=$readCurrent($candidate,$active['scope']);
        if(!is_array($row)||!InventoryAlertMatch::stillEligible($active['scope'],$candidate,$fingerprint,$row))return false;
        return $this->sameRequest($active);
    }
    private function start(array $active,array $claim):bool
    {
        return $this->atomic(function()use($active,$claim){
            if(!$this->sameRequest($active))return false;
            return $this->run("UPDATE inventory_alert_deliveries SET status='submitting',started_at=? WHERE request_id=?
                AND claim_hash=? AND status='reserved'",[$this->now(),$claim['request_id'],$claim['claim_hash']])->rowCount()===1;
        });
    }
    private function finish(array $claim,string $status,?string $receipt):string
    {
        return $this->atomic(function()use($claim,$status,$receipt){
            $now=$this->now();
            if($this->run("UPDATE inventory_alert_deliveries SET status=?,receipt_hash=?,finished_at=?,claim_hash=NULL
                WHERE request_id=? AND claim_hash=? AND status='submitting'",
                [$status,$receipt===null?null:hash('sha256',$receipt),$now,$claim['request_id'],$claim['claim_hash']])->rowCount()!==1){
                return 'unknown';
            }
            if($status==='accepted'){
                $this->run("UPDATE inventory_alert_requests SET status='completed',closed_at=?,email='',scope_json='',
                    confirm_hash=NULL,cancel_hash=NULL,baseline_json=NULL,verified_recipient_hash=NULL,pending_recipient_hash=NULL WHERE id=? AND status='active' AND consent_version=?",
                    [$now,$claim['request_id'],InventoryAlertRequests::CONSENT_VERSION]);
            }
            return $status;
        });
    }

    /** Injected mock adapter receives only opaque deterministic submission key and listing/request identity. */
    public function attempt(int $requestId,callable $discover,callable $readCurrent,callable $adapter):string
    {
        $active=$this->requests->active($requestId);
        if($active===null)return 'inactive';
        $existing=$this->run('SELECT status FROM inventory_alert_deliveries WHERE request_id=?',[$requestId])->fetchColumn();
        if($existing!==false&&$existing!=='withdrawn')return 'held';
        $current=InventoryAlertMatch::snapshot($active['scope'],$discover($active['scope']));
        $new=InventoryAlertMatch::newlyEligible($active['baseline'],$current);
        if(!$new)return 'no_match';
        if($this->message===null)return 'unavailable';
        // No transport attempt when an explicit approved message origin is absent.
        $message=$this->message->available($active['scope']);
        $candidate=array_key_first($new);$fingerprint=$new[$candidate];
        if(!$this->current($active,$candidate,$fingerprint,$readCurrent))return 'not_eligible';
        $claim=$this->reserve($active,$candidate,$fingerprint);
        if($claim===null)return 'held';
        try{
            if(!$this->current($active,$candidate,$fingerprint,$readCurrent)||!$this->start($active,$claim)){
                $this->withdraw($claim);return 'withdrawn';
            }
            // The durable submitting receipt precedes this final read.
            if(!$this->current($active,$candidate,$fingerprint,$readCurrent)){
                $this->withdraw($claim);return 'withdrawn';
            }
        }catch(\Throwable $e){
            $this->withdraw($claim);return 'withdrawn';
        }
        // A stale-recovery callback may have lost the claim during the final catalog read.
        if(!$this->sameRequest($active)){
            $this->withdraw($claim);return 'withdrawn';
        }
        if(!$this->run("SELECT 1 FROM inventory_alert_deliveries WHERE request_id=? AND claim_hash=? AND submission_key=? AND status='submitting'",
            [$requestId,$claim['claim_hash'],$claim['submission_key']])->fetchColumn())return 'unknown';

        $status='unknown';$receipt=null;
        try{
            $reply=$adapter(['request_id'=>$requestId,'candidate_id'=>$candidate,'submission_key'=>$claim['submission_key'],'message'=>$message]);
            if(is_array($reply)&&count($reply)===2&&in_array($reply['status']??null,['accepted','not_submitted'],true)
                &&is_string($reply['receipt']??null)&&$reply['receipt']!==''&&strlen($reply['receipt'])<=256
                &&preg_match('//u',$reply['receipt'])===1&&!preg_match('/[\x00-\x1f\x7f]/',$reply['receipt'])){
                $status=$reply['status'];$receipt=$reply['receipt'];
            }
        }catch(\Throwable $e){/* possibly submitted: never log raw error or retry */}
        return $this->finish($claim,$status,$receipt);
    }

    /** Stale started attempts remain unknown and are never reclaimed or retried. */
    public function holdStale(int $ageSeconds=900,int $limit=100):int
    {
        if($ageSeconds<60||$ageSeconds>86400||$limit<1||$limit>500)throw new \InvalidArgumentException('Invalid hold policy.');
        return $this->atomic(function()use($ageSeconds,$limit){
            $now=$this->now();
            return $this->run("UPDATE inventory_alert_deliveries SET status='unknown',claim_hash=NULL,finished_at=? WHERE request_id IN
                (SELECT request_id FROM inventory_alert_deliveries WHERE status='submitting' AND started_at<=? ORDER BY request_id LIMIT ?)",
                [$now,$now-$ageSeconds,$limit])->rowCount();
        });
    }
}
