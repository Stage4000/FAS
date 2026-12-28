<?php
declare(strict_types=1);
namespace FAS\Showcase;

/** Dormant reward pricing rule only; no entitlement check, coupon issuance or redemption. */
final class ShowcaseRewardPricing
{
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
