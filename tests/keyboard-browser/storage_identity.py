"""Exact storage overlay restoration; pure bytes only, no server/browser/network."""
from pathlib import Path
import base64, gzip, hashlib, json
import malformed_identity
import shipping_identity
MANIFEST_SHA256 = '23e23bceb7d6fb04edf25356ba590f3642b7700d17e27bd06efb7cd60d8faed5'

LIVE_CHECKOUT_CART_SHA256 = '70e1ebb8777af67a94377dfc6d5b237b65f409da448f7ce10b32c757a1606b59'
LIVE_CHECKOUT_CART_PREIMAGE_SHA256 = '3a0582b94aced2bae6000b3de9ca713efda19ab8abc217e6fdd819116211c46f'
LIVE_CHECKOUT_CART_DELTAS = (
    (b'<select class="form-select form-select-sm" name="state" id="cart-estimate-state" autocomplete="address-level1" required>\n    <?php require __DIR__ . \'/includes/us-state-options.php\'; ?>\n</select>\n', b'<input type="text" class="form-control form-control-sm text-uppercase" id="cart-estimate-state" name="state" maxlength="2" placeholder="OR" autocomplete="address-level1">\n'),
    (b'<div id="cart-price-review" class="container alert alert-warning" role="status" hidden></div><script src="/public/js/cart-pricing.js"></script><script>\n', b'<script>\n'),
)


def restore_pre_live_checkout_cart(data):
    if hashlib.sha256(data).hexdigest() != LIVE_CHECKOUT_CART_SHA256:
        raise ValueError('Exact live checkout cart source required')
    for new, previous in LIVE_CHECKOUT_CART_DELTAS:
        if data.count(new) != 1:
            raise ValueError('Exact checkout-only cart edit required')
        data = data.replace(new, previous, 1)
    if hashlib.sha256(data).hexdigest() != LIVE_CHECKOUT_CART_PREIMAGE_SHA256:
        raise ValueError('Cart fixture restoration differs from its reviewed preimage')
    return data


def manifest():
    raw=(Path(__file__).parent/'storage-sources.json').read_bytes()
    if hashlib.sha256(raw).hexdigest()!=MANIFEST_SHA256: raise ValueError('Storage manifest identity mismatch')
    return json.loads(raw)

def restore(path, data, strict=False):
    if path == 'cart.php':
        if hashlib.sha256(data).hexdigest() == LIVE_CHECKOUT_CART_SHA256:
            data = restore_pre_live_checkout_cart(data)
        data = shipping_identity.restore(path, data)
    data = malformed_identity.restore(path, data)
    entry=manifest()['files'].get(path)
    if entry is None: return data
    digest=hashlib.sha256(data).hexdigest()
    if digest!=entry['after_sha256']:
        if strict: raise ValueError('Exact storage candidate required: '+path)
        return data
    before=gzip.decompress(base64.b64decode(entry['baseline_gzip_b64'],validate=True))
    if hashlib.sha256(before).hexdigest()!=entry['before_sha256']: raise ValueError('Storage preimage mismatch')
    return before

def verify_runtime(root):
    return {path:restore(path,(root/path).read_bytes(),strict=True) for path in manifest()['files']}
