<?php
declare(strict_types=1);
namespace FAS\Marketing;

require_once __DIR__.'/InventoryAlertMatch.php';

/** Pure purpose-bound message contract; no registration, sender or real recipient. */
final class InventoryAlertMessage
{
    private string $origin;
    public function __construct(string $approvedOrigin)
    {
        $parts=parse_url($approvedOrigin);
        // An explicitly configured, canonical HTTPS origin. Never a submitted
        // referrer, Host header or arbitrary browser destination.
        if(!is_array($parts)||array_keys($parts)!==['scheme','host']||$parts['scheme']!=='https'
            ||strlen($parts['host'])>253||$parts['host']!==strtolower($parts['host'])
            ||!filter_var($parts['host'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
            ||!str_contains($parts['host'],'.')||str_ends_with($parts['host'],'.')||filter_var($parts['host'],FILTER_VALIDATE_IP)!==false
            ||$approvedOrigin!=='https://'.$parts['host']){
            throw new \InvalidArgumentException('Approved canonical HTTPS storefront origin required.');
        }
        $this->origin=$approvedOrigin;
    }

    private function catalog(array $scope):string
    {
        return $this->origin.InventoryAlertMatch::catalogPath($scope);
    }
    private static function capability(mixed $token):string
    {
        if(!is_string($token)||preg_match('/^[a-f0-9]{64}$/D',$token)!==1)throw new \InvalidArgumentException('Invalid private capability.');
        return $token;
    }

    /** Planned dormant landing paths. Fragment secrets are not sent by GET. */
    public function verification(array $scope,string $confirm,string $cancel):array
    {
        $confirm=self::capability($confirm);$cancel=self::capability($cancel);
        if(hash_equals($confirm,$cancel))throw new \InvalidArgumentException('Independent capabilities required.');
        $confirmUrl=$this->origin.'/inventory-alert/confirm#'.$confirm;
        $cancelUrl=$this->origin.'/inventory-alert/cancel#'.$cancel;
        return [
            'subject'=>'Confirm your one-time inventory alert',
            'text'=>implode("\n",[
                'You requested one email when newly available inventory matches your exact part identifier, manufacturer and any selected category narrowing.',
                'To verify your request, open the link below and explicitly confirm on the page:',
                $confirmUrl,
                '',
                'To cancel the request, open the link below and explicitly cancel on the page:',
                $cancelUrl,
                '',
                'Your requested catalog search: '.$this->catalog($scope),
                'If you did not request this alert, you can ignore this message. No inventory alert is activated without confirmation.',
                'This is separate from promotional emails and does not subscribe you to marketing.',
            ]),
        ];
    }

    /** One completed intent means no continuing subscription. No stock/price/fitment promise. */
    public function available(array $scope):array
    {
        return [
            'subject'=>'New inventory matched your one-time alert',
            'text'=>implode("\n",[
                'A newly available item matched your verified one-time inventory search.',
                'Check current listings: '.$this->catalog($scope),
                'Availability and price can change. A matching identifier or category does not establish vehicle compatibility.',
                'This is your one-time inventory notice, not a recurring or promotional subscription.',
            ]),
        ];
    }
}
