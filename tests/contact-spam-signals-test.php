<?php
declare(strict_types=1);
require __DIR__.'/../includes/contact-spam-signals.php';
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$dir = sys_get_temp_dir().'/fas-contact-spam-test-'.bin2hex(random_bytes(7));
mkdir($dir, 0700);
try {
    $server = ['REMOTE_ADDR'=>'::ffff:8.8.8.8', 'HTTP_CF_CONNECTING_IP'=>'9.9.9.9',
        'HTTP_X_FORWARDED_FOR'=>'9.9.9.9', 'HTTP_CF_IPCOUNTRY'=>'GB'];
    check(fas_contact_spam_ip($server) === '8.8.8.8', 'Ignore forged proxy headers and normalize mapped IPv4');
    check(fas_contact_spam_ip(['REMOTE_ADDR'=>'127.0.0.1']) === null, 'No private/non-global address');
    check(!fas_contact_spam_record($dir, $server, 'accepted'), 'Disabled without the country database');
    $range = new SQLite3($dir.'/country.sqlite3');
    $range->exec("CREATE TABLE ip_country (family INTEGER, first TEXT, last TEXT, country TEXT, PRIMARY KEY(family,first)) WITHOUT ROWID");
    $range->exec("INSERT INTO ip_country VALUES (4,'08080800','080808ff','US'),
        (16,'26064700000000000000000000000000','26064700ffffffffffffffffffffffff','CA')");
    $range->close();
    check(fas_contact_spam_country($dir.'/country.sqlite3','8.8.9.1') === null, 'No country for IP in gap');
    check(fas_contact_spam_country($dir.'/country.sqlite3','2606:4700::1') === 'CA', 'IPv6 range lookup');
    $now = strtotime('2026-12-05 12:00:00 UTC');
    check(fas_contact_spam_record($dir, $server, 'accepted', $now-30*86400), 'Record historical fixture');
    check(fas_contact_spam_record($dir, $server, 'accepted', $now), 'Record accepted contact');
    check(fas_contact_spam_record($dir, $server, 'accepted', $now), 'Aggregate repeat');
    check(fas_contact_spam_record($dir, $server, 'verification_rejected', $now), 'Record rejected contact');
    check(!fas_contact_spam_record($dir, $server, 'arbitrary', $now), 'Reject undefined outcomes');
    $db = new SQLite3($dir.'/events.sqlite3');
    check($db->querySingle('SELECT COUNT(*) FROM events') === 2, 'Pruned old row, separated outcomes');
    check($db->querySingle("SELECT hits FROM events WHERE outcome='accepted'") === 2, 'Aggregate same-day records');
    check($db->querySingle("SELECT country FROM events WHERE outcome='accepted'") === 'US', 'Use offline data, not request header');
    check($db->querySingle("SELECT ip FROM events WHERE outcome='accepted'") === '8.8.8.8', 'Store validated IP');
    $db->close();
    if (DIRECTORY_SEPARATOR === '/') check((fileperms($dir.'/events.sqlite3') & 0077) === 0, 'Event database is private');
    echo "Contact spam signals tests passed.\n";
} finally {
    foreach (glob($dir.'/*') as $file) unlink($file);
    rmdir($dir);
}
