<?php
declare(strict_types=1);

namespace FAS\Showcase;

require_once __DIR__.'/ShowcaseRewardCode.php';

/** Private delivery queue. The worker supplies transport after the queue commits its claim. */
final class ShowcaseRewardOutbox
{
    private const RETRY_SECONDS = 300;
    private const STALE_CLAIM_SECONDS = 600;
    private const MAX_LIFETIME_SECONDS = 30 * 86400;
    private const MAX_BATCH = 100;

    private \PDO $db;
    private $clock;

    public static function initialize(\PDO $db): void
    {
        self::checkConnection($db);
        self::transaction($db, static function () use ($db): void {
            $db->exec("CREATE TABLE IF NOT EXISTS main.showcase_reward_outbox (
                id TEXT PRIMARY KEY NOT NULL CHECK(length(id)=64),
                kind TEXT NOT NULL CHECK(kind IN ('verification','reward')),
                email TEXT,
                payload TEXT,
                expires_at INTEGER NOT NULL,
                ready_at INTEGER NOT NULL,
                claimed_at INTEGER,
                status TEXT NOT NULL CHECK(status IN ('queued','sending','uncertain','accepted','expired')),
                CHECK((status IN ('accepted','expired') AND email IS NULL AND payload IS NULL)
                    OR (status IN ('queued','sending','uncertain') AND email IS NOT NULL AND payload IS NOT NULL))
            )");
            $db->exec('CREATE INDEX IF NOT EXISTS main.showcase_reward_outbox_ready
                ON showcase_reward_outbox(status,ready_at,id)');
            $db->exec('CREATE INDEX IF NOT EXISTS main.showcase_reward_outbox_expiry
                ON showcase_reward_outbox(status,expires_at,id)');
        });
    }

    public function __construct(\PDO $db, ?callable $clock = null)
    {
        self::checkConnection($db);
        $db->query('SELECT id,kind,email,payload,expires_at,ready_at,claimed_at,status
            FROM main.showcase_reward_outbox LIMIT 0');
        $this->db = $db;
        $this->clock = $clock ?? 'time';
    }

    public function enqueue(string $id, string $kind, string $email, array $payload): void
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $id) || strlen($email)>254 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || !in_array($kind, ['verification','reward'], true)) {
            throw new \InvalidArgumentException('Invalid Showcase delivery message.');
        }
        $now = $this->now();
        $expiry = $payload['expires_at_utc'] ?? null;
        $tokenKey = $kind === 'verification' ? 'proof' : 'code';
        $token = $payload[$tokenKey] ?? null;
        if (count($payload) !== 2 || !is_string($token) || !is_string($expiry)
            || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/D', $expiry)
            || ($kind === 'verification' ? !preg_match('/\A[a-f0-9]{40}\z/D', $token) : !ShowcaseRewardCode::matches($token))) {
            throw new \InvalidArgumentException('Invalid Showcase delivery payload.');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $expiry, new \DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d H:i:s') !== $expiry || $date->getTimestamp() < 1
            || $date->getTimestamp() > $now + self::MAX_LIFETIME_SECONDS) {
            throw new \InvalidArgumentException('Invalid Showcase delivery expiration.');
        }
        $expiresAt = $date->getTimestamp();
        $encoded = json_encode([$tokenKey=>$token, 'expires_at_utc'=>$expiry], JSON_THROW_ON_ERROR);
        $active = $expiresAt > $now;
        self::transaction($this->db, function () use ($id, $kind, $email, $encoded, $expiresAt, $now, $active): void {
            $insert = $this->run('INSERT INTO main.showcase_reward_outbox
                (id,kind,email,payload,expires_at,ready_at,status) VALUES (?,?,?,?,?,?,?) ON CONFLICT(id) DO NOTHING',
                [$id,$kind,$active ? $email : null,$active ? $encoded : null,$expiresAt,$now,$active ? 'queued' : 'expired']);
            if ($insert->rowCount() === 1) {
                return;
            }
            $existing = $this->run('SELECT kind,email,payload,expires_at FROM main.showcase_reward_outbox WHERE id=?', [$id])
                ->fetch(\PDO::FETCH_ASSOC);
            if (!$existing || $existing['kind'] !== $kind || (int)$existing['expires_at'] !== $expiresAt
                || ($existing['payload'] !== null && ($existing['email'] !== $email || $existing['payload'] !== $encoded))) {
                throw new \LogicException('Showcase delivery ID is already in use.');
            }
        });
    }

    /** Only a definite false allows retry. Exceptions and interrupted workers leave an uncertain claim. */
    public function sendBatch(callable $sender, int $limit = 20): array
    {
        if ($limit < 1 || $limit > self::MAX_BATCH) {
            throw new \InvalidArgumentException('Showcase delivery batch limit is out of bounds.');
        }
        $now = $this->now();
        $stale = $now - self::STALE_CLAIM_SECONDS;
        $expired = $this->run("UPDATE main.showcase_reward_outbox
            SET status='expired',email=NULL,payload=NULL,claimed_at=NULL WHERE id IN (
                SELECT id FROM main.showcase_reward_outbox WHERE expires_at<=?
                AND (status IN ('queued','uncertain') OR (status='sending' AND claimed_at<=?))
                ORDER BY expires_at,id LIMIT $limit)", [$now,$stale])->rowCount();
        $uncertain = $this->run("UPDATE main.showcase_reward_outbox SET status='uncertain' WHERE id IN (
                SELECT id FROM main.showcase_reward_outbox WHERE status='sending' AND claimed_at<=? AND expires_at>?
                ORDER BY claimed_at,id LIMIT $limit)", [$stale,$now])->rowCount();
        $counts = ['accepted'=>0, 'failed'=>0, 'uncertain'=>$uncertain, 'expired'=>$expired];

        for ($index=0; $index<$limit; $index++) {
            $claimedAt = $this->now();
            $message = $this->claim($claimedAt);
            if ($message === null) {
                break;
            }
            try {
                $payload = json_decode($message['payload'], true, 4, JSON_THROW_ON_ERROR);
                $accepted = $sender($message['id'], $message['kind'], $message['email'], $payload);
            } catch (\Throwable $failure) {
                $accepted = null;
            }
            if ($accepted === true) {
                $this->run("UPDATE main.showcase_reward_outbox
                    SET status='accepted',email=NULL,payload=NULL,claimed_at=NULL
                    WHERE id=? AND claimed_at=? AND status IN ('sending','uncertain')", [$message['id'],$claimedAt]);
                $counts['accepted']++;
            } elseif ($accepted === false) {
                $this->run("UPDATE main.showcase_reward_outbox SET status='queued',ready_at=?,claimed_at=NULL
                    WHERE id=? AND claimed_at=? AND status IN ('sending','uncertain')",
                    [$this->now()+self::RETRY_SECONDS,$message['id'],$claimedAt]);
                $counts['failed']++;
            } else {
                $this->run("UPDATE main.showcase_reward_outbox SET status='uncertain'
                    WHERE id=? AND claimed_at=? AND status='sending'", [$message['id'],$claimedAt]);
                $counts['uncertain']++;
            }
        }
        return $counts;
    }

    private function claim(int $now): ?array
    {
        return self::transaction($this->db, function () use ($now): ?array {
            $row = $this->run("SELECT id,kind,email,payload FROM main.showcase_reward_outbox
                WHERE status='queued' AND ready_at<=? AND expires_at>? ORDER BY ready_at,id LIMIT 1", [$now,$now])
                ->fetch(\PDO::FETCH_ASSOC);
            if ($row === false) {
                return null;
            }
            $this->run("UPDATE main.showcase_reward_outbox SET status='sending',claimed_at=? WHERE id=?", [$now,$row['id']]);
            return $row;
        });
    }

    private function now(): int
    {
        $now = ($this->clock)();
        if (!is_int($now) || $now < 1 || $now > PHP_INT_MAX - self::MAX_LIFETIME_SECONDS) {
            throw new \LogicException('Invalid Showcase delivery clock.');
        }
        return $now;
    }

    private function run(string $sql, array $parameters): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }

    private static function checkConnection(\PDO $db): void
    {
        if ($db->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite' || $db->getAttribute(\PDO::ATTR_ERRMODE) !== \PDO::ERRMODE_EXCEPTION) {
            throw new \LogicException('Showcase delivery requires SQLite with exception mode.');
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
            try {
                $db->exec('ROLLBACK');
            } catch (\PDOException $alreadyClosed) {
                // A disputed commit must leave the message unavailable until its persisted state is read.
            }
            throw $failure;
        }
    }
}
