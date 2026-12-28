<?php
declare(strict_types=1);
namespace FAS\Payments;

/** Pure merchant message from the saved capture intent, not a sender. */
final class PaidOrderNoticeMessage
{
    private static function label(mixed $value):bool
    {
        return is_string($value)&&trim($value)!==''&&strlen($value)<=255&&preg_match('//u',$value)===1
            &&!preg_match('/[\x00-\x1f\x7f]/',$value);
    }

    /** Plain text only. Caller supplies the eventual approved private destination separately. */
    public static function render(array $intent):array
    {
        foreach(['order_id','payment_method','settlement','shipping_state','provider','courier_name','service_name','quoted_cents','currency'] as $key){
            if(!array_key_exists($key,$intent))throw new \InvalidArgumentException('Incomplete paid-order notice snapshot.');
        }
        $id=$intent['order_id'];
        if(!is_int($id)||$id<1||!in_array($intent['payment_method'],['paypal','applepay','googlepay'],true)
            ||!in_array($intent['settlement'],['paid','review'],true)
            ||!in_array($intent['shipping_state'],['saved','missing','unavailable','inconsistent'],true)){
            throw new \InvalidArgumentException('Invalid paid-order notice snapshot.');
        }
        $methods=['paypal'=>'PayPal','applepay'=>'Apple Pay','googlepay'=>'Google Pay'];
        $review=$intent['settlement']==='review';
        $subject=($review?'Payment captured — review required':'Paid order received').': internal order #'.$id;
        $lines=[
            $review?'Payment was captured, but the order requires manual review. Do not fulfill it until reviewed.':'Payment was captured for this order.',
            'Internal order: #'.$id,
            'Payment method: '.$methods[$intent['payment_method']],
            '',
        ];
        if($intent['shipping_state']==='saved'){
            $cents=$intent['quoted_cents'];
            if(!in_array($intent['provider'],['free','easyship','usps','ups'],true)||!self::label($intent['courier_name'])
                ||!self::label($intent['service_name'])||!is_int($cents)||$cents<0||$cents>9999999999||$intent['currency']!=='USD'
                ||($intent['provider']==='free'&&$cents!==0)){
                throw new \InvalidArgumentException('Invalid saved shipping snapshot.');
            }
            $amount=intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT);
            $lines[]='Original checkout shipping choice:';
            $lines[]='Carrier: '.$intent['courier_name'];
            $lines[]='Service: '.$intent['service_name'];
            $lines[]='Saved quoted shipping amount: $'.$amount.' USD';
        }else{
            foreach(['provider','courier_name','service_name','quoted_cents','currency'] as $key){
                if($intent[$key]!==null)throw new \InvalidArgumentException('Invalid unsettled shipping snapshot.');
            }
            $notes=[
                'missing'=>'No original checkout shipping selection was saved.',
                'unavailable'=>'The original checkout shipping evidence was unavailable.',
                'inconsistent'=>'The saved shipping quote did not agree with the recorded order charge.',
            ];
            $lines[]=$notes[$intent['shipping_state']];
            $lines[]='Review the order in the staff order workspace; do not guess the carrier, service or price.';
        }
        $lines[]='';
        $lines[]='Open the internal staff order workspace to review this order. This notice does not confirm a shipping label, carrier pickup or delivery.';
        return ['subject'=>$subject,'text'=>implode("\n",$lines)];
    }
}
