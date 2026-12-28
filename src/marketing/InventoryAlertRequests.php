<?php
declare(strict_types=1);
namespace FAS\Marketing;

require_once __DIR__.'/InventoryAlertMatch.php';

/** Dormant private verification, cancellation and retention boundary. */
final class InventoryAlertRequests
{
    public const CONSENT_VERSION='inventory-one-time-v1';
    public const CONSENT_TEXT='Email me one notice when new inventory matches this exact part identifier and manufacturer. This does not subscribe me to promotional emails.';
    private \PDO $db;
    private int $confirmationTtl;
    private int $activeTtl;
    private $clock;

    public function __construct(\PDO $db,int $confirmationTtl,int $activeTtl,?callable $clock=null)
    {
        if($db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite' || $db->getAttribute(\PDO::ATTR_ERRMODE)!==\PDO::ERRMODE_EXCEPTION){
            throw new \InvalidArgumentException('Private SQLite with exception mode required.');
        }
        if($confirmationTtl<60 || $confirmationTtl>86400 || $activeTtl<60 || $activeTtl>31536000){
            throw new \InvalidArgumentException('Explicit bounded retention policy required.');
        }
        $this->db=$db;$this->confirmationTtl=$confirmationTtl;$this->activeTtl=$activeTtl;
        $this->clock=$clock??static fn()=>time();
    }

    /** Explicit private setup. No legacy leads or newsletters are enrolled. */
    public static function install(\PDO $db):void
    {
        if($db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite' || $db->getAttribute(\PDO::ATTR_ERRMODE)!==\PDO::ERRMODE_EXCEPTION){
            throw new \InvalidArgumentException('Private SQLite with exception mode required.');
        }
        $db->exec("CREATE TABLE IF NOT EXISTS inventory_alert_requests(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT NOT NULL,scope_json TEXT NOT NULL,scope_hash TEXT NOT NULL,
            consent_version TEXT NOT NULL,consented_at INTEGER NOT NULL,
            status TEXT NOT NULL CHECK(status IN ('pending','active','cancelled','expired','completed')),
            confirm_hash TEXT UNIQUE,cancel_hash TEXT UNIQUE,
            confirm_expires INTEGER NOT NULL,verified_at INTEGER,active_expires INTEGER,
            baseline_json TEXT,closed_at INTEGER,verified_recipient_hash TEXT,pending_recipient_hash TEXT
        )");
        // Explicit additive compatibility only. Historical verified rows are
        // deliberately not backfilled or granted recipient authority.
        $columns=array_column($db->query('PRAGMA table_info(inventory_alert_requests)')->fetchAll(\PDO::FETCH_ASSOC),'name');
        if(!in_array('verified_recipient_hash',$columns,true))$db->exec('ALTER TABLE inventory_alert_requests ADD COLUMN verified_recipient_hash TEXT');
        if(!in_array('pending_recipient_hash',$columns,true))$db->exec('ALTER TABLE inventory_alert_requests ADD COLUMN pending_recipient_hash TEXT');
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS inventory_alert_open_scope ON inventory_alert_requests(email,scope_hash)
            WHERE status IN ('pending','active')");
    }

    private function run(string $sql,array $params=[]):\PDOStatement
    {
        $stmt=$this->db->prepare($sql);$stmt->execute($params);return $stmt;
    }
    private function atomic(callable $work):mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try{$result=$work();$this->db->exec('COMMIT');return $result;}
        catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
    }
    private function now():int
    {
        $now=($this->clock)();
        if(!is_int($now)||$now<1||$now>PHP_INT_MAX-31536000)throw new \RuntimeException('Invalid request clock.');
        return $now;
    }
    public static function normalizeRecipient(mixed $value):string
    {
        if(!is_string($value)||strlen($value)>320||preg_match('/[\x00-\x1f\x7f]/',$value)){
            throw new \InvalidArgumentException('A valid email is required.');
        }
        $value=strtolower(trim($value));
        if(strlen($value)>254||filter_var($value,FILTER_VALIDATE_EMAIL)===false){
            throw new \InvalidArgumentException('A valid email is required.');
        }
        return $value;
    }
    /** Private exact verified-recipient drift proof, scrubbed on closure. */
    public static function recipientProof(int $id,string $scopeHash,int $verifiedAt,string $recipient):string
    {
        if($id<1||$verifiedAt<1||preg_match('/^[a-f0-9]{64}$/D',$scopeHash)!==1||self::normalizeRecipient($recipient)!==$recipient){
            throw new \InvalidArgumentException('Invalid private verified-recipient identity.');
        }
        return hash('sha256',json_encode(['inventory-verified-recipient-v1',$id,$scopeHash,$verifiedAt,$recipient],JSON_THROW_ON_ERROR));
    }

    private static function pendingProof(array $row):?string
    {
        try{
            if(!is_string($row['scope_hash']??null)||preg_match('/^[a-f0-9]{64}$/D',$row['scope_hash'])!==1
                ||!is_string($row['confirm_hash']??null)||preg_match('/^[a-f0-9]{64}$/D',$row['confirm_hash'])!==1
                ||!is_int($row['consented_at']??null)||$row['consented_at']<1
                ||self::normalizeRecipient($row['email']??null)!==$row['email'])return null;
            return hash('sha256',json_encode(['inventory-pending-recipient-v1',$row['scope_hash'],$row['consented_at'],$row['confirm_hash'],$row['email']],JSON_THROW_ON_ERROR));
        }catch(\InvalidArgumentException|\TypeError $e){return null;}
    }
    private static function hasPendingProof(array $row):bool
    {
        $proof=self::pendingProof($row);
        return $proof!==null&&is_string($row['pending_recipient_hash']??null)&&hash_equals($row['pending_recipient_hash'],$proof);
    }

    private static function capability(mixed $token):?string
    {
        return is_string($token)&&preg_match('/^[a-f0-9]{64}$/D',$token)===1?hash('sha256',$token):null;
    }
    private static function scopeJson(array $scope):string
    {
        return json_encode(InventoryAlertMatch::scope($scope),JSON_THROW_ON_ERROR);
    }
    private static function storedScope(array $row):array
    {
        $raw=json_decode($row['scope_json'],true,16,JSON_THROW_ON_ERROR);
        if(!is_array($raw))throw new \RuntimeException('Invalid stored scope.');
        $canonical=self::scopeJson($raw);
        if($canonical!==$row['scope_json']||!hash_equals(hash('sha256',$canonical),$row['scope_hash'])){
            throw new \RuntimeException('Stored scope identity changed.');
        }
        return $raw;
    }

    /** Private receipt only: public route must never expose existence or capabilities. */
    public function request(mixed $email,array $scope,mixed $consentVersion,mixed $consent):array
    {
        if($consent!==true||$consentVersion!==self::CONSENT_VERSION)throw new \InvalidArgumentException('Explicit one-time consent required.');
        $email=self::normalizeRecipient($email);
        $scopeJson=self::scopeJson($scope);$scopeHash=hash('sha256',$scopeJson);
        return $this->atomic(function()use($email,$scopeJson,$scopeHash){
            $now=$this->now();
            $this->run("UPDATE inventory_alert_requests SET status='expired',closed_at=?,email='',scope_json='',confirm_hash=NULL,
                cancel_hash=NULL,baseline_json=NULL,verified_recipient_hash=NULL,pending_recipient_hash=NULL WHERE email=? AND scope_hash=? AND status IN ('pending','active') AND
                ((status='pending' AND confirm_expires<=?) OR (status='active' AND active_expires<=?) OR consent_version<>?)",
                [$now,$email,$scopeHash,$now,$now,self::CONSENT_VERSION]);
            if($this->run("SELECT 1 FROM inventory_alert_requests WHERE email=? AND scope_hash=? AND status IN ('pending','active')",
                [$email,$scopeHash])->fetchColumn())return ['created'=>false];
            $confirm=bin2hex(random_bytes(32));$cancel=bin2hex(random_bytes(32));
            $confirmHash=hash('sha256',$confirm);
            $pendingProof=self::pendingProof(['email'=>$email,'scope_hash'=>$scopeHash,'consented_at'=>$now,'confirm_hash'=>$confirmHash]);
            if($pendingProof===null)throw new \RuntimeException('Invalid private pending recipient proof.');
            $this->run("INSERT INTO inventory_alert_requests(email,scope_json,scope_hash,consent_version,consented_at,status,confirm_hash,cancel_hash,confirm_expires,pending_recipient_hash)
                VALUES(?,?,?,?,?,'pending',?,?,?,?)",[$email,$scopeJson,$scopeHash,self::CONSENT_VERSION,$now,
                $confirmHash,hash('sha256',$cancel),$now+$this->confirmationTtl,$pendingProof]);
            return ['created'=>true,'id'=>(int)$this->db->lastInsertId(),'confirm'=>$confirm,'cancel'=>$cancel];
        });
    }

    /** A private verification attempt must still target the current pending generation. */
    public function verificationReady(int $id,mixed $token):bool
    {
        $hash=self::capability($token);
        if($id<1||$hash===null)return false;
        $pending=$this->run("SELECT email,scope_hash,consented_at,confirm_hash,pending_recipient_hash FROM inventory_alert_requests
            WHERE id=? AND confirm_hash=? AND status='pending' AND consent_version=? AND confirm_expires>?",
            [$id,$hash,self::CONSENT_VERSION,$this->now()])->fetch(\PDO::FETCH_ASSOC);
        return $pending!==false&&self::hasPendingProof($pending);
    }

    /** Server-owned current catalog snapshot is captured at verified activation. */
    public function confirm(mixed $token,callable $catalog):bool
    {
        $hash=self::capability($token);if($hash===null)return false;
        $pending=$this->run("SELECT * FROM inventory_alert_requests WHERE confirm_hash=? AND status='pending'
            AND consent_version=? AND confirm_expires>?",[$hash,self::CONSENT_VERSION,$this->now()])->fetch(\PDO::FETCH_ASSOC);
        if(!$pending||!self::hasPendingProof($pending))return false;
        $scope=self::storedScope($pending);
        $baseline=InventoryAlertMatch::snapshot($scope,$catalog($scope));
        $baselineJson=json_encode($baseline,JSON_THROW_ON_ERROR);
        return $this->atomic(function()use($pending,$hash,$baselineJson){
            $now=$this->now();
            $recipientProof=self::recipientProof((int)$pending['id'],$pending['scope_hash'],$now,$pending['email']);
            return $this->run("UPDATE inventory_alert_requests SET status='active',verified_at=?,active_expires=?,baseline_json=?,confirm_hash=NULL,verified_recipient_hash=?,pending_recipient_hash=NULL
                WHERE id=? AND status='pending' AND confirm_hash=? AND consent_version=? AND consented_at=? AND scope_hash=?
                AND scope_json=? AND email=? AND pending_recipient_hash=? AND confirm_expires>?",
                [$now,$now+$this->activeTtl,$baselineJson,$recipientProof,$pending['id'],$hash,self::CONSENT_VERSION,$pending['consented_at'],
                $pending['scope_hash'],$pending['scope_json'],$pending['email'],$pending['pending_recipient_hash'],$now])->rowCount()===1;
        });
    }

    public function cancel(mixed $token):bool
    {
        $hash=self::capability($token);if($hash===null)return false;
        return $this->atomic(fn()=>$this->run("UPDATE inventory_alert_requests SET status='cancelled',closed_at=?,email='',scope_json='',
            confirm_hash=NULL,cancel_hash=NULL,baseline_json=NULL,verified_recipient_hash=NULL,pending_recipient_hash=NULL WHERE cancel_hash=? AND status IN ('pending','active')",
            [$this->now(),$hash])->rowCount()===1);
    }

    public function expire(int $limit=100):int
    {
        if($limit<1||$limit>500)throw new \InvalidArgumentException('Invalid maintenance bound.');
        return $this->atomic(function()use($limit){
            $now=$this->now();
            return $this->run("UPDATE inventory_alert_requests SET status='expired',closed_at=?,email='',scope_json='',confirm_hash=NULL,
                cancel_hash=NULL,baseline_json=NULL,verified_recipient_hash=NULL,pending_recipient_hash=NULL WHERE id IN (SELECT id FROM inventory_alert_requests WHERE status IN ('pending','active')
                AND ((status='pending' AND confirm_expires<=?) OR (status='active' AND active_expires<=?) OR consent_version<>?)
                ORDER BY id LIMIT ?)",[$now,$now,$now,self::CONSENT_VERSION,$limit])->rowCount();
        });
    }

    /** No recipient details or raw capability leave this private matching view. */
    public function active(int $id):?array
    {
        if($id<1)return null;
        $row=$this->run("SELECT * FROM inventory_alert_requests WHERE id=? AND status='active' AND consent_version=?
            AND verified_at IS NOT NULL AND active_expires>?",[$id,self::CONSENT_VERSION,$this->now()])->fetch(\PDO::FETCH_ASSOC);
        if(!$row||!is_string($row['verified_recipient_hash']??null))return null;
        try{
            $proof=self::recipientProof((int)$row['id'],$row['scope_hash'],(int)$row['verified_at'],$row['email']);
        }catch(\InvalidArgumentException|\TypeError $e){return null;}
        if(!hash_equals($row['verified_recipient_hash'],$proof))return null;
        $scope=self::storedScope($row);$baseline=json_decode($row['baseline_json'],true,32,JSON_THROW_ON_ERROR);
        if(!is_array($baseline)||!isset($baseline['scope_hash'])||!is_string($baseline['scope_hash'])||
            !hash_equals($row['scope_hash'],$baseline['scope_hash'])){
            throw new \RuntimeException('Stored baseline identity changed.');
        }
        InventoryAlertMatch::newlyEligible($baseline,$baseline);
        return ['id'=>(int)$row['id'],'scope'=>$scope,'baseline'=>$baseline,'verified_at'=>(int)$row['verified_at'],
            'expires'=>(int)$row['active_expires'],'consent_version'=>$row['consent_version']];
    }
}
