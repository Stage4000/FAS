<?php
declare(strict_types=1);
namespace FAS\Marketing;

require_once __DIR__.'/InventoryAlertEnrollment.php';
require_once __DIR__.'/InventoryAlertAdmission.php';
require_once __DIR__.'/InventoryAlertLanding.php';
require_once __DIR__.'/../security/ClientIp.php';
use FAS\Security\ClientIp;

/** Dormant route boundary; no actual route registration or provider binding. */
final class InventoryAlertHttp
{
    private ?InventoryAlertEnrollment $handler;
    private ?InventoryAlertAdmission $outerAdmission;
    private string $origin;
    private const MAX_BODY=4096;
    public function __construct(string $approvedOrigin,?InventoryAlertEnrollment $handler=null,?InventoryAlertAdmission $outerAdmission=null)
    {
        // Reuse the exact approved-origin contract; never derive from Host.
        new InventoryAlertMessage($approvedOrigin);
        $this->origin=$approvedOrigin;$this->handler=$handler;$this->outerAdmission=$outerAdmission;
    }

    private static function json(int $status,string $message):array
    {
        return ['status'=>$status,'headers'=>[
            'Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'private, no-store',
            'Referrer-Policy'=>'no-referrer','X-Content-Type-Options'=>'nosniff','X-Robots-Tag'=>'noindex, nofollow',
        ],'body'=>json_encode(['message'=>$message],JSON_THROW_ON_ERROR)];
    }

    /** Exact internal route/path and the actual bounded body from the server. */
    public function dispatch(string $path,array $server,string $body=''):array
    {
        // Missing reviewed runtime binding means not registered/available, with
        // no parsing, quota access, token handling or mutation.
        if($this->handler===null||$this->outerAdmission===null)return self::json(404,'Not found.');
        if(preg_match('~^/inventory-alert/(confirm|cancel)$~D',$path,$match)===1){
            if(($server['REQUEST_METHOD']??null)!=='GET')return self::json(405,'GET required.');
            // Correct links contain a fragment secret, never an HTTP query.
            if(($server['QUERY_STRING']??'')!==''||$body!=='')return self::json(404,'Not found.');
            return InventoryAlertLanding::response($match[1]);
        }
        if(preg_match('~^/api/inventory-alert/(request|confirm|cancel)$~D',$path,$match)!==1)return self::json(404,'Not found.');
        if(($server['REQUEST_METHOD']??null)!=='POST')return self::json(405,'POST required.');
        if(($server['HTTP_ORIGIN']??null)!==$this->origin
            ||(isset($server['HTTP_SEC_FETCH_SITE'])&&$server['HTTP_SEC_FETCH_SITE']!=='same-origin')
            ||($server['QUERY_STRING']??'')!=='')return self::json(403,'Same-origin request required.');
        try{
            // Existing canonical proxy-aware resolver trusts only the configured
            // peer, not body input or a forged untrusted forwarding header.
            $actor=ClientIp::resolve($server)['ip'];
            if(!is_string($actor)||ClientIp::normalize($actor)==='')return self::json(503,'The request is temporarily unavailable.');
            // Separate private outer attempt ledger, charged before even malformed
            // body processing. A fixed internal quota subject is not an email
            // destination and no actual address is used by this outer gate.
            if(!$this->outerAdmission->admit($actor,'inventory-alert-attempt@internal.invalid')){
                return self::json(429,'Too many requests. Try again later.');
            }
            $type=$server['CONTENT_TYPE']??null;
            if(!is_string($type)||!preg_match('~^application/json(?:\s*;\s*charset=utf-8)?$~iD',trim($type))){
                return self::json(415,'JSON required.');
            }
            if(strlen($body)>self::MAX_BODY)return self::json(413,'Request too large.');
            if(isset($server['CONTENT_LENGTH'])&&
                ((!is_string($server['CONTENT_LENGTH'])&&!is_int($server['CONTENT_LENGTH']))||
                    !preg_match('/^(0|[1-9][0-9]{0,5})$/D',(string)$server['CONTENT_LENGTH'])||
                    (int)$server['CONTENT_LENGTH']!==strlen($body))){
                return self::json(400,'Invalid request length.');
            }
            try{$input=json_decode($body,true,8,JSON_THROW_ON_ERROR);}
            catch(\JsonException $e){return self::json(422,'Invalid request.');}
            if(!is_array($input)||array_is_list($input))return self::json(422,'Invalid request.');
            $result=$this->handler->handle($match[1],'POST',$input,$actor);
            return self::json($result['status'],$result['body']['message']);
        }catch(\Throwable $e){
            // Never emit submitted detail, address, raw token or adapter diagnostics.
            return self::json(503,'The request is temporarily unavailable.');
        }
    }
}
