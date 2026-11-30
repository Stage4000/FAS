<?php
declare(strict_types=1);
namespace FAS\Showcase;
/** Dormant composition. Caller must hold PHP's exclusive session lock throughout.
 * No bootstrap, routes, session_start, config loading or output on include.
 */
final class ShowcaseIntakeApplication
{
 private $repository; private $rate; private $slots; private $version; private $text; private $action;
 private $ttl; private $capacity; private $clock; private $enabled; private $identity;
 private $rewards;
 public function __construct(ShowcaseRepository $repository,ShowcaseRateAdmission $rate,ShowcaseConcurrency $slots,
  string $version,string $text,string $action,int $ttl,int $capacity,callable $clock,callable $enabled,callable $identity,?ShowcaseRewards $rewards=null)
 {
  $this->repository=$repository;$this->rate=$rate;$this->slots=$slots;$this->version=$version;$this->text=$text;$this->action=$action;
  $this->ttl=$ttl;$this->capacity=$capacity;$this->clock=$clock;$this->enabled=$enabled;$this->identity=$identity;
  $this->rewards=$rewards;
 }
 /** Identity callback resolves a trusted server identity, never raw user POST data.
  * Configure concurrency's own gate as a strict capacity policy (not a second quota).
  */
 public function handle(array $server,array $post,array $files,array &$session):array
 {
  try {
   if(($this->enabled)()!==true)return self::failure(404);
   $method=$server['REQUEST_METHOD']??'';
   if(!in_array($method,['GET','POST'],true))return self::failure(405);
   if(session_status()!==PHP_SESSION_ACTIVE)return self::failure(503);
   $identity=($this->identity)();if(!is_string($identity)||$identity==='')return self::failure(503);
   $operation=function()use($server,$post,$files,$method,$identity,&$session):array {
    if(($this->enabled)()!==true)return self::failure(404);
    $this->rate->admit($identity); // Exactly once, prior to issuance/decode.
    if(($this->enabled)()!==true)return self::failure(404);
    $bucket=$session['showcase_forms']??[];
    if(!is_array($bucket))throw new \LogicException('Invalid session bucket.');
    $forms=new ShowcaseSessionForms($bucket,$this->ttl,$this->capacity,$this->clock);
    $admitted=true;
    try {
     $request=new ShowcaseRequest($this->repository,$this->version,$this->text,
      function($action)use(&$admitted):bool{return $admitted && ($this->enabled)()===true && $action==='submit';},
      $this->rewards === null ? null : [$this->rewards,'accepted']);
     $controller=new ShowcaseIntakeController($request,$forms,$this->action,
      function()use(&$admitted):bool{return $admitted && ($this->enabled)()===true;},
      static function($verb)use(&$admitted,$method):bool{return $admitted && $verb===$method;});
     $response=$controller->handle($server,$post,$files);
     if($method==='GET' && $response['status']===200){
      if(($this->enabled)()!==true)return self::failure(404);
      $session['showcase_forms']=$bucket;
     }
     if ($method==='POST' && $response['status']===200 && $this->rewards!==null) {
      $response['body'].='<p>Check your inbox for your Showcase email. '
       . 'If you still need to confirm your address, <a href="/showcase.php?verify=1">verify your email</a>.</p>';
     }
     return $response;
    } finally {$admitted=false;}
   };
   return $method==='POST' ? $this->slots->execute($operation) : $operation();
  }catch(\OverflowException $e){return self::failure(429);}
  catch(\Throwable $e){return self::failure(503);}
 }
 public function verifyReward(array $server,array $post,array &$session):array
 {
  try {
   if ($this->rewards === null || ($this->enabled)() !== true) return self::failure(404);
   if (session_status() !== PHP_SESSION_ACTIVE) return self::failure(503);
   $method = $server['REQUEST_METHOD'] ?? '';
   if (!in_array($method,['GET','POST'],true)) return self::failure(405);
   $identity = ($this->identity)();
   if (!is_string($identity) || $identity === '') return self::failure(503);
   $this->rate->admit($identity);
   if (($this->enabled)() !== true) return self::failure(404);
   if ($method === 'GET') {
    if (!isset($session['showcase_reward_csrf'])) $session['showcase_reward_csrf'] = bin2hex(random_bytes(32));
    $token = $session['showcase_reward_csrf'];
    if (!is_string($token) || !preg_match('/\A[a-f0-9]{64}\z/D',$token)) return self::failure(503);
    $body = '<h1>Verify your email</h1><form action="/showcase.php?verify=1" method="post">'
     . '<input type="hidden" name="csrf_token" value="'.$token.'"><p><label>Email used for your photo<br>'
     . '<input name="email" type="email" autocomplete="email" required maxlength="254"></label></p>'
     . '<p><label>Verification code from your email<br><input name="proof" autocomplete="one-time-code" '
     . 'autocapitalize="none" spellcheck="false" maxlength="40"></label></p>'
     . '<button type="submit" name="action" value="verify">Verify email</button> '
     . '<button type="submit" name="action" value="request">Email me a verification code</button></form>';
   } else {
    $type = strtolower(trim(explode(';',$server['CONTENT_TYPE'] ?? '',2)[0]));
    $size = filter_var($server['CONTENT_LENGTH'] ?? null,FILTER_VALIDATE_INT);
    if ($type !== 'application/x-www-form-urlencoded' || !$size || $size < 0 || $size > 2048
      || array_diff(array_keys($post),['action','email','proof','csrf_token'])
      || !is_string($session['showcase_reward_csrf'] ?? null) || !is_string($post['csrf_token'] ?? null)
      || !hash_equals($session['showcase_reward_csrf'],$post['csrf_token'])
      || !is_string($post['email'] ?? null) || !is_string($post['proof'] ?? '')) return self::failure(400);
    if (($post['action'] ?? null) === 'request') {
     $this->rewards->requestVerification($post['email']);
     $body = '<p role="status">Check your inbox for your Showcase email. A verification code is valid for 24 hours.</p>';
    } elseif (($post['action'] ?? null) === 'verify') {
     $this->rewards->verify($post['email'],$post['proof'] ?? '');
     $body = '<p role="status">Your email is verified. If you have already submitted your photo, check your inbox for your Showcase reward.</p>'
      . '<p><a href="/showcase.php">Back to the Showcase</a></p>';
    } else return self::failure(400);
   }
   return ['status'=>200,'headers'=>[],'body'=>$body];
  } catch (\OverflowException $error) { return self::failure(429); }
  catch (\InvalidArgumentException | \DomainException $error) {
   return ['status'=>400,'headers'=>[],'body'=>'<p role="alert">Check the email address and verification code, or request a new code.</p>'];
  } catch (\Throwable $error) { return self::failure(503); }
 }
 private static function failure(int $status):array
 {
  return ['status'=>$status,'headers'=>['Content-Type'=>'text/html; charset=utf-8','Cache-Control'=>'private, no-store','Pragma'=>'no-cache','X-Content-Type-Options'=>'nosniff'],
   'body'=>'<p role="alert">This request could not be completed. Please try again later.</p>','error'=>'unavailable'];
 }
}
