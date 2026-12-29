<?php
declare(strict_types=1);
namespace FAS\Payments;
require_once __DIR__ . '/ApplePayContext.php';
require_once __DIR__ . '/WalletPayPalClient.php';
require_once __DIR__ . '/ApplePayService.php';
require_once __DIR__ . '/CheckoutPricing.php';
require_once __DIR__ . '/PaidOrderNoticePolicy.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../models/Coupon.php';
require_once __DIR__ . '/../../includes/sale-helper.php';

final class ApplePayFactory
{
    public static function make(string $wallet = 'applepay'): ApplePayService
    {
        $config = require __DIR__ . '/../config/config.php';
        $db = \FAS\Config\Database::getInstance()->getConnection();
        $coupon = new \FAS\Models\Coupon($db);
        $service = new ApplePayService($db, new WalletPayPalClient($config['paypal']),
            static function (array $product): float {
                // Match the storefront and classic checkout's authoritative
                // product price, including an explicit website override.
                return CheckoutPricing::effectiveUnitPrice($product);
            },
            static function (string $code, int $subtotal) use ($coupon): int {
                $result = $coupon->validateCoupon($code, $subtotal / 100);
                if (empty($result['valid'])) {
                    throw new CheckoutProblem('invalid_coupon', 'The coupon is no longer valid. Remove it and review your total.');
                }
                return ApplePayContext::catalogCents($result['discount']);
            }, (string)$config['paypal']['mode'], null, $wallet);
        $service->setRewardCheckout(static function(string $code,string $email,callable $work) use ($db,$config) {
            require_once __DIR__.'/ShowcaseRewardCheckout.php';
            return ShowcaseRewardCheckout::withConfigured($db,$config['showcase_reward_checkout']??null,$code,$email,$work);
        });
        $service->setPaidNoticePreparation(PaidOrderNoticePolicy::prepare($db));
        return $service;
    }
}
