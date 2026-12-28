<?php
declare(strict_types=1);
namespace FAS\Marketing;

require_once __DIR__.'/InventoryAlertRequests.php';
require_once __DIR__.'/InventoryAlertMessage.php';

/**
 * Dormant public-response contract, with injected private verification adapter.
 * No route registration, HTML UI, actual sender, provider or production configuration.
 */
final class InventoryAlertEnrollment
{
    private \PDO $db;
    private InventoryAlertRequests $requests;
    private $catalog;
    private $verification;
    private $admission;
    private $categoryTree;
    private ?InventoryAlertMessage $message;
    private const GENERIC='If your request can be processed, check your email for the verification message. Existing requests may already be pending.';

    public function __construct(\PDO $db,int $confirmationTtl,int $activeTtl,callable $catalog,callable $verification,?callable $clock=null,?callable $admission=null,?callable $categoryTree=null,?InventoryAlertMessage $message=null)
    {
        if($db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite'||$db->getAttribute(\PDO::ATTR_ERRMODE)!==\PDO::ERRMODE_EXCEPTION){
            throw new \InvalidArgumentException('Private SQLite with exception mode required.');
        }
        $this->db=$db;$this->requests=new InventoryAlertRequests($db,$confirmationTtl,$activeTtl,$clock);$this->catalog=$catalog;$this->verification=$verification;$this->admission=$admission;$this->categoryTree=$categoryTree;$this->message=$message;
    }

    /** Explicit setup only; caller must independently authorize a real verification adapter. */
    public static function install(\PDO $db):void
    {
        if($db->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='sqlite'||$db->getAttribute(\PDO::ATTR_ERRMODE)!==\PDO::ERRMODE_EXCEPTION){
            throw new \InvalidArgumentException('Private SQLite with exception mode required.');
        }
        $db->exec("CREATE TABLE IF NOT EXISTS inventory_alert_confirmations(
            request_id INTEGER PRIMARY KEY,submission_key TEXT NOT NULL UNIQUE,
            state TEXT NOT NULL CHECK(state IN ('submitting','accepted','not_submitted','unknown')),
            receipt_hash TEXT
        )");
    }
    private function statement(string $sql,array $params=[]):\PDOStatement
    {
        $s=$this->db->prepare($sql);$s->execute($params);return $s;
    }
    private static function response(int $status,string $message):array
    {
        return ['status'=>$status,'body'=>['message'=>$message]];
    }

    /** Only strict explicit POST operations, no public recipient or capability receipt. */
    public function handle(string $operation,string $method,array $input,?string $trustedActor=null):array
    {
        if($method!=='POST')return self::response(405,'POST required.');
        if(!in_array($operation,['request','confirm','cancel'],true))return self::response(404,'Not found.');
        try{
            if($operation==='request')return $this->begin($input,$trustedActor);
            if(array_diff(array_keys($input),['token','intent'])||count($input)!==2||($input['intent']??null)!==true||
                !is_string($input['token']??null)||preg_match('/^[a-f0-9]{64}$/D',$input['token'])!==1){
                return self::response(422,'Open your verification or cancellation link and confirm your choice.');
            }
            if($operation==='confirm'){
                $this->statement('SELECT request_id,submission_key,state,receipt_hash FROM inventory_alert_confirmations LIMIT 0');
                // Possession of a valid capability can verify even an ambiguous
                // submission if the message arrives. Known non-submission cannot.
                $state=$this->statement("SELECT c.state FROM inventory_alert_confirmations c
                    JOIN inventory_alert_requests r ON r.id=c.request_id WHERE r.confirm_hash=?",
                    [hash('sha256',$input['token'])])->fetchColumn();
                if(in_array($state,['submitting','accepted','unknown'],true)){
                    $this->requests->confirm($input['token'],$this->catalog);
                }
                return self::response(202,'If the link was valid and unexpired, your inventory request is confirmed.');
            }
            $this->requests->cancel($input['token']);
            return self::response(202,'If the link was valid, your inventory request is cancelled.');
        }catch(\InvalidArgumentException $e){
            return self::response(422,'Choose an exact part number and manufacturer, a valid email, and explicitly accept one-time inventory notices.');
        }catch(\Throwable $e){
            // No raw address, capability, SQL/provider details or exception body.
            return self::response(503,'The request is temporarily unavailable. Please try again later.');
        }
    }

    private function begin(array $input,?string $trustedActor):array
    {
        if(count($input)<5||count($input)>8||array_diff(array_keys($input),['email','manufacturer','search','consent_version','consent','cat1','cat2','cat3'])||
            ($input['consent']??null)!==true||($input['consent_version']??null)!==InventoryAlertRequests::CONSENT_VERSION){
            throw new \InvalidArgumentException('Explicit one-time consent required.');
        }
        // Fail before retaining any personal data unless explicitly set up.
        $this->statement('SELECT request_id,submission_key,state,receipt_hash FROM inventory_alert_confirmations LIMIT 0');
        $recipient=InventoryAlertRequests::normalizeRecipient($input['email']??null);
        $scopeInput=['manufacturer'=>$input['manufacturer']??null,'search'=>$input['search']??null];
        $categoryRequest=array_intersect_key($input,array_fill_keys(['cat1','cat2','cat3'],true));
        if($categoryRequest){
            if($this->categoryTree===null)throw new \RuntimeException('Trusted category taxonomy unavailable.');
            $tree=($this->categoryTree)();
            if(!is_array($tree))throw new \RuntimeException('Trusted category taxonomy unavailable.');
            $scopeInput['category_scope']=InventoryAlertCategoryScope::resolve($categoryRequest,$tree);
        }
        $scope=InventoryAlertMatch::scope($scopeInput);
        if($this->message===null)throw new \RuntimeException('Approved message origin unavailable.');
        if($this->admission===null||$trustedActor===null)throw new \RuntimeException('Private admission unavailable.');
        $admitted=($this->admission)($trustedActor,$recipient);
        if(!is_bool($admitted))throw new \RuntimeException('Invalid private admission result.');
        // Same generic response as an accepted/duplicate generation. Never reveal
        // that a recipient, actor or global quota was reached.
        if(!$admitted)return self::response(202,self::GENERIC);
        $receipt=$this->requests->request($recipient,$scope,$input['consent_version'],$input['consent']);
        if(!$receipt['created'])return self::response(202,self::GENERIC);
        $id=$receipt['id'];
        $key=hash('sha256','inventory-verification-v1:'.$id);
        // Only newly created generation may create this durable attempt.
        // A crash before reservation is pending; after reservation is unknown,
        // neither permits a new send or implicit retry.
        $this->statement("INSERT INTO inventory_alert_confirmations(request_id,submission_key,state) VALUES(?,?,'submitting')",[$id,$key]);
        // An expiry or revocation before calling the adapter has a locally
        // proven no-call result; never send an already-invalid capability.
        if(!$this->requests->verificationReady($id,$receipt['confirm'])){
            $this->statement("UPDATE inventory_alert_confirmations SET state='not_submitted' WHERE request_id=? AND state='submitting' AND submission_key=?",
                [$id,$key]);
            return self::response(202,self::GENERIC);
        }
        try{$preparedMessage=$this->message->verification($scope,$receipt['confirm'],$receipt['cancel']);}
        catch(\Throwable $e){
            $this->statement("UPDATE inventory_alert_confirmations SET state='not_submitted' WHERE request_id=? AND state='submitting' AND submission_key=?",[$id,$key]);
            return self::response(202,self::GENERIC);
        }
        $status='unknown';$proof=null;
        try{
            $reply=($this->verification)(['request_id'=>$id,'submission_key'=>$key,'recipient'=>$recipient,
                'confirm_token'=>$receipt['confirm'],'cancel_token'=>$receipt['cancel'],'catalog_path'=>InventoryAlertMatch::catalogPath($scope),
                'message'=>$preparedMessage]);
            if(is_array($reply)&&count($reply)===2&&in_array($reply['status']??null,['accepted','not_submitted'],true)&&
                is_string($reply['receipt']??null)&&$reply['receipt']!==''&&strlen($reply['receipt'])<=256&&
                preg_match('//u',$reply['receipt'])===1&&!preg_match('/[\x00-\x1f\x7f]/',$reply['receipt'])){
                $status=$reply['status'];$proof=hash('sha256',$reply['receipt']);
            }
        }catch(\Throwable $e){/* unknown: never expose raw response or retry */}
        $this->statement("UPDATE inventory_alert_confirmations SET state=?,receipt_hash=? WHERE request_id=? AND state='submitting' AND submission_key=?",
            [$status,$proof,$id,$key]);
        return self::response(202,self::GENERIC);
    }
}
