<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../src/security/SecurityStore.php';
use FAS\Security\SecurityStore;

$checks = 0;
function checkConstructor(bool $ok, string $message): void {
    global $checks; ++$checks;
    if (!$ok) throw new RuntimeException($message);
}
function connection(string $path): PDO {
    return new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
}
function meta(PDO $db): array {
    return $db->query("SELECT name,value FROM security_meta ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR);
}
function writer(PDO $db, callable $fn, string $mode='IMMEDIATE'): void {
    $db->exec('BEGIN '.$mode);
    try { $fn(); } finally { $db->exec('ROLLBACK'); }
}
function busy(callable $fn, string $message): void {
    try { $fn(); }
    catch (PDOException $e) {
        checkConstructor((int)($e->errorInfo[1] ?? 0)===5,$message); return;
    }
    throw new RuntimeException($message.': expected SQLITE_BUSY');
}
function invalid(callable $fn, string $message): void {
    try { $fn(); }
    catch (RuntimeException $e) {
        checkConstructor($e->getMessage()==='Invalid security metadata.',$message); return;
    }
    throw new RuntimeException($message.': expected rejection');
}
function fixture(callable $fn): void {
    $path=tempnam(sys_get_temp_dir(),'fas-security-constructor-');
    if ($path===false) throw new RuntimeException('Unable to create isolated SQLite fixture');
    try { $fn($path,connection($path)); }
    finally {
        foreach ([$path,$path.'-journal',$path.'-wal',$path.'-shm'] as $file) {
            if (is_file($file)) unlink($file);
        }
    }
}

fixture(function(string $path, PDO $db): void {
    // The initial schema/metadata writer is still mandatory and cannot bypass a held lock.
    writer($db,fn()=>busy(fn()=>new SecurityStore(connection($path)),
        'First initialization requires write access'));
    checkConstructor((int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE name='security_meta'")->fetchColumn()===0,
        'Failed first initialization leaves no metadata table');
    $store=new SecurityStore($db);
    $initial=meta($db);
    checkConstructor($initial['active']==='0' && preg_match('/\A[0-9a-f]{64}\z/',$initial['secret'])===1,
        'Unlocked first initialization retains generated secret and observe default');
    $store->activate(true);
    $store->saveRule('contact',1,3600,'enforce','192.0.2.1',1);
    checkConstructor($store->check(['contact'=>'192.0.2.1'],'192.0.2.1')['allowed'],'Seed one real reservation');
    // Avoid changing secret bytes during the test; use an uppercase valid case as a separate control.
    $before=meta($db);
    $buckets=$db->query("SELECT * FROM security_buckets ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $opened=null;
    writer($db,function() use ($path,&$opened,$before): void {
        // BEGIN IMMEDIATE reserves the writer lock but permits readers. No lock release
        // or retry occurs between the attempted constructor and these assertions.
        $opened=new SecurityStore(connection($path));
        checkConstructor($opened->active() && meta($opened->db)===$before,
            'Fully initialized metadata can be read under an independent held writer without writes');
        checkConstructor((int)$opened->db->query('PRAGMA busy_timeout')->fetchColumn()===750,
            'Original bounded busy timeout is unchanged');
        busy(fn()=>$opened->check(['contact'=>'192.0.2.1'],'192.0.2.1'),
            'Real rate reservation still requires writer lock, never bypasses capacity');
    });
    checkConstructor(meta($db)===$before && $db->query("SELECT * FROM security_buckets ORDER BY id")->fetchAll(PDO::FETCH_ASSOC)===$buckets,
        'Held lock leaves metadata and rate buckets unchanged');
    checkConstructor(!$opened->check(['contact'=>'192.0.2.1'],'192.0.2.1')['allowed'],
        'Opened instance honors exhausted capacity after writer release');
    writer($db,fn()=>busy(fn()=>new SecurityStore(connection($path)),
        'Exclusive lock blocks even initialized readers; do not bypass storage failure'),'EXCLUSIVE');
    checkConstructor(meta($db)===$before,'Unavailable reads leave metadata unchanged');
});

fixture(function(string $path, PDO $db): void {
    $store=new SecurityStore($db);
    $original=meta($db);
    $db->exec("DELETE FROM security_meta WHERE name='active'");
    writer($db,fn()=>busy(fn()=>new SecurityStore(connection($path)),
        'Missing active state still requires writer access'));
    checkConstructor(meta($db)===['secret'=>$original['secret']],'Locked partial initialization does not invent active state');
    $reopened=new SecurityStore(connection($path));
    checkConstructor(meta($db)===$original && !$reopened->active(),'Unlocked partial initialization restores only missing observe default');
    $reopened->activate(true);
    $db->exec("DELETE FROM security_meta WHERE name='secret'");
    writer($db,fn()=>busy(fn()=>new SecurityStore(connection($path)),
        'Missing secret still requires writer access'));
    checkConstructor(meta($db)===['active'=>'1'],'Locked missing secret preserves enforcement state');
    $reopened=new SecurityStore(connection($path));
    $new=meta($db);
    checkConstructor($new['active']==='1' && $reopened->active() && preg_match('/\A[0-9a-f]{64}\z/',$new['secret'])===1,
        'Unlocked missing secret is initialized without resetting enforcement');
});

fixture(function(string $path, PDO $db): void {
    $store=new SecurityStore($db);
    $upper=str_repeat('AB',32);
    $stmt=$db->prepare("UPDATE security_meta SET value=? WHERE name='secret'");
    $stmt->execute([$upper]);
    $db->exec("UPDATE security_meta SET value='1' WHERE name='active'");
    $expected=meta($db);
    writer($db,function() use ($path,$expected): void {
        $reopened=new SecurityStore(connection($path));
        checkConstructor(meta($reopened->db)===$expected && $reopened->active(),'Valid uppercase secret bytes are preserved');
    });
    foreach (['','invalid-secret',str_repeat('x',64)] as $badSecret) {
        $stmt->execute([$badSecret]); $before=meta($db);
        invalid(fn()=>new SecurityStore(connection($path)),'Malformed existing secret rejected without fallback');
        checkConstructor(meta($db)===$before,'Malformed existing secret not silently overwritten');
    }
    $stmt->execute([$upper]);
    foreach (['','yes','2'] as $badActive) {
        $active=$db->prepare("UPDATE security_meta SET value=? WHERE name='active'");
        $active->execute([$badActive]); $before=meta($db);
        invalid(fn()=>new SecurityStore(connection($path)),'Malformed active state rejected, never implicitly observe');
        checkConstructor(meta($db)===$before,'Malformed active state not silently overwritten');
    }
    $db->exec("DELETE FROM security_meta WHERE name='secret'");
    $before=meta($db);
    writer($db,fn()=>invalid(fn()=>new SecurityStore(connection($path)),
        'Invalid present metadata rejects before initializing missing counterpart'));
    checkConstructor(meta($db)===$before,'Invalid partial metadata does not generate replacement rows');
    $db->prepare("INSERT INTO security_meta(name,value) VALUES ('secret',?)")->execute([$upper]);
    $db->exec("UPDATE security_meta SET value='private-invalid-fixture-marker' WHERE name='active'");
    $before=meta($db);
    // Exercise the actual entry-point wrapper separately from this fixture's PDO.
    $code='putenv('.var_export('FAS_SECURITY_DB_PATH='.$path,true).'); require '
        .var_export(__DIR__.'/../includes/security.php',true).'; echo json_encode(['
        .'fas_security_check(["contact"=>"fixture"]),fas_security_check(["payment_recovery"=>"fixture"],true)]);';
    $process=proc_open([PHP_BINARY,'-r',$code],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    $out=stream_get_contents($pipes[1]); $err=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    checkConstructor(proc_close($process)===0 && $err==='','Existing security wrapper handles invalid storage without a crash');
    $response=json_decode($out,true,512,JSON_THROW_ON_ERROR);
    checkConstructor($response[0]['allowed']===false && $response[0]['status']===503 && $response[0]['rule']==='storage',
        'Malformed metadata fails closed for new submissions through existing wrapper');
    checkConstructor($response[1]['allowed']===true && $response[1]['status']===200 && $response[1]['rule']==='storage',
        'Existing payment recovery outage behavior is preserved');
    checkConstructor(!str_contains($out,'private-invalid-fixture-marker') && !str_contains($out,$path) && meta($db)===$before,
        'Wrapper exposes no corrupt metadata/path and never rewrites storage');
});

fixture(function(string $path, PDO $db): void {
    $store=new SecurityStore($db); $existing=meta($db);
    // Recreate the genuine pre-geo shape while all other schema objects remain initialized.
    $db->exec('DROP TABLE security_events');
    $db->exec("CREATE TABLE security_events (id INTEGER PRIMARY KEY AUTOINCREMENT, time INTEGER NOT NULL,
        ip TEXT NOT NULL, rule TEXT NOT NULL, outcome TEXT NOT NULL, path TEXT NOT NULL, actor INTEGER NOT NULL,
        detail TEXT NOT NULL, count INTEGER NOT NULL DEFAULT 1, aggregate_key TEXT UNIQUE);
        CREATE INDEX security_event_time ON security_events(time);
        CREATE INDEX security_event_filter ON security_events(outcome,time);");
    writer($db,fn()=>busy(fn()=>new SecurityStore(connection($path)),
        'Valid metadata cannot bypass required legacy schema migration'));
    $columns=array_column($db->query('PRAGMA table_info(security_events)')->fetchAll(),'name');
    checkConstructor(!in_array('geo_country',$columns,true) && meta($db)===$existing,'Locked migration leaves legacy metadata/schema intact');
    $reopened=new SecurityStore(connection($path));
    $columns=array_column($db->query('PRAGMA table_info(security_events)')->fetchAll(),'name');
    checkConstructor(count(array_intersect(['geo_country','geo_region','geo_city'],$columns))===3 && meta($db)===$existing,
        'Unlocked legacy migration remains intact and preserves metadata');
});
echo "$checks security constructor checks passed\n";
