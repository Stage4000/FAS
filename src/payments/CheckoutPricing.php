<?php
declare(strict_types=1);
namespace FAS\Payments;

require_once __DIR__.'/ApplePayContext.php';
require_once __DIR__.'/../../includes/sale-helper.php';

/** Reprices the classic checkout from inventory and coupon records. */
final class CheckoutPricing
{
    /** Look up a cart using only product IDs and quantities supplied by the buyer. */
    public static function catalogCart(\PDO $db, array $cart, callable $priceResolver): array
    {
        $lookup = $db->prepare('SELECT * FROM products WHERE id = ?');
        return self::priceCart($cart, static function (int $id) use ($lookup) {
            $lookup->execute([$id]);
            return $lookup->fetch(\PDO::FETCH_ASSOC);
        }, $priceResolver);
    }

    private static function priceCart(array $cart, callable $lookup, callable $priceResolver): array
    {
        $subtotal = 0;
        $regularCents = 0;
        $items = [];
        foreach ($cart as $id => $quantity) {
            $product = $lookup($id);
            if (!$product || empty($product['is_active']) || empty($product['show_on_website'])
                || (int)$product['quantity'] < $quantity) {
                throw new CheckoutProblem('unavailable', 'An item is no longer available. Review your cart.');
            }
            $price = $priceResolver($product);
            $unit = ApplePayContext::catalogCents(is_array($price) ? $price['effective_price'] : $price);
            $line = $unit * $quantity;
            if (is_array($price) && $price['on_sale'] === false) {
                $regularCents += $line;
            }
            $subtotal += $line;
            $items[] = ['product_id' => $id, 'product_name' => (string)$product['name'],
                'product_sku' => $product['sku'] ?? null, 'quantity' => $quantity, 'unit_cents' => $unit];
        }
        ApplePayContext::money($subtotal);
        return [$items, $subtotal, $regularCents];
    }

    public static function calculate(array $input, array $cart, \FAS\Models\Product $products, int $shippingCents): array
    {
        if (!is_array($input['items'] ?? null) || !$input['items'] || count($input['items']) > 100) {
            throw new CheckoutProblem('invalid_cart', 'Review your cart and try again.', 400);
        }
        if ($shippingCents < 0) {
            throw new CheckoutProblem('invalid_shipping', 'Calculate shipping again.', 400);
        }
        $submitted=[];
        foreach ($input['items'] as $item) {
            if (!is_array($item)) throw new CheckoutProblem('invalid_cart', 'Review your cart and try again.', 400);
            $id=$item['product_id'] ?? null;
            $quantity=$item['quantity'] ?? null;
            if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,8}$/D',(string)$id)
                || (!is_int($quantity) && !is_string($quantity))
                || !preg_match('/^[1-9][0-9]{0,2}$/D',(string)$quantity)) {
                throw new CheckoutProblem('invalid_cart', 'Review your cart and try again.', 400);
            }
            $id=(int)$id;
            if (isset($submitted[$id])) throw new CheckoutProblem('invalid_cart', 'Review your cart and try again.', 400);
            $submitted[$id]=['quantity'=>(int)$quantity,'unit_price'=>$item['unit_price'] ?? null];
        }
        ksort($submitted,SORT_NUMERIC);
        if (array_map(static fn($item)=>$item['quantity'],$submitted)!==$cart) {
            throw new CheckoutProblem('shipping_changed', 'Your cart changed. Calculate shipping again.');
        }
        [$lines, $subtotal, $regularCents] = self::priceCart(
            $cart, static fn(int $id) => $products->getById($id, true), 'getProductEffectivePrice'
        );
        $orderItems=[];
        foreach ($lines as $line) {
            $unit = $line['unit_cents'];
            if ($unit !== ApplePayContext::catalogCents($submitted[$line['product_id']]['unit_price'])) {
                throw new CheckoutProblem('total_changed', 'An item price changed. Refresh your cart before paying.');
            }
            unset($line['unit_cents']);
            $orderItems[] = $line + ['unit_price'=>$unit / 100,'total_price'=>$unit * $line['quantity'] / 100];
        }
        if ($subtotal!==ApplePayContext::catalogCents($input['subtotal'] ?? null)
            || ApplePayContext::catalogCents($input['tax_amount'] ?? 0)!==0) {
            throw new CheckoutProblem('total_changed', 'Your checkout total changed. Review the cart before paying.');
        }
        $code=$input['discount_code'] ?? null;
        if ($code!==null && (!is_string($code) || strlen($code)>100)) {
            throw new CheckoutProblem('invalid_coupon', 'Remove the invalid coupon and try again.', 400);
        }
        $code=strtoupper(trim((string)$code));
        $discount=0;
        if ($code!=='') {
            require_once __DIR__.'/../models/Coupon.php';
            $coupon=new \FAS\Models\Coupon($products->getDb());
            $result=$coupon->validateCoupon($code,$subtotal/100,$regularCents);
            if (empty($result['valid'])) {
                throw new CheckoutProblem('invalid_coupon', 'Coupon eligibility changed. Reapply the coupon before paying.');
            }
            $discount=ApplePayContext::catalogCents($result['discount']);
        }
        if ($discount>$subtotal || $discount!==ApplePayContext::catalogCents($input['discount_amount'] ?? 0)) {
            throw new CheckoutProblem('total_changed', 'The discount changed. Reapply the coupon before paying.');
        }
        $total=$subtotal+$shippingCents-$discount;
        if ($total<1 || $total!==ApplePayContext::catalogCents($input['total_amount'] ?? null)) {
            throw new CheckoutProblem('total_changed', 'Your checkout total changed. Review the cart before paying.');
        }
        ApplePayContext::money($total);
        return ['items'=>$orderItems,'subtotal'=>$subtotal/100,'shipping_cost'=>$shippingCents/100,
            'tax_amount'=>0,'discount_code'=>$code!==''?$code:null,'discount_amount'=>$discount/100,
            'total_amount'=>$total/100];
    }
}
