<?php
declare(strict_types=1);
final class PaidMailOutbox {
 public static function install(PDO $db): void {
  $db->exec('BEGIN IMMEDIATE');
  try {
   $db->exec("CREATE TABLE IF NOT EXISTS paid_mail_config (id INTEGER PRIMARY KEY CHECK(id=1), merchant_enabled INTEGER NOT NULL DEFAULT 0 CHECK(merchant_enabled IN (0,1)), customer_enabled INTEGER NOT NULL DEFAULT 0 CHECK(customer_enabled IN (0,1)));
    INSERT OR IGNORE INTO paid_mail_config(id) VALUES (1);
    CREATE TABLE IF NOT EXISTS paid_mail_queue(order_id INTEGER NOT NULL, audience TEXT NOT NULL CHECK(audience IN ('merchant','customer')), recipient TEXT, state TEXT NOT NULL DEFAULT 'pending' CHECK(state IN ('pending','sending','accepted','review')), PRIMARY KEY(order_id,audience));
    CREATE INDEX IF NOT EXISTS paid_mail_pending ON paid_mail_queue(state,order_id,audience);");
   foreach (['insert'=>['INSERT',''], 'update'=>['UPDATE OF payment_status', "AND OLD.payment_status IS NOT 'completed'"]] as $name=>[$event,$condition]) {
    $db->exec("CREATE TRIGGER IF NOT EXISTS paid_mail_$name AFTER $event ON orders
     WHEN NEW.payment_status = 'completed' $condition BEGIN
      INSERT OR IGNORE INTO paid_mail_queue(order_id,audience,recipient)
        SELECT NEW.id,'merchant',NEW.customer_email FROM paid_mail_config WHERE id=1 AND merchant_enabled=1;
      INSERT OR IGNORE INTO paid_mail_queue(order_id,audience,recipient)
        SELECT NEW.id,'customer',NEW.customer_email FROM paid_mail_config WHERE id=1 AND customer_enabled=1;
     END;");
   }
   $db->exec('COMMIT');
  } catch (Throwable $error) { $db->exec('ROLLBACK'); throw $error; }
 }
 public static function next(PDO $db, string $merchant, callable $submit): ?string {
  $db->exec('BEGIN IMMEDIATE');
  try {
   $row=$db->query("SELECT q.*,o.order_number,o.order_status FROM paid_mail_queue q JOIN orders o ON o.id=q.order_id JOIN paid_mail_config c ON c.id=1
    WHERE q.state='pending' AND o.payment_status='completed' AND ((q.audience='merchant' AND c.merchant_enabled=1) OR (q.audience='customer' AND c.customer_enabled=1))
    ORDER BY q.order_id,q.audience LIMIT 1")->fetch(PDO::FETCH_ASSOC);
   if ($row) {
    $s=$db->prepare("UPDATE paid_mail_queue SET state='sending' WHERE order_id=? AND audience=? AND state='pending'");
    $s->execute([$row['order_id'],$row['audience']]);
    if ($s->rowCount()!==1) throw new RuntimeException('Claim lost.');
   }
   $db->exec('COMMIT');
  } catch(Throwable $error) { $db->exec('ROLLBACK'); throw $error; }
  if (!$row) return null;
  $state='review';
  try {
   $recipient=$row['audience']==='merchant' ? $merchant : $row['recipient'];
   $number=(string)$row['order_number'];
   if (is_string($recipient) && !preg_match('/[\r\n]/',$recipient) && filter_var($recipient,FILTER_VALIDATE_EMAIL) &&
       preg_match('/^[a-zA-Z0-9-]{1,80}$/D',$number)) {
    $review=$row['order_status']==='pending' ? ' Availability is being reviewed before fulfillment.' : '';
    $body=$row['audience']==='merchant'
      ? "Payment was received for order $number.$review Sign in to Flip & Strip admin to review fulfillment."
      : "We received payment for your Flip & Strip order $number.$review This is not a shipping confirmation.";
        $replyTo='orders@flipandstrip.com';
    $customer=$row['recipient']??null;
    if ($row['audience']==='merchant' && is_string($customer) && !preg_match('/[\r\n]/',$customer) && filter_var($customer,FILTER_VALIDATE_EMAIL))
        $replyTo=$customer;
    if ($submit($recipient,"Flip & Strip: payment received for $number",$body,$replyTo)===true) $state='accepted';
   }
  } catch(Throwable) { /* Transport outcome ambiguous; never retry automatically. */ }
  $s=$db->prepare("UPDATE paid_mail_queue SET state=?, recipient=NULL WHERE order_id=? AND audience=? AND state='sending'");
  $s->execute([$state,$row['order_id'],$row['audience']]);
  return $state;
 }
}



if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
umask(0077);
try {
    $private=realpath(__DIR__);$web=realpath(__DIR__.'/../httpdocs');
    if(!is_string($private)||!is_string($web)||basename($private)!=='fas-private'||dirname($private)!==dirname($web))throw new RuntimeException('Unexpected production subscription');
    $cfg=require $web.'/src/config/config.php';
    $path=$cfg['database']['path']??$web.'/database/flipandstrip.db';
    $path=is_string($path)?realpath($path):false;
    if(!is_string($path)||!str_starts_with($path,dirname($web).'/')||!is_file($path))throw new RuntimeException('Live order database not verified');
    $db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READWRITE]);
    $db->exec('PRAGMA busy_timeout=5000');
    $col=$db->query('PRAGMA table_info(orders)')->fetchAll(PDO::FETCH_ASSOC);
    if(count(array_diff(['id','order_number','payment_status','order_status','customer_email'],array_column($col,'name')))>0)
        throw new RuntimeException('Required existing order fields missing');
    if(!function_exists('mail')||trim((string)ini_get('sendmail_path'))==='')throw new RuntimeException('Local PHP mail transport is not configured');
    $arg=$argv[1]??'preflight';
    $present=(bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='paid_mail_config'")->fetchColumn();
    if($arg==='init'&&!$present){
        $free=disk_free_space($private);
        if($free===false||$free<filesize($path)*2+8*1024*1024)throw new RuntimeException('Insufficient verified backup space');
        $backup=$private.'/orders-before-paid-mail-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4)).'.sqlite';
        $db->exec('VACUUM INTO '.$db->quote($backup));chmod($backup,0600);
        $check=new PDO('sqlite:'.$backup,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY]);
        if($check->query('PRAGMA quick_check')->fetchColumn()!=='ok')throw new RuntimeException('Order backup integrity check failed');
        $check=null;
        PaidMailOutbox::install($db);
        $present=true;
        echo "Private order database backup verified; paid-mail ledger initialized with both audiences disabled and no backfill.\n";
    }
    if($arg==='preflight') {
        echo "Existing order schema and local PHP sendmail transport verified; no email sent.\n";
        if(!$present)exit;
    }
    if(!$present)throw new RuntimeException('Paid-mail ledger is not installed');
    if($arg==='enable-both') {
        $count=(int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='trigger' AND name IN ('paid_mail_insert','paid_mail_update')")->fetchColumn();
        if($count!==2)throw new RuntimeException('Cannot enable without both verified paid-order triggers');
        $db->exec('UPDATE paid_mail_config SET merchant_enabled=1,customer_enabled=1 WHERE id=1');
    } elseif($arg==='enable-merchant') {
        $db->exec('UPDATE paid_mail_config SET merchant_enabled=1 WHERE id=1');
    } elseif($arg==='enable-customer'){
        $db->exec('UPDATE paid_mail_config SET customer_enabled=1 WHERE id=1');
    } elseif($arg==='dispatch') {
        $tally=['accepted'=>0,'review'=>0];
        for($i=0;$i<15;$i++){
            $result=PaidMailOutbox::next($db,'orders@flipandstrip.com',static function(string $to,string $subject,string $body,string $replyTo):bool {
                $headers=implode("\r\n",['From: Flip & Strip <orders@flipandstrip.com>','Reply-To: ' . $replyTo,'MIME-Version: 1.0','Content-Type: text/plain; charset=UTF-8','Content-Transfer-Encoding: 8bit']);
                return mail($to,$subject,$body,$headers,'-forders@flipandstrip.com');
            });
            if($result===null)break;
            $tally[$result]++;
        }
        echo json_encode($tally,JSON_THROW_ON_ERROR).PHP_EOL;
        exit;
    } elseif(!in_array($arg,['init','check','preflight'],true)){
        throw new RuntimeException('Unsupported paid-mail operation');
    }
    $config=$db->query('SELECT merchant_enabled,customer_enabled FROM paid_mail_config WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $counts=$db->query('SELECT audience,state,COUNT(*) as total FROM paid_mail_queue GROUP BY audience,state')->fetchAll(PDO::FETCH_ASSOC);
    $triggerCount=(int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='trigger' AND name IN ('paid_mail_insert','paid_mail_update')")->fetchColumn();
    echo json_encode(['flags'=>$config,'outbox'=>$counts,'verified_triggers'=>$triggerCount],JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,'Paid-mail operation stopped: '.$e->getMessage()."\n");exit(1);}
