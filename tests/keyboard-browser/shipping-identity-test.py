"""Exact shipping-copy and historical identity controls; no app/browser/network."""
from pathlib import Path
import copy, hashlib, json, re, subprocess, tempfile
import heading_runner as h
import shipping_identity as s
ROOT = Path(__file__).resolve().parents[2]
checks = 0

def check(value):
    global checks
    assert value
    checks += 1

def reject(fn):
    try:
        fn()
    except (ValueError, KeyError):
        check(True)
    else:
        raise AssertionError('Unexpected shipping source accepted')

manifest = json.loads((ROOT/'tests/keyboard-browser/heading-sources.json').read_text())
for path,(before,after,marker) in s.SHIPPING_RETURN_HELP_PINS.items():
    current=(ROOT/path).read_bytes()
    if path=='product.php':
        check(h.sha256(current)==s.TRANSLATION_CURRENT)
        original=current
        current=s.normalize_translation(path,original)
        check(h.sha256(current)==s.TRANSLATION_PRIOR==s.SOURCE_HEADING_AFTER)
        for bad in (original+b'changed',original[:-1],original+s.TRANSLATION_INVERSE[0][0]):
            check(s.normalize_translation(path,bad)==bad)
            reject(lambda bad=bad:s.restore_pre_shipping_return_help(path,bad))
        check(s.normalize_translation(path,current)==current)
        check(h.sha256(current)==s.SOURCE_HEADING_AFTER)
        prior_heading=s.restore_pre_source_heading(current)
        check(h.sha256(prior_heading)==s.SOURCE_HEADING_BEFORE==s.MARKETPLACE_COPY_AFTER)
        check(prior_heading.count(s.MARKETPLACE_COPY_NEW_LINE)==1)
        check(prior_heading.replace(s.MARKETPLACE_COPY_NEW_LINE,s.SOURCE_HEADING_NEW_LINE,1)==current)
        for bad in (prior_heading,current+b'changed',current[:-1],current.replace(s.SOURCE_HEADING_NEW_LINE,s.SOURCE_HEADING_NEW_LINE*2)):
            reject(lambda bad=bad:s.restore_pre_source_heading(bad))
        current=prior_heading
        check(h.sha256(current)==s.MARKETPLACE_COPY_AFTER)
        previous=s.restore_pre_marketplace_copy(current)
        check(h.sha256(previous)==s.MARKETPLACE_COPY_BEFORE)
        for bad in (previous,current+b'changed',current.replace(s.MARKETPLACE_COPY_NEW_LINE,s.MARKETPLACE_COPY_NEW_LINE*2)):
            reject(lambda bad=bad:s.restore_pre_marketplace_copy(bad))
        current=previous
    if path=='checkout.php':
        check(h.sha256(current)==s.SHOWCASE_CHECKOUT_AFTER)
        old=s.restore_pre_showcase_checkout(current)
        check(h.sha256(old)==s.SHOWCASE_CHECKOUT_BEFORE)
        for bad in (old,current+b'changed',current[:-1]):
            reject(lambda bad=bad:s.restore_pre_showcase_checkout(bad))
        current=old
    check(h.sha256(current)==after)
    prior=s.restore_pre_shipping_return_help(path,current)
    check(h.sha256(prior)==before)
    for mutation in [prior,current+b'changed',current.replace(marker,marker+marker)]:
        reject(lambda mutation=mutation:s.restore_pre_shipping_return_help(path,mutation))
raw = {p:s.normalize_shipping_return_help(p,(ROOT/p).read_bytes()) for p in h.EXPECTED_PATHS}
check(set(s.HASHES) == set(s.COPIES) == {'product.php', 'cart.php'})
check([len(s.COPIES[p]) for p in ['product.php','cart.php']] == [3,1])
h.verify_candidate(manifest,raw); check(True)
# Independently pin each exact runtime substitution; never normalize mutations.
for path, (before, after, blocks) in s.CATALOG_PRICING_PINS.items():
    data = raw[path]
    if path == 'products.php':
        check(h.sha256(data) == s.MODEL_FINDER_AFTER)
        pre_finder = s.restore_pre_model_finder(data)
        check(h.sha256(pre_finder) == s.MODEL_FINDER_BEFORE == after)
        for bad in (pre_finder, data+b'changed', data[:-1]):
            reject(lambda b=bad: s.restore_pre_model_finder(b))
        data = pre_finder
    if path == 'includes/product-merchandising.php':
        check(h.sha256(data) == s.RELATED_MERCHANDISING_AFTER)
        pre_related = s.restore_pre_related_merchandising(data)
        check(h.sha256(pre_related) == s.RELATED_MERCHANDISING_BEFORE == after)
        current, prior = s.RELATED_MERCHANDISING_BLOCK
        check(pre_related.count(prior) == 1)
        check(pre_related.replace(prior, current, 1) == data)
        for bad in (pre_related, data+b'changed', data[:-1]):
            reject(lambda b=bad: s.restore_pre_related_merchandising(b))
        data = pre_related
    check(h.sha256(data) == after)
    restored = s.restore_pre_catalog_pricing(path, data)
    check(h.sha256(restored) == before)
    rebuilt = restored
    for current, prior in blocks:
        check(rebuilt.count(prior) == 1)
        rebuilt = rebuilt.replace(prior, current, 1)
        reject(lambda path=path,data=data,current=current: s.restore_pre_catalog_pricing(path,data+current))
    check(rebuilt == data)
    for altered in [restored, data + b'changed']:
        reject(lambda path=path, altered=altered: s.restore_pre_catalog_pricing(path, altered))
    reject(lambda path=path, data=data: h.verify_candidate(manifest, dict(raw, **{path:data+b'changed'})))
# New detail price presentation is exact, and its inverse is exactly the old live-checkout page.
presentation = raw['product.php']
check(h.sha256(presentation) == s.PRODUCT_PRESENTATION_AFTER)
detail = s.restore_pre_product_presentation(presentation)
check(h.sha256(detail) == s.DETAIL_PRICE_AFTER)
for bad in (detail, presentation+b'changed', presentation[:-1]):
    reject(lambda b=bad: s.restore_pre_product_presentation(b))
check(s.later_heading_preimage('product.php', presentation) == s.restore_pre_detail_price(detail))
# Reconstruct each finite reviewed presentation from its exact preimage.
# The current contact CTA transition is independently pinned to the verified
# editorial presentation; the original editorial inverse remains mandatory.
current = presentation
transitions = []
for expected in ('6331a191c59bf7ef205e37231ecb9ea53a1d073e73e478b4b93635b3113e0902',
                 'fdafb49f0a36add79c907a0c1ec34321d904bb6d174ac2e6c7ee3442bd21a2ff',
                 'a0f6b017659648986d37b05b1c14509d96d99f5aaf74d35b844a4aebae073b0a',
                 'e60fa1b01ed113b170346fa3a2a4e4d8cb7f9c7f3b308213ac10645d6c29df91',
                 '74090eea774998fbb885aecb637ccbc34bd7961283a180be45d59be3e87c351e'):
    check(h.sha256(current) == expected)
    before, blocks = s.PRODUCT_PRESENTATION_PINS[expected]
    transitions.append((current, blocks))
    for after, prior in blocks:
        check(current.count(after) == 1)
        current = current.replace(after, prior, 1)
    check(h.sha256(current) == before)
    reject(lambda b=current: s.restore_pre_product_presentation(b))
check(current == detail)
rebuilt_presentation = detail
for expected, blocks in reversed(transitions):
    for after, prior in reversed(blocks):
        check(rebuilt_presentation.count(prior) == 1)
        rebuilt_presentation = rebuilt_presentation.replace(prior, after, 1)
    check(rebuilt_presentation == expected)
check(rebuilt_presentation == presentation)
prior_detail = s.restore_pre_detail_price(detail)
check(h.sha256(prior_detail) == s.DETAIL_PRICE_BEFORE == h.LIVE_CHECKOUT_PRODUCT_SHA256)
rebuilt = prior_detail
for current, prior in s.DETAIL_PRICE_BLOCKS:
    check(rebuilt.count(prior) == 1)
    rebuilt = rebuilt.replace(prior, current, 1)
    reject(lambda current=current: s.restore_pre_detail_price(detail + current))
check(rebuilt == detail)
# Pair the historical detail and merchandising dependencies without changing runtime.
merchandising = raw['includes/product-merchandising.php']
pre_related_merchandising = s.restore_pre_related_merchandising(merchandising)
prior_merchandising = s.restore_pre_catalog_pricing('includes/product-merchandising.php', pre_related_merchandising)
check(s.later_heading_preimage('product.php', detail) == prior_detail)
check(s.later_heading_preimage('includes/product-merchandising.php', merchandising) == prior_merchandising)
check(s.later_heading_preimage('includes/product-merchandising.php', pre_related_merchandising) == prior_merchandising)
check(b'fasProductDisplayPrice(' in detail and b'function fasProductDisplayPrice(' in merchandising)
check(b'fasProductDisplayPrice(' not in prior_detail and b'function fasProductDisplayPrice(' not in prior_merchandising)
check(h.sha256(raw['product.php']) == s.PRODUCT_PRESENTATION_AFTER)
check(h.sha256(raw['includes/product-merchandising.php']) == s.RELATED_MERCHANDISING_AFTER)
check(h.sha256(pre_related_merchandising) == s.CATALOG_PRICING_PINS['includes/product-merchandising.php'][1])
for bad in [prior_detail, detail + b'changed', detail[:-1]]:
    reject(lambda bad=bad: s.restore_pre_detail_price(bad))
live_cart_sha256 = h.sha256(raw["cart.php"])
checkout_input = dict(raw)
for path, restore in [('product.php', h.restore_pre_live_checkout_product), ('cart.php', h.restore_pre_live_checkout_cart)]:
    pristine = raw[path]
    check(restore(pristine) != pristine)
    for altered in (pristine + b'\n', pristine[:-1]):
        reject(lambda b=altered: restore(b))
        reject(lambda p=path,b=altered: h.verify_candidate(manifest, dict(raw, **{p:b})))
    checkout_input[path] = restore(pristine)
raw = checkout_input
product_before_focus = h.restore_pre_gallery_focus(raw['product.php'])
for mutation in [product_before_focus, raw['product.php'].replace(b'gap-2 p-2"', b'gap-2"'),
                 raw['product.php'].replace(b".product-thumbnail:focus-visible", b".product-thumbnail")]:
    reject(lambda b=mutation:h.verify_candidate(manifest,dict(raw,**{'product.php':b})))
for path in s.HASHES:
    current = product_before_focus if path == 'product.php' else s.later_heading_preimage(path,raw[path])
    prior = s.restore(path,current)
    check(h.sha256(current) == s.HASHES[path][0])
    check(h.sha256(prior) == s.HASHES[path][1] and prior != current)
    check(s.restore(path,prior) == prior)
    reject(lambda p=path,b=prior:h.verify_candidate(manifest,dict(raw,**{p:b})))
    mutants = [current+b'changed',current[:-1],b'']
    for old,new in s.COPIES[path]:
        old,new = old.encode(),new.encode()
        check(current.count(new) == 1)
        mutants += [current.replace(new,old,1),current+new,current.replace(new,b'changed',1)]
    for bad in mutants:
        check(s.restore(path,bad) == bad)
        reject(lambda p=path,b=bad:h.verify_candidate(manifest,dict(raw,**{p:b})))
    pins = s.HASHES[path]
    try:
        s.HASHES[path] = (pins[0],'0'*64)
        reject(lambda p=path,b=current:s.restore(p,b))
    finally:
        s.HASHES[path] = pins
check(s.restore('other.php',b'unchanged') == b'unchanged')
fixture = {p:h.storage_identity.restore(p,s.later_heading_preimage(p,b)) for p,b in raw.items()}
h.verify_candidate(manifest,fixture); check(True)
h.cart_restoration(fixture,h.decode_manifest(manifest)); check(True)
h.residual_restoration(fixture); check(True)
check(h.sha256(s.restore('product.php',product_before_focus)) == h.GALLERY_FIXED_SHA256)
check(h.sha256(h.restore_pre_gallery_selection(raw['product.php'])) == h.GALLERY_PREIMAGE_SHA256)
check(h.sha256(h.storage_identity.restore('cart.php',raw['cart.php'],strict=True)) == h.storage_identity.manifest()['files']['cart.php']['before_sha256'])
base = {'entries':[{'path':'src/runtime.php','mode':'100644','type':'blob','sha':'base'}]}
tree = {'src/runtime.php':{'mode':'100644','type':'blob','sha':'base'}}
tree.update({p:{'mode':'100644','type':'blob','sha':'reviewed'} for p in h.INTEGRATION_PATHS})
tree.update(copy.deepcopy(h.REVIEWED_OVERLAY))
historical_inputs = {**h.SHIPPING_INTEGRATION_BLOBS, **h.COUPON_SUMMARY_BLOBS}
reviewed = h.manuals_policy(ROOT, checkout=False)['overlay']
current_inputs = {path: reviewed.get(path, entry) for path, entry in historical_inputs.items()}
tree.update(copy.deepcopy(current_inputs))
h.verify_tree(base,tree,{},current_inputs); check(True)
for path,expected in current_inputs.items():
    data = (ROOT/path).read_bytes()
    check(hashlib.sha1(b'blob '+str(len(data)).encode()+b'\0'+data).hexdigest() == expected['sha'])
    for field,value in [('sha','0'*40),('mode','100755'),('type','tree')]:
        bad = copy.deepcopy(tree);bad[path][field] = value
        reject(lambda b=bad:h.verify_tree(base,b,{},current_inputs))
    bad = copy.deepcopy(tree);del bad[path]
    reject(lambda:h.verify_tree(base,bad,{},current_inputs))
# Both browser suites must bind their actual runtime and fixture Cart inputs.
for name in ['storage-unavailable.cjs','malformed-hydration.cjs']:
    source = (ROOT/'tests/keyboard-browser'/name).read_text()
    match = re.search(r"const CART='([0-9a-f]{64})';",source)
    check(match is not None and match.group(1) == live_cart_sha256)
    check(source.count("assert.equal(hash(fs.readFileSync(path.join(__dirname,'../../cart.php'))),CART)") == 1)
    check(source.count("assert.equal(fixture.source_sha256['cart.php'],CART)") == 1)
# Exercise Git's actual non-cone sparse pattern matching, not a guessed glob rule.
workflow = (ROOT/'.github/workflows/keyboard-browser.yml').read_text().splitlines()
start = next(i for i,line in enumerate(workflow) if line.strip() == 'sparse-checkout: |') + 1
end = start
while end < len(workflow) and workflow[end].startswith('            '):
    end += 1
patterns = [line.strip() for line in workflow[start:end]]
required = set(current_inputs)
with tempfile.TemporaryDirectory(prefix='shipping-sparse-') as temporary:
    repository = Path(temporary)
    subprocess.run(['git','init','-q',temporary],check=True,capture_output=True)
    def included(rules):
        (repository/'.git/info/exclude').write_text('\n'.join(rules)+'\n')
        result = subprocess.run(['git','check-ignore','--no-index','-z','--stdin'],cwd=repository,
                                input=b''.join(p.encode()+b'\0' for p in sorted(required)),
                                capture_output=True,check=True)
        return set(result.stdout.decode().split('\0')[:-1])
    check(included(patterns) == required)
    for path in ['api/shipping-estimate.php','.github/workflows/keyboard-browser.yml']:
        line = '/' + path
        check(patterns.count(line) == 1)
        check(path not in included([p for p in patterns if p != line]))
print(json.dumps({'passed':True,'checks':checks,'scope':'offline exact shipping copy, gallery/storage chains and finite tree controls'}))
