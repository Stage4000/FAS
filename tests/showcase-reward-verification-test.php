<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
foreach (['Photo','Submission','Repository','RewardVerification','RewardVerificationMessage'] as $name) {
    require_once __DIR__.'/../src/showcase/Showcase'.$name.'.php';
}
use FAS\Showcase\ShowcasePhoto;
use FAS\Showcase\ShowcaseSubmission;
use FAS\Showcase\ShowcaseRepository;
use FAS\Showcase\ShowcaseRewardVerification as Verification;
$checks=0;
function vcheck(bool $value,string $why): void {global $checks;if(!$value)throw new RuntimeException($why);++$checks;}
function vreject(callable $fn,string $type,string $why): void {try{$fn();}catch(Throwable $e){vcheck($e instanceof $type,$why.': '.get_class($e));vcheck(!str_contains($e->getMessage(),'@example.invalid'),$why.' no private email error');return;}throw new RuntimeException('Expected rejection: '.$why);}
function vdb(string $path): PDO {$p=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_STRINGIFY_FETCHES=>false]);$p->exec('PRAGMA foreign_keys=ON');$p->exec('PRAGMA synchronous=FULL');$p->exec('PRAGMA busy_timeout=1000');return $p;}
function vkey(string $s): string {return str_pad($s,40,'_');}
function rows(PDO $db): array{return $db->query('SELECT * FROM main.showcase_reward_verification_claims ORDER BY email_key')->fetchAll(PDO::FETCH_ASSOC);}
if (($argv[1]??'')==='--worker') {
    $source=vdb($argv[2]);$proofDb=vdb($argv[3]);
    $repo=new ShowcaseRepository($source,static fn()=>false,100,10000000);
    $v=new Verification($repo,$proofDb,hash('sha256','isolated synthetic test key',true),100,static fn()=>(int)$argv[4]);
    file_put_contents($argv[5],'ready');$deadline=microtime(true)+8;
    while(!is_file($argv[6])&&microtime(true)<$deadline){usleep(10000);}
    if(!is_file($argv[6])){fwrite(STDERR,'Barrier timed out');exit(3);}
    $result=$argv[7]==='prepare'?$v->prepare($argv[8],$argv[9]):$v->verify($argv[8],$argv[9]);
    echo json_encode($result,JSON_THROW_ON_ERROR);exit;
}
function vrace(string $dir,int $now,string $op,string $arg1,string $arg2): array {
    $procs=[];$start=$dir.'/start-'.$op;
    for($i=0;$i<2;$i++){
        $ready=$dir.'/ready-'.$op.'-'.$i;
        $cmd=[PHP_BINARY,__FILE__,'--worker',$dir.'/source.sqlite',$dir.'/proof.sqlite',(string)$now,$ready,$start,$op,$arg1,$arg2];
        $process=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Cannot start synthetic verification race.');
        fclose($pipes[0]);$procs[]=[$process,$pipes,$ready];
    }
    $deadline=microtime(true)+8;
    while((!is_file($procs[0][2])||!is_file($procs[1][2]))&&microtime(true)<$deadline){usleep(10000);}
    file_put_contents($start,'start');$results=[];
    foreach($procs as [$process,$pipes,$ready]){
        $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        vcheck(proc_close($process)===0,'Concurrent fixture operation completed: '.$err);
        $results[]=json_decode($out,true,16,JSON_THROW_ON_ERROR);
    }
    return $results;
}
$dir=sys_get_temp_dir().'/fas-dormant-showcase-verification-'.bin2hex(random_bytes(8));mkdir($dir,0700);
try {
 $db=vdb($dir.'/source.sqlite');$ledger=vdb($dir.'/proof.sqlite');$other=vdb($dir.'/unrelated.sqlite');$other->exec('CREATE TABLE sqliteXunrelated(id INTEGER)');
 ShowcaseRepository::initializeSchema($db);$repo=new ShowcaseRepository($db,static fn($actor,$action,$snapshot)=>$actor===7&&in_array($action,['review','moderate'],true),100,10000000);
 $secret=hash('sha256','isolated synthetic test key',true);$wrong=hash('sha256','wrong isolated synthetic key',true);$now=1700000000;$clock=static function()use(&$now){return $now;};
 vreject(static fn()=>new Verification($repo,$ledger,$secret,100,$clock),LogicException::class,'missing schema stays closed');
 vcheck((int)$ledger->query('SELECT COUNT(*) FROM sqlite_master')->fetchColumn()===0,'constructor cannot initialize');
 vreject(static fn()=>Verification::initialize($repo,$db,$secret),LogicException::class,'same database refused');
 $sam=vdb($dir.'/source.sqlite');vreject(static fn()=>Verification::initialize($repo,$sam,$secret),LogicException::class,'same physical DB via second handle refused');unset($sam);
 if(DIRECTORY_SEPARATOR==='/'&&function_exists('link')&&link($dir.'/source.sqlite',$dir.'/source-alias.sqlite')){ $alias=vdb($dir.'/source-alias.sqlite');vreject(static fn()=>Verification::initialize($repo,$alias,$secret),LogicException::class,'same inode via different hardlink path refused');unset($alias);unlink($dir.'/source-alias.sqlite'); }
 $ledger->exec("ATTACH DATABASE ':memory:' AS extra");vreject(static fn()=>Verification::initialize($repo,$ledger,$secret),LogicException::class,'attached verification connection refused');$ledger->exec('DETACH DATABASE extra');
 $mem=vdb(':memory:');vreject(static fn()=>Verification::initialize($repo,$mem,$secret),LogicException::class,'non-file verification DB refused');
 vreject(static fn()=>Verification::initialize($repo,$other,$secret),LogicException::class,'unrelated existing storage refused');
 vcheck((int)$other->query('SELECT COUNT(*) FROM sqlite_master')->fetchColumn()===1,'unrelated schema not altered');
 vreject(static fn()=>Verification::initialize($repo,$ledger,'short'),InvalidArgumentException::class,'short key refused');
 Verification::initialize($repo,$ledger,$secret);Verification::initialize($repo,$ledger,$secret);
 vreject(static fn()=>new Verification($repo,$ledger,$wrong,100,$clock),LogicException::class,'wrong key refuses existing store');
 vreject(static fn()=>Verification::initialize($repo,$ledger,$wrong),LogicException::class,'wrong key cannot reinitialize store');
 $v=new Verification($repo,$ledger,$secret,100,$clock);
 foreach([0,-1,1000001] as $limit)vreject(static fn()=>new Verification($repo,$ledger,$secret,$limit,$clock),InvalidArgumentException::class,'invalid explicit verification capacity');
 $im=imagecreatetruecolor(16,12);imagefilledrectangle($im,0,0,15,11,0x235686);ob_start();imagepng($im);$photo=ShowcasePhoto::fromBytes(ob_get_clean());
 $consent='Synthetic exact consent, no live submission.';
 $make=static function(string $tag,string $email)use($repo,$photo,$consent):array{
  $sub=ShowcaseSubmission::prepare(['display_name'=>'Synthetic Name','email'=>$email,'caption'=>'Synthetic caption','consent'=>true],$photo,'test-v1',$consent);
  return $repo->accept($sub,$consent,vkey($tag));
 };
 $decide=static function(array $receipt,string $status)use($repo):array{$row=$repo->readForModeration($receipt['id'],7);return $repo->moderate($row['id'],7,$row['version'],$row['photo_sha256'],$row['consent_text_sha256'],$status,'Synthetic decision');};
 $pending=$make('pending','Guest@EXAMPLE.INVALID');
 vcheck($pending['status']==='pending_review','committed pending receipt is source');
 vreject(static fn()=>$v->prepare(str_repeat('f',32),vkey('pending')),DomainException::class,'fabricated receipt denied');
 vreject(static fn()=>$v->prepare($pending['id'],vkey('wrong')),DomainException::class,'foreign retry key denied');
 vreject(static fn()=>$v->prepare($pending['id'],'short'),DomainException::class,'malformed retry key denied');
 vcheck(rows($ledger)===[],'invalid prepare creates no claim');
 $sourceBefore=$db->query('SELECT * FROM showcase_submissions WHERE id='.$db->quote($pending['id']))->fetch(PDO::FETCH_ASSOC);
 $first=$v->prepare($pending['id'],vkey('pending'));$intent=$first['private_intent'];
 vcheck($first['state']==='verification_pending'&&$intent['recipient']==='Guest@EXAMPLE.INVALID','exact stored mailbox retained for private future adapter');
 vcheck($intent['expires_at']===$now+86400&&preg_match('/^[a-f0-9]{32}$/D',$intent['challenge_id'])===1&&preg_match('/^[a-f0-9]{64}$/D',$intent['proof'])===1,'bounded opaque proof');
 vcheck($v->prepare($pending['id'],vkey('pending'))===$first,'same committed retry exact private intent/message identity');
 $renderer=new \FAS\Showcase\ShowcaseRewardVerificationMessage('https://fixture.example.invalid');
 $message=$renderer->render($intent,$now);
 vcheck(array_keys($message)===['subject','text']&&$message['subject']==='Confirm your Flip & Strip photo submission email','exact dormant plain-text purpose copy');
 preg_match_all('~https://[^\s]+~',$message['text'],$urls);
 vcheck(count($urls[0])===1,'only one direct HTTPS verification link exists');
 $urlParts=parse_url($urls[0][0]);
 vcheck(is_array($urlParts)&&is_string($urlParts['fragment']??null),'verification capabilities require a fragment');
 parse_str($urlParts['fragment'],$fragment);
 vcheck($urlParts['scheme']==='https'&&$urlParts['host']==='fixture.example.invalid'&&$urlParts['path']==='/showcase/verify-email'
    &&!array_intersect(['query','user','pass','port'],array_keys($urlParts))
    &&$fragment===['challenge'=>$intent['challenge_id'],'proof'=>$intent['proof']]
    &&substr_count($message['text'],$intent['proof'])===1&&substr_count($message['text'],$intent['challenge_id'])===1,'challenges are present exclusively once in planned URL fragment');
 vcheck(str_contains($message['text'],'explicitly confirm')&&str_contains($message['text'],'Opening the link alone does not verify')
    &&str_contains($message['text'],'expires within 24 hours')&&str_contains($message['text'],'not a subscription to marketing'),'scanner-safe explicit action and no promotional enrollment claims');
 vcheck(!str_contains($message['text'],$intent['recipient'])&&!str_contains($message['text'],$intent['message_id'])
    &&!str_contains($message['subject'],$intent['proof'])&&!str_contains($message['subject'],$intent['challenge_id'])
    &&!preg_match('/coupon|discount|reward|drawing|tracking/i',$message['subject'].' '.$message['text']),'no recipient, internal ID, reward promotion or capability in subject');
 vcheck($renderer->render($v->prepare($pending['id'],vkey('pending'))['private_intent'],$now)===$message,'same committed private intent renders identically without new claim');
 vcheck($renderer->render($intent,$intent['expires_at']-1)===$message,'last eligible second renders same private direct link');
 foreach([0,$intent['expires_at'],$intent['expires_at']+1,$now-1] as $badNow){
    vreject(static fn()=>$renderer->render($intent,$badNow),InvalidArgumentException::class,'expired/future-bound private message is invalid');
 }
 foreach(['http://fixture.example.invalid','https://fixture.example.invalid/','https://fixture.example.invalid?x=1','https://fixture.example.invalid#fragment',
    'https://User@fixture.example.invalid','https://fixture.example.invalid:443','https://127.0.0.1','https://FIXTURE.example.invalid'] as $badOrigin){
    vreject(static fn()=>new \FAS\Showcase\ShowcaseRewardVerificationMessage($badOrigin),InvalidArgumentException::class,'unapproved/noncanonical origin shape is invalid');
 }
 foreach([['challenge_id'=>'x'],['proof'=>str_repeat('a',63)],['recipient'=>"bad\n@example.invalid"],['message_id'=>str_repeat('b',63)],
     ['expires_at'=>(string)$intent['expires_at']],['expires_at'=>$now+86401],['unexpected'=>'metadata']] as $badField){
    vreject(static fn()=>$renderer->render(array_replace($intent,$badField),$now),InvalidArgumentException::class,'malformed or extra private intent field rejected');
 }
 vcheck(!str_contains(file_get_contents(__DIR__.'/../.htaccess'),'/showcase/verify-email'),'planned verification URL does not register an active route');

 $two=$make('second','Guest@example.invalid');
 vcheck($v->prepare($two['id'],vkey('second'))===['state'=>'pending_existing'],'domain case folds only, duplicate no second proof');
 $three=$make('third','guest@example.invalid');$third=$v->prepare($three['id'],vkey('third'));
 vcheck($third['state']==='verification_pending'&&$third['private_intent']['recipient']==='guest@example.invalid','local-part case retained, mailbox alias not guessed');
 vcheck(count(rows($ledger))===2,'one challenge per exact normalized mailbox');
 $limited=new Verification($repo,$ledger,$secret,2,$clock);vcheck($limited->prepare($pending['id'],vkey('pending'))===$first,'exact retry survives full verification quota');
 $full=$make('capacity','capacity@example.invalid');vreject(static fn()=>$limited->prepare($full['id'],vkey('capacity')),OverflowException::class,'new identity refused at explicit storage capacity');
 vcheck(count(rows($ledger))===2,'full quota creates no extra state');
 $json=json_encode(rows($ledger),JSON_THROW_ON_ERROR);vcheck(!str_contains($json,'@')&&!str_contains($json,$intent['proof'])&&!str_contains($json,vkey('pending'))&&!str_contains($json,'Synthetic Name'),'ledger retains no raw personal details, retry secret or proof');
 vreject(static fn()=>$v->verify($intent['challenge_id'],str_repeat('0',64)),DomainException::class,'wrong proof denied');
 vreject(static fn()=>$v->verify($third['private_intent']['challenge_id'],$intent['proof']),DomainException::class,'another email cannot use proof');
 vreject(static fn()=>$v->verify('bad',$intent['proof']),DomainException::class,'invalid opaque identity');
 vcheck(array_column(rows($ledger),'verified_at')===[null,null],'invalid proof changes no verification state');
 $now+=2;$ok=$v->verify($intent['challenge_id'],$intent['proof']);
 vcheck($ok['state']==='verified'&&$ok['submission_id']===$pending['id']&&$ok['verified_at']===$now,'actual committed pending photo verifies without moderation');
 vcheck(array_keys($ok)===['state','email_key','submission_id','verified_at'],'verified result excludes contact, proof and reward');
 vcheck($v->verify($intent['challenge_id'],$intent['proof'])===['state'=>'already_verified'],'replay cannot create new verified record');
 vcheck($v->prepare($two['id'],vkey('second'))===['state'=>'already_verified'],'second same verified address cannot get new proof');
 vcheck(count(array_filter(rows($ledger),static fn($r)=>$r['verified_at']!==null))===1,'one durable verified row');
 vcheck($db->query('SELECT * FROM showcase_submissions WHERE id='.$db->quote($pending['id']))->fetch(PDO::FETCH_ASSOC)===$sourceBefore,'proof preparation and verification do not mutate the committed source');
 $approved=$decide($three,'approved');vcheck($approved['status']==='approved','approval remains distinct');
 $approvedProof=$third['private_intent'];vcheck($v->verify($approvedProof['challenge_id'],$approvedProof['proof'])['state']==='verified','approved photo same verification contract');
 $rejected=$decide($make('rejected','rejected@example.invalid'),'rejected');
 vreject(static fn()=>$v->prepare($rejected['id'],vkey('rejected')),DomainException::class,'rejected policy remains held');
 $with=$make('withdrawn','withdrawn@example.invalid');$withProof=$v->prepare($with['id'],vkey('withdrawn'))['private_intent'];$decide($with,'withdrawn');
 vreject(static fn()=>$v->verify($withProof['challenge_id'],$withProof['proof']),DomainException::class,'withdrawal between prepare and proof fails closed');
 vreject(static fn()=>$v->prepare($with['id'],vkey('withdrawn')),DomainException::class,'withdrawn cannot prepare');
 $exp=$make('expired','expiry@example.invalid');$e=$v->prepare($exp['id'],vkey('expired'))['private_intent'];
 $now=$e['expires_at'];vreject(static fn()=>$v->verify($e['challenge_id'],$e['proof']),DomainException::class,'exact expiry denied');
 $fresh=$v->prepare($exp['id'],vkey('expired'))['private_intent'];vcheck($fresh['challenge_id']!==$e['challenge_id']&&$fresh['message_id']!==$e['message_id'],'expired challenge rotates not duplicate ledger');
 vreject(static fn()=>$v->verify($e['challenge_id'],$e['proof']),DomainException::class,'replaced proof denied');
 $now-=1;vreject(static fn()=>$v->verify($fresh['challenge_id'],$fresh['proof']),DomainException::class,'clock before challenge fails closed');$now+=1;
 $forged=$make('forged','forged@example.invalid');$db->prepare('UPDATE showcase_submissions SET caption=? WHERE id=?')->execute(['altered committed caption',$forged['id']]);
 vreject(static fn()=>$v->prepare($forged['id'],vkey('forged')),UnexpectedValueException::class,'committed payload drift before any intent denied');
 $drift=$make('drift','drift@example.invalid');$d=$v->prepare($drift['id'],vkey('drift'))['private_intent'];
 $db->prepare('UPDATE showcase_submissions SET contact_email=? WHERE id=?')->execute(['changed@example.invalid',$drift['id']]);
 vreject(static fn()=>$v->verify($d['challenge_id'],$d['proof']),UnexpectedValueException::class,'stored email differs from committed payload');
 $db->prepare('UPDATE showcase_submissions SET contact_email=? WHERE id=?')->execute(['drift@example.invalid',$drift['id']]);
 $db->prepare('UPDATE showcase_consent_versions SET text_sha256=? WHERE version=?')->execute([str_repeat('0',64),'test-v1']);
 vreject(static fn()=>$v->verify($d['challenge_id'],$d['proof']),UnexpectedValueException::class,'catalog consent hash drift denied');
 $db->prepare('UPDATE showcase_consent_versions SET text_sha256=? WHERE version=?')->execute([hash('sha256',$consent),'test-v1']);
 $db->prepare('UPDATE showcase_submissions SET photo_jpeg=zeroblob(photo_bytes) WHERE id=?')->execute([$drift['id']]);
 vreject(static fn()=>$v->verify($d['challenge_id'],$d['proof']),UnexpectedValueException::class,'stored derivative drift denied');
 $restore=$db->prepare('UPDATE showcase_submissions SET photo_jpeg=? WHERE id=?');$restore->bindValue(1,$photo->bytes(),PDO::PARAM_LOB);$restore->bindValue(2,$drift['id']);$restore->execute();
 // Binding/ownership errors never create extra rows; existing ledger quality
 // guards must refuse caller transactions and unexpected schema mutations.
 $ledger->exec('BEGIN IMMEDIATE');vreject(static fn()=>$v->prepare($exp['id'],vkey('expired')),LogicException::class,'caller ledger transaction not owned');$ledger->exec('ROLLBACK');
 $ledger->exec('CREATE TABLE sqliteXunrelated(id INTEGER)');vreject(static fn()=>$v->prepare($exp['id'],vkey('expired')),LogicException::class,'schema drift refuses operation, including nonreserved sqliteX prefix');$ledger->exec('DROP TABLE sqliteXunrelated');
 $v2=new Verification($repo,$ledger,$secret,100,$clock);vcheck($v2->prepare($two['id'],vkey('second'))===['state'=>'already_verified'],'verified state survives new instance');
 // Two independent real file-backed repository/ledger connections prepare and
 // verify the same committed receipt at a barrier. Exactly one claim/state.
 $race=$make('race','race@example.invalid');$prepared=vrace($dir,$now,'prepare',$race['id'],vkey('race'));
 vcheck($prepared[0]===$prepared[1]&&$prepared[0]['state']==='verification_pending','concurrent prepare returns same stable proof');
 $ri=$prepared[0]['private_intent'];$verified=vrace($dir,$now,'verify',$ri['challenge_id'],$ri['proof']);
 $states=array_column($verified,'state');sort($states);vcheck($states===['already_verified','verified'],'concurrent proof advances only one state');
 $q=$ledger->prepare('SELECT COUNT(*) FROM showcase_reward_verification_claims WHERE submission_id=? AND verified_at IS NOT NULL');$q->execute([$race['id']]);vcheck((int)$q->fetchColumn()===1,'exact one durable verified race row');
 vcheck($db->query("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE '%reward%' OR name='coupons'")->fetchColumn()===0,'showcase store contains no reward schema or coupon');
 vcheck($ledger->query("SELECT COUNT(*) FROM sqlite_master WHERE name='coupons'")->fetchColumn()===0,'verification ledger contains no coupon');
 echo "PASS $checks dormant committed-submission verification assertions; no issuance, sender, route or actual customer.\n";
} finally {
 unset($v,$v2,$repo,$db,$ledger,$other,$mem,$sam);
 foreach (glob($dir.'/*')?:[] as $f)unlink($f);rmdir($dir);
}
