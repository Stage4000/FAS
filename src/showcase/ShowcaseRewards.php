<?php
declare(strict_types=1);

namespace FAS\Showcase;

require_once __DIR__ . '/ShowcaseRewardCode.php';

/** Durable guest identity and coupon issuance in the same SQLite DB as checkout.
 * The injected private queue must durably deduplicate by message ID and throw if
 * it cannot accept the message. No transport, secrets or production switches here.
 */
final class ShowcaseRewards
{
    private const PROOF_SECONDS = 86400;
    public const REWARD_SECONDS = 30 * 86400;
    private $db;
    private $showcase;
    private $secret;
    private $enqueue;
    private $clock;

    public function __construct(\PDO $inventory, ShowcaseRepository $showcase, string $secret, callable $enqueue, ?callable $clock = null)
    {
        self::checkStore($inventory, $secret);
        self::checkKey($inventory, $secret);
        $this->db = $inventory;
        $this->showcase = $showcase;
        $this->secret = $secret;
        $this->enqueue = $enqueue;
        $this->clock = $clock ?? 'time';
    }

    /** Explicit provisioning, never invoked by a public request or constructor. */
    public static function initialize(\PDO $inventory, string $secret): void
    {
        self::checkStore($inventory, $secret);
        self::transaction($inventory, static function () use ($inventory, $secret): void {
            $present = (int)$inventory->query("SELECT COUNT(*) FROM main.sqlite_master WHERE name IN
                ('showcase_reward_config','showcase_reward_contacts','showcase_reward_issues')")->fetchColumn();
            if ($present !== 0) {
                if ($present !== 3) throw new \LogicException('Incomplete reward schema.');
                self::checkKey($inventory, $secret);
                return;
            }
            $inventory->query('SELECT id,code,discount_type,discount_value,minimum_purchase,max_uses,times_used,expires_at,is_active FROM main.coupons LIMIT 0');
            $inventory->exec('CREATE TABLE main.showcase_reward_config (
                id INTEGER PRIMARY KEY CHECK (id=1), key_check TEXT NOT NULL)');
            $inventory->exec('CREATE TABLE main.showcase_reward_contacts (
                email_key TEXT PRIMARY KEY NOT NULL CHECK(length(email_key)=64),
                challenge_at INTEGER NOT NULL, challenge_queued INTEGER NOT NULL DEFAULT 0,
                verified_at INTEGER, submission_id TEXT CHECK(length(submission_id)=32))');
            $inventory->exec('CREATE TABLE main.showcase_reward_issues (
                email_key TEXT PRIMARY KEY NOT NULL REFERENCES showcase_reward_contacts(email_key),
                coupon_id INTEGER UNIQUE NOT NULL REFERENCES coupons(id), issued_at INTEGER NOT NULL,
                reward_queued INTEGER NOT NULL DEFAULT 0, reserved_order_id INTEGER)');
            $inventory->prepare('INSERT INTO main.showcase_reward_config VALUES (1,?)')
                ->execute([self::keyCheck($secret)]);
        });
    }

    /** Called after a genuine committed receipt, including lost-response retries.
     * A trusted repair worker can replay the same ID without inventing submissions.
     */
    public function accepted(string $submissionId): void
    {
        $message = $this->showcase->withEligibleRewardContact($submissionId, function (string $contact) use ($submissionId) {
            return $this->advance($contact, $submissionId, null);
        });
        $this->dispatch($message);
    }

    /** Optional pre-submission verification. Public adapters must rate-limit sends.
     * The response never returns the inbox proof or coupon to the caller.
     */
    public function requestVerification(string $email): void
    {
        $this->dispatch($this->advance($email, null, null));
    }

    /** Confirm by POST from the recipient; only the private queue sees the reward. */
    public function verify(string $email, string $proof): void
    {
        if (!preg_match('/\A[0-9a-f]{40}\z/D', $proof)) {
            throw new \DomainException('Invalid or expired verification.');
        }
        $this->dispatch($this->advance($email, null, $proof));
    }

    private function advance(string $email, ?string $submissionId, ?string $proof): ?array
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $email)) throw new \InvalidArgumentException('Enter a valid email.');
        $email = strtolower(trim($email));
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Enter a valid email.');
        }
        $key = hash_hmac('sha256', "email\0" . $email, $this->secret);
        return self::transaction($this->db, function () use ($email, $key, $submissionId, $proof) {
            $now = ($this->clock)();
            if (!is_int($now) || $now < 1 || $now > PHP_INT_MAX - self::REWARD_SECONDS) {
                throw new \LogicException('Invalid server clock.');
            }
            $row = $this->query('SELECT * FROM main.showcase_reward_contacts WHERE email_key=?', [$key])->fetch(\PDO::FETCH_ASSOC);
            if ($proof !== null) {
                if (!$row || $now < $row['challenge_at'] || $now >= $row['challenge_at'] + self::PROOF_SECONDS
                    || !hash_equals($this->proof($key, (int)$row['challenge_at']), $proof)) {
                    throw new \DomainException('Invalid or expired verification.');
                }
                $this->query('UPDATE main.showcase_reward_contacts SET verified_at=COALESCE(verified_at,?) WHERE email_key=?', [$now, $key]);
                $row['verified_at'] = $row['verified_at'] ?? $now;
            } elseif (!$row) {
                $this->query('INSERT INTO main.showcase_reward_contacts(email_key,challenge_at) VALUES (?,?)', [$key, $now]);
                $row = ['challenge_at' => $now, 'challenge_queued' => 0, 'verified_at' => null, 'submission_id' => null];
            }
            if ($submissionId !== null && $row['submission_id'] === null) {
                $this->query('UPDATE main.showcase_reward_contacts SET submission_id=? WHERE email_key=?', [$submissionId, $key]);
                $row['submission_id'] = $submissionId;
            }
            if ($row['verified_at'] === null) {
                if ($now >= $row['challenge_at'] + self::PROOF_SECONDS) {
                    $this->query('UPDATE main.showcase_reward_contacts SET challenge_at=?,challenge_queued=0 WHERE email_key=?', [$now, $key]);
                    $row['challenge_at'] = $now;
                    $row['challenge_queued'] = 0;
                }
                if ((int)$row['challenge_queued'] === 1) return null;
                return ['kind' => 'verification', 'key' => $key, 'email' => $email, 'time' => (int)$row['challenge_at'],
                    'payload' => ['proof' => $this->proof($key, (int)$row['challenge_at']),
                        'expires_at_utc' => gmdate('Y-m-d H:i:s', (int)$row['challenge_at'] + self::PROOF_SECONDS)]];
            }
            if ($row['submission_id'] === null) return null;
            return $this->reward($email, $key, $now);
        });
    }

    private function reward(string $email, string $key, int $now): ?array
    {
        $issued = $this->query('SELECT i.issued_at,i.reward_queued,c.code,c.expires_at,c.is_active,c.times_used
            FROM main.showcase_reward_issues i LEFT JOIN main.coupons c ON c.id=i.coupon_id WHERE i.email_key=?', [$key])
            ->fetch(\PDO::FETCH_ASSOC);
        if (!$issued) {
            $code = ShowcaseRewardCode::generate();
            $expires = gmdate('Y-m-d H:i:s', $now + self::REWARD_SECONDS);
            $this->query("INSERT INTO main.coupons(code,description,discount_type,discount_value,minimum_purchase,max_uses,times_used,expires_at,is_active)
                VALUES (?,'Customer Showcase','percentage',5,0,1,0,?,1)", [$code, $expires]);
            $couponId = $this->db->lastInsertId();
            $this->query('INSERT INTO main.showcase_reward_issues(email_key,coupon_id,issued_at) VALUES (?,?,?)', [$key, $couponId, $now]);
        } else {
            if ((int)$issued['reward_queued'] === 1 || (int)$issued['is_active'] !== 1 || (int)$issued['times_used'] > 0
                || $now >= (int)$issued['issued_at'] + self::REWARD_SECONDS) return null;
            $code = $issued['code'];
            $expires = $issued['expires_at'];
            if (!is_string($code) || !ShowcaseRewardCode::matches($code) || $expires !== gmdate('Y-m-d H:i:s', (int)$issued['issued_at'] + self::REWARD_SECONDS)) {
                throw new \LogicException('Issued reward data is inconsistent.');
            }
            $now = (int)$issued['issued_at'];
        }
        return ['kind' => 'reward', 'key' => $key, 'email' => $email, 'time' => $now,
            'payload' => ['code' => $code, 'expires_at_utc' => $expires]];
    }

    private function dispatch(?array $message): void
    {
        if ($message === null) return;
        $id = hash_hmac('sha256', implode('|', [$message['kind'], $message['key'], $message['time']]), $this->secret);
        ($this->enqueue)($id, $message['kind'], $message['email'], $message['payload']);
        if ($message['kind'] === 'verification') {
            $this->query('UPDATE main.showcase_reward_contacts SET challenge_queued=1 WHERE email_key=? AND challenge_at=?',
                [$message['key'], $message['time']]);
        } else {
            $this->query('UPDATE main.showcase_reward_issues SET reward_queued=1 WHERE email_key=? AND issued_at=?',
                [$message['key'], $message['time']]);
        }
    }

    private function proof(string $key, int $time): string
    {
        return substr(hash_hmac('sha256', "proof\0" . $key . '|' . $time, $this->secret), 0, 40);
    }

    private function query(string $sql, array $values): \PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($values);
        return $stmt;
    }

    private static function checkStore(\PDO $db, string $secret): void
    {
        if (strlen($secret) < 32 || $db->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            || $db->getAttribute(\PDO::ATTR_ERRMODE) !== \PDO::ERRMODE_EXCEPTION) {
            throw new \LogicException('A stable secret and SQLite inventory with exception mode are required.');
        }
    }

    private static function keyCheck(string $secret): string
    {
        return hash_hmac('sha256', 'showcase-reward-key-v1', $secret);
    }

    private static function checkKey(\PDO $db, string $secret): void
    {
        $check = $db->query('SELECT key_check FROM main.showcase_reward_config WHERE id=1')->fetchColumn();
        if (!is_string($check) || !hash_equals($check, self::keyCheck($secret))) {
            throw new \LogicException('Reward identity key differs from the provisioned key.');
        }
    }

    private static function transaction(\PDO $db, callable $operation)
    {
        $db->exec('BEGIN IMMEDIATE');
        try {
            $result = $operation();
            $db->exec('COMMIT');
            return $result;
        } catch (\Throwable $failure) {
            try { $db->exec('ROLLBACK'); } catch (\PDOException $alreadyRolledBack) {}
            throw $failure;
        }
    }
}
