"""Exact gallery delta must restore the prior source before historical heading checks."""
from pathlib import Path
import sys, json, copy
ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tests/keyboard-browser'))
import heading_runner as h
checks = 0
def check(ok):
    global checks
    assert ok
    checks += 1
def rejected(fn):
    try: fn()
    except (ValueError, KeyError): check(True)
    else: raise AssertionError('Unexpected source accepted')
actual_help_product=(ROOT/'product.php').read_bytes()
product=h.shipping_identity.restore_pre_shipping_return_help('product.php',actual_help_product)
for mutation in [product,actual_help_product+b'changed']:
    rejected(lambda mutation=mutation:h.shipping_identity.restore_pre_shipping_return_help('product.php',mutation))
manifest = json.loads((ROOT / 'tests/keyboard-browser/heading-sources.json').read_text())
manifest['files'] = [e for e in manifest['files'] if e['path'] == 'product.php']
check(h.sha256(product) == h.shipping_identity.PRODUCT_PRESENTATION_AFTER)
detail = h.shipping_identity.restore_pre_product_presentation(product)
check(h.sha256(detail) == h.shipping_identity.DETAIL_PRICE_AFTER)
for bad in (detail, product+b'changed', product[:-1]):
    rejected(lambda bad=bad: h.shipping_identity.restore_pre_product_presentation(bad))
prior_detail = h.shipping_identity.restore_pre_detail_price(detail)
check(h.sha256(prior_detail) == h.shipping_identity.DETAIL_PRICE_BEFORE == h.LIVE_CHECKOUT_PRODUCT_SHA256)
for bad in [prior_detail, detail + b'changed', detail[:-1]]:
    rejected(lambda bad=bad: h.shipping_identity.restore_pre_detail_price(bad))
if h.sha256(product) in {h.LIVE_CHECKOUT_PRODUCT_SHA256, h.shipping_identity.DETAIL_PRICE_AFTER, h.shipping_identity.PRODUCT_PRESENTATION_AFTER}:
    gallery_focus = h.restore_pre_live_checkout_product(product)
    check(h.sha256(gallery_focus) == h.GALLERY_FOCUS_SHA256)
    check(h.restore_pre_gallery_selection(gallery_focus) == h.restore_pre_gallery_selection(product))
    rejected(lambda: h.restore_pre_live_checkout_product(product + b'\nthird change'))
    saved_hash = h.GALLERY_FOCUS_SHA256
    try:
        h.GALLERY_FOCUS_SHA256 = '0' * 64
        rejected(lambda: h.restore_pre_live_checkout_product(product))
    finally: h.GALLERY_FOCUS_SHA256 = saved_hash
cart = (ROOT / 'cart.php').read_bytes()
if h.sha256(cart) == h.LIVE_CHECKOUT_CART_SHA256:
    prior_cart = h.restore_pre_live_checkout_cart(cart)
    check(h.sha256(prior_cart) == h.storage_identity.LIVE_CHECKOUT_CART_PREIMAGE_SHA256)
    check(h.heading_identity_bytes('cart.php', cart) == h.heading_identity_bytes('cart.php', prior_cart))
    rejected(lambda: h.restore_pre_live_checkout_cart(cart + b'changed'))
    saved_hash = h.storage_identity.LIVE_CHECKOUT_CART_PREIMAGE_SHA256
    try:
        h.storage_identity.LIVE_CHECKOUT_CART_PREIMAGE_SHA256 = '0' * 64
        rejected(lambda: h.restore_pre_live_checkout_cart(cart))
    finally: h.storage_identity.LIVE_CHECKOUT_CART_PREIMAGE_SHA256 = saved_hash
previous = h.restore_pre_gallery_selection(product)
check(h.sha256(previous) == h.SHARE_FIXED_SHA256 == h.GALLERY_PREIMAGE_SHA256)
check(h.heading_identity_bytes('product.php', product) == h.heading_identity_bytes('product.php', previous))
check(h.heading_identity_bytes('other.php', product) == product)
h.verify_candidate(manifest, {'product.php': product}); check(True)
mutations = [previous, b'', product + b'changed', product.replace(b'$activeImageIndex ?', b'0 ?', 1),
             product.replace(b'array_search($mainImage, $images, true)', b'array_search($mainImage, $images, false)'),
             product.replace(b'<h2', b'<h4', 1), product + h.GALLERY_INDEX_DECLARATION]
for mutation in mutations:
    rejected(lambda: h.restore_pre_gallery_selection(mutation))
    rejected(lambda: h.verify_candidate(manifest, {'product.php': mutation}))
rejected(lambda: h.verify_candidate(manifest, {}))
old = h.GALLERY_PREIMAGE_SHA256
try:
    h.GALLERY_PREIMAGE_SHA256 = '0' * 64
    rejected(lambda: h.restore_pre_gallery_selection(product))
finally: h.GALLERY_PREIMAGE_SHA256 = old
old = h.GALLERY_INDEX_DECLARATION
try:
    h.GALLERY_INDEX_DECLARATION = b'missing'
    rejected(lambda: h.restore_pre_gallery_selection(product))
finally: h.GALLERY_INDEX_DECLARATION = old
print(f'PASS {checks} exact gallery identity checks')
