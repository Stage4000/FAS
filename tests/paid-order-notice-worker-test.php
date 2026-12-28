<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../src/payments/PaidOrderNoticeWorker.php';
require_once __DIR__.'/../src/payments/PaidOrderNoticePolicy.php';
require __DIR__.'/paid-order-notice-test.php';
use FAS\Payments\PaidOrderNoticeWorker as Worker;
use FAS\Payments\PaidOrderNoticeQueue as WorkerQueue;
use FAS\Payments\PaidOrderNoticeDelivery as WorkerDelivery;
$previous=$checks;
$dir=sys_get_temp_dir().'/fas-paid-worker-'.bin2hex(random_bytes(8));mkdir($dir,0700);
try{
    $path=$dir.'/orders.sqlite';$db=new PDO('sqlite:'.$path);$db->exec(file_get_contents(__DIR__.'/fixtures/security-catalog.sql'));
    $db->exec('UPDATE products SET quantity=100 WHERE id=1');\FAS\Shipping\ShippingOrder::install($db);
    $unbound=new Worker($db);check($unbound->batch(0,2,60)['status']==='unavailable','No private scan/setup without approved adapter');
    check($db->query("SELECT COUNT(*) FROM sqlite_master WHERE name='paid_order_notice_intents'")->fetchColumn()===0,'Worker never provisions a historical store');
    $first=order($db,201);finish($db,$first,false);WorkerQueue::install($db);WorkerDelivery::install($db);
    $ids=[];
    for($i=202;$i<209;$i++){$item=order($db,$i);finish($db,$item,true);$ids[]=$item[0];}
    [$inactive,$invalid,$stale,$accepted,$known,$unknown,$later]=$ids;
    $db->exec("UPDATE orders SET payment_status='refunded',order_status='cancelled' WHERE id=$inactive");
    $db->prepare('UPDATE paid_order_notice_intents SET courier_name=? WHERE order_id=?')->execute(["invalid\nlabel",$invalid]);
    $db->prepare("INSERT INTO paid_order_notice_receipts(order_id,submission_key,claim_hash,status,started_at) VALUES(?,?,?,'submitting',100)")
        ->execute([$stale,str_repeat('a',64),str_repeat('b',64)]);
    $db->exec('CREATE TABLE mock_worker_calls(order_id INTEGER,payload TEXT)');
    $root=realpath(__DIR__.'/..');$bootstrap=$dir.'/bootstrap.php';
    file_put_contents($bootstrap,'<?php require_once '.var_export($root.'/src/payments/PaidOrderNoticeWorker.php',true).'; '
        .'$db=new PDO('.var_export('sqlite:'.$path,true).');$db->exec("PRAGMA busy_timeout=5000");'
        .'return new FAS\\Payments\\PaidOrderNoticeWorker($db,static function(array $p)use($db){'
        .'$db->prepare("INSERT INTO mock_worker_calls VALUES(?,?)")->execute([$p["order_id"],json_encode($p)]);'
        .'if($p["order_id"]==='.$known.')return ["status"=>"not_submitted","receipt"=>"synthetic-known"];'
        .'if($p["order_id"]==='.$unknown.')throw new RuntimeException("secret mock failure");'
        .'return ["status"=>"accepted","receipt"=>"synthetic-accepted"];},static fn()=>1000);');
    $run=static function(?string $boot,array $args)use($root):array{
        if($boot===null)putenv('FAS_PAID_ORDER_NOTICE_WORKER_BOOTSTRAP');else putenv('FAS_PAID_ORDER_NOTICE_WORKER_BOOTSTRAP='.$boot);
        $cmd=[PHP_BINARY];if(php_ini_loaded_file()){$cmd[]='-c';$cmd[]=php_ini_loaded_file();}
        array_push($cmd,'-d','disable_functions=mail,curl_exec,curl_multi_exec',$root.'/scripts/paid-order-notice-worker.php',...$args);
        $proc=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($proc))throw new RuntimeException('Could not launch private mock worker.');
        fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$status=proc_close($proc);
        check($err===''&&!str_contains($out,'secret')&&!str_contains($out,'buyer@')&&!str_contains($out,'CAPTURENOTICE'),'Private CLI outcome does not leak payload/errors');
        return [$status,json_decode($out,true,512,JSON_THROW_ON_ERROR)];
    };
    $bounds=['--after=0','--limit=2','--hold-age=60'];
    $linked=$dir.'/linked.php';symlink($bootstrap,$linked);
    foreach([null,$linked,$root.'/scripts/paid-order-notice-worker.php'] as $bad){
        [$code,$res]=$run($bad,$bounds);check($code===1&&$res['status']==='unavailable','Absent, linked and public bindings stay closed');
    }
    [$code,$res]=$run($bootstrap,['--after=0','--limit=0','--hold-age=60']);check($code===1&&$res['status']==='unavailable','Explicit finite bounds required');
    check((int)$db->query('SELECT COUNT(*) FROM mock_worker_calls')->fetchColumn()===0,'No call during invalid startup');
    [$code,$res]=$run($bootstrap,$bounds);
    check($code===0&&$res['status']==='processed'&&$res['scanned']===2&&$res['inactive']===1&&$res['invalid']===1&&$res['stale_held']===1&&$res['next_cursor']===$invalid,'Low inactive and invalid entries cannot starve later intents, stale unknown not reclaimed');
    [$code,$res]=$run($bootstrap,['--after='.$res['next_cursor'],'--limit=2','--hold-age=60']);
    check($code===0&&$res['accepted']===1&&$res['not_submitted']===1&&$res['next_cursor']===$known,'Exact subsequent bounded accepted and known non-submission');
    [$code,$res]=$run($bootstrap,['--after='.$res['next_cursor'],'--limit=2','--hold-age=60']);
    check($code===0&&$res['unknown']===1&&$res['accepted']===1&&$res['next_cursor']===null,'Ambiguous adapter held and no more queued pages');
    [$code,$res]=$run($bootstrap,['--after=0','--limit=10','--hold-age=60']);
    check($code===0&&$res['scanned']===2&&$res['inactive']===1&&$res['invalid']===1&&$res['accepted']===0,'Repeated cycle never resends accepted, unknown, or known non-submission');
    $calls=$db->query('SELECT order_id,payload FROM mock_worker_calls ORDER BY rowid')->fetchAll(PDO::FETCH_ASSOC);
    check(array_column($calls,'order_id')===[$accepted,$known,$unknown,$later],'Only newly verified eligible intent rows passed to explicit mock, never historical/refunded/invalid/stale');
    foreach($calls as $call){$payload=json_decode($call['payload'],true,512,JSON_THROW_ON_ERROR);check(!str_contains($call['payload'],'buyer@')&&!str_contains($call['payload'],'PAYPALNOTICE')&&str_contains($payload['message']['text'],'Saved quoted shipping amount: $5.00 USD'),'Mock worker exact merchant-only snapshot without private address/payment ID');}
    $receipts=$db->query('SELECT order_id,status FROM paid_order_notice_receipts ORDER BY order_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    check($receipts===[$stale=>'unknown',$accepted=>'accepted',$known=>'not_submitted',$unknown=>'unknown',$later=>'accepted'],'Distinct durable outcomes preserved without automatic replay');
    check(!array_key_exists($first[0],$receipts),'No historical receipt synthesized');
    // Explicitly malformed fixture keeps apparent order primary keys but loses
    // the unique submission-key constraint. No worker mutation or adapter
    // should happen when the durable receipt identity cannot be established.
    $badDb=new PDO('sqlite::memory:');
    $badDb->exec(file_get_contents(__DIR__.'/fixtures/security-catalog.sql'));
    $badDb->exec('UPDATE products SET quantity=100 WHERE id=1');
    \FAS\Shipping\ShippingOrder::install($badDb);
    WorkerQueue::install($badDb);
    $badDb->exec("CREATE TABLE paid_order_notice_receipts(order_id INTEGER PRIMARY KEY,submission_key TEXT NOT NULL,
        claim_hash TEXT,status TEXT NOT NULL,started_at INTEGER NOT NULL,finished_at INTEGER,receipt_hash TEXT)");
    $candidate=order($badDb,310);finish($badDb,$candidate,true);
    $held=order($badDb,311);finish($badDb,$held,true);
    $badDb->prepare("INSERT INTO paid_order_notice_receipts(order_id,submission_key,claim_hash,status,started_at) VALUES(?,?,?,'submitting',100)")
        ->execute([$held[0],str_repeat('e',64),str_repeat('f',64)]);
    $beforeBad=$badDb->query('SELECT * FROM paid_order_notice_receipts ORDER BY order_id')->fetchAll(PDO::FETCH_ASSOC);
    $callsBad=0;
    $badAdapter=static function()use(&$callsBad){$callsBad++;return ['status'=>'accepted','receipt'=>'mock-unsafe'];};
    $badWorker=new Worker($badDb,$badAdapter,static fn()=>1000);
    $malformedResult=$badWorker->batch(0,10,60);
    check($malformedResult['status']==='unavailable'&&$callsBad===0
        &&$badDb->query('SELECT * FROM paid_order_notice_receipts ORDER BY order_id')->fetchAll(PDO::FETCH_ASSOC)===$beforeBad,
        'Malformed durable receipt schema cannot hold stale claims or invoke a mock adapter');
    $badDelivery=new WorkerDelivery($badDb,static fn()=>1000);
    try{$badDelivery->attempt($candidate[0],$badAdapter);throw new RuntimeException('Malformed schema direct attempt accepted');}
    catch(PDOException $e){check($callsBad===0,'Direct delivery also fails before adapter on malformed durable schema');}
    try{$badDelivery->holdStale(60);throw new RuntimeException('Malformed schema stale mutation accepted');}
    catch(RuntimeException $e){check($e->getMessage()==='Private notice receipt schema unavailable.','Direct stale reconciliation rejects unavailable schema');}
    check(WorkerDelivery::preview($badDb,$candidate[0])===null,'Private preview fails closed on malformed durable schema');
    check($badDb->query('SELECT * FROM paid_order_notice_receipts ORDER BY order_id')->fetchAll(PDO::FETCH_ASSOC)===$beforeBad,
        'Direct guarded entry points preserve malformed receipt state');
    putenv('FAS_PAID_ORDER_NOTICE_PREPARE=1');
    $policy=\FAS\Payments\PaidOrderNoticePolicy::class;
    check(!$policy::prepare($badDb),'Feature flag does not bypass malformed durable receipt identity');
    $badDb->exec("CREATE UNIQUE INDEX partial_receipt ON paid_order_notice_receipts(submission_key) WHERE status='submitting'");
    check(!$policy::prepare($badDb),'A partial unique key is not whole-store identity');
    $badDb->exec('CREATE UNIQUE INDEX composite_receipt ON paid_order_notice_receipts(submission_key,status)');
    check(!$policy::prepare($badDb),'A composite unique key is not exact submission identity');
    $badDb->exec('CREATE UNIQUE INDEX nocase_receipt ON paid_order_notice_receipts(submission_key COLLATE NOCASE)');
    check(!$policy::prepare($badDb),'A noncanonical collation is not the exact submission identity');
    $badDb->exec('CREATE UNIQUE INDEX exact_receipt ON paid_order_notice_receipts(submission_key)');
    check($policy::prepare($badDb),'Equivalent complete unconditional binary unique key permits private preparation only');
    $badDb->exec('CREATE TEMP TABLE paid_order_notice_receipts(order_id INTEGER PRIMARY KEY,status TEXT)');
    check(!$policy::prepare($badDb)&&WorkerDelivery::preview($badDb,$candidate[0])===null,'TEMP shadow of proven main receipt table is rejected');
    $badDb->exec('DROP TABLE temp.paid_order_notice_receipts');
    putenv('FAS_PAID_ORDER_NOTICE_PREPARE');
    $badIntent=new PDO('sqlite::memory:');
    $badIntent->exec(file_get_contents(__DIR__.'/fixtures/security-catalog.sql'));
    $badIntent->exec('UPDATE products SET quantity=100 WHERE id=1');
    \FAS\Shipping\ShippingOrder::install($badIntent);
    WorkerQueue::install($badIntent);WorkerDelivery::install($badIntent);
    $intentSql=$badIntent->query("SELECT sql FROM sqlite_master WHERE name='paid_order_notice_intents'")->fetchColumn();
    $badIntent->exec('DROP TABLE paid_order_notice_intents');
    $badIntent->exec(str_replace('capture_hash TEXT NOT NULL UNIQUE','capture_hash TEXT NOT NULL',$intentSql));
    $capture=order($badIntent,312);$payment=finish($badIntent,$capture,true);
    check($payment['state']==='completed'&&(int)$badIntent->query('SELECT quantity FROM products WHERE id=1')->fetchColumn()===99
        &&(int)$badIntent->query('SELECT COUNT(*) FROM paid_order_notice_intents')->fetchColumn()===0,
        'Missing unique capture identity cannot prepare notice, but verified payment and stock remain authoritative');

    echo 'PASS '.($checks-$previous)." actual private worker CLI synthetic assertions; no sender or recipient.\n";
}finally{
    putenv('FAS_PAID_ORDER_NOTICE_WORKER_BOOTSTRAP');$db=null;
    foreach(new FilesystemIterator($dir) as $item)unlink($item->getPathname());rmdir($dir);
}
