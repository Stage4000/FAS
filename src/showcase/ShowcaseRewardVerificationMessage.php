<?php
declare(strict_types=1);
namespace FAS\Showcase;

/** Pure dormant copy for a trusted, committed private verification intent. No route, sender or reward. */
final class ShowcaseRewardVerificationMessage
{
    public function __construct(private string $approvedOrigin)
    {
        $parts=parse_url($approvedOrigin);
        if(!is_array($parts)||array_keys($parts)!==['scheme','host']||$parts['scheme']!=='https'
            ||strlen($parts['host'])>253||$parts['host']!==strtolower($parts['host'])
            ||!filter_var($parts['host'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
            ||!str_contains($parts['host'],'.')||str_ends_with($parts['host'],'.')
            ||filter_var($parts['host'],FILTER_VALIDATE_IP)!==false||$approvedOrigin!=='https://'.$parts['host']){
            throw new \InvalidArgumentException('Approved canonical HTTPS storefront origin required.');
        }
    }

    /**
     * Accept only a private intent obtained from ShowcaseRewardVerification.
     * Structural and expiry checks do not confer proof or delivery authority.
     * The planned landing is intentionally not registered by this renderer.
     */
    public function render(array $intent,int $now):array
    {
        $expected=['recipient','challenge_id','proof','expires_at','message_id'];
        if(count($intent)!==count($expected)||array_diff($expected,array_keys($intent))
            ||!is_string($intent['recipient'])||strlen($intent['recipient'])>254
            ||preg_match('/[\x00-\x1f\x7f]/',$intent['recipient'])
            ||filter_var($intent['recipient'],FILTER_VALIDATE_EMAIL)===false
            ||!is_string($intent['challenge_id'])||preg_match('/\A[a-f0-9]{32}\z/D',$intent['challenge_id'])!==1
            ||!is_string($intent['proof'])||preg_match('/\A[a-f0-9]{64}\z/D',$intent['proof'])!==1
            ||!is_string($intent['message_id'])||preg_match('/\A[a-f0-9]{64}\z/D',$intent['message_id'])!==1
            ||!is_int($intent['expires_at'])||$now<1||$now>PHP_INT_MAX-86400
            ||$intent['expires_at']<=$now||$intent['expires_at']>$now+86400){
            throw new \InvalidArgumentException('Invalid or expired private verification intent.');
        }
        $url=$this->approvedOrigin.'/showcase/verify-email#challenge='.$intent['challenge_id'].'&proof='.$intent['proof'];
        return [
            'subject'=>'Confirm your Flip & Strip photo submission email',
            'text'=>implode("\n",[
                'A photo submission was received on Flip & Strip using this email address.',
                'To verify the address, open the link below and explicitly confirm on the page:',
                $url,
                '',
                'This verification link expires within 24 hours. Opening the link alone does not verify your email.',
                'If you did not submit a photo, ignore this message. No email is verified without your confirmation.',
                'This is a one-time verification request, not a subscription to marketing emails.',
                '',
                'Flip & Strip',
            ]),
        ];
    }
}
