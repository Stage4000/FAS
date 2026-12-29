<?php
// Disable error display in production to prevent HTML corruption
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Ensure proper content type (must be first)
header('Content-Type: text/html; charset=UTF-8');

// Load configuration for PayPal
$configFile = __DIR__ . '/src/config/config.php';
if (!file_exists($configFile)) {
    $configFile = __DIR__ . '/src/config/config.example.php';
}
$config = require $configFile;
$paypalClientId = $config['paypal']['client_id'] ?? '';
$paypalMode = $config['paypal']['mode'] ?? 'sandbox';
require_once __DIR__ . '/src/payments/GooglePayContext.php';
$googlePaySettings = \FAS\Payments\GooglePayContext::settings();
$googlePayAvailable = \FAS\Payments\GooglePayContext::allowed();
$googlePayUiAvailable = $googlePayAvailable || isset($_COOKIE[session_name()]);

require_once __DIR__ . '/src/payments/ApplePayContext.php';
$applePaySettings = \FAS\Payments\ApplePayContext::settings();
$applePayAvailable = \FAS\Payments\ApplePayContext::allowed($applePaySettings);
// Keep recovery controls available to existing sessions after the rollout switch is disabled.
$applePayUiAvailable = $applePayAvailable || isset($_COOKIE[session_name()]);
$applePayCsrf = ($applePayUiAvailable || $googlePayUiAvailable) ? \FAS\Payments\ApplePayContext::csrf() : '';
if (($applePaySettings['enabled'] ?? false) === true || $applePayUiAvailable || $googlePayUiAvailable) {
    header('Cache-Control: private, no-store');
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$pageTitle = 'Checkout';
$metaTitle = 'Checkout | Flip and Strip';
$metaDescription = 'Secure checkout for selected Flip and Strip parts.';
$canonicalUrl = 'https://flipandstrip.com/checkout';
$robotsMeta = 'noindex, follow';
require_once __DIR__ . '/includes/header.php';
?>

<div class="container my-5">
<h1 class="mb-4 fw-bold">Checkout</h1>
<p id="checkout-price-unavailable" class="alert alert-warning" role="alert" hidden>An item’s price is currently unavailable. <a href="/cart" class="alert-link">Review your cart</a> or return to the product to try again later. Your saved cart has not changed.</p>

<div id="checkout-guidance-card" class="checkout-guidance-card alert border shadow-sm mb-4">
<div class="d-flex gap-3">
<i class="fas fa-shield-alt text-danger fs-3 mt-1"></i>
<div>
<h2 class="h5 fw-bold mb-2">Before You Pay</h2>
<ul class="mb-0 ps-3">
<li>Enter your shipping address to calculate accurate delivery options.</li>
<li>Apply any coupon before payment; discounts update the final total.</li>
<li>Review the complete total before approving your chosen payment method.</li>
<li>Eligible orders are covered by a 30-day return policy.</li>
</ul>
<p class="small mb-0 mt-2"><a href="/contact#shipping-returns" class="alert-link">Shipping and return help</a></p>
</div>
</div>
</div>

<div class="row">
        <!-- Checkout Form -->
        <div id="checkout-form-column" class="col-lg-8">
            <form id="checkout-form" data-address-autofill>
                <!-- Customer Information -->
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <h4 class="mb-4"><i class="bi bi-person me-2"></i>Customer Information</h4>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="checkout-first_name" class="form-label">First Name *</label>
                                <input type="text" class="form-control" name="first_name" id="checkout-first_name" autocomplete="given-name" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="checkout-last_name" class="form-label">Last Name *</label>
                                <input type="text" class="form-control" name="last_name" id="checkout-last_name" autocomplete="family-name" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="checkout-email" class="form-label">Email *</label>
                                <input type="email" class="form-control" name="email" id="checkout-email" autocomplete="email" required>
                                <div class="form-check mt-3">
                                    <input type="checkbox" id="cart-reminder-optin" name="cart_reminder" class="form-check-input">
                                    <label for="cart-reminder-optin" class="form-check-label small">Email me one reminder if I leave this cart behind. No newsletter signup.</label>
                                </div>
                                <p id="cart-reminder-status" class="small mt-2 mb-0" role="status" aria-live="polite"></p>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="checkout-phone" class="form-label">Phone</label>
                                <input type="tel" class="form-control" name="phone" id="checkout-phone" autocomplete="tel">
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- Shipping Address -->
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <h4 class="mb-4"><i class="bi bi-truck me-2"></i>Shipping Address</h4>
                        <div class="mb-3">
                            <label for="checkout-address1" class="form-label">Address Line 1 *</label>
                            <input type="text" class="form-control" name="address1" id="checkout-address1" autocomplete="address-line1" required>
                        </div>
                        <div class="mb-3">
                            <label for="checkout-address2" class="form-label">Address Line 2</label>
                            <input type="text" class="form-control" name="address2" id="checkout-address2" autocomplete="address-line2">
                        </div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="checkout-city" class="form-label">City *</label>
                                <input type="text" class="form-control" name="city" id="checkout-city" autocomplete="address-level2" required>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label for="checkout-state" class="form-label">State *</label>
                                <select class="form-select" name="state" id="checkout-state" autocomplete="address-level1" required>
                                    <?php require __DIR__ . '/includes/us-state-options.php'; ?>
                                </select>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label for="checkout-zip" class="form-label">ZIP Code *</label>
                                <input type="text" class="form-control" name="zip" id="checkout-zip" autocomplete="postal-code" required>
                            </div>
                        </div>
                        <button type="button" class="btn btn-danger col-12" id="calculate-shipping-btn">
                            <i class="bi bi-calculator"></i> Calculate Shipping
                        </button>
                        <div id="saved-checkout-details" class="small mt-2" hidden>
                            Details saved on this browser.
                            <button type="button" class="btn btn-link btn-sm text-danger p-0 ms-1 align-baseline" id="forget-checkout-details">Forget saved details</button>
                        </div>
                    </div>
                </div>
                
                <!-- Shipping Options -->
                <div class="card border-0 shadow-sm mb-4" id="shipping-options-card" style="display: none;">
                    <div class="card-body p-4">
                        <h4 class="mb-4"><i class="bi bi-box-seam me-2"></i>Select Shipping Method</h4>
                        <div id="shipping-options-container">
                            <!-- Shipping options will be loaded here -->
                        </div>
                    </div>
                </div>
                
                <!-- Order Notes -->
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <h4 class="mb-4"><i class="bi bi-chat-left-text me-2"></i>Order Notes (Optional)</h4>
                        <textarea class="form-control" name="notes" rows="3" placeholder="Special instructions or notes about your order"></textarea>
                    </div>
                </div>
            </form>
        </div>
        
        <!-- Order Summary -->
        <div id="checkout-payment-column" class="col-lg-4">
            <div id="checkout-summary-card" class="card border-0 shadow-sm sticky-top" style="top: 100px; z-index: 100;">
                <div class="card-body p-4">
                    <div id="checkout-summary-regular">
                    <h4 class="mb-4">Order Summary</h4>
                    
                    <!-- Cart Items -->
                    <p id="checkout-price-updated" class="alert alert-info small" role="status" hidden>One or more item prices changed. This checkout shows the current prices. Review the updated total before paying.</p>
                    <div id="checkout-items" class="mb-4">
                        <!-- Items will be loaded here -->
                    </div>
                    
                    <hr>
                    
                    <!-- Coupon Code Section -->
                    <div class="mb-3">
                        <label class="form-label small">Have a coupon code?</label>
                        <div class="input-group">
                            <input type="text" class="form-control" id="coupon-code" placeholder="Enter code" style="text-transform: uppercase;">
                            <button class="btn btn-outline-danger" type="button" id="apply-coupon-btn" onclick="applyCoupon()">
                                Apply
                            </button>
                        </div>
                        <div id="coupon-message" class="small mt-1"></div>
                    </div>
                    
                    <hr>
                    
                    <div class="d-flex justify-content-between mb-2">
                        <span>Subtotal:</span>
                        <span id="checkout-subtotal">$0.00</span>
                    </div>
                    <div class="d-none justify-content-between mb-2" id="discount-row">
                        <span>
                            Discount (<span id="discount-code"></span>)
                            <button type="button" class="btn btn-sm btn-link text-danger p-0 ms-1" onclick="removeCoupon()" style="font-size: 0.8rem;">Remove</button>
                        </span>
                        <span class="text-success" id="checkout-discount">-$0.00</span>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span>Shipping:</span>
                        <span id="checkout-shipping" class="text-muted">Calculated</span>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span>Tax:</span>
                        <span id="checkout-tax">$0.00</span>
                    </div>
                    <hr>
                        <div class="d-flex justify-content-between mb-4">
                            <strong class="fs-5">Total:</strong>
                            <strong id="checkout-total" class="text-danger fs-4">$0.00</strong>
                        </div>

                        <div class="checkout-summary-note alert border small mb-3">
                            Shipping, discounts, and item totals update here before the payment window opens. Review this total before approving payment.
                        </div>
                    </div>
                    <div id="checkout-pending-summary" hidden style="display:none">
                        <h4 class="h5 mb-3">Payment awaiting confirmation</h4>
                        <p>Your cart is saved. Confirm the earlier payment using the PayPal reference below before starting another checkout.</p>
                    </div>

                    <!-- One payment section; keep provider-rendered controls intact. -->
                    <section class="checkout-payment-options" aria-labelledby="checkout-payment-title">
                        <h5 id="checkout-payment-title" class="h6 fw-bold mb-3">Choose how to pay</h5>
                        <div id="paypal-instructions" class="alert alert-info mb-3 text-center" role="alert">
                            <i class="fas fa-info-circle me-2" aria-hidden="true"></i>
                            <strong>Complete your details and choose a shipping method to unlock payment options.</strong>
                            <span class="d-block mt-1">Use a two-letter state and ZIP code when calculating shipping.</span>
                        </div>
                        <div id="paypal-retry-guidance" class="alert alert-warning mb-3" tabindex="-1" hidden>
                            <strong>PayPal could not finish this attempt.</strong>
                            <p class="mb-2">If you already approved a payment, check PayPal before trying again. Otherwise, choose another payment option below. If you opened this store in Facebook or another app, open it in your browser and try again.</p>
                            <a id="paypal-retry-card-link" href="#checkout-paypal-card" class="alert-link" hidden>Go to Debit or Credit Card</a>
                        </div>
                        <div id="order-recovery" class="alert alert-warning" hidden>
                            <p data-recovery-message role="status" aria-live="polite"></p>
                            <button type="button" class="btn btn-outline-dark">Retry order confirmation</button>
                        </div>
                        <?php if ($applePayUiAvailable): ?>
                        <div id="applepay-payment" class="checkout-wallet-option" hidden>
                            <!-- Notices stay above the buttons, not between payment choices. -->
                            <p data-applepay-message class="small mt-0 mb-3" role="status" aria-live="polite" hidden></p>
                            <button type="button" class="btn btn-outline-secondary btn-sm mb-2" data-applepay-check hidden>Check payment status</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm mb-2" data-applepay-stop hidden>Cancel this payment attempt</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm mb-2" data-applepay-finish hidden>Finish this same payment</button>
                            <div data-applepay-button class="checkout-wallet-button"></div>
                        </div>
                        <?php endif; ?>
                        <?php if ($googlePayUiAvailable): ?>
                        <div id="googlepay-payment" class="checkout-wallet-option" hidden>
                            <p data-googlepay-message class="small mb-3" role="status" aria-live="polite" hidden></p>
                            <button type="button" class="btn btn-outline-secondary btn-sm mb-2" data-googlepay-check hidden>Check payment status</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm mb-2" data-googlepay-stop hidden>Cancel this payment attempt</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm mb-2" data-googlepay-finish hidden>Finish this same payment</button>
                            <div data-googlepay-button class="checkout-wallet-button"></div>
                        </div>
                        <?php endif; ?>
                        <div id="paypal-button-container"></div>
                    </section>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Load one PayPal SDK instance for all available payment methods. -->
<?php if (!empty($paypalClientId) && strpos($paypalClientId, 'YOUR_') !== 0): ?>
<script src="https://www.paypal.com/sdk/js?client-id=<?php echo htmlspecialchars(rawurlencode($paypalClientId), ENT_QUOTES, 'UTF-8'); ?>&amp;currency=USD&amp;components=buttons,funding-eligibility<?php echo $applePayAvailable ? ',applepay' : ''; ?><?php echo $googlePayAvailable ? ',googlepay' : ''; ?>"></script>
<?php if ($applePayAvailable): ?>
<script src="https://applepay.cdn-apple.com/jsapi/1.latest/apple-pay-sdk.js"></script>
<?php endif; ?>
<?php endif; ?>

<script src="/public/js/order-recovery.js?v=<?php echo (int)filemtime(__DIR__.'/public/js/order-recovery.js'); ?>"></script>
<script type="text/javascript">
let selectedShippingRate = null;
let applePayShippingQuoteId = null;
let applePayShippingQuoteSnapshot = null;
// Only the current, non-invalidated calculation may publish a result or reset its button.
let shippingCalculationGeneration = 0;
let appliedCoupon = null; // Store applied coupon data
let couponValidationGeneration = 0;
let couponValidationPending = false;
let pendingOrderResult = null; // Store DB order result for PayPal completion
const buyNowStorageKey = 'flipandstrip_buy_now';
const buyNowMaxAgeMs = 2 * 60 * 60 * 1000;
const checkoutDetailsStorageKey = 'fas_checkout_details_v1';
const checkoutDetailsForgottenKey = 'fas_checkout_details_forgotten';
const checkoutCustomerFields = ['first_name', 'last_name', 'email', 'phone'];
const checkoutShippingFields = ['address1', 'address2', 'city', 'state', 'zip'];
let submittedShippingDetails = null;
const checkoutUrlParams = new URLSearchParams(window.location.search);
// The site changes this attribute for both the toggle and system preference.
new MutationObserver(() => document.dispatchEvent(new Event('fas:checkout-theme-change')))
    .observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
let buyNowCheckoutItem = null;
let buyNowShippingEstimate = null;

function escapeHtml(value) {
    const div = document.createElement('div');
    div.textContent = value || '';
    return div.innerHTML;
}

function safeJsonParse(value) {
    try {
        return value ? JSON.parse(value) : null;
    } catch (error) {
        return null;
    }
}

function showSavedCheckoutDetails(show) {
    const notice = document.getElementById('saved-checkout-details');
    if (notice) notice.hidden = !show;
}

function restoreCheckoutDetails() {
    const form = document.getElementById('checkout-form');
    if (!form) return;

    let saved = null;
    try {
        saved = safeJsonParse(localStorage.getItem(checkoutDetailsStorageKey));
    } catch (error) {
        return;
    }
    if (!saved || saved.version !== 1 || !saved.fields || typeof saved.fields !== 'object') return;

    const fieldsToRestore = buyNowShippingEstimate?.address
        ? checkoutCustomerFields
        : [...checkoutCustomerFields, ...checkoutShippingFields];
    fieldsToRestore.forEach(name => {
        const field = form.elements[name];
        const value = saved.fields[name];
        if (field && !field.value.trim() && typeof value === 'string') {
            if (name === 'state') {
                const state = value.trim().toUpperCase();
                const option = Array.from(field.options || []).find(item =>
                    item.value === state || item.textContent.trim().toUpperCase() === state);
                if (option) field.value = option.value;
            } else {
                field.value = value.slice(0, 255);
            }
        }
    });
    showSavedCheckoutDetails(true);
}

function saveCheckoutDetails() {
    if (!submittedShippingDetails) return;
    const form = document.getElementById('checkout-form');
    if (!form) return;

    const fields = { ...submittedShippingDetails };
    checkoutCustomerFields.forEach(name => {
        fields[name] = form.elements[name].value.trim().slice(0, 255);
    });
    try {
        localStorage.setItem(checkoutDetailsStorageKey, JSON.stringify({ version: 1, fields }));
        localStorage.removeItem(checkoutDetailsForgottenKey);
        showSavedCheckoutDetails(true);
    } catch (error) {
        // Checkout must work when browser storage is disabled.
    }
}

function forgetCheckoutDetails() {
    submittedShippingDetails = null;
    try {
        localStorage.removeItem(checkoutDetailsStorageKey);
        localStorage.removeItem('fas_shipping_address');
        localStorage.setItem(checkoutDetailsForgottenKey, '1');
    } catch (error) {
        // Clearing the current form still works when storage is unavailable.
    }

    const form = document.getElementById('checkout-form');
    [...checkoutCustomerFields, ...checkoutShippingFields].forEach(name => {
        form.elements[name].value = '';
    });
    showSavedCheckoutDetails(false);
    invalidateShippingSelection();
    form.elements.first_name.focus();
}

function normalizeCheckoutItem(item) {
    if (!item || typeof item !== 'object') {
        return null;
    }

    const productId = String(item.id || item.product_id || '').trim();
    const name = String(item.name || item.product_name || '').trim();
    const price = Number(item.price || item.product_price || 0);
    const quantity = Math.max(1, parseInt(item.quantity || 1, 10) || 1);

    if (!productId || !name || !Number.isFinite(price) || price < 0) {
        return null;
    }

    return {
        id: productId,
        name,
        price,
        quantity,
        image: item.image || '',
        image_alt: item.image_alt || name,
        sku: item.sku || item.product_sku || '',
        category: item.category || '',
        manufacturer: item.manufacturer || '',
        source: item.source || '',
        weight: Number(item.weight || 1.0),
        length: Number(item.length || 10.0),
        width: Number(item.width || 10.0),
        height: Number(item.height || 10.0),
        free_shipping: item.free_shipping === true || item.free_shipping === '1',
        stock: parseInt(item.stock || 999, 10) || 999
    };
}

function clearBuyNowCheckout() {
buyNowCheckoutItem = null;
buyNowShippingEstimate = null;
try {
localStorage.removeItem(buyNowStorageKey);
} catch (error) {}
}

function loadBuyNowCheckoutItem() {
    if (!checkoutUrlParams.has('buy_now')) {
        return null;
    }

    let payload = null;
    try {
        payload = safeJsonParse(localStorage.getItem(buyNowStorageKey));
    } catch (error) {
        return null;
    }

    if (!payload || !payload.item) {
        return null;
    }

    const createdAt = Number(payload.created_at || 0);
    const expiresAt = Number(payload.expires_at || 0);
    if ((expiresAt && Date.now() > expiresAt) || (!expiresAt && createdAt && Date.now() - createdAt > buyNowMaxAgeMs)) {
        clearBuyNowCheckout();
        return null;
    }

    buyNowShippingEstimate = payload.shipping_estimate || null;
    return normalizeCheckoutItem(payload.item);
}

function getCheckoutItems() {
    if (buyNowCheckoutItem) {
        return [buyNowCheckoutItem];
    }

    return window.cart && Array.isArray(window.cart.cart) ? window.cart.cart : [];
}

function getCheckoutSubtotal() {
    return getCheckoutItems().reduce((total, item) => {
        return total + (Number(item.price || 0) * Math.max(1, Number(item.quantity || 1)));
    }, 0);
}

function getCheckoutMode() {
    return buyNowCheckoutItem ? 'buy_now' : 'cart';
}

function getEmptyCheckoutRedirect() {
    return checkoutUrlParams.has('buy_now') ? '/products' : '/cart';
}

function getCheckoutSummary(extra = {}) {
    const items = getCheckoutItems();
    const summary = items.reduce((totals, item) => {
        const quantity = Math.max(1, Number(item.quantity || 1));
        totals.cart_unique_items += 1;
        totals.cart_items_count += quantity;
        totals.cart_value += Number(item.price || 0) * quantity;
        return totals;
    }, {
        cart_unique_items: 0,
        cart_items_count: 0,
        cart_value: 0
    });

return Object.assign(summary, {
checkout_mode: getCheckoutMode(),
is_buy_now: !!buyNowCheckoutItem
}, extra);
}

function applyBuyNowShippingEstimate() {
if (!buyNowShippingEstimate || !buyNowShippingEstimate.address) {
return;
}

const form = document.getElementById('checkout-form');
if (!form) {
return;
}

const address = buyNowShippingEstimate.address;
const fieldMap = {
address1: address.address1 && address.address1 !== 'Shipping estimate' ? address.address1 : '',
city: address.city || '',
state: address.state || '',
zip: address.zip || ''
};

Object.keys(fieldMap).forEach(name => {
const field = form.elements[name];
if (field && !field.value && fieldMap[name]) {
field.value = fieldMap[name];
field.dispatchEvent(new Event('input', { bubbles: true }));
field.dispatchEvent(new Event('change', { bubbles: true }));
}
});

const shippingButton = document.getElementById('calculate-shipping-btn');
if (shippingButton && !document.getElementById('buy-now-estimate-prefill-note')) {
const note = document.createElement('div');
note.id = 'buy-now-estimate-prefill-note';
note.className = 'alert alert-light border small mt-3 mb-0 checkout-estimate-prefill-note';
note.innerHTML = '<i class="fas fa-location-dot text-danger me-2"></i>Destination copied from the product-page estimate. Recalculate shipping here to confirm the final checkout rate before PayPal.';
shippingButton.insertAdjacentElement('afterend', note);
}

trackCheckoutEvent('shipping_estimate_prefilled', {
source: 'product_page',
destination_state: address.state || '',
destination_zip_prefix: address.zip ? String(address.zip).slice(0, 3) : '',
estimate_age_seconds: buyNowShippingEstimate.created_at ? Math.round((Date.now() - Number(buyNowShippingEstimate.created_at)) / 1000) : null
});
}

function clearCheckoutSourceAfterOrder() {
    if (buyNowCheckoutItem) {
        clearBuyNowCheckout();
        return;
    }

    if (window.cart && typeof window.cart.clearCart === 'function') {
        window.cart.clearCart();
    }
}

function trackCheckoutEvent(eventType, data = {}) {
    if (window.fasAnalytics && typeof window.fasAnalytics.track === 'function') {
        const payload = Object.assign({}, data);
        if (!payload.checkout_step) {
            payload.checkout_step = eventType;
        }
        if (payload.provider && !payload.payment_provider) {
            payload.payment_provider = payload.provider;
        }
        window.fasAnalytics.track(eventType, payload, { immediate: true });
    }
}

// Best-effort checkout diagnostics: fixed labels and numeric metadata only.
const checkoutTrace = Math.random().toString(36).slice(2) + Date.now().toString(36);
let checkoutTraceSequence = 0;
let checkoutTraceProgress = 0;
let checkoutApiSequence = 0;
let checkoutPaymentAttempt = 0;
let checkoutPaymentMethod = 'unknown';
const checkoutMethods = ['paypal', 'card', 'paylater', 'venmo', 'credit', 'apple_pay', 'google_pay', 'unknown'];
const checkoutIssues = ['invalid_form', 'missing_quote', 'recovery_pending', 'wallet_busy',
    'transport', 'invalid_response', 'rejected', 'rate_limited', 'unavailable', 'timeout',
    'invalid_shipping', 'shipping_changed', 'invalid_cart', 'invalid_coupon', 'total_changed',
    'INSTRUMENT_DECLINED', 'PAYER_ACTION_REQUIRED', 'TRANSACTION_REFUSED', 'CANCELED', 'DEVELOPER_ERROR'];
const checkoutStages = ['shipping_started', 'shipping_blocked', 'shipping_ready', 'shipping_failed', 'shipping_superseded',
    'sdk_unavailable', 'button_render_failed', 'payment_selected', 'payment_blocked', 'store_order_started',
    'store_order_created', 'store_order_failed', 'provider_order_started', 'provider_order_created',
    'provider_order_failed', 'provider_button_failed', 'payment_approved', 'capture_started', 'capture_returned',
    'capture_failed', 'finalization_started', 'finalization_completed', 'finalization_failed', 'payment_cancelled',
    'wallet_open_requested', 'wallet_open_failed', 'wallet_merchant_validated', 'wallet_merchant_failed',
    'wallet_authorized', 'wallet_request_returned', 'wallet_request_failed', 'wallet_confirm_started',
    'wallet_confirmed', 'wallet_confirm_failed', 'wallet_sheet_closed'];
const checkoutFailures = new Set(['shipping_failed', 'sdk_unavailable', 'button_render_failed',
    'store_order_failed', 'provider_order_failed', 'provider_button_failed', 'capture_failed',
    'finalization_failed', 'wallet_open_failed', 'wallet_merchant_failed', 'wallet_request_failed', 'wallet_confirm_failed']);
function checkoutProviderIssue(error) {
    // Never send provider message, response body, stack, or order/token identifiers.
    return [error?.details?.[0]?.issue, error?.issue, error?.statusCode, error?.code, error?.name]
        .find(value => checkoutIssues.includes(value)) || null;
}
function checkoutRequestTrace() {
    const request = ++checkoutApiSequence;
    return { request, header: checkoutTrace + '.' + request };
}
function checkoutDiagnostic(stage, method, fields = {}) {
    try {
        if (!checkoutStages.includes(stage) || checkoutTraceSequence >= 24) return;
        if (!checkoutFailures.has(stage) && checkoutTraceProgress++ >= 16) return;
        const sequence = ++checkoutTraceSequence;
        const { status, issue, order, action, started, request, debug } = fields;
        const orderId = /^\d{1,12}$/.test(String(order ?? '')) ? String(order) : undefined;
        const details = {
            trace_id: checkoutTrace,
            sequence,
            attempt: checkoutPaymentAttempt,
            stage,
            method: checkoutMethods.includes(method) ? method : 'unknown',
            shipping_ready: Boolean(selectedShippingRate && applePayShippingQuoteId)
        };
        if (checkoutIssues.includes(issue)) details.issue = issue;
        if (Number.isInteger(request) && request > 0 && request < 10000) details.request = request;
        if (typeof debug === 'string' && /^[a-f0-9]{12,20}$/i.test(debug)) details.paypal_debug_id = debug;
        if (Number.isInteger(status) && status >= 100 && status <= 599) details.http_status = status;
        if (['create', 'capture', 'status', 'abandon'].includes(action)) details.action = action;
        if (Number.isFinite(started)) details.elapsed_ms = Math.max(0, Math.min(120000, Math.round(Date.now() - started)));
        // A separate checkout area keeps diagnostics searchable without raw SDK errors.
        void fetch('/api/log-client-error.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, keepalive: true,
            body: JSON.stringify({
                area: 'checkout', severity: checkoutFailures.has(stage) ? 'warning' : 'info',
                source: 'checkout-diagnostics-v1', message: 'Checkout diagnostic: ' + stage,
                page: 'checkout', url: window.location.origin + window.location.pathname,
                order_id: orderId, context: details
            })
        }).catch(() => {});
    } catch (_) { /* Diagnostics cannot affect checkout. */ }
}
function selectCheckoutMethod(method) {
    checkoutPaymentAttempt += 1;
    checkoutPaymentMethod = method;
    checkoutDiagnostic('payment_selected', method);
}

// Function to check if form is ready for payment
function isFormReadyForPayment() {
    const form = document.getElementById('checkout-form');
    if (!form) return false;
    
    // Check required fields
    const requiredFields = form.querySelectorAll('[required]');
    for (let field of requiredFields) {
        if (!field.value) {
            return false;
        }
    }
    
    // Check if shipping is selected
    if (!selectedShippingRate || !applePayShippingQuoteId) {
        return false;
    }
    
    return true;
}

// Function to update payment button state
function updatePaymentButtonState() {
    const container = document.getElementById('paypal-button-container');
    const instructions = document.getElementById('paypal-instructions');
    const isReady = isFormReadyForPayment() && !window.FASOrderRecovery?.pending()
        && !window.FASGooglePay?.busy() && !window.FASApplePay?.busy?.();
    
    if (container) {
        container.style.opacity = isReady ? '1' : '0.5';
        container.style.pointerEvents = isReady ? 'auto' : 'none';
    }
    
    // Show instructions when form is not ready, hide when ready
    if (instructions) {
        instructions.style.display = isReady ? 'none' : 'block';
    }
    window.FASApplePay?.refresh();
    window.FASGooglePay?.refresh();
    window.FASPayPalTheme?.refresh();
}

/**
 * Validate cart items to ensure all products still exist
 */
async function validateCartItems() {
    const items = getCheckoutItems();
    if (items.length === 0) return true;

    const invalidItems = [];
    const prices = new Map();

    // Check public catalog availability and current prices before enabling payment.
    for (const item of items) {
        try {
            const response = await fetch(`/api/product-check.php?id=${encodeURIComponent(item.id)}`);
            const data = await response.json();
            if (!response.ok || typeof data.exists !== 'boolean' || typeof data.active !== 'boolean') {
                alert(data.error || 'Item availability could not be checked. Please try again shortly.');
                return false;
            }

            if (!data.exists || !data.active || data.purchasable === false) {
                invalidItems.push(item);
            } else {
                if (data.price_available === false) {
                    document.getElementById('checkout-price-unavailable').hidden = false;
                    return false;
                }
                if (!Number.isSafeInteger(data.unit_price_cents) || data.unit_price_cents < 0) {
                    alert('The current item price could not be checked. Reload checkout before paying.');
                    return false;
                }
                prices.set(item, data.unit_price_cents / 100);
            }
        } catch (error) {
            console.error('Error validating product:', item.id, error);
            alert('Item availability could not be checked. Please try again shortly.');
            return false;
        }
    }

    if (invalidItems.length > 0) {
        const wasBuyNowCheckout = !!buyNowCheckoutItem;
        let message = wasBuyNowCheckout
            ? 'This item is no longer available and cannot be purchased right now:\n'
            : 'Some items are no longer available and have been removed from your cart:\n';

        invalidItems.forEach(item => {
            message += `- ${item.name}\n`;
            if (!wasBuyNowCheckout && window.cart && typeof window.cart.removeItem === 'function') {
                window.cart.removeItem(item.id);
            }
        });

        if (wasBuyNowCheckout) {
            clearBuyNowCheckout();
        }

        alert(message);

        if (getCheckoutItems().length === 0) {
            window.location.href = wasBuyNowCheckout ? '/products' : getEmptyCheckoutRedirect();
            return false;
        }

        displayCheckoutItems();
    }

    let pricesChanged = false;
    for (const item of getCheckoutItems()) {
        if (!prices.has(item)) continue;
        const currentPrice = prices.get(item);
        if (item.price !== currentPrice) {
            item.price = currentPrice;
            pricesChanged = true;
        }
    }
    if (pricesChanged) {
        const notice = document.getElementById('checkout-price-updated');
        if (notice) notice.hidden = false;
    }
    return true;
}

document.addEventListener('DOMContentLoaded', async function() {
    buyNowCheckoutItem = loadBuyNowCheckoutItem();
    applyBuyNowShippingEstimate();
    restoreCheckoutDetails();
    document.getElementById('forget-checkout-details').addEventListener('click', forgetCheckoutDetails);

    if (window.FASOrderRecovery?.pending()) {
        window.FASOrderRecovery.render();
        return;
    }
    if (window.FASGooglePay?.pending()) {
        window.FASGooglePayResumeCheckout = () => window.location.reload();
        document.dispatchEvent(new Event('fas:checkout-ready'));
        return;
    }

    // Validate cart items before proceeding
    const checkoutItemsAreValid = await validateCartItems();
    if (!checkoutItemsAreValid) {
        return;
    }

    displayCheckoutItems();
    trackCheckoutEvent('checkout_started', getCheckoutSummary());

    // Calculate shipping button
    document.getElementById('calculate-shipping-btn').addEventListener('click', calculateShipping);
    
    // Setup PayPal button
    setupPayPalButton();
    
    // Monitor form fields for changes to enable/disable payment button
    const form = document.getElementById('checkout-form');
    if (form) {
        const onCheckoutChange = (event) => {
            if (['address1', 'address2', 'city', 'state', 'zip'].includes(event.target.name)) {
                invalidateShippingSelection();
            }
            if (checkoutCustomerFields.includes(event.target.name)) {
                saveCheckoutDetails();
            }
            updatePaymentButtonState();
        };
        form.addEventListener('input', onCheckoutChange);
        form.addEventListener('change', onCheckoutChange);
    }
    
    // Initial state
    updatePaymentButtonState();
    document.dispatchEvent(new Event('fas:checkout-ready'));
});

/**
 * Setup PayPal Button with full integration
 */
function setupPayPalButton() {
    const container = document.getElementById('paypal-button-container');
    
    // Payments cannot be started without the provider button.
    if (typeof paypal === 'undefined') {
        checkoutDiagnostic('sdk_unavailable', 'paypal');
        container.innerHTML = `
            <div class="alert alert-warning mb-0" role="alert">
                Payment is temporarily unavailable. Please try again later or contact us for help.
            </div>
        `;
        return;
    }
    
    let paymentInProgress = false;
    let renderedTheme = null;
    const handledOrderStartError = 'Checkout already explained why the order could not start';
    const themeColor = () => document.documentElement.getAttribute('data-theme') === 'dark' ? 'black' : 'white';
    const finishPayment = () => {
        paymentInProgress = false;
        // Let the PayPal callback finish before replacing its frame.
        setTimeout(renderButtons, 0);
    };
    // Share the same payment handlers across eligible provider-rendered buttons.
    const buttonOptions = {
        style: {
            layout: 'vertical',
            color: themeColor(),
            shape: 'rect',
            label: 'pay',
            height: 48,
            borderRadius: 12
        },

        onClick: function() {
            paymentInProgress = true;
            const guidance = document.getElementById('paypal-retry-guidance');
            if (guidance) guidance.hidden = true;
        },
        
        // Create order on PayPal
        createOrder: async function(data, actions) {
            if (window.FASGooglePay?.busy() || window.FASApplePay?.busy?.()) {
                checkoutDiagnostic('payment_blocked', checkoutPaymentMethod, { issue: 'wallet_busy' });
                throw new Error('Resolve the current wallet payment before starting another payment.');
            }
            // Validate form
            const form = document.getElementById('checkout-form');
            if (!form.checkValidity()) {
                checkoutDiagnostic('payment_blocked', checkoutPaymentMethod, { issue: 'invalid_form' });
                form.reportValidity();
                throw new Error('Please fill in all required fields');
            }
            
            // Validate shipping
            if (!selectedShippingRate) {
                checkoutDiagnostic('payment_blocked', checkoutPaymentMethod, { issue: 'missing_quote' });
                alert('Enter your shipping address, calculate rates, and choose a shipping method before opening PayPal.');
                throw new Error('Shipping not selected');
            }
            
            // Create order in our database first
            const orderResult = await createOrder();
            if (!orderResult) {
                throw new Error(handledOrderStartError);
            }
            pendingOrderResult = orderResult;
            
            // Calculate amounts
            const cart = getCheckoutItems();
            const subtotal = getCheckoutSubtotal();
            const tax = 0; // Tax removed - will be implemented based on customer location in future
            const shipping = selectedShippingRate.cost;
            const discount = appliedCoupon ? appliedCoupon.discount_amount : 0;
            const total = subtotal - discount + tax + shipping;
            
            // Create PayPal order
            const orderBreakdown = {
                item_total: {
                    currency_code: 'USD',
                    value: subtotal.toFixed(2)
                },
                shipping: {
                    currency_code: 'USD',
                    value: shipping.toFixed(2)
                },
                tax_total: {
                    currency_code: 'USD',
                    value: tax.toFixed(2)
                }
            };
            
            // Only add discount if it exists
            if (discount > 0) {
                orderBreakdown.discount = {
                    currency_code: 'USD',
                    value: discount.toFixed(2)
                };
            }
            
            const started = Date.now();
            const diagnostic = { order: orderResult.order_id, started };
            checkoutDiagnostic('provider_order_started', checkoutPaymentMethod, diagnostic);
            try {
            const providerOrder = await actions.order.create({
                purchase_units: [{
                    invoice_id: orderResult.order_number,
                    custom_id: 'FAS-CHECKOUT-' + orderResult.order_id,
                    amount: {
                        currency_code: 'USD',
                        value: total.toFixed(2),
                        breakdown: orderBreakdown
                    },
                    items: cart.map(item => ({
                        name: item.name,
                        description: item.sku || '',
                        unit_amount: {
                            currency_code: 'USD',
                            value: item.price.toFixed(2)
                        },
                        quantity: item.quantity.toString()
                    })),
                    shipping: {
                        name: {
                            full_name: form.first_name.value + ' ' + form.last_name.value
                        },
                        address: {
                            address_line_1: form.address1.value,
                            address_line_2: form.address2.value || '',
                            admin_area_2: form.city.value,
                            admin_area_1: form.state.value,
                            postal_code: form.zip.value,
                            country_code: 'US' // Hardcoded for US-only shipping
                        }
                    }
                }],
                application_context: {
                    shipping_preference: 'SET_PROVIDED_ADDRESS'
                }
            });
            checkoutDiagnostic('provider_order_created', checkoutPaymentMethod, diagnostic);
            return providerOrder;
            } catch (error) {
                checkoutDiagnostic('provider_order_failed', checkoutPaymentMethod, { ...diagnostic, issue: checkoutProviderIssue(error), debug: error?.debug_id ?? error?.debugId });
                throw error;
            }
        },

        // Handle payment approval
        onApprove: async function(data, actions) {
            checkoutDiagnostic('payment_approved', checkoutPaymentMethod, { order: pendingOrderResult?.order_id });
            if (!pendingOrderResult || !pendingOrderResult.order_id) {
                finishPayment();
                alert('Your order reference could not be recovered. Contact support with PayPal reference ' + data.orderID + ' before making another payment.');
                return;
            }
            // Retain the reference if capture succeeds but its browser response is lost.
            window.FASOrderRecovery.begin(data.orderID, '', pendingOrderResult.order_id);
            const started = Date.now();
            const order = pendingOrderResult.order_id;
            checkoutDiagnostic('capture_started', checkoutPaymentMethod, { order });
            try {
                const orderData = await actions.order.capture();
                checkoutDiagnostic('capture_returned', checkoutPaymentMethod, { order, started });
                const captureId = orderData?.purchase_units?.[0]?.payments?.captures?.[0]?.id || '';
                await completeOrder(data.orderID, captureId, pendingOrderResult.order_id);
            } catch (error) {
                checkoutDiagnostic('capture_failed', checkoutPaymentMethod, { order, started, issue: checkoutProviderIssue(error), debug: error?.debug_id ?? error?.debugId });
                window.FASOrderRecovery.render();
                alert('Your payment needs confirmation. Retry this same order or contact support with your PayPal reference. Do not pay again.');
            } finally {
                finishPayment();
            }
        },
        
        // Handle errors
        onError: function(err) {
            finishPayment();
            if (err?.message === handledOrderStartError) {
                if (window.FASOrderRecovery.pending()) window.FASOrderRecovery.render();
                return;
            }
            const issue = checkoutProviderIssue(err);
            checkoutDiagnostic('provider_button_failed', checkoutPaymentMethod, { order: pendingOrderResult?.order_id, issue, debug: err?.debug_id ?? err?.debugId });
            trackCheckoutEvent('payment_error', { provider: checkoutPaymentMethod, reason: issue || 'provider_callback' });
            if (window.FASOrderRecovery.pending()) {
                window.FASOrderRecovery.render();
                alert('This payment needs confirmation. Retry this same order or contact support with your PayPal reference. Do not pay again.');
            } else {
                const guidance = document.getElementById('paypal-retry-guidance');
                const cardLink = document.getElementById('paypal-retry-card-link');
                const cardHost = document.getElementById('checkout-paypal-card');
                if (cardLink) cardLink.hidden = !cardHost?.querySelector('iframe');
                if (guidance) {
                    guidance.hidden = false;
                    guidance.focus();
                } else {
                    alert('PayPal could not complete the payment. Please review your details, try again, or contact support.');
                }
            }
        },

        // Handle cancellation
        onCancel: function(data) {
            finishPayment();
            if (window.FASOrderRecovery.pending()) {
                window.FASOrderRecovery.render();
                return;
            }
            checkoutDiagnostic('payment_cancelled', checkoutPaymentMethod, { order: pendingOrderResult?.order_id });
            trackCheckoutEvent('payment_cancelled', {
                provider: 'paypal',
                paypal_order_id: data && data.orderID ? data.orderID : ''
            });
            alert('Payment was cancelled. Your cart items are still saved so you can adjust shipping or continue shopping.');
        }
    };
    // Separate hosts let each payment choice share the site's outline without
    // modifying PayPal's protected frame or its branding below the card button.
    function renderButtons() {
        const theme = themeColor();
        if (paymentInProgress || renderedTheme === theme || window.FASOrderRecovery?.pending()) return;
        renderedTheme = theme;
        container.replaceChildren();
        paypal.getFundingSources().forEach(function (fundingSource) {
            const button = paypal.Buttons({ ...buttonOptions, style: { ...buttonOptions.style, color: theme }, fundingSource,
                onClick: function(data, actions) {
                    selectCheckoutMethod(fundingSource);
                    return buttonOptions.onClick(data, actions);
                }
            });
            if (!button.isEligible()) return;
            const host = document.createElement('div');
            host.className = 'checkout-paypal-option';
            if (fundingSource === 'card') {
                host.id = 'checkout-paypal-card';
                host.tabIndex = -1;
            }
            container.appendChild(host);
            button.render(host).catch(function (error) {
                host.remove();
                checkoutDiagnostic('button_render_failed', fundingSource, { issue: checkoutProviderIssue(error) });
            });
        });
    }
    document.addEventListener('fas:checkout-theme-change', renderButtons);
    window.FASPayPalTheme = { refresh: renderButtons };
    renderButtons();
}

async function calculateShipping() {
    const form = document.getElementById('checkout-form');
    const address = {
        address1: form.address1.value,
        address2: form.address2.value,
        city: form.city.value,
        state: form.state.value,
        zip: form.zip.value,
        country: 'US' // Hardcoded for US-only shipping
    };
    
    // Validate address fields
    if (!address.address1 || !address.city || !address.state || !address.zip) {
        checkoutDiagnostic('shipping_blocked', 'unknown', { issue: 'invalid_form' });
        trackCheckoutEvent('shipping_calculation_invalid', {
            missing_required_address_fields: true
        });
        alert('Please enter the required shipping address fields so rates can be calculated.');
        return;
    }
    
    const cart = getCheckoutItems();
        const items = cart.map(item => ({
            id: item.id,
            product_id: item.id,
            name: item.name,
            sku: item.sku,
            price: item.price,
            quantity: item.quantity,
            weight: item.weight || 1.0, // Use product weight from cart, fallback to 1.0 lb
            length: item.length || 10.0,
            width: item.width || 10.0,
            height: item.height || 10.0,
            free_shipping: item.free_shipping === true
        }));

    trackCheckoutEvent('shipping_calculation_started', {
        destination_state: address.state,
        destination_country: address.country,
        cart_items_count: items.reduce((total, item) => total + Number(item.quantity || 0), 0)
    });

    invalidateShippingSelection();
    const btn = document.getElementById('calculate-shipping-btn');
    const generation = shippingCalculationGeneration;
    const started = Date.now();
    const { request, header } = checkoutRequestTrace();
    let status;
    let issue = 'transport';
    checkoutDiagnostic('shipping_started', 'unknown', { request });
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Calculating...';
    
    try {
        const response = await fetch('/api/shipping-rates.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json', 'X-FAS-Checkout-Trace': header
            },
            body: JSON.stringify({ items, address })
        });
        
        status = response.status;
        issue = 'invalid_response';
        const data = await response.json();
        if (generation !== shippingCalculationGeneration) {
            checkoutDiagnostic('shipping_superseded', 'unknown', { request, status, started });
            return;
        }
        
    if (data.success && data.rates) {
                applePayShippingQuoteId = data.shipping_quote || data.applepay_shipping_quote || null;
                applePayShippingQuoteSnapshot = { address, items };
                displayShippingOptions(data.rates, data.free_shipping || null);
                if (Array.isArray(data.rates) && data.rates.length > 0) {
                    submittedShippingDetails = Object.fromEntries(checkoutShippingFields.map(name => [name, String(address[name] || '').trim().slice(0, 255)]));
                    saveCheckoutDetails();
                }
                checkoutDiagnostic('shipping_ready', 'unknown', { request, status, started });
                trackCheckoutEvent('shipping_rates_returned', {
                    rates_count: data.rates.length,
                    lowest_rate: data.rates.length ? Math.min(...data.rates.map(rate => Number(rate.total_charge || 0))) : 0,
                    highest_rate: data.rates.length ? Math.max(...data.rates.map(rate => Number(rate.total_charge || 0))) : 0,
                    free_shipping_items: data.free_shipping ? Number(data.free_shipping.item_count || 0) : 0,
                    rated_shipping_items: data.free_shipping ? Number(data.free_shipping.rated_item_count || 0) : cart.length
                });
    } else {
        checkoutDiagnostic('shipping_failed', 'unknown', { request, status, issue: 'rejected', started });
        trackCheckoutEvent('shipping_calculation_failed', { reason: 'rejected' });
        alert('Shipping rates could not be calculated: ' + (data.error || 'Please review the address and try again.'));
    }
} catch (error) {
    if (generation !== shippingCalculationGeneration) return;
    checkoutDiagnostic('shipping_failed', 'unknown', { request, status, issue, started });
    trackCheckoutEvent('shipping_calculation_failed', { reason: issue });
    alert('Shipping rates could not be calculated. Please review the address and try again.');
    } finally {
        if (generation === shippingCalculationGeneration) {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-calculator"></i> Calculate Shipping';
        }
    }
}

function invalidateShippingSelection() {
    shippingCalculationGeneration += 1;
    const btn = document.getElementById('calculate-shipping-btn');
    if (btn) {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-calculator"></i> Calculate Shipping';
    }
    applePayShippingQuoteId = null;
    applePayShippingQuoteSnapshot = null;
    selectedShippingRate = null;
    const card = document.getElementById('shipping-options-card');
    if (card) card.style.display = 'none';
    updateCheckoutSummary();
    updatePaymentButtonState();
}

function displayShippingOptions(rates, freeShippingSummary = null) {
    const container = document.getElementById('shipping-options-container');
    const card = document.getElementById('shipping-options-card');

    let html = '';
    if (freeShippingSummary && freeShippingSummary.destination_eligible === false && getCheckoutItems().some(item => item.free_shipping)) {
        html += `
            <div class="alert alert-warning border-0 py-2 px-3 small mb-3">
                <i class="fas fa-circle-info me-2"></i>Free shipping is available only to eligible addresses in the 48 contiguous states and Washington, DC. Rates below include all items for this destination.
            </div>
        `;
    }

    if (freeShippingSummary && Number(freeShippingSummary.item_count || 0) > 0) {
        const freeCount = Number(freeShippingSummary.item_count || 0);
        const ratedCount = Number(freeShippingSummary.rated_item_count || 0);
        const message = ratedCount > 0
            ? `${freeCount} ${freeCount === 1 ? 'item qualifies' : 'items qualify'} for free shipping to this address. Rates below cover only the remaining items.`
            : `${freeCount === 1 ? 'This item qualifies' : `All ${freeCount} items qualify`} for free shipping to this address.`;
        html += `
            <div class="alert alert-success border-0 py-2 px-3 small mb-3">
                <i class="fas fa-truck-fast me-2"></i>${message}
            </div>
        `;
    }

    rates.forEach((rate, index) => {
        const charge = Number(rate.total_charge || 0);
        const priceLabel = rate.is_free_shipping ? 'FREE' : `$${charge.toFixed(2)}`;
        const priceClass = rate.is_free_shipping ? 'text-success' : 'text-danger';
        html += `
        <div class="form-check mb-3 p-3 border rounded">
            <input class="form-check-input" type="radio" name="shipping_method"
                   id="shipping_${index}" value="${index}"
                   data-cost="${charge}"
                   data-courier="${rate.courier_id}"
                   onchange="selectShippingMethod(${index}, ${charge})">
            <label class="form-check-label w-100" for="shipping_${index}">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <strong>${rate.courier_name}</strong> - ${rate.service_name}<br>
                        <small class="text-muted">${rate.delivery_time_text}</small>
                    </div>
                    <strong class="${priceClass}">${priceLabel}</strong>
                </div>
            </label>
        </div>
        `;
    });
    
    container.innerHTML = html;
    card.style.display = 'block';
    
    // Auto-select cheapest option
    if (rates.length > 0) {
        document.getElementById('shipping_0').checked = true;
        selectShippingMethod(0, rates[0].total_charge);
    }
}

function selectShippingMethod(index, cost) {
    selectedShippingRate = { index, cost };
    trackCheckoutEvent('shipping_method_selected', {
        shipping_index: index,
        shipping_cost: Number(cost || 0),
        event_value: Number(cost || 0)
    });
    updateCheckoutSummary();
    updatePaymentButtonState(); // Enable payment button when shipping is selected
}

function displayCheckoutItems() {
    const container = document.getElementById('checkout-items');
    const cart = getCheckoutItems();
    
    if (cart.length === 0) {
        window.location.href = getEmptyCheckoutRedirect();
        return;
    }
    
    let html = buyNowCheckoutItem ? `
        <div class="checkout-summary-note alert border small mb-3">
            <i class="fas fa-bolt text-danger me-1"></i>
            Buy Now checkout: only this item will be purchased. Items already in your cart are not changed.
        </div>
    ` : '';
    cart.forEach(item => {
        const imageSrc = escapeHtml(item.image || '');
        const imageAlt = escapeHtml(item.image_alt || item.name || 'Product image');
        const itemName = escapeHtml(item.name || '');

        html += `
            <div class="d-flex justify-content-between align-items-center mb-3 pb-3 border-bottom">
                <div class="d-flex align-items-center">
                    ${imageSrc ? `<img src="${imageSrc}" class="me-2" style="width: 50px; height: 50px; object-fit: cover;" alt="${imageAlt}">` : ''}
                    <div>
                        <div class="small fw-bold">${itemName}</div>
                        <div class="text-muted small">Qty: ${item.quantity}</div>
                    </div>
                </div>
                <div class="fw-bold">$${(item.price * item.quantity).toFixed(2)}</div>
            </div>
        `;
    });
    
    container.innerHTML = html;
    updateCheckoutSummary();
}

function updateCheckoutSummary() {
    const subtotal = getCheckoutSubtotal();
    const tax = 0; // Tax removed - will be implemented based on customer location in future
    const shipping = selectedShippingRate ? selectedShippingRate.cost : 0;
    
    // Calculate discount
    const discount = appliedCoupon ? appliedCoupon.discount_amount : 0;
    
    // Update discount display
    const discountRow = document.getElementById('discount-row');
    discountRow.classList.toggle('d-none', !appliedCoupon);
    discountRow.classList.toggle('d-flex', appliedCoupon !== null);
    if (appliedCoupon) {
        document.getElementById('discount-code').textContent = showcaseRewardCode(appliedCoupon.code) ? 'Showcase reward' : appliedCoupon.code;
        document.getElementById('checkout-discount').textContent = `-$${discount.toFixed(2)}`;
    }
    
    const total = subtotal - discount + tax + shipping;
    
    document.getElementById('checkout-subtotal').textContent = `$${subtotal.toFixed(2)}`;
    document.getElementById('checkout-tax').textContent = `$${tax.toFixed(2)}`;
    
        if (selectedShippingRate) {
            document.getElementById('checkout-shipping').textContent = shipping === 0 ? 'FREE' : `$${shipping.toFixed(2)}`;
            document.getElementById('checkout-shipping').classList.remove('text-muted');
        } else {
        document.getElementById('checkout-shipping').textContent = 'Calculate shipping';
        document.getElementById('checkout-shipping').classList.add('text-muted');
    }
    
    document.getElementById('checkout-total').textContent = `$${total.toFixed(2)}`;
    window.FASApplePay?.refresh();
    window.FASGooglePay?.refresh();
}

/**
 * Process order creation
 */
async function createOrder() {
    if (!window.FASOrderRecovery.canStart()) {
        checkoutDiagnostic('payment_blocked', checkoutPaymentMethod, { issue: 'recovery_pending' });
        return null;
    }
    if (!selectedShippingRate || !applePayShippingQuoteId) {
        checkoutDiagnostic('payment_blocked', checkoutPaymentMethod, { issue: 'missing_quote' });
        alert('Calculate shipping and choose a current method before paying.');
        return null;
    }
    const form = document.getElementById('checkout-form');
    const cart = getCheckoutItems();
    
    // Validate form
    if (!form.checkValidity()) {
        form.reportValidity();
        return null;
    }
    
    // Prepare order data
    const subtotal = getCheckoutSubtotal();
    const tax = 0; // Tax removed - will be implemented based on customer location in future
    const shipping = selectedShippingRate ? selectedShippingRate.cost : 0;
    const discount = appliedCoupon ? appliedCoupon.discount_amount : 0;
    const total = subtotal - discount + tax + shipping;
    
    const orderData = {
        action: 'create_order',
        customer_email: form.email.value,
        customer_name: form.first_name.value + ' ' + form.last_name.value,
        customer_phone: form.phone.value,
        shipping_address: {
            address1: form.address1.value,
            address2: form.address2.value,
            city: form.city.value,
            state: form.state.value,
            zip: form.zip.value,
            country: 'US' // Hardcoded for US-only shipping
        },
        items: cart.map(item => ({
            product_id: item.id,
            product_name: item.name,
            product_sku: item.sku,
            quantity: item.quantity,
            unit_price: item.price
        })),
        subtotal: subtotal,
        shipping_cost: shipping,
        tax_amount: tax,
        discount_code: appliedCoupon ? appliedCoupon.code : null,
        discount_amount: discount,
        total_amount: total,
        shipping_quote: applePayShippingQuoteId || '',
        shipping_index: selectedShippingRate ? selectedShippingRate.index : null,
        notes: form.notes.value,
        checkout_mode: getCheckoutMode(),
        paypal_order_id: 'PENDING-' + Date.now() // Will be updated with actual PayPal order ID
    };
    
    const started = Date.now();
    const { request, header } = checkoutRequestTrace();
    checkoutDiagnostic('store_order_started', checkoutPaymentMethod, { request });
    let failureKind = 'transport';
    let responseStatus = null;
    let rejectionCode = null;
    const knownRejections = ['invalid_shipping', 'shipping_changed', 'invalid_cart', 'invalid_coupon', 'total_changed', 'unavailable'];
    try {
        const response = await fetch('/api/process-order.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json', 'X-FAS-Checkout-Trace': header
            },
            body: JSON.stringify(orderData)
        });
        responseStatus = response.status;

        // A maintenance page or gateway can send non-JSON with a retry status.
        if (response.status === 429 || response.status === 503) {
            window.FASOrderRecovery.wait(response);
            checkoutDiagnostic('store_order_failed', checkoutPaymentMethod, { request, status: responseStatus, issue: responseStatus === 429 ? 'rate_limited' : 'unavailable', started });
            const body = await response.json().catch(() => null);
            alert(body?.error || 'Checkout is temporarily unavailable. Please wait before trying again.');
            return null;
        }

        failureKind = 'invalid_response';
        const data = await response.json();
        if (!data || typeof data !== 'object' || Array.isArray(data)) {
            throw new Error('Order API response was not an object');
        }
        rejectionCode = knownRejections.includes(data.code) ? data.code : null;
        if (!response.ok && (rejectionCode === 'shipping_changed' || rejectionCode === 'invalid_shipping')) {
            invalidateShippingSelection();
            checkoutDiagnostic('store_order_failed', checkoutPaymentMethod, { request, status: responseStatus, issue: rejectionCode, started });
            alert('Your shipping quote could not be used. Check your address and select Calculate Shipping again.');
            document.getElementById('calculate-shipping-btn')?.focus();
            return null;
        }
        if (!response.ok) {
            failureKind = 'rejected';
            throw new Error('Order API rejected the request');
        }
        if (data.success !== true || !data.order_id || !data.order_number) {
            throw new Error('Order API response did not include an order reference');
        }

        checkoutDiagnostic('store_order_created', checkoutPaymentMethod, { request, status: responseStatus, order: data.order_id, started });
        return data;
    } catch (error) {
        checkoutDiagnostic('store_order_failed', checkoutPaymentMethod, { request, status: responseStatus, issue: rejectionCode || failureKind, started });
        if (rejectionCode === 'invalid_coupon') {
            alert('This coupon could not be used. Remove or reapply it before trying again.');
        } else if (['total_changed', 'invalid_cart', 'unavailable'].includes(rejectionCode)) {
            alert('Your cart or total changed. Review your items before trying again.');
        } else {
            alert('We could not start your order. Your cart is saved. Try again, or contact support if the problem continues.');
        }
        return null;
    }
}

/**
 * Complete order after payment
 */
async function completeOrder(paypalOrderId, paypalTransactionId, orderId) {
    const started = Date.now();
    const { request, header } = checkoutRequestTrace();
    let status;
    let issue = 'transport';
    checkoutDiagnostic('finalization_started', checkoutPaymentMethod, { order: orderId, request });
    window.FASOrderRecovery.begin(paypalOrderId, paypalTransactionId, orderId);
    try {
        const response = await fetch('/api/process-order.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json', 'X-FAS-Checkout-Trace': header
            },
            body: JSON.stringify({
                action: 'complete_order',
                paypal_order_id: paypalOrderId,
                paypal_transaction_id: paypalTransactionId,
                order_id: orderId
            })
        });
        
        status = response.status;
        issue = 'invalid_response';
        const data = await response.json();

        if (response.status === 429 || response.status === 503) {
            window.FASOrderRecovery.wait(response);
            checkoutDiagnostic('finalization_failed', checkoutPaymentMethod,
                { request, status, issue: status === 429 ? 'rate_limited' : 'unavailable', order: orderId, started });
            return false;
        }
        if (!response.ok) {
            issue = 'rejected';
            throw new Error(data.error || 'Failed to complete order');
        }
        checkoutDiagnostic('finalization_completed', checkoutPaymentMethod, { request, status, order: orderId, started });

        const subtotal = getCheckoutSubtotal();
        const shipping = selectedShippingRate ? Number(selectedShippingRate.cost || 0) : 0;
        const discount = appliedCoupon ? Number(appliedCoupon.discount_amount || 0) : 0;
        const total = subtotal - discount + shipping;
        trackCheckoutEvent('order_completed', {
            order_id: orderId,
            order_number: data.order_number || '',
            paypal_order_id: paypalOrderId,
            subtotal,
            shipping_cost: shipping,
            discount_amount: discount,
            total_amount: total,
            event_value: total
        });

        // Clear cart
        if (window.FASOrderRecovery.sameSource()) clearCheckoutSourceAfterOrder();
        window.FASOrderRecovery.clear();
        
        // Redirect to success page
        alert('Order completed successfully! Order #' + data.order_number);
        window.location.href = '/';
        return true;
        
    } catch (error) {
        checkoutDiagnostic('finalization_failed', checkoutPaymentMethod, { request, status, issue, order: orderId, started });
        trackCheckoutEvent('order_completion_failed', { order_id: orderId, reason: issue });
        window.FASOrderRecovery.render();
        alert('Your payment needs order confirmation. Use Retry order confirmation for this same payment, or contact support with your PayPal reference. Do not pay again.');
        return false;
    }
}
/**
 * Apply coupon code
 */
function showcaseRewardCode(value) { return String(value || '').trim().toUpperCase().startsWith('FAS-SHOWCASE-'); }
function couponAnalyticsCode(value) { return showcaseRewardCode(value) ? 'showcase_reward' : value; }
async function applyCoupon() {
    if (couponValidationPending || appliedCoupon) return;
    const input = document.getElementById('coupon-code');
    const code = input.value.trim().toUpperCase();
    const messageDiv = document.getElementById('coupon-message');
    const btn = document.getElementById('apply-coupon-btn');
    
    if (!code) {
        messageDiv.className = 'small mt-1 text-danger';
        messageDiv.textContent = 'Please enter a coupon code';
        trackCheckoutEvent('coupon_apply_invalid', {
            reason: 'empty_code'
        });
        return;
    }

    const subtotal = getCheckoutSubtotal();
    trackCheckoutEvent('coupon_apply_attempted', {
        coupon_code: couponAnalyticsCode(code),
        cart_value: subtotal
    });
    
    btn.disabled = true;
    btn.textContent = 'Applying...';
    input.disabled = true;
    couponValidationPending = true;
    const generation = ++couponValidationGeneration;
    messageDiv.className = 'small mt-1';
    messageDiv.textContent = '';
    
    try {
        const response = await fetch('/api/validate-coupon.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json'
            },
            body: JSON.stringify(showcaseRewardCode(code) ? {
                code, subtotal, email: document.getElementById('checkout-email').value.trim(),
                items: getCheckoutItems().map(item => ({product_id: item.id, quantity: item.quantity}))
            } : { code, subtotal })
        });
        
        const data = await response.json();
        if (generation !== couponValidationGeneration) return;
        
        if (response.ok && data.valid) {
            appliedCoupon = {
                code: data.code,
                discount_type: data.discount_type,
                discount_value: data.discount_value,
                discount_amount: data.discount_amount,
                description: data.description
            };
            trackCheckoutEvent('coupon_applied', {
                coupon_code: couponAnalyticsCode(data.code),
                discount_type: data.discount_type,
                discount_value: data.discount_value,
                discount_amount: data.discount_amount,
                event_value: data.discount_amount,
                cart_value: subtotal
            });

            messageDiv.className = 'small mt-1 text-success';
            messageDiv.textContent = '✓ Coupon applied successfully!';
            input.value = appliedCoupon.code;
            input.disabled = true;
            btn.style.display = 'none';
            
            updateCheckoutSummary();
        } else {
            messageDiv.className = 'small mt-1 text-danger';
            messageDiv.textContent = data.message || 'Invalid coupon code';
            trackCheckoutEvent('coupon_rejected', {
                coupon_code: couponAnalyticsCode(code),
                reason: data.message || 'Invalid coupon code',
                cart_value: subtotal
            });
            appliedCoupon = null;
        }
    } catch (error) {
        if (generation !== couponValidationGeneration) return;
        console.error('Coupon validation error:', error);
        messageDiv.className = 'small mt-1 text-danger';
        messageDiv.textContent = 'Failed to validate coupon. Please try again.';
        trackCheckoutEvent('coupon_rejected', {
            coupon_code: couponAnalyticsCode(code),
            reason: error.message || 'Coupon validation error',
            cart_value: subtotal
        });
        appliedCoupon = null;
    } finally {
        // A removed request cannot unlock or relabel a newer validation.
        if (generation === couponValidationGeneration) {
            couponValidationPending = false;
            input.disabled = appliedCoupon !== null;
            btn.disabled = false;
            btn.textContent = 'Apply';
        }
    }
}

/**
 * Remove applied coupon
 */
function removeCoupon() {
    ++couponValidationGeneration;
    couponValidationPending = false;
    const removedCoupon = appliedCoupon ? appliedCoupon.code : '';
    appliedCoupon = null;
    trackCheckoutEvent('coupon_removed', {
        coupon_code: couponAnalyticsCode(removedCoupon)
    });

    const input = document.getElementById('coupon-code');
    const btn = document.getElementById('apply-coupon-btn');
    const messageDiv = document.getElementById('coupon-message');
    
    input.value = '';
    input.disabled = false;
    btn.disabled = false;
    btn.textContent = 'Apply';
    btn.style.display = '';
    messageDiv.textContent = '';
    
    updateCheckoutSummary();
}

</script>

<?php if ($applePayUiAvailable || $googlePayUiAvailable): ?>
<script>
window.FASApplePayOptions = {
    csrf: <?php echo json_encode($applePayCsrf, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    sessionFingerprint: <?php echo json_encode(hash('sha256', $applePayCsrf)); ?>,
    displayName: <?php echo json_encode((string)$applePaySettings['display_name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    preview: <?php echo $applePayAvailable && ($applePaySettings['admin_only'] ?? true) !== false ? 'true' : 'false'; ?>,
    getState: function () {
        const form = document.getElementById('checkout-form');
        const field = name => form.elements[name].value;
        const subtotal = Number(getCheckoutSubtotal());
        const shipping = Number(selectedShippingRate ? selectedShippingRate.cost : 0);
        const discount = Number(appliedCoupon ? appliedCoupon.discount_amount : 0);
        return {
            ready: isFormReadyForPayment(),
            checkout_mode: getCheckoutMode(),
            items: getCheckoutItems().map(item => ({ product_id: String(item.id), quantity: item.quantity,
                unit_price: Number(item.price).toFixed(2) })),
            first_name: field('first_name'), last_name: field('last_name'), email: field('email'),
            phone: field('phone'), notes: field('notes'),
            address: { address1: field('address1'), address2: field('address2'), city: field('city'),
                state: field('state'), zip: field('zip'), country: 'US' },
            shipping_quote: applePayShippingQuoteId || '',
            shipping_snapshot: applePayShippingQuoteSnapshot,
            shipping_index: selectedShippingRate ? selectedShippingRate.index : null,
            coupon_code: appliedCoupon ? appliedCoupon.code : '',
            expected_total: (subtotal + shipping - discount).toFixed(2)
        };
    },
    requestTrace: checkoutRequestTrace,
    onDiagnostic: function (method, stage, fields) {
        if (stage === 'wallet_open_requested') selectCheckoutMethod(method);
        checkoutDiagnostic(stage, method, fields);
    },
    onUnlock: function () { updatePaymentButtonState(); },
    onShippingChanged: function () { invalidateShippingSelection(); },
    onPaid: function (result, sameCheckoutSource) {
        try {
            trackCheckoutEvent('order_completed', { provider: 'paypal_' + (result.payment_method || 'applepay'), order_id: result.order_id,
                order_number: result.order_number, paypal_order_id: result.paypal_order_id,
                total_amount: Number(result.amount), event_value: Number(result.amount) });
        } catch (_) {}
        if (sameCheckoutSource) {
            try { clearCheckoutSourceAfterOrder(); } catch (_) {}
        }
        window.location.assign('/?order_success=1');
    }
};
</script>
<?php if ($applePayUiAvailable): ?>
<script src="/public/js/applepay-checkout.js?v=<?php echo (int)filemtime(__DIR__.'/public/js/applepay-checkout.js'); ?>" defer></script>
<?php endif; ?>
<?php if ($googlePayUiAvailable): ?>
<script>
window.FASGooglePayOptions = {
    ...window.FASApplePayOptions,
    enabled: <?php echo $googlePayAvailable ? 'true' : 'false'; ?>,
    environment: <?php echo json_encode($paypalMode === 'live' ? 'PRODUCTION' : 'TEST'); ?>,
    merchantId: <?php echo json_encode((string)$googlePaySettings['merchant_id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    preview: <?php echo $googlePayAvailable && ($googlePaySettings['admin_only'] ?? true) !== false ? 'true' : 'false'; ?>
};
</script>
<script src="/public/js/googlepay-checkout.js?v=<?php echo (int)filemtime(__DIR__.'/public/js/googlepay-checkout.js'); ?>"></script>
<?php if ($googlePayAvailable): ?>
<script async src="https://pay.google.com/gp/p/js/pay.js" onload="onGooglePayLoaded()"></script>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
