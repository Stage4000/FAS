RUNNER = "<?php\ndeclare(strict_types=1);\n// Isolated PHP endpoint harness; no real mail or verifier traffic.\n$site = $argv[1];\n$_SERVER = ['REQUEST_METHOD'=>'POST','REMOTE_ADDR'=>'8.8.8.8','HTTP_CF_CONNECTING_IP'=>'9.9.9.9'];\n$_POST = ['name'=>'Synthetic visitor','email'=>'visitor@example.invalid','subject'=>'Parts question',\n    'message'=>'Synthetic inquiry','cf-turnstile-response'=>'fixture'];\nfunction mail($to, $subject, $message, $headers, $params): bool {\n    if (str_contains($message.$headers, '8.8.8.8') || str_contains($message.$headers, 'Approximate country')) {\n        throw new RuntimeException('Diagnostics appeared in mail.');\n    }\n    if (!str_contains($headers, 'Reply-To: visitor@example.invalid')) throw new RuntimeException('Reply-to changed.');\n    file_put_contents(__DIR__.'/mail-ok', 'fixture');\n    return true;\n}\nrequire $site.'/api/contact-form.php';\n"
from contextlib import closing
import gzip
import json
import os
from pathlib import Path
import shutil
import sqlite3
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('PHP_BIN', 'php')

with tempfile.TemporaryDirectory(prefix='fas-contact-spam-integration-') as tmp:
    base = Path(tmp)
    site = base / 'site'
    private = base / 'fas-private/contact-spam'
    private.mkdir(parents=True, mode=0o700)
    for rel in ('api/contact-form.php', 'includes/contact-spam-signals.php', 'src/security/ClientIp.php'):
        dest = site / rel
        dest.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(ROOT / rel, dest)
    (site/'src/config').mkdir()
    (site/'src/config/config.php').write_text("<?php return [];")
    (site/'includes/security.php').write_text("<?php function fas_security_guard(...$args) {} function fas_security_body(...$args) {}")
    (site/'includes/contact-turnstile.php').write_text("""<?php
function fas_contact_turnstile_settings($config) { return ['enabled'=>true]; }
function fas_contact_turnstile_status($settings,$token) { return (int) getenv('FIXTURE_STATUS'); }
function fas_contact_recipient() { return 'support@example.invalid'; }
""")
    runner = base/'runner.php'
    runner.write_text(RUNNER)
    source = base/'country.csv.gz'
    with gzip.open(source, 'wt') as out:
        out.write('8.8.8.0,8.8.8.255,US\n2606:4700::,2606:4700:ffff:ffff:ffff:ffff:ffff:ffff,CA\n')
    subprocess.run([PHP, str(ROOT/'scripts/contact-country-data.php'), str(source),
                    str(private/'country.sqlite3')], check=True)
    def attempt(status):
        result = subprocess.run([PHP, '-d', 'disable_functions=mail', str(runner), str(site)],
                                env={**os.environ, 'FIXTURE_STATUS': str(status)}, check=True,
                                capture_output=True, text=True)
        return json.loads(result.stdout)
    assert not attempt(403)['success'] and not (base/'mail-ok').exists()
    assert attempt(200)['success'] and (base/'mail-ok').exists()
    assert not attempt(503)['success']
    with closing(sqlite3.connect(private/'events.sqlite3')) as db:
        assert db.execute('SELECT ip,country,outcome,hits FROM events ORDER BY outcome').fetchall() == [
            ('8.8.8.8', 'US', 'accepted', 1), ('8.8.8.8', 'US', 'verification_rejected', 1)
        ]
    (private/'country.sqlite3').unlink()
    assert attempt(200)['success']
print('Contact endpoint: accepted/rejected routing, mail privacy, fail-open diagnostics, offline import passed.')
