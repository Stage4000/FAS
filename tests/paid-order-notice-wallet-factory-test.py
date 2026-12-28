"""Actual wallet factories with an isolated local SQLite and disabled provider transport."""
from pathlib import Path
import os
import shutil
import sqlite3
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='fas-notice-wallet-factory-') as directory:
    root = Path(directory)
    for folder in ['src', 'includes']:
        shutil.copytree(ROOT / folder, root / folder, ignore=shutil.ignore_patterns(
            'config.php', 'config.local.php', 'config.production.php', '*.db', '*.sqlite', '*.log'))
    (root / 'src/config/config.php').write_text('''<?php
return ['database'=>['path'=>__DIR__.'/../../fixture.sqlite'],
 'paypal'=>['client_id'=>'synthetic-fixture','client_secret'=>'synthetic-fixture','mode'=>'sandbox','currency'=>'USD']];
''')
    (root / 'test.php').write_text('''<?php
require_once __DIR__.'/src/payments/ApplePayFactory.php';
require_once __DIR__.'/src/payments/PaidOrderNoticeQueue.php';
require_once __DIR__.'/src/payments/PaidOrderNoticeDelivery.php';
$db=\\FAS\\Config\\Database::getInstance()->getConnection();
if($argv[1]==='complete'){
 \\FAS\\Payments\\PaidOrderNoticeQueue::install($db);
 \\FAS\\Payments\\PaidOrderNoticeDelivery::install($db);
}elseif($argv[1]==='intent-only'){
 \\FAS\\Payments\\PaidOrderNoticeQueue::install($db);
}elseif($argv[1]==='bad-key'){
 \\FAS\\Payments\\PaidOrderNoticeQueue::install($db);
 $db->exec('CREATE TABLE paid_order_notice_receipts(order_id INTEGER,status TEXT)');
}
foreach(['applepay','googlepay'] as $wallet){
 $service=\\FAS\\Payments\\ApplePayFactory::make($wallet);
 $prepared=new ReflectionProperty($service,'preparePaidNotice');
 $walletProperty=new ReflectionProperty($service,'wallet');
 if($prepared->getValue($service)!==($argv[2]==='true')||$walletProperty->getValue($service)!==$wallet)
   throw new RuntimeException('Unexpected factory feature policy');
 echo $wallet."\\n";
}
''')
    checks = 0
    for schema, flag, expected in [('missing', None, False), ('missing', '1', False),
        ('intent-only', '1', False), ('bad-key', '1', False), ('complete', None, False),
        ('complete', '0', False), ('complete', 'true', False), ('complete', '1', True)]:
        db = root / 'fixture.sqlite'
        if db.exists(): db.unlink()
        env = {k: v for k, v in os.environ.items() if k != 'FAS_PAID_ORDER_NOTICE_PREPARE'}
        if flag is not None: env['FAS_PAID_ORDER_NOTICE_PREPARE'] = flag
        result = subprocess.run(['php', '-d', 'disable_functions=mail,curl_exec,curl_multi_exec',
            str(root / 'test.php'), schema, 'true' if expected else 'false'], env=env,
            capture_output=True, text=True)
        assert result.returncode == 0, result.stderr
        assert result.stdout.splitlines() == ['applepay', 'googlepay'], result.stderr
        with sqlite3.connect(db) as connection:
            tables = {r[0] for r in connection.execute("SELECT name FROM sqlite_master WHERE type='table'")}
            want = {'paid_order_notice_intents', 'paid_order_notice_receipts'} if schema in ('complete','bad-key') else ({'paid_order_notice_intents'} if schema == 'intent-only' else set())
            assert tables == want, (schema, tables)
            assert all(connection.execute('SELECT COUNT(*) FROM '+table).fetchone()[0] == 0 for table in tables)
        checks += 2
    print(f'PASS {checks} actual wallet factory feature-mode cases; no provider request, implicit migration or queued intent')
