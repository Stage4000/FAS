<?php
declare(strict_types=1);
namespace FAS\Marketing;

/** Dormant, mandatory, purpose-specific abuse quota; never records raw actor or recipient. */
final class InventoryAlertAdmission
{
    private \PDO $db;
    private string $secret;
    private int $actorLimit;
    private int $recipientLimit;
    private int $globalLimit;
    private int $windowSeconds;
    private $clock;
    private string $binding;

    public function __construct(\PDO $db,string $secret,int $actorLimit,int $recipientLimit,int $globalLimit,int $windowSeconds,?callable $clock=null)
    {
        if($db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite'||$db->getAttribute(\PDO::ATTR_ERRMODE)!==\PDO::ERRMODE_EXCEPTION
            ||strlen($secret)<32||strlen($secret)>1024||$actorLimit<1||$recipientLimit<1||$globalLimit<1||$globalLimit>10000
            ||$actorLimit>$globalLimit||$recipientLimit>$globalLimit||$windowSeconds<60||$windowSeconds>86400){
            throw new \InvalidArgumentException('Explicit bounded private admission policy required.');
        }
        $this->db=$db;$this->secret=$secret;$this->actorLimit=$actorLimit;$this->recipientLimit=$recipientLimit;
        $this->globalLimit=$globalLimit;$this->windowSeconds=$windowSeconds;$this->clock=$clock??static fn()=>time();
        $this->binding=hash_hmac('sha256',json_encode([$actorLimit,$recipientLimit,$globalLimit,$windowSeconds],JSON_THROW_ON_ERROR),$secret);
    }

    /** Explicit setup only. Existing policy is not reset or silently rotated. */
    public function install():void
    {
        $this->atomic(function(){
            $this->db->exec("CREATE TABLE IF NOT EXISTS inventory_alert_quota_state(id INTEGER PRIMARY KEY CHECK(id=1),
                binding TEXT NOT NULL, clock INTEGER NOT NULL, started INTEGER NOT NULL, used INTEGER NOT NULL)");
            $this->db->exec("CREATE TABLE IF NOT EXISTS inventory_alert_quota(kind TEXT NOT NULL CHECK(kind IN ('actor','recipient')),
                token TEXT NOT NULL,used INTEGER NOT NULL,PRIMARY KEY(kind,token))");
            $this->statement("INSERT OR IGNORE INTO inventory_alert_quota_state VALUES(1,?,0,0,0)",[$this->binding]);
            $this->state();
        });
    }
    private function statement(string $sql,array $params=[]):\PDOStatement
    {
        $stmt=$this->db->prepare($sql);$stmt->execute($params);return $stmt;
    }
    private function atomic(callable $work):mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try{$result=$work();$this->db->exec('COMMIT');return $result;}
        catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
    }
    private function state():array
    {
        $state=$this->db->query('SELECT id,binding,clock,started,used FROM inventory_alert_quota_state LIMIT 2')->fetchAll(\PDO::FETCH_ASSOC);
        if(count($state)!==1||$state[0]['id']!==1||!is_string($state[0]['binding'])||!hash_equals($this->binding,$state[0]['binding'])){
            throw new \RuntimeException('Admission policy unavailable.');
        }
        $s=$state[0];
        foreach(['clock','started','used'] as $field)if(!is_int($s[$field])||$s[$field]<0)throw new \RuntimeException('Invalid private quota state.');
        if($s['started']>$s['clock']||$s['used']>$this->globalLimit||($s['started']===0)!==($s['used']===0))throw new \RuntimeException('Invalid private quota state.');
        // Counts must agree with the durable global charge; corrupt/missing rows
        // may not silently enlarge either actor or recipient capacity.
        $rows=$this->db->query('SELECT kind,token,used FROM inventory_alert_quota LIMIT '.(2*$this->globalLimit+1))->fetchAll(\PDO::FETCH_ASSOC);
        if(count($rows)>2*$this->globalLimit)throw new \RuntimeException('Invalid private quota cardinality.');
        $sums=['actor'=>0,'recipient'=>0];$seen=[];
        foreach($rows as $row){
            if(!isset($sums[$row['kind']])||!is_string($row['token'])||preg_match('/^[a-f0-9]{64}$/D',$row['token'])!==1
                ||!is_int($row['used'])||$row['used']<1||$row['used']>($row['kind']==='actor'?$this->actorLimit:$this->recipientLimit)){
                throw new \RuntimeException('Invalid private quota row.');
            }
            $identity=$row['kind'].':'.$row['token'];
            if(isset($seen[$identity]))throw new \RuntimeException('Duplicate private quota identity.');
            $seen[$identity]=true;$sums[$row['kind']]+=$row['used'];
        }
        if($sums['actor']!==$s['used']||$sums['recipient']!==$s['used'])throw new \RuntimeException('Incomplete private quota ledger.');
        return $s;
    }

    /** Caller supplies a verified server-side actor identity, never client body/header text. */
    public function admit(string $trustedActor,string $recipient):bool
    {
        if($trustedActor===''||strlen($trustedActor)>1024||preg_match('/[\x00-\x1f\x7f]/',$trustedActor)
            ||strlen($recipient)>254||filter_var($recipient,FILTER_VALIDATE_EMAIL)===false||$recipient!==strtolower(trim($recipient))){
            throw new \InvalidArgumentException('Bounded trusted admission subjects required.');
        }
        $actor=hash_hmac('sha256',"actor\0".$trustedActor,$this->secret);
        $address=hash_hmac('sha256',"recipient\0".$recipient,$this->secret);
        return $this->atomic(function()use($actor,$address){
            $now=($this->clock)();
            if(!is_int($now)||$now<1||$now>PHP_INT_MAX-86400)throw new \RuntimeException('Invalid quota clock.');
            $s=$this->state();if($now<$s['clock'])throw new \RuntimeException('Quota clock rollback.');
            if($s['started']===0||$s['started']<=$now-$this->windowSeconds){
                $this->db->exec('DELETE FROM inventory_alert_quota');$s['used']=0;$s['started']=$now;
            }
            $a=(int)$this->statement("SELECT used FROM inventory_alert_quota WHERE kind='actor' AND token=?",[$actor])->fetchColumn();
            $r=(int)$this->statement("SELECT used FROM inventory_alert_quota WHERE kind='recipient' AND token=?",[$address])->fetchColumn();
            if($s['used']>=$this->globalLimit||$a>=$this->actorLimit||$r>=$this->recipientLimit){
                $this->statement('UPDATE inventory_alert_quota_state SET clock=?,started=?,used=? WHERE id=1',[$now,$s['started'],$s['used']]);
                return false;
            }
            foreach(['actor'=>$actor,'recipient'=>$address] as $kind=>$token){
                $this->statement('INSERT INTO inventory_alert_quota(kind,token,used) VALUES(?,?,1)
                    ON CONFLICT(kind,token) DO UPDATE SET used=used+1',[$kind,$token]);
            }
            $this->statement('UPDATE inventory_alert_quota_state SET clock=?,started=?,used=? WHERE id=1',[$now,$s['started'],$s['used']+1]);
            return true;
        });
    }

    /** Explicit maintenance only. Never extends a window or erases an active one. */
    public function expire():bool
    {
        return $this->atomic(function(){
            $now=($this->clock)();$s=$this->state();
            if(!is_int($now)||$now<1||$now>PHP_INT_MAX-86400||$now<$s['clock'])throw new \RuntimeException('Invalid quota clock.');
            if($s['started']===0||$s['started']>$now-$this->windowSeconds)return false;
            $this->db->exec('DELETE FROM inventory_alert_quota');
            $this->statement('UPDATE inventory_alert_quota_state SET clock=?,started=0,used=0 WHERE id=1',[$now]);
            return true;
        });
    }
}
