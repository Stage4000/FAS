<?php
declare(strict_types=1);

function fas_contact_spam_directory(): string
{
    return dirname(__DIR__, 2) . '/fas-private/contact-spam';
}

function fas_contact_spam_ip(array $server): ?string
{
    // Use the same allow-listed proxy policy as the existing abuse controls.
    require_once __DIR__ . '/../src/security/ClientIp.php';
    $ip = \FAS\Security\ClientIp::resolve($server)['ip'];
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) ? $ip : null;
}

function fas_contact_spam_country(string $file, string $ip): ?string
{
    if (!is_file($file) || is_link($file)) return null;
    $packed = inet_pton($ip);
    $db = new SQLite3($file, SQLITE3_OPEN_READONLY);
    $db->enableExceptions(true);
    $query = $db->prepare('SELECT last, country FROM ip_country WHERE family = :family AND first <= :first ORDER BY first DESC LIMIT 1');
    $query->bindValue(':family', strlen($packed), SQLITE3_INTEGER);
    $query->bindValue(':first', bin2hex($packed), SQLITE3_TEXT);
    $row = $query->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$row || strcmp(bin2hex($packed), $row['last']) > 0) return null;
    return preg_match('/\A[A-Z]{2}\z/D', $row['country']) && $row['country'] !== 'ZZ' ? $row['country'] : null;
}

function fas_contact_spam_prune(SQLite3 $db, int $now): void
{
    $query = $db->prepare('DELETE FROM events WHERE day < :oldest');
    $query->bindValue(':oldest', gmdate('Y-m-d', $now - 29 * 86400), SQLITE3_TEXT);
    $query->execute();
}

function fas_contact_spam_record(string $dir, array $server, string $outcome, ?int $now = null): bool
{
    if (!in_array($outcome, ['verification_rejected', 'accepted', 'mail_unavailable'], true)) return false;
    // Opt in by provisioning a private directory and the offline country database.
    $countryFile = $dir . '/country.sqlite3';
    $ip = fas_contact_spam_ip($server);
    if ($ip === null || is_link($dir) || !is_dir($dir) || !is_file($countryFile) || is_link($countryFile)) return false;
    if (DIRECTORY_SEPARATOR === '/' && (fileperms($dir) & 0077) !== 0) return false;
    $eventFile = $dir . '/events.sqlite3';
    if (is_link($eventFile) || (file_exists($eventFile) && !is_file($eventFile))) return false;
    try {
        $country = null;
        try { $country = fas_contact_spam_country($countryFile, $ip); } catch (Throwable) {}
        $mask = umask(0077);
        try { $db = new SQLite3($eventFile); } finally { umask($mask); }
        $db->enableExceptions(true);
        $db->busyTimeout(150);
        $db->exec('PRAGMA secure_delete=ON');
        $db->exec('CREATE TABLE IF NOT EXISTS events (day TEXT NOT NULL, ip TEXT NOT NULL, outcome TEXT NOT NULL, country TEXT, hits INTEGER NOT NULL, PRIMARY KEY (day, ip, outcome)) WITHOUT ROWID');
        $now ??= time();
        $db->exec('BEGIN IMMEDIATE');
        fas_contact_spam_prune($db, $now);
        // Limit stored rows per UTC day. Existing rows can still be counted at capacity.
        $query = $db->prepare('INSERT INTO events(day,ip,outcome,country,hits)
            SELECT :day,:ip,:outcome,:country,1
            WHERE EXISTS(SELECT 1 FROM events WHERE day=:day AND ip=:ip AND outcome=:outcome)
               OR (SELECT COUNT(*) FROM events WHERE day=:day) < 2000
            ON CONFLICT(day,ip,outcome) DO UPDATE SET hits=min(hits+1,2147483647), country=COALESCE(excluded.country,events.country)');
        $query->bindValue(':day', gmdate('Y-m-d', $now), SQLITE3_TEXT);
        $query->bindValue(':ip', $ip, SQLITE3_TEXT);
        $query->bindValue(':outcome', $outcome, SQLITE3_TEXT);
        $query->bindValue(':country', $country, $country === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $query->execute();
        $db->exec('COMMIT');
        return true;
    } catch (Throwable) {
        // Diagnostic outages must never affect mail delivery or expose metadata.
        return false;
    }
}
