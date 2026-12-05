<?php
declare(strict_types=1);
require __DIR__.'/../scripts/paid-order-notifications.php';
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE orders(id INTEGER PRIMARY KEY,order_number TEXT,customer_email TEXT,payment_status TEXT,order_status TEXT);INSERT INTO orders VALUES(1,'old-1','old@example.org','completed','processing')");
PaidMailOutbox::install($db);
assert((int)$db->query('SELECT COUNT(*) FROM paid_mail_queue')->fetchColumn()===0);
$db->exec("UPDATE paid_mail_config SET merchant_enabled=1,customer_enabled=1");
foreach(['paypal','apple','google'] as $i=>$method){
 $n=$i+2; $stmt=$db->prepare("INSERT INTO orders VALUES(?,?,?,'pending','processing')");$stmt->execute([$n,$method.'-'.$n,'buyer'.$n.'@example.org']);
 $db->exec("UPDATE orders SET payment_status='completed' WHERE id=$n;UPDATE orders SET payment_status='completed' WHERE id=$n");
}
$seen=[];
$sender=static function($to,$subject,$body,$replyTo)use(&$seen):bool{$seen[]=[$to,$replyTo,$subject];return true;};
while(PaidMailOutbox::next($db,'orders@flipandstrip.com',$sender)!==null){}
assert(count($seen)===6);
foreach([2,3,4] as $n){$customer='buyer'.$n.'@example.org';
 assert(count(array_filter($seen,fn($m)=>$m[0]===$customer&&$m[1]==='orders@flipandstrip.com'))===1);
 assert(count(array_filter($seen,fn($m)=>$m[0]==='orders@flipandstrip.com'&&$m[1]===$customer))===1);
}
assert((int)$db->query("SELECT COUNT(*) FROM paid_mail_queue WHERE state='accepted' AND recipient IS NULL")->fetchColumn()===6);
echo 'Six mock sends across three payment transitions; duplicated callbacks did not duplicate emails; correct To and Reply-To for both audiences.',PHP_EOL;
