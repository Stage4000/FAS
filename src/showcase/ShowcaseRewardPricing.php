<?php
declare(strict_types=1);
namespace FAS\Showcase;

/** Dormant reward pricing rule only; no entitlement check, coupon issuance or redemption. */
final class ShowcaseRewardPricing
{
    /** Trusted server-side price preview for an allocated private reward.
     * Accept product IDs and quantities only, never client prices or shipping.
     * No coupon lookup, order, payment, reservation, or redemption occurs. */
    public static function quoteEffectiveMerchandise(\FAS\Models\Product $products,array $cart): array
    {
        require_once __DIR__.'/../payments/CheckoutPricing.php';
        if (!$cart || count($cart)>100) throw new \InvalidArgumentException('Valid merchandise cart required.');
        $subtotal=0;
        foreach ($cart as $id=>$quantity) {
            if (!is_int($id) || $id<1 || $id>999999999 || !is_int($quantity) || $quantity<1 || $quantity>999) {
                throw new \InvalidArgumentException('Valid merchandise cart required.');
            }
            $product=$products->getById($id,true);
            if (!$product || empty($product['is_active']) || empty($product['show_on_website']) || (int)$product['quantity']<$quantity) {
                throw new \DomainException('Merchandise unavailable for reward preview.');
            }
            $unit=\FAS\Payments\ApplePayContext::catalogCents(\FAS\Payments\CheckoutPricing::effectiveUnitPrice($product));
            $line=$unit*$quantity;
            if ($line<0 || !is_int($line) || $line>9999999999-$subtotal) throw new \InvalidArgumentException('Valid merchandise total required.');
            $subtotal+=$line;
        }
        return ['state'=>'private_preview','merchandise_subtotal_cents'=>$subtotal,
            'discount_cents'=>self::discountCents($subtotal,false)];
    }

    /** Accept only a server-authoritatively repriced merchandise subtotal, never browser input or shipping. */
    public static function discountCents(int $effectiveMerchandiseSubtotalCents,bool $anotherCouponApplied):int
    {
        if($anotherCouponApplied)throw new \InvalidArgumentException('Only one coupon is permitted.');
        if($effectiveMerchandiseSubtotalCents<1||$effectiveMerchandiseSubtotalCents>9999999999)throw new \InvalidArgumentException('Valid merchandise total required.');
        // Five percent of the effective merchandise subtotal, including existing
        // individual and site-wide sale prices. Half-up rounding in integer cents.
        return intdiv($effectiveMerchandiseSubtotalCents*5+50,100);
    }
}
