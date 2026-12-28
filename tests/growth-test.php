<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../src/marketing/Growth.php';
use FAS\Marketing\Growth;
$checks=0;
function growthCheck($value,string $message):void {global $checks;$checks++;if(!$value)throw new RuntimeException($message);}
function growthFixture(string $siteUrl = 'https://fixture.invalid'):array {
    $inventory=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $inventory->exec(file_get_contents(__DIR__.'/fixtures/applepay-schema.sql'));
    $clock=(object)['now'=>1800000000];
    $g=new Growth(new PDO('sqlite::memory:'),$inventory,['url'=>$siteUrl,'reply_to_email'=>'reply@example.invalid'],fn()=>$clock->now);
    return [$g,$inventory,$clock];
}
function enableGrowth(Growth $g):void {$g->saveSettings(['from_email'=>'noreply@example.invalid','reply_to'=>'reply@example.invalid','postal_address'=>'Fixture PO Box 1, Test City, ZZ 00000','mail_enabled'=>'1']);}
function queuedPayload(Growth $g,string $kind):array {return json_decode($g->run('SELECT payload FROM growth_messages WHERE kind=? ORDER BY id DESC LIMIT 1',[$kind])->fetchColumn(),true);}
[$g,$db,$clock]=growthFixture();
growthCheck(!$g->ready(),'Email sends disabled by default');
$g->signup('Person@example.invalid');
$p=queuedPayload($g,'confirmation');
growthCheck($g->summary()['pending']===1 && $g->summary()['subscribers']===0,'Unconfirmed signups never count as subscribers');
$g->signup('person@example.invalid');
growthCheck($g->summary()['queued']===1,'Duplicate signup does not queue duplicate email');
growthCheck(!$g->confirm(str_repeat('f',64)),'Forged confirmation rejected');
growthCheck($g->confirm($p['confirm']),'Valid confirmation accepted');
growthCheck(!$g->confirm($p['confirm']),'Confirmation single use');
growthCheck($g->summary()['subscribers']===1,'Confirmed signup counted');
growthCheck($g->unsubscribe($p['unsubscribe']),'Unsubscribe works');
growthCheck($g->summary()['subscribers']===0,'Unsubscribe removes from active list');
[$g,$db,$clock]=growthFixture();
$g->signup('expired@example.invalid');$p=queuedPayload($g,'confirmation');$clock->now+=172801;
growthCheck(!$g->confirm($p['confirm']),'Expired confirmation rejected');
[$g,$db,$clock]=growthFixture();enableGrowth($g);
$owner=str_repeat('o',64);$items=[['id'=>1,'quantity'=>3,'price'=>0.01],['id'=>2,'quantity'=>99]];
$g->saveCart($owner,'buyer@example.invalid',$items,true);
$p=queuedPayload($g,'cart_link');
growthCheck($g->summary()['queued']===2,'Cart link and one delayed reminder queued');
$catalog=$g->restore($p['restore']);
growthCheck($catalog[0]['price']===10.0 && $catalog[1]['price']===15.0,'Restored prices are authoritative including sale price');
growthCheck($catalog[1]['quantity']===2,'Restored quantities clamped to current stock');
$db->exec("UPDATE products SET quantity=1,price=12.5 WHERE id=1;UPDATE products SET is_active=0 WHERE id=2");
$catalog=$g->restore($p['restore']);
growthCheck(count($catalog)===1 && $catalog[0]['quantity']===1 && $catalog[0]['price']===12.5,'Unavailable items omitted and changed prices refreshed');
$g->saveCart($owner,'buyer@example.invalid',[['id'=>1,'quantity'=>1]],true);
growthCheck($g->summary()['queued']===2,'Same cart re-save does not duplicate immediate email');
$sent=[];$send=function($m)use(&$sent){$sent[]=$m;return true;};
$result=$g->sendBatch($send);
growthCheck(count($sent)===1 && $result['sent']===1,'Only immediate cart link sends before abandonment window');
growthCheck(strpos($sent[0]['body'],'unsubscribe=')!==false && strpos($sent[0]['body'],'Fixture PO Box')!==false,'Email includes opt-out and postal address');
growthCheck(strpos($sent[0]['body'],'buyer@example.invalid')===false,'Customer email not embedded in restore link/body');
$clock->now+=86401;$g->sendBatch($send);
growthCheck(count($sent)===2,'Exactly one reminder after inactivity');
$g->sendBatch($send);growthCheck(count($sent)===2,'Worker rerun does not duplicate sends');
growthCheck($g->run("SELECT COUNT(*) FROM growth_messages WHERE payload<>'{}'")->fetchColumn()==0,'Sent message tokens removed from outbox');
[$g,$db,$clock]=growthFixture();enableGrowth($g);
$g->saveCart($owner,'buyer@example.invalid',[['id'=>1,'quantity'=>1]],false);
$p=queuedPayload($g,'cart_reminder');
growthCheck($g->summary()['queued']===1,'Checkout consent queues only one reminder');
$clock->now+=86000;$g->updateCart($owner,[['id'=>1,'quantity'=>2]]);$clock->now+=1000;
$sent=[];$result=$g->sendBatch($send);
growthCheck(count($sent)===0 && $g->summary()['queued']===1 && $result['deferred']===1 && $result['cancelled']===0,'Active cart postpones reminder without duplication or false cancellation');
$clock->now+=86401;
$db->exec("INSERT INTO orders(id,customer_email,payment_status,updated_at) VALUES(1,'buyer@example.invalid','pending','2027-01-01')");
$g->sendBatch($send);
growthCheck(count($sent)===0,'Uncertain/pending payment suppresses reminder');
growthCheck($g->run('SELECT status FROM growth_carts')->fetchColumn()==='payment_pending','Pending payment recorded separately');
[$g,$db,$clock]=growthFixture();enableGrowth($g);
$g->saveCart($owner,'buyer@example.invalid',[['id'=>1,'quantity'=>1]],false);$p=queuedPayload($g,'cart_reminder');
$g->restore($p['restore']);
$db->exec("INSERT INTO orders(id,customer_email,payment_status,updated_at) VALUES(1,'buyer@example.invalid','completed','2027-01-01')");
$clock->now+=86401;$sent=[];$g->sendBatch($send);
growthCheck(count($sent)===0 && $g->summary()['converted']===1,'Completed order suppresses reminder and records returned-cart order');
[$g,$db,$clock]=growthFixture();enableGrowth($g);
$g->saveCart($owner,'buyer@example.invalid',[['id'=>1,'quantity'=>1]],true);$p=queuedPayload($g,'cart_link');
growthCheck($g->unsubscribe($p['unsubscribe']),'Cart-only recipient can unsubscribe');
$g->saveCart(str_repeat('b',64),'buyer@example.invalid',[['id'=>1,'quantity'=>1]],true);
$sent=[];$g->sendBatch($send);
growthCheck(count($sent)===0,'Another visitor cannot override an email opt-out through cart capture');
[$g,$db,$clock]=growthFixture();enableGrowth($g);
$g->saveCart($owner,'buyer@example.invalid',[['id'=>1,'quantity'=>1]],true);
$g->saveCart(str_repeat('b',64),'buyer@example.invalid',[['id'=>1,'quantity'=>1]],true);
$sent=[];$g->sendBatch($send);
growthCheck(count($sent)===1,'Multiple carts for the same email respect address-wide email ceiling');
[$g,$db,$clock]=growthFixture();enableGrowth($g);
$g->saveCart($owner,'buyer@example.invalid',[['id'=>1,'quantity'=>1]],true);
$g->stopCart($owner);$sent=[];$g->sendBatch($send);
growthCheck(count($sent)===0,'Revoking cart consent cancels queued messages');
[$g,$db,$clock]=growthFixture();enableGrowth($g);
$g->signup('failure@example.invalid');
$g->sendBatch(function(){throw new RuntimeException('uncertain transport');});
growthCheck($g->run('SELECT status FROM growth_messages')->fetchColumn()==='uncertain','Unknown mail outcome retained for review');
$sent=[];$g->sendBatch($send);growthCheck(count($sent)===0,'Uncertain transport is never automatically resent');

[$g,$db,$clock]=growthFixture();
growthCheck(!$g->confirmationReady(),'Dedicated confirmations default off');
$g->saveConfirmationSettings(['confirmation_from'=>'noreply@example.invalid','confirmation_reply_to'=>'reply@example.invalid','confirmation_enabled'=>'1']);
growthCheck($g->confirmationReady() && !$g->ready(),'Dedicated confirmation setup leaves marketing disabled');
$g->signup('older@example.invalid');
$g->signup('previous-claim@example.invalid');
$g->run("UPDATE growth_messages SET status='sending',claimed_at=? WHERE email=?",[$clock->now-601,'previous-claim@example.invalid']);
$cutoff=(int)$g->run('SELECT MAX(id) FROM growth_messages')->fetchColumn();
$g->saveCart($owner,'cart@example.invalid',[['id'=>1,'quantity'=>1]],true);
$g->signup('fresh@example.invalid');
$sent=[];
$result=$g->sendConfirmationBatch($send,20,null,$cutoff);
growthCheck($result['sent']===1 && array_column($sent,'to')===['fresh@example.invalid'],'The scheduler sends only opted-in confirmation rows after the cutover ID');
growthCheck($g->run("SELECT status FROM growth_messages WHERE email='older@example.invalid'")->fetchColumn()==='queued','A viable older confirmation stays queued');
growthCheck($g->run("SELECT status FROM growth_messages WHERE email='previous-claim@example.invalid'")->fetchColumn()==='sending','Old interrupted claims stay unchanged');
growthCheck((int)$g->run("SELECT COUNT(*) FROM growth_messages WHERE email='cart@example.invalid' AND status='queued'")->fetchColumn()===2,'Newer cart email stays queued');
growthCheck($g->sendConfirmationBatch($send,20,null,$cutoff)['sent']===0 && count($sent)===1,'A rerun never resends the confirmation');

// Both real worker paths use only the same neutral, purpose-specific copy.
// A mock sender receives the exact eligible recipient and canonical fragment capability.
function checkConfirmationCopy(array $mail,array $payload,string $email,string $from,string $reply):void {
    growthCheck(array_keys($mail)===['to','subject','body','from','reply_to'] && $mail['to']===$email
        && $mail['from']===$from && $mail['reply_to']===$reply,'Original recipient and independent configured sender/reply-to routing unchanged');
    growthCheck($mail['subject']==='Confirm your Flip & Strip email signup','Recognizable store and explicit requested action in subject');
    $body=$mail['body'];$link='https://flipandstrip.com/email-preferences.php#confirm='.$payload['confirm'];
    preg_match_all('~https?://[^\s]+~',$body,$urls);
    growthCheck($urls[0]===[$link] && !str_contains($body,'?confirm=') && !str_contains($body,'unsubscribe='),
        'Single exact HTTPS fragment-only confirmation link, no extra destination');
    growthCheck(str_contains($body,'You requested email updates from Flip & Strip at flipandstrip.com.')
        && str_contains($body,'confirm your choice') && str_contains($body,'expires 48 hours after your request')
        && str_contains($body,'If you did not request this signup, you can ignore this message.')
        && str_contains($body,'You will not be subscribed unless you confirm.'),'Purpose, explicit action, truthful expiry and no unsolicited subscription');
    growthCheck(str_contains($body,'Questions? support@flipandstrip.com') && str_ends_with($body,"\n\nFlip & Strip")
        && !str_contains($body,$email) && !str_contains($body,$payload['unsubscribe']) && !preg_match('~<[^>]*>|utm_|tracking[=-]|limited.time~i',$body),
        'Plain-text recognized support and signature; no recipient echo, extra token, HTML, tracking or promotional urgency');
}
[$g,$db,$clock]=growthFixture('https://flipandstrip.com');
$g->saveConfirmationSettings(['confirmation_from'=>'confirmation@example.invalid','confirmation_reply_to'=>'confirm-reply@example.invalid','confirmation_enabled'=>'1']);
$g->signup('confirm-fixture@example.invalid');$payload=queuedPayload($g,'confirmation');$sent=[];
$g->signup('confirm-fixture@example.invalid');
$result=$g->sendConfirmationBatch($send,20,'confirm-fixture@example.invalid');
growthCheck($result['sent']===1 && count($sent)===1 && !$g->ready(),'Dedicated confirmation sends only current mock recipient, keeps marketing off');
checkConfirmationCopy($sent[0],$payload,'confirm-fixture@example.invalid','confirmation@example.invalid','confirm-reply@example.invalid');
growthCheck($g->summary()['subscribers']===0 && $g->summary()['pending']===1,'Delivery is not confirmation or subscription');
growthCheck($g->sendConfirmationBatch($send,20,'confirm-fixture@example.invalid')['sent']===0 && count($sent)===1,
    'Duplicate request and worker rerun never send twice');
growthCheck($g->run("SELECT payload FROM growth_messages")->fetchColumn()==='{}','Successful delivery scrubs queued tokens');
growthCheck($g->confirm($payload['confirm']) && !$g->confirm($payload['confirm']) && $g->summary()['subscribers']===1,
    'Actual explicit confirmation single use is the only activation');
[$g,$db,$clock]=growthFixture('https://flipandstrip.com');enableGrowth($g);
$g->signup('general-fixture@example.invalid');$payload=queuedPayload($g,'confirmation');$sent=[];
growthCheck($g->sendBatch($send)['sent']===1 && count($sent)===1,'Existing alternate worker uses confirmation content, not a marketing message');
checkConfirmationCopy($sent[0],$payload,'general-fixture@example.invalid','noreply@example.invalid','reply@example.invalid');
growthCheck($g->summary()['pending']===1 && $g->summary()['subscribers']===0,'Alternate worker remains confirmation-only for this message kind');
[$g,$db,$clock]=growthFixture('https://flipandstrip.com');
$g->saveConfirmationSettings(['confirmation_from'=>'confirmation@example.invalid','confirmation_reply_to'=>'confirm-reply@example.invalid','confirmation_enabled'=>'1']);
$g->signup('expired-fixture@example.invalid');$clock->now+=172800;$sent=[];
growthCheck($g->sendConfirmationBatch($send,20,'expired-fixture@example.invalid')['cancelled']===1 && !$sent,'Expired queue is not delivered at cutoff');
$g->signup('original-fixture@example.invalid');$original=queuedPayload($g,'confirmation');$g->signup('other-fixture@example.invalid');$other=queuedPayload($g,'confirmation');
$g->run("UPDATE growth_messages SET email='other-fixture@example.invalid' WHERE email='original-fixture@example.invalid'");
$sent=[];$result=$g->sendConfirmationBatch($send,20,'other-fixture@example.invalid');
growthCheck($result['cancelled']===1 && $result['sent']===1 && count($sent)===1,'Wrong-recipient token suppressed; independently requested current token allowed');
checkConfirmationCopy($sent[0],$other,'other-fixture@example.invalid','confirmation@example.invalid','confirm-reply@example.invalid');
growthCheck(!str_contains($sent[0]['body'],$original['confirm']),'Recipient cannot receive another queued confirmation capability');
$g->signup('revoked-fixture@example.invalid');$revoked=queuedPayload($g,'confirmation');$g->unsubscribe($revoked['unsubscribe']);$sent=[];
growthCheck($g->sendConfirmationBatch($send,20,'revoked-fixture@example.invalid')['sent']===0 && !$sent,
    'Unsubscribe before confirmation blocks sending');
$g->signup('uncertain-fixture@example.invalid');$result=$g->sendConfirmationBatch(static function(){throw new RuntimeException('private synthetic error');},20,'uncertain-fixture@example.invalid');
growthCheck($result['failed']===1 && $g->run("SELECT status FROM growth_messages WHERE email='uncertain-fixture@example.invalid'")->fetchColumn()==='uncertain','Uncertain dedicated confirmation retained for review');
$sent=[];growthCheck($g->sendConfirmationBatch($send,20,'uncertain-fixture@example.invalid')['sent']===0 && !$sent,'Uncertain dedicated transport is not automatically replayed');

echo "PASS $checks growth assertions; all mail transports mocked.\n";
