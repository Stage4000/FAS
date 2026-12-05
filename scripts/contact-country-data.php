<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/contact-spam-signals.php';

if ($argc === 2 && $argv[1] === '--prune') {
    $file = fas_contact_spam_directory() . '/events.sqlite3';
    if (!is_file($file) || is_link($file)) exit;
    $db = new SQLite3($file, SQLITE3_OPEN_READWRITE);
    $db->enableExceptions(true);
    $db->busyTimeout(1000);
    $db->exec('PRAGMA secure_delete=ON');
    fas_contact_spam_prune($db, time());
    exit;
}
if ($argc !== 3 || !is_file($argv[1]) || file_exists($argv[2]) || is_link($argv[2])) {
    fwrite(STDERR, "Usage: php contact-country-data.php <DB-IP CSV.gz> <new SQLite output>\n");
    exit(2);
}
umask(0077);
$input = gzopen($argv[1], 'rb');
if ($input === false) exit(1);
// Build a staging file. The operator installs it only after the import succeeds.
$db = new SQLite3($argv[2]);
$db->enableExceptions(true);
$db->exec('CREATE TABLE ip_country (family INTEGER, first TEXT, last TEXT, country TEXT, PRIMARY KEY (family, first)) WITHOUT ROWID');
$db->exec('BEGIN');
$insert = $db->prepare('INSERT INTO ip_country VALUES (:family,:first,:last,:country)');
$rows = 0;
while (($line = gzgets($input, 2048)) !== false) {
    [$first, $last, $country] = array_pad(str_getcsv(trim($line), ',', '"', ''), 3, '');
    $a = filter_var($first, FILTER_VALIDATE_IP) ? inet_pton($first) : false;
    $b = filter_var($last, FILTER_VALIDATE_IP) ? inet_pton($last) : false;
    if ($a === false || $b === false || strlen($a) !== strlen($b) || strcmp($a, $b) > 0
        || !preg_match('/\A[A-Z]{2}\z/D', $country)) throw new RuntimeException('Invalid country range.');
    $insert->bindValue(':family', strlen($a), SQLITE3_INTEGER);
    $insert->bindValue(':first', bin2hex($a), SQLITE3_TEXT);
    $insert->bindValue(':last', bin2hex($b), SQLITE3_TEXT);
    $insert->bindValue(':country', $country, SQLITE3_TEXT);
    $insert->execute();
    ++$rows;
}
gzclose($input);
if (!$rows) throw new RuntimeException('No country ranges imported.');
$db->exec('COMMIT');
if ($db->querySingle('PRAGMA quick_check') !== 'ok') throw new RuntimeException('Country database failed verification.');
echo "Imported $rows country ranges.\n";
