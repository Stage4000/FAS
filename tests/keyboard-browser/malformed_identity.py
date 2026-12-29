"""Pure exact malformed overlay identity; no browser/server/network."""
from pathlib import Path
import base64,gzip,hashlib,json
MANIFEST_SHA256 = 'f2d85b16feadfbb91c6fb8382e567c9355314a524cb5bedf0fd33962137bb299'

PRICE_PREIMAGE_SHA256 = 'd4ed1e5bc6e6eef56b50bac94065609602773788e04868bdbf18173fbfb2046e'
PRICE_RUNTIME_SHA256 = '8fc4d478a2add6d15b57be157ea30635279404e1d1c253c415598c60760379a5'
PRICE_OLD = b'        return this.isUsableSavedCart(parsedCart) ? parsedCart : this.preserveMalformedCart();'
PRICE_NEW = b"        if (!this.isUsableSavedCart(parsedCart)) return this.preserveMalformedCart();\n        const stored = cart;\n        const items = parsedCart;\n        // Explicit price acceptance lives separately so it cannot overwrite a\n        // quantity/add/remove saved by another tab. Any different saved cart\n        // makes the old acceptance inapplicable.\n        let acceptance;\n        try { acceptance = JSON.parse(localStorage.getItem('flipandstrip_cart_price_acceptance_v1')); }\n        catch (_) { return items; }\n        if (!acceptance || acceptance.version !== 1 || acceptance.currency !== 'USD' || acceptance.cart !== stored ||\n            !Array.isArray(items) || items.some(item => !item || typeof item !== 'object') ||\n            !Array.isArray(acceptance.prices) || !acceptance.prices.length) return items;\n        const ids = new Set();\n        for (const price of acceptance.prices) {\n            if (!price || typeof price.id !== 'string' || ids.has(price.id) ||\n                !Number.isSafeInteger(price.before) || price.before < 0 ||\n                !Number.isSafeInteger(price.after) || price.after < 1) return items;\n            ids.add(price.id);\n            const matching = items.filter(item => item && String(item.id) === price.id);\n            if (matching.length !== 1 || Math.round(Number(matching[0].price) * 100) !== price.before) return items;\n        }\n        const accepted = items.map(item => {\n            const price = acceptance.prices.find(candidate => candidate.id === String(item.id));\n            return price ? {...item, price: price.after / 100} : item;\n        });\n        return this.isUsableSavedCart(accepted) ? accepted : items;"

def restore_price_acceptance(data):
    if hashlib.sha256(data).hexdigest()!=PRICE_RUNTIME_SHA256 or data.count(PRICE_NEW)!=1:
        raise ValueError('Exact current cart-price acceptance source required')
    restored=data.replace(PRICE_NEW,PRICE_OLD,1)
    if hashlib.sha256(restored).hexdigest()!=PRICE_PREIMAGE_SHA256:
        raise ValueError('Exact prior cart runtime required')
    return restored

def manifest():
    raw=(Path(__file__).parent/'malformed-sources.json').read_bytes()
    if hashlib.sha256(raw).hexdigest()!=MANIFEST_SHA256: raise ValueError('Malformed manifest identity mismatch')
    return json.loads(raw)

def restore(path,data,strict=False):
    if path=='public/js/main.js' and hashlib.sha256(data).hexdigest()==PRICE_RUNTIME_SHA256:
        data=restore_price_acceptance(data)
    entry=manifest()['files'].get(path)
    if entry is None:return data
    if hashlib.sha256(data).hexdigest()!=entry['after_sha256']:
        if strict:raise ValueError('Exact malformed candidate required: '+path)
        return data
    before=gzip.decompress(base64.b64decode(entry['baseline_gzip_b64'],validate=True))
    if hashlib.sha256(before).hexdigest()!=entry['before_sha256']:raise ValueError('Malformed preimage identity mismatch')
    return before

def verify_runtime(root):
    return {path:restore(path,(root/path).read_bytes(),strict=True) for path in manifest()['files']}
