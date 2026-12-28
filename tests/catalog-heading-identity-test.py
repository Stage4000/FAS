"""Exact catalog restoration compatibility; no server, browser, or network."""
from pathlib import Path
import hashlib,json,sys
ROOT=Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT/'tests/keyboard-browser'))
import heading_runner as h
manifest=json.loads((ROOT/'tests/keyboard-browser/heading-sources.json').read_text())
candidate={e['path']:(ROOT/e['path']).read_bytes() for e in manifest['files']}
checks=0
def check(value):
 global checks
 checks+=1
 assert value
def reject(callback):
 global checks
 checks+=1
 try:callback()
 except (ValueError,KeyError):return
 raise AssertionError('Unexpected source was accepted')
new=candidate['products.php'];catalog_preimage=h.shipping_identity.later_heading_preimage('products.php',new)
check(catalog_preimage != new)
check(h.sha256(new)==h.shipping_identity.MODEL_FINDER_AFTER)
pre_finder=h.shipping_identity.restore_pre_model_finder(new)
check(h.sha256(pre_finder)==h.shipping_identity.MODEL_FINDER_BEFORE)
check(h.sha256(pre_finder)==h.shipping_identity.CATALOG_PRICING_PINS['products.php'][1])
for invalid in (pre_finder,new+b'changed',new[:-1]):
 reject(lambda b=invalid:h.shipping_identity.restore_pre_model_finder(b))
pre_pricing=h.shipping_identity.restore_pre_catalog_pricing('products.php',pre_finder)
check(h.sha256(pre_pricing)==h.shipping_identity.LATER_HEADING_BYTES['products.php'][1])
check(h.sha256(pre_pricing)==h.shipping_identity.CATALOG_PRICING_PINS['products.php'][0])
for invalid in (pre_pricing, pre_finder+b'changed', pre_finder[:-1]):
 reject(lambda b=invalid:h.shipping_identity.restore_pre_catalog_pricing('products.php',b))
check(h.sha256(catalog_preimage)==h.shipping_identity.LATER_HEADING_BYTES['products.php'][0])
prior=h.restore_pre_notification_form('products.php',catalog_preimage);published=h.restore_pre_zero_search('products.php',prior);old=h.restore_pre_catalog_review(published)
check(hashlib.sha256(published).hexdigest()=='60885c5aa58f3e343f94528e7d8c4fab06b8bc3b2b09400acc5fa19936578c33')
check(hashlib.sha256(old).hexdigest()=='70eaceb74c05cf1d73bd4af201653cdc9692cce99daee2e36832fb0820706d23')
check(next(e for e in manifest['files'] if e['path']=='products.php')['candidate_sha256']==h.CATALOG_PREIMAGE_SHA256)
h.verify_candidate(manifest,candidate);check(True)

footer_path='includes/footer.php'
current_footer=candidate[footer_path]
before,after,marker=h.shipping_identity.SHIPPING_RETURN_HELP_PINS[footer_path]
check(h.sha256(current_footer)==after)
check(current_footer.count(marker)==1)
# Historical support/footer controls apply to the exact verified predecessor
# after removing only this reviewed successor line. Do not normalize edits
# that change any other byte or bypass the existing exact heading guard.
footer=h.shipping_identity.restore_pre_shipping_return_help(footer_path,current_footer)
check(h.sha256(footer)==before)
check(h.shipping_identity.later_heading_preimage(footer_path,current_footer)==h.shipping_identity.later_heading_preimage(footer_path,footer))
reject(lambda:h.shipping_identity.restore_pre_shipping_return_help(footer_path,footer))
for changed in (current_footer+b'changed',current_footer.replace(marker,marker+marker,1),
                current_footer.replace(b'>Shipping and returns</a>',b'>Changed link</a>',1)):
 check(changed!=current_footer)
 reject(lambda b=changed:h.shipping_identity.restore_pre_shipping_return_help(footer_path,b))
 reject(lambda b=changed:h.verify_candidate(manifest,dict(candidate,**{footer_path:b})))
check(h.sha256(footer)==h.shipping_identity.SUPPORT_FOOTER_SHA256)
check(h.sha256(h.shipping_identity.restore_pre_public_support_footer(footer))==h.shipping_identity.MANUALS_FOOTER_SHA256)
check(footer.count(h.shipping_identity.MANUALS_FOOTER_LINE)==1)
check(h.sha256(h.shipping_identity.later_heading_preimage(footer_path,footer))==h.GBP_FOOTER_AFTER_SHA256)
for changed in (footer+b'\nchanged', footer.replace(b'>Manuals</a>', b'>Other</a>', 1)):
 check(changed!=footer)
 check(h.shipping_identity.later_heading_preimage(footer_path,changed)==changed)
 reject(lambda b=changed:h.verify_candidate(manifest,dict(candidate,**{footer_path:b})))
for bad in [old,new+b'\ninjected',new[:-1],new.replace(b'<h1',b'<h2',1),new.replace(b'if (existing === null)',b'if (false)',1),b'<script>unexpected</script>'+new]:
 check(bad!=new);reject(lambda b=bad:h.verify_candidate(manifest,dict(candidate,**{'products.php':b})))
missing=dict(candidate);del missing['products.php'];reject(lambda:h.verify_candidate(manifest,missing))
for path,data in candidate.items():reject(lambda p=path,d=data:h.verify_candidate(manifest,dict(candidate,**{p:d+b'\nchanged'})))
original=h.CATALOG_PREIMAGE_SHA256
try:
 h.CATALOG_PREIMAGE_SHA256='0'*64
 reject(lambda:h.restore_pre_catalog_review(published))
finally:h.CATALOG_PREIMAGE_SHA256=original
print(json.dumps({'checks':checks,'passed':True,'scope':'Pure source identity; no hosted/browser acceptance'}))

for path in ('products.php','api/products.php'):
 source=h.shipping_identity.later_heading_preimage(path,candidate[path]);data=h.restore_pre_notification_form(path,source);before=h.restore_pre_zero_search(path,data)
 for bad in (data, candidate[path]+b'changed', candidate[path].replace(b'saved-search-notify-form.php', b'other.php', 1)):
  reject(lambda p=path,b=bad:h.restore_pre_notification_form(p,b))
  reject(lambda p=path,b=bad:h.verify_candidate(manifest,dict(candidate,**{p:b})))
 check(h.sha256(h.restore_pre_badge(path,data))==h.ZERO_SEARCH_HASHES[path][0]);check(h.sha256(before)==h.ZERO_SEARCH_HASHES[path][1])
 for bad in (before,data+b'changed',data[:-1],data.replace(h.ZERO_SEARCH_NEW,h.ZERO_SEARCH_OLD,1),b''):
  reject(lambda p=path,b=bad:h.verify_candidate(manifest,dict(candidate,**{p:b})))
  reject(lambda p=path,b=bad:h.restore_pre_zero_search(p,b))
 missing=dict(candidate);del missing[path];reject(lambda:h.verify_candidate(manifest,missing))
 prior=h.ZERO_SEARCH_HASHES[path]
 try:
  h.ZERO_SEARCH_HASHES[path]=(prior[0],'0'*64)
  reject(lambda:h.restore_pre_zero_search(path,data))
 finally:h.ZERO_SEARCH_HASHES[path]=prior
print(json.dumps({'checks':checks,'passed':True,'scope':'Exact catalog and API zero-query identity, not hosted acceptance'}))


historical = h.decode_manifest(manifest)
aligned = h.browser_notification_baseline(historical)
check({p for p in historical if aligned[p] != historical[p]} == {'products.php', 'api/products.php'})
for p, (before, after) in h.NOTIFICATION_BASELINE_HASHES.items():
 check(h.sha256(historical[p]) == before and h.sha256(aligned[p]) == after)
 check(aligned[p].count(h.NOTIFICATION_RESTORATIONS[p][2]) == 1)
 for invalid in (aligned[p], historical[p][:-1], historical[p]+b'changed'):
  reject(lambda p=p, value=invalid: h.browser_notification_baseline(dict(historical, **{p:value})))
print(json.dumps({'checks':checks,'passed':True,'scope':'Exact browser notification fixtures for heading comparisons'}))
