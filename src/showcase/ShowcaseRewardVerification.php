<?php
declare(strict_types=1);

namespace FAS\Showcase;

/** Dormant private proof and allocation only. No active coupon, redemption,
 * transport, public route, scheduler, marketing subscription or gallery action.
 * Callers must protect the existing files and never expose/log private intents. */
final class ShowcaseRewardVerification
{
    private const PROOF_SECONDS = 86400;
    private const REWARD_SECONDS = 2592000;
    private const ISSUANCE_SCHEMA = "CREATE TABLE showcase_reward_issuances (
        email_key TEXT PRIMARY KEY NOT NULL CHECK(length(email_key)=64) REFERENCES showcase_reward_verification_claims(email_key),
        issuance_id TEXT UNIQUE NOT NULL CHECK(length(issuance_id)=32),
        submission_id TEXT NOT NULL CHECK(length(submission_id)=32),
        verified_at INTEGER NOT NULL CHECK(verified_at>0),
        issued_at INTEGER NOT NULL CHECK(issued_at>=verified_at),
        expires_at INTEGER NOT NULL CHECK(expires_at>issued_at),
        max_redemptions INTEGER NOT NULL CHECK(max_redemptions>=1 AND max_redemptions<=1000000),
        redemption_binding TEXT NOT NULL CHECK(redemption_binding IN ('verified_email','bearer')),
        code_hash TEXT UNIQUE NOT NULL CHECK(length(code_hash)=64))";
    private const SCHEMA = [
        'showcase_reward_verification_config' => "CREATE TABLE showcase_reward_verification_config (
            id INTEGER PRIMARY KEY CHECK(id=1), key_check TEXT NOT NULL CHECK(length(key_check)=64))",
        'showcase_reward_verification_claims' => "CREATE TABLE showcase_reward_verification_claims (
            email_key TEXT PRIMARY KEY NOT NULL CHECK(length(email_key)=64),
            challenge_id TEXT UNIQUE NOT NULL CHECK(length(challenge_id)=32),
            submission_id TEXT NOT NULL CHECK(length(submission_id)=32),
            retry_hash TEXT NOT NULL CHECK(length(retry_hash)=64),
            payload_hash TEXT NOT NULL CHECK(length(payload_hash)=64),
            issued_at INTEGER NOT NULL CHECK(issued_at>0),
            expires_at INTEGER NOT NULL CHECK(expires_at>issued_at),
            verified_at INTEGER CHECK(verified_at>=issued_at AND verified_at<expires_at))",
    ];

    private $source;
    private $db;
    private $secret;
    private $clock;
    private $maxClaims;

    public static function initialize(ShowcaseRepository $source, \PDO $db, string $secret): void
    {
        self::checkSecret($secret);
        $source->requireSeparateRewardStore($db);
        self::transaction($db, static function () use ($db,$secret): void {
            $objects = $db->query("SELECT name FROM main.sqlite_master WHERE substr(name,1,7)<>'sqlite_'")->fetchAll(\PDO::FETCH_COLUMN);
            if (!$objects) {
                foreach (self::SCHEMA as $sql) { $db->exec(preg_replace('/^CREATE TABLE /','CREATE TABLE main.',$sql)); }
                $db->prepare('INSERT INTO main.showcase_reward_verification_config VALUES (1,?)')->execute([self::keyCheck($secret)]);
            }
            self::checkSchema($db,$secret);
        });
    }

    /** Explicit operator-only additive private allocation store. No implicit
     * provisioning by verification, quote, or issuance requests. */
    public static function initializeRewardIssuance(ShowcaseRepository $source, \PDO $db, string $secret): void
    {
        self::checkSecret($secret);
        $source->requireSeparateRewardStore($db);
        self::transaction($db, static function () use ($db,$secret): void {
            self::checkSchema($db,$secret);
            if ($db->query("SELECT name FROM main.sqlite_master WHERE name='showcase_reward_issuances'")->fetchColumn()===false) {
                $db->exec(preg_replace('/^CREATE TABLE /','CREATE TABLE main.',self::ISSUANCE_SCHEMA));
            }
            self::checkSchema($db,$secret,true);
        });
    }

    public function __construct(ShowcaseRepository $source, \PDO $db, string $secret, int $maxClaims, ?callable $clock = null)
    {
        self::checkSecret($secret);
        $source->requireSeparateRewardStore($db);
        self::checkSchema($db,$secret);
        if ($maxClaims<1 || $maxClaims>1000000) { throw new \InvalidArgumentException('Explicit positive verification capacity required.'); }
        $this->maxClaims=$maxClaims;
        $this->source=$source;
        $this->db=$db;
        $this->secret=$secret;
        $this->clock=$clock ?? 'time';
    }

    /** Trusted caller supplies the already committed receipt and server-only retry key.
     * Private pending intent is suitable only for a future reviewed delivery adapter;
     * repeated requests return the same challenge. No delivery occurs here. */
    public function prepare(string $submissionId, string $retryKey): array
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{32,128}\z/D',$retryKey)) {
            throw new \DomainException('No eligible committed submission.');
        }
        $this->source->requireSeparateRewardStore($this->db);
        return $this->source->withCommittedRewardContact($submissionId,hash('sha256',$retryKey),function (array $contact): array {
            return self::transaction($this->db,function () use ($contact): array {
                self::checkSchema($this->db,$this->secret);
                $now=$this->now();
                $key=$this->emailKey($contact['email']);
                $existing=$this->by('email_key',$key);
                if ($existing && $existing['verified_at'] !== null) { return ['state'=>'already_verified']; }
                if ($existing && $now < $existing['issued_at']) { throw new \DomainException('No current verification intent.'); }
                if ($existing && $now < $existing['expires_at']) {
                    if (!$this->matchesContact($existing,$contact,$key)) { return ['state'=>'pending_existing']; }
                    return $this->privateIntent($existing,$contact['email']);
                }
                $row=['email_key'=>$key,'challenge_id'=>bin2hex(random_bytes(16)),
                    'submission_id'=>$contact['id'],'retry_hash'=>$contact['retry_hash'],'payload_hash'=>$contact['payload_hash'],
                    'issued_at'=>$now,'expires_at'=>$now+self::PROOF_SECONDS,'verified_at'=>null];
                if ($existing) {
                    $q=$this->db->prepare('UPDATE main.showcase_reward_verification_claims SET challenge_id=?,submission_id=?,retry_hash=?,payload_hash=?,issued_at=?,expires_at=? WHERE email_key=? AND verified_at IS NULL');
                    $q->execute([$row['challenge_id'],$row['submission_id'],$row['retry_hash'],$row['payload_hash'],$row['issued_at'],$row['expires_at'],$key]);
                    if ($q->rowCount()!==1) { throw new \DomainException('No current verification intent.'); }
                } else {
                    $count=$this->db->query('SELECT COUNT(*) FROM main.showcase_reward_verification_claims')->fetchColumn();
                    if (!is_int($count) || $count >= $this->maxClaims) {
                        throw new \OverflowException('Verification storage budget is full.');
                    }
                    $this->db->prepare('INSERT INTO main.showcase_reward_verification_claims VALUES (?,?,?,?,?,?,?,NULL)')
                        ->execute([$key,$row['challenge_id'],$row['submission_id'],$row['retry_hash'],$row['payload_hash'],$row['issued_at'],$row['expires_at']]);
                }
                return $this->privateIntent($row,$contact['email']);
            });
        });
    }

    /** Recipient capability validation for a future explicit-action adapter.
     * Returns only private verified state; no reward is issued or consumed. */
    public function verify(string $challengeId, string $proof): array
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D',$challengeId) || !preg_match('/\A[a-f0-9]{64}\z/D',$proof)) {
            throw new \DomainException('Invalid or expired verification.');
        }
        $this->source->requireSeparateRewardStore($this->db);
        self::checkSchema($this->db,$this->secret);
        $initial=$this->by('challenge_id',$challengeId);
        $this->requireProof($initial,$proof,$this->now());
        // No writer lock on verification storage while acquiring the source
        // lock; all state changes use source-first, separate-ledger ordering.
        return $this->source->withCommittedRewardContact($initial['submission_id'],$initial['retry_hash'],function (array $contact) use ($challengeId,$proof,$initial): array {
            return self::transaction($this->db,function () use ($contact,$challengeId,$proof,$initial): array {
                self::checkSchema($this->db,$this->secret);
                $now=$this->now();
                $current=$this->by('challenge_id',$challengeId);
                $this->requireProof($current,$proof,$now);
                $key=$this->emailKey($contact['email']);
                if (!$this->matchesContact($current,$contact,$key) || $current['issued_at']!==$initial['issued_at']) {
                    throw new \DomainException('Invalid or expired verification.');
                }
                if ($current['verified_at']!==null) { return ['state'=>'already_verified']; }
                $q=$this->db->prepare('UPDATE main.showcase_reward_verification_claims SET verified_at=? WHERE email_key=? AND challenge_id=? AND verified_at IS NULL');
                $q->execute([$now,$key,$challengeId]);
                if ($q->rowCount()!==1) { throw new \DomainException('Invalid or expired verification.'); }
                return ['state'=>'verified','email_key'=>$key,'submission_id'=>$current['submission_id'],'verified_at'=>$now];
            });
        });
    }

    /** Private allocation only, not creation or activation of a coupon.
     * The trusted operator must explicitly supply the unresolved redemption
     * policy; no default cap, transferability, sender, or checkout binding. */
    public function allocateReward(string $submissionId,string $retryKey,int $maxRedemptions,string $redemptionBinding): array
    {
        self::requireRewardPolicy($maxRedemptions,$redemptionBinding);
        return $this->withVerifiedReward($submissionId,$retryKey,function(array $claim,array $contact,int $now) use ($maxRedemptions,$redemptionBinding):array {
            $row=$this->issuance($claim);
            $created=false;
            if (!$row) {
                if ($now>253402300799-self::REWARD_SECONDS) throw new \LogicException('Invalid reward issuance clock.');
                $row=['email_key'=>$claim['email_key'],'issuance_id'=>bin2hex(random_bytes(16)),
                    'submission_id'=>$claim['submission_id'],'verified_at'=>$claim['verified_at'],'issued_at'=>$now,
                    'expires_at'=>$now+self::REWARD_SECONDS,'max_redemptions'=>$maxRedemptions,'redemption_binding'=>$redemptionBinding];
                $row['code_hash']=hash('sha256',$this->rewardCode($row));
                $this->db->prepare('INSERT INTO main.showcase_reward_issuances (email_key,issuance_id,submission_id,verified_at,issued_at,expires_at,max_redemptions,redemption_binding,code_hash)
                    VALUES (?,?,?,?,?,?,?,?,?)')->execute(array_values($row));
                $created=true;
            }
            $this->requireRewardMatch($row,$now,$maxRedemptions,$redemptionBinding);
            if ($now >= $row['expires_at']) return ['state'=>'expired_existing'];
            // Repeated allocation returns the same private intent; it does not
            // authorize a new delivery, coupon, redemption or a reset of expiry.
            return ['state'=>$created?'allocated':'already_allocated','private_intent'=>[
                'recipient'=>$contact['email'],'issuance_id'=>$row['issuance_id'],
                'issued_at'=>$row['issued_at'],'expires_at'=>$row['expires_at'],
                'redemption_binding'=>$row['redemption_binding'],
                'coupon_candidate'=>['code'=>$this->rewardCode($row),'description'=>'Showcase verified photo reward',
                    'discount_type'=>'percentage','discount_value'=>5,'minimum_purchase'=>0,
                    'max_uses'=>$row['max_redemptions'],'expires_at'=>gmdate('Y-m-d H:i:s',$row['expires_at']),
                    'is_active'=>0]]];
        });
    }

    /** Trusted private allocation preview; the original committed, explicitly
     * verified receipt is required even for a proposed bearer policy. This is
     * not a public checkout validation, order reservation or redemption. */
    public function quoteAllocatedReward(string $submissionId,string $retryKey,string $code,int $maxRedemptions,
        string $redemptionBinding,\FAS\Models\Product $products,array $cart,bool $anotherCouponApplied): array
    {
        self::requireRewardPolicy($maxRedemptions,$redemptionBinding);
        if (!preg_match('/\AFAS-SHOWCASE-[A-F0-9]{32}\z/D',$code) || $anotherCouponApplied) {
            throw new \DomainException('No eligible private reward quote.');
        }
        $this->withVerifiedReward($submissionId,$retryKey,function(array $claim,array $contact,int $now) use ($code,$maxRedemptions,$redemptionBinding):void {
            $row=$this->issuance($claim);
            if (!$row) throw new \DomainException('No eligible private reward quote.');
            $this->requireRewardMatch($row,$now,$maxRedemptions,$redemptionBinding);
            if ($now >= $row['expires_at'] || !hash_equals($row['code_hash'],hash('sha256',$code))) {
                throw new \DomainException('No eligible private reward quote.');
            }
        });
        // Price only after releasing the separate source/proof locks. A read
        // preview makes no order or hold and must never authorize a charge.
        require_once __DIR__.'/ShowcaseRewardPricing.php';
        return ShowcaseRewardPricing::quoteEffectiveMerchandise($products,$cart);
    }

    /** Authenticate the buyer-held capability against the already committed,
     * explicitly verified source. The callback may perform only local commerce
     * work: never a provider call while these private locks are held. */
    public function withCheckoutReward(string $code,string $email,callable $operation)
    {
        if (!preg_match('/\AFAS-SHOWCASE-[A-F0-9]{32}\z/D',$code)) throw new \DomainException('Reward unavailable.');
        $key=$this->emailKey($email);
        self::checkSchema($this->db,$this->secret,true);
        $initial=$this->by('email_key',$key);
        if (!$initial || $initial['verified_at']===null) throw new \DomainException('Reward unavailable.');
        return $this->source->withCommittedRewardContact($initial['submission_id'],$initial['retry_hash'],function(array $contact) use ($code,$key,$operation,$initial) {
            return self::transaction($this->db,function() use ($contact,$code,$key,$operation,$initial) {
                self::checkSchema($this->db,$this->secret,true);
                $claim=$this->by('email_key',$key);$now=$this->now();
                if (!$claim || $claim['verified_at']===null || $claim['verified_at']!==$initial['verified_at']
                    || $now<$claim['verified_at'] || !hash_equals($key,$this->emailKey($contact['email']))
                    || !$this->matchesContact($claim,$contact,$key)) throw new \DomainException('Reward unavailable.');
                $row=$this->issuance($claim);
                if (!$row) throw new \DomainException('Reward unavailable.');
                $this->requireRewardMatch($row,$now,1,'verified_email');
                if ($now >= $row['expires_at'] || !hash_equals($row['code_hash'],hash('sha256',$code))) {
                    throw new \DomainException('Reward unavailable.');
                }
                $at=strrpos($contact['email'],'@'); // Already verified by emailKey.
                $mailbox=substr($contact['email'],0,$at+1).strtolower(substr($contact['email'],$at+1));
                return $operation(['issuance_id'=>$row['issuance_id'],'buyer_digest'=>hash('sha256',$mailbox),'issued_at'=>$row['issued_at'],
                    'expires_at'=>$row['expires_at'],'authorized_at'=>$now]);
            });
        });
    }

    private function withVerifiedReward(string $submissionId,string $retryKey,callable $operation)
    {
        if (!preg_match('/\A[A-Za-z0-9_-]{32,128}\z/D',$retryKey)) throw new \DomainException('No eligible verified reward.');
        $this->source->requireSeparateRewardStore($this->db);
        return $this->source->withCommittedRewardContact($submissionId,hash('sha256',$retryKey),function(array $contact) use ($operation) {
            return self::transaction($this->db,function() use ($contact,$operation) {
                self::checkSchema($this->db,$this->secret,true);
                $now=$this->now();$key=$this->emailKey($contact['email']);$claim=$this->by('email_key',$key);
                if (!$claim || $claim['verified_at']===null || $now<$claim['verified_at'] || !$this->matchesContact($claim,$contact,$key)) {
                    throw new \DomainException('No eligible verified reward.');
                }
                return $operation($claim,$contact,$now);
            });
        });
    }

    private static function requireRewardPolicy(int $maxRedemptions,string $redemptionBinding): void
    {
        if ($maxRedemptions<1 || $maxRedemptions>1000000 || !in_array($redemptionBinding,['verified_email','bearer'],true)) {
            throw new \InvalidArgumentException('Explicit finite redemption limit and binding policy required.');
        }
    }

    private function rewardCode(array $row): string
    {
        return 'FAS-SHOWCASE-'.strtoupper(substr(hash_hmac('sha256',"showcase-reward-code\0".implode("\0",[
            $row['email_key'],$row['issuance_id'],$row['submission_id'],$row['verified_at'],$row['issued_at'],
            $row['expires_at'],$row['max_redemptions'],$row['redemption_binding']]),$this->secret),0,32));
    }

    private function issuance(array $claim): ?array
    {
        $q=$this->db->prepare('SELECT * FROM main.showcase_reward_issuances WHERE email_key=?');$q->execute([$claim['email_key']]);
        $row=$q->fetch(\PDO::FETCH_ASSOC);if (!$row) return null;
        if ($row['email_key']!==$claim['email_key'] || $row['submission_id']!==$claim['submission_id']
            || $row['verified_at']!==$claim['verified_at'] || !is_string($row['issuance_id']) || !preg_match('/\A[a-f0-9]{32}\z/D',$row['issuance_id'])
            || !is_int($row['issued_at']) || $row['issued_at']<$claim['verified_at'] || $row['issued_at']>253402300799-self::REWARD_SECONDS
            || !is_int($row['expires_at']) || $row['expires_at']!==$row['issued_at']+self::REWARD_SECONDS
            || !is_int($row['max_redemptions']) || !is_string($row['redemption_binding']) || !is_string($row['code_hash'])) {
            throw new \UnexpectedValueException('Invalid private reward allocation.');
        }
        self::requireRewardPolicy($row['max_redemptions'],$row['redemption_binding']);
        if (!hash_equals($row['code_hash'],hash('sha256',$this->rewardCode($row)))) {
            throw new \UnexpectedValueException('Invalid private reward allocation.');
        }
        return $row;
    }

    private function requireRewardMatch(array $row,int $now,int $maxRedemptions,string $redemptionBinding): void
    {
        if ($row['max_redemptions']!==$maxRedemptions || $row['redemption_binding']!==$redemptionBinding || $now<$row['issued_at']) {
            throw new \DomainException('No matching current private reward policy.');
        }
    }

    private function privateIntent(array $row,string $recipient): array
    {
        return ['state'=>'verification_pending','private_intent'=>['recipient'=>$recipient,
            'challenge_id'=>$row['challenge_id'],'proof'=>$this->proof($row),'expires_at'=>$row['expires_at'],
            'message_id'=>hash_hmac('sha256',"showcase-verification-message\0".$row['challenge_id'],$this->secret)]];
    }

    private function emailKey(string $email): string
    {
        // Domain is case-insensitive; preserve exact local part and do not guess
        // aliases, dots, or plus tags. Never alter the actual recipient.
        $at=strrpos($email,'@');
        if ($at===false || strlen($email)>254 || filter_var($email,FILTER_VALIDATE_EMAIL)===false) {
            throw new \DomainException('No eligible committed submission.');
        }
        $normalized=substr($email,0,$at+1).strtolower(substr($email,$at+1));
        return hash_hmac('sha256',"showcase-email-key\0".$normalized,$this->secret);
    }

    private function matchesContact(array $row,array $contact,string $key): bool
    {
        return hash_equals($row['email_key'],$key) && $row['submission_id']===$contact['id']
            && hash_equals($row['retry_hash'],$contact['retry_hash']) && hash_equals($row['payload_hash'],$contact['payload_hash']);
    }

    private function proof(array $row): string
    {
        return hash_hmac('sha256',"showcase-verification-proof\0".implode("\0",[$row['email_key'],$row['challenge_id'],
            $row['submission_id'],$row['retry_hash'],$row['payload_hash'],$row['issued_at'],$row['expires_at']]),$this->secret);
    }

    private function requireProof(?array $row,string $proof,int $now): void
    {
        if (!$row || $now<$row['issued_at'] || $now>=$row['expires_at'] || !hash_equals($this->proof($row),$proof)) {
            throw new \DomainException('Invalid or expired verification.');
        }
    }

    private function by(string $column,string $value): ?array
    {
        if (!in_array($column,['email_key','challenge_id'],true)) { throw new \LogicException('Invalid verification lookup.'); }
        $q=$this->db->prepare('SELECT * FROM main.showcase_reward_verification_claims WHERE '.$column.'=?');
        $q->execute([$value]);
        $row=$q->fetch(\PDO::FETCH_ASSOC);
        if (!$row) { return null; }
        foreach (['email_key','retry_hash','payload_hash'] as $key) {
            if (!is_string($row[$key]) || !preg_match('/\A[a-f0-9]{64}\z/D',$row[$key])) { throw new \UnexpectedValueException('Invalid private verification identity.'); }
        }
        foreach (['challenge_id','submission_id'] as $key) {
            if (!is_string($row[$key]) || !preg_match('/\A[a-f0-9]{32}\z/D',$row[$key])) { throw new \UnexpectedValueException('Invalid private verification identity.'); }
        }
        if (!is_int($row['issued_at']) || !is_int($row['expires_at']) || $row['issued_at']<1
            || $row['issued_at']>PHP_INT_MAX-self::PROOF_SECONDS || $row['expires_at']!==$row['issued_at']+self::PROOF_SECONDS
            || ($row['verified_at']!==null && (!is_int($row['verified_at']) || $row['verified_at']<$row['issued_at'] || $row['verified_at']>=$row['expires_at']))) {
            throw new \UnexpectedValueException('Invalid private verification interval.');
        }
        return $row;
    }

    private function now(): int
    {
        $now=($this->clock)();
        if (!is_int($now) || $now<1 || $now>PHP_INT_MAX-self::PROOF_SECONDS) { throw new \LogicException('Invalid server clock.'); }
        return $now;
    }

    private static function checkSecret(string $secret): void
    {
        if (strlen($secret)<32 || strlen($secret)>128) { throw new \InvalidArgumentException('Dedicated verification key required.'); }
    }

    private static function keyCheck(string $secret): string { return hash_hmac('sha256','showcase-verification-key-check-v1',$secret); }

    private static function checkSchema(\PDO $db,string $secret,bool $requireIssuance=false): void
    {
        $names=$db->query("SELECT name FROM main.sqlite_master WHERE substr(name,1,7)<>'sqlite_' ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN);
        $expected=array_keys(self::SCHEMA);sort($expected);
        $extended=self::SCHEMA+['showcase_reward_issuances'=>self::ISSUANCE_SCHEMA];
        $extendedNames=array_keys($extended);sort($extendedNames);
        if (($names!==$extendedNames && ($requireIssuance || $names!==$expected))
            || (int)$db->query("SELECT COUNT(*) FROM temp.sqlite_master WHERE type='trigger'")->fetchColumn()!==0) {
            throw new \LogicException('Exact dedicated verification store required.');
        }
        $schema=$names===$extendedNames?$extended:self::SCHEMA;
        foreach ($schema as $name=>$sql) {
            $q=$db->prepare('SELECT type,sql FROM main.sqlite_master WHERE name=?');$q->execute([$name]);$row=$q->fetch(\PDO::FETCH_ASSOC);
            if (!$row || $row['type']!=='table' || trim($row['sql'])!==trim($sql)) { throw new \LogicException('Exact dedicated verification schema required.'); }
        }
        $rows=$db->query('SELECT id,key_check FROM main.showcase_reward_verification_config')->fetchAll(\PDO::FETCH_ASSOC);
        if (count($rows)!==1 || $rows[0]['id']!==1 || !is_string($rows[0]['key_check']) || !hash_equals(self::keyCheck($secret),$rows[0]['key_check'])) {
            throw new \LogicException('Verification key binding required.');
        }
    }

    private static function transaction(\PDO $db,callable $operation)
    {
        $owned=false;
        try {
            $db->exec('BEGIN IMMEDIATE');$owned=true;$result=$operation();$db->exec('COMMIT');$owned=false;return $result;
        } catch (\Throwable $error) {
            if ($owned) {
                try {$db->exec('ROLLBACK');} catch (\Throwable $rollbackError) { throw new \RuntimeException('Verification rollback could not be verified.',0,$error); }
            }
            throw $error;
        }
    }
}
