"""Pure fixture/identity/report helpers only. Never starts PHP, Node, browser or network."""
import copy, hashlib, json, tempfile
from pathlib import Path
import heading_runner as h

suite=Path(__file__).parent
manifest=json.loads((suite/'heading-sources.json').read_text())
baseline=h.decode_manifest(manifest)
checks=0
def check(condition):
    global checks
    checks+=1
    assert condition
def rejected(fn):
    global checks
    checks+=1
    try: fn()
    except (ValueError, KeyError): return
    raise AssertionError('Mutation was incorrectly accepted')

check(len(baseline)==9)
base_map=json.loads((suite/'heading-base-tree.json').read_text())
check(h.base_tree_hash(base_map['entries'])==base_map['base_tree'])
bad_entries=copy.deepcopy(base_map['entries']);bad_entries[0]['sha']='0'*40
check(h.base_tree_hash(bad_entries)!=base_map['base_tree'])
for field,value in [('base','wrong')]:
    bad=copy.deepcopy(manifest);bad[field]=value;rejected(lambda:h.decode_manifest(bad))
for index in range(9):
    bad=copy.deepcopy(manifest);bad['files'][index]['baseline_sha256']='0'*64
    rejected(lambda:h.decode_manifest(bad))
bad=copy.deepcopy(manifest);bad['files'].append(bad['files'][0]);rejected(lambda:h.decode_manifest(bad))
bad=copy.deepcopy(manifest);bad['files'][0]['path']='../config.php';rejected(lambda:h.decode_manifest(bad))
# GBP source is exact, reversible, and cannot mask unrelated footer edits.
current_help_footer=(suite.parents[1]/'includes/footer.php').read_bytes()
footer=h.shipping_identity.restore_pre_shipping_return_help('includes/footer.php',current_help_footer)
check(h.sha256(footer)==h.shipping_identity.SUPPORT_FOOTER_SHA256)
for bad in [footer,current_help_footer+b'changed',current_help_footer[:-1]]:
    rejected(lambda:h.shipping_identity.restore_pre_shipping_return_help('includes/footer.php',bad))
prior_support = h.shipping_identity.restore_pre_public_support_footer(footer)
check(h.sha256(prior_support) == h.shipping_identity.MANUALS_FOOTER_SHA256)
for invalid_support in (prior_support, footer+b'changed', footer.replace(b'support@flipandstrip.com', b'other@example.invalid',1)):
    rejected(lambda: h.shipping_identity.restore_pre_public_support_footer(invalid_support))
check(h.restore_pre_gbp_footer(footer) == h.restore_pre_gbp_footer(h.shipping_identity.later_heading_preimage('includes/footer.php',footer)))
footer = h.shipping_identity.later_heading_preimage('includes/footer.php',footer)
pre_gbp = h.restore_pre_gbp_footer(footer)
check(h.sha256(pre_gbp)==h.GBP_FOOTER_BEFORE_SHA256)
check(pre_gbp + b'' != footer and len(footer)-len(pre_gbp)==230)
for bad_footer in [pre_gbp, footer+b'changed', footer+h.GBP_FOOTER_LINE,
                   footer.replace(b'Find us on Google',b'Changed link'),
                   footer.replace(b'noopener noreferrer',b'noopener',1)]:
    rejected(lambda:h.restore_pre_gbp_footer(bad_footer))

# All historical controls retain heading/copy differences, but render the
# exact reviewed forms with the same readiness as the candidate.
runtime = {p: h.shipping_identity.normalize_shipping_return_help(p,(suite.parents[1]/p).read_bytes()) for p in h.EXPECTED_PATHS}
photo_runtime = h.trim_photo_prior_product('candidate',runtime['product.php'])
related_runtime = h.photo_prior_product('candidate',photo_runtime)
check(h.sha256(photo_runtime)==h.PHOTO_PRODUCT_CURRENT_SHA256)
check(h.trim_photo_forward_product('candidate',photo_runtime)==runtime['product.php'])
check(h.sha256(related_runtime)==h.RELATED_PRODUCT_CURRENT_SHA256)
check(h.photo_forward_product('candidate',related_runtime)==photo_runtime)
for variant,prior_product in [('candidate',related_runtime),
                              ('cta-prior',h.related_product_without_cta(related_runtime)),
                              ('related-prior',h.related_prior_product(related_runtime))]:
    current_product=h.photo_forward_product(variant,prior_product)
    check(h.sha256(current_product)==h.PHOTO_PRODUCT_COMPARISON_HASHES[variant][1])
    check(h.photo_prior_product(variant,current_product)==prior_product)
    for altered in (prior_product,current_product+b'changed',current_product[:-1]):
        rejected(lambda:h.photo_prior_product(variant,altered))
    for altered in (current_product,prior_product+b'changed',prior_product[:-1]):
        rejected(lambda:h.photo_forward_product(variant,altered))
    trimmed_product=h.trim_photo_forward_product(variant,current_product)
    check(h.sha256(trimmed_product)==h.TRIM_PHOTO_COMPARISON_HASHES[variant][1])
    check(h.trim_photo_prior_product(variant,trimmed_product)==current_product)
    for altered in (current_product,trimmed_product+b'changed',trimmed_product[:-1]):
        rejected(lambda:h.trim_photo_prior_product(variant,altered))
    for altered in (trimmed_product,current_product+b'changed',current_product[:-1]):
        rejected(lambda:h.trim_photo_forward_product(variant,altered))
candidate = {p: h.storage_identity.restore(p, data) for p, data in runtime.items()}
controls = {p: h.shipping_identity.later_heading_preimage(p, data) for p, data in candidate.items()}
for variant, source in {
        'baseline': h.browser_notification_baseline(baseline),
        'cart-parent-restored': h.cart_restoration(controls, baseline),
        'residual-restored': h.residual_restoration(controls),
}.items():
    rendered = h.browser_form_readiness(variant, source)
    check({p for p in source if rendered[p] != source[p]} == set(h.FORM_READINESS_ANCHORS))
    check(b'enableSavedSearchNotifyForms(content);' in rendered['products.php'])
    check(b'20261121-form-ready' in rendered['includes/footer.php'])
    check((h.GBP_FOOTER_LINE in rendered['includes/footer.php']) == (variant == 'cart-parent-restored'))
    public_link = h.shipping_identity.MANUALS_FOOTER_LINE
    same_shell = h.browser_manuals_link(variant, rendered, runtime['includes/footer.php'])
    check({p for p in rendered if same_shell[p] != rendered[p]} == {'includes/footer.php'})
    check(same_shell['includes/footer.php'].count(public_link) == 1)
    cart_shell = h.browser_checkout_cart(variant, same_shell, runtime['cart.php'])
    check({p for p in same_shell if same_shell[p] != cart_shell[p]} == {'cart.php'})
    check(h.sha256(cart_shell['cart.php']) == h.BROWSER_CART_COMPARISON_HASHES[variant][1])
    rejected(lambda:h.browser_checkout_cart(variant, cart_shell, runtime['cart.php']))
    rejected(lambda:h.browser_checkout_cart(variant, same_shell, runtime['cart.php']+b'changed'))
    rejected(lambda:h.browser_checkout_cart(variant, dict(same_shell, **{'cart.php':same_shell['cart.php']+b'changed'}), runtime['cart.php']))
    contact_runtime=h.related_prior_product(related_runtime)
    contact_shell=h.browser_listing_contact(variant,cart_shell,contact_runtime)
    check({p for p in cart_shell if contact_shell[p]!=cart_shell[p]}=={'product.php'})
    check(h.sha256(contact_shell['product.php'])==h.BROWSER_CONTACT_COMPARISON_HASHES[variant][1])
    cta,prior=h.contact_cta_block()
    check(contact_shell['product.php'].count(cta)==1 and contact_shell['product.php'].replace(cta,prior,1)==cart_shell['product.php'])
    check(h.sha256(h.pre_contact_product(contact_runtime))==h.CONTACT_CTA_PRIOR_SHA256)
    rejected(lambda:h.browser_listing_contact(variant,contact_shell,contact_runtime))
    rejected(lambda:h.browser_listing_contact(variant,cart_shell,contact_runtime+b'changed'))
    rejected(lambda:h.browser_listing_contact(variant,dict(cart_shell,**{'product.php':cart_shell['product.php']+b'changed'}),contact_runtime))
    rejected(lambda:h.pre_contact_product(h.pre_contact_product(contact_runtime)))
    rejected(lambda:h.pre_contact_product(contact_runtime[:-1]))
    related_shell=h.browser_related_inventory(variant,contact_shell,related_runtime,runtime['includes/product-merchandising.php'])
    check({p for p in contact_shell if contact_shell[p]!=related_shell[p]}=={'product.php','includes/product-merchandising.php'})
    hashes=h.BROWSER_RELATED_COMPARISON_HASHES[variant]
    check(h.sha256(related_shell['product.php'])==hashes[1])
    check(h.sha256(related_shell['includes/product-merchandising.php'])==hashes[3])
    check(h.sha256(h.related_prior_product(related_runtime))==h.CONTACT_CTA_RUNTIME_SHA256)
    check(h.sha256(h.related_product_without_cta(related_runtime))==h.RELATED_WITHOUT_CTA_SHA256)
    rejected(lambda:h.related_prior_product(contact_runtime))
    rejected(lambda:h.related_prior_product(related_runtime+b'changed'))
    rejected(lambda:h.related_product_without_cta(related_runtime[:-1]))
    rejected(lambda:h.browser_related_inventory(variant,related_shell,related_runtime,runtime['includes/product-merchandising.php']))
    rejected(lambda:h.browser_related_inventory(variant,contact_shell,related_runtime,runtime['includes/product-merchandising.php']+b'changed'))
    rejected(lambda:h.browser_related_inventory(variant,dict(contact_shell,**{'includes/product-merchandising.php':contact_shell['includes/product-merchandising.php']+b'changed'}),related_runtime,runtime['includes/product-merchandising.php']))

    check(same_shell['includes/footer.php'].count(h.shipping_identity.SUPPORT_FOOTER_NEW) == 2)
    check(same_shell['includes/footer.php'].replace(public_link, b'', 1).replace(
        h.shipping_identity.SUPPORT_FOOTER_NEW,h.shipping_identity.SUPPORT_FOOTER_OLD) == rendered['includes/footer.php'])
    for altered in (same_shell,dict(rendered, **{'includes/footer.php':rendered['includes/footer.php']+b'changed'})):
        rejected(lambda:h.browser_manuals_link(variant,altered,runtime['includes/footer.php']))
    rejected(lambda:h.browser_manuals_link(variant,rendered,runtime['includes/footer.php'].replace(public_link,public_link.replace(b'Manuals',b'Other'))))
    for path in h.FORM_READINESS_ANCHORS:
        for bad in [source[path]+b'changed', rendered[path]]:
            rejected(lambda: h.browser_form_readiness(variant, dict(source, **{path: bad})))

# Quantity overlay pins precede the generic integration-file exception.
main_bytes=(suite.parents[1]/'public/js/main.js').read_bytes()
pre_storage=h.storage_identity.restore("public/js/main.js",main_bytes,strict=True)
pre_quantity=h.restore_pre_quantity_main(pre_storage)
check(h.sha256(pre_quantity)==h.QUANTITY_BEFORE_SHA256)
for bad_main in [pre_quantity, pre_storage+b'changed', pre_storage+h.QUANTITY_GUARD,
                 pre_storage.replace(b'Number.isFinite(newQuantity)',b'Number.isNaN(newQuantity)')]:
    rejected(lambda:h.restore_pre_quantity_main(bad_main))

# The historical heading identity admits only the exact menu palette change.
native_focus_css = (suite.parents[1] / 'public/css/style.css').read_bytes()
select_css = h.restore_pre_native_select_focus(native_focus_css)
check(h.sha256(select_css) == h.SELECT_CONTRAST_SHA256)
check(h.sha256(h.heading_identity_bytes('public/css/style.css', native_focus_css)) == h.CATALOG_SCROLL_BEFORE_SHA256)
for changed_css in [select_css, native_focus_css+b'\n', native_focus_css.replace(b'transition-property:',b'transition:',1)]:
    rejected(lambda: h.restore_pre_native_select_focus(changed_css))
navbar_css = h.restore_pre_select_contrast(select_css)
check(h.sha256(navbar_css) == h.NAVBAR_PALETTE_SHA256)
check(h.sha256(h.heading_identity_bytes('public/css/style.css', select_css)) == h.CATALOG_SCROLL_BEFORE_SHA256)
for changed_css in [navbar_css, select_css + b'\n', select_css.replace(b'#a0a0a0', b'#a0a0a1', 1)]:
    rejected(lambda: h.restore_pre_select_contrast(changed_css))
prior_css = h.restore_pre_navbar_palette(navbar_css)
check(h.sha256(prior_css) == h.CATALOG_SCROLL_AFTER_SHA256)
check(h.sha256(h.heading_identity_bytes('public/css/style.css', navbar_css)) == h.CATALOG_SCROLL_BEFORE_SHA256)
for changed_css in [prior_css, navbar_css + b'\n', navbar_css.replace(b'border-color: ButtonText', b'border-color: Canvas', 1)]:
    rejected(lambda: h.restore_pre_navbar_palette(changed_css))

# The historical heading identity admits only the exact responsive markup.
home = (suite.parents[1] / 'index.php').read_bytes()
prior_home = h.restore_pre_responsive_hero(home)
check(h.sha256(prior_home) == h.HERO_BEFORE_SHA256)
check(h.heading_identity_bytes('index.php', home) == prior_home)
for changed_home in [prior_home, home + b'\n', home.replace(b'900w', b'800w', 1)]:
    rejected(lambda: h.restore_pre_responsive_hero(changed_home))

# One valid synthetic mapping, then exactly one changed path per negative test.
synthetic={path:('synthetic candidate '+path).encode() for path in baseline}
synthetic_manifest=copy.deepcopy(manifest)
for entry in synthetic_manifest['files']:entry['candidate_sha256']=h.sha256(synthetic[entry['path']])
h.verify_candidate(synthetic_manifest,synthetic);check(True)
for path in baseline:
    changed=dict(synthetic);changed[path]=baseline[path]
    rejected(lambda:h.verify_candidate(synthetic_manifest,changed))
cart_candidate=dict(baseline)
cart_candidate['cart.php']=baseline['cart.php'].replace(b'<h4 class="h5 fw-bold text-center mb-3">Popular Parts Shoppers Are Viewing</h4>',b'<h2 class="h5 fw-bold text-center mb-3">Popular Parts Shoppers Are Viewing</h2>')
for path,changes in manifest['residual_changes'].items():
    for old,new,code in changes:
        cart_candidate[path]=cart_candidate[path].replace(old.encode(),new.encode())
restored=h.cart_restoration(cart_candidate,baseline)
check(h.residual_restoration(restored,verify=False)==baseline)
check(restored['includes/ebay-seller-rating.php']==cart_candidate['includes/ebay-seller-rating.php'])
for path,changes in manifest['residual_changes'].items():
    for old,new,code in changes:
        check(h.residual_restoration(cart_candidate,verify=False)[path].count(old.encode())==1)
        bad=dict(cart_candidate);bad[path]=bad[path].replace(new.encode(),b'missing')
        rejected(lambda:h.residual_restoration(bad,verify=False))
bad=dict(cart_candidate);bad['cart.php']+=b'changed';rejected(lambda:h.cart_restoration(bad,baseline))

# Exact clipboard delta is normalized for historical heading identity only.
actual_help_product=(suite.parents[1]/'product.php').read_bytes()
product=h.shipping_identity.restore_pre_shipping_return_help('product.php',actual_help_product)
check(h.sha256(product)==h.shipping_identity.PRODUCT_PRESENTATION_AFTER)
for bad in [product,actual_help_product+b'changed',actual_help_product[:-1]]:
    rejected(lambda:h.shipping_identity.restore_pre_shipping_return_help('product.php',bad))
previous_product=h.restore_pre_gallery_focus(h.restore_pre_live_checkout_product(product))
check(h.sha256(previous_product)==h.shipping_identity.HASHES['product.php'][0])
check(h.sha256(h.shipping_identity.restore('product.php',previous_product))==h.GALLERY_FIXED_SHA256)
check(h.sha256(h.restore_pre_gallery_selection(product))==h.SHARE_FIXED_SHA256)
restored_product=h.heading_identity_bytes('product.php',product)
check(h.sha256(restored_product)==h.SHARE_PREIMAGE_SHA256)
check(h.heading_identity_bytes('other.php',product)==product)
check(h.heading_identity_bytes('product.php',restored_product)==restored_product)
product_manifest={'files':[next(e for e in manifest['files'] if e['path']=='product.php')]}
h.verify_candidate(product_manifest,{'product.php':product});check(True)
for mutation in [restored_product, product+h.SHARE_NEW, product.replace(b"execCommand('copy')",b"execCommand('cut')"), product+b'changed',product.replace(b'Clipboard copy was not accepted',b'changed'),product.replace(b'<h2',b'<h4',1)]:
    rejected(lambda:h.verify_candidate(product_manifest,{'product.php':mutation}))
check(h.heading_identity_bytes('product.php',product+b'changed')==product+b'changed')

row=lambda key:{'key':key,'visual':[{'text':'Synthetic heading','visible':True,'style':{'fontSize':'20px'},'rect':{'x':0,'y':0,'width':100,'height':20}}]}
empty={'rows':[row(k) for k in sorted(h.EXPECTED_KEYS)],'semantic_failures':[],'infrastructure_failures':[]}
reports={name:copy.deepcopy(empty) for name in h.VARIANTS}
required=['HOME_CATEGORY','HOME_FEATURE','CATALOG_CARD','CATALOG_EMPTY','PRODUCT_SECTION','FOOTER','CART_PARENT','SHARED_CARD']
reports['baseline']['semantic_failures']=[{'code':c} for c in required+sorted(h.RESIDUAL_CODES)]
reports['residual-restored']['semantic_failures']=[{'code':c} for c in sorted(h.RESIDUAL_CODES)]
reports['cart-parent-restored']['semantic_failures']=[{'code':'CART_PARENT'}]
check(h.evaluate_reports(reports)==[])
# Separate causal CTA proof rejects unexpected changes without altering the
# original historical comparison or its existing report mutation cases.
product_keys=sorted(k for k in h.EXPECTED_KEYS if k.startswith('product-'))
def cta_row(key,added):
    upstream={'text':'Upstream','tag':'H2','visible':True,'style':{'fontSize':'20px'},'rect':{'x':0,'y':0,'width':100,'height':20}}
    downstream={'text':'Downstream','tag':'H2','visible':True,'style':{'fontSize':'20px'},'rect':{'x':0,'y':100+(63 if added else 0),'width':100,'height':20}}
    return {'key':key,'visual':[upstream,downstream],'listingCTA':[{'visible':True,'href':'/contact?part=1','rect':{'x':0,'y':50,'height':47,'width':100},'marginTop':16,'marginBottom':0}] if added else [],'overflow':False}
causal_prior={'rows':[cta_row(k,False) for k in product_keys],'semantic_failures':[],'infrastructure_failures':[]}
causal_current={'rows':[cta_row(k,True) for k in product_keys]}
check(h.evaluate_contact_causal(causal_prior,causal_current)==[])
for mutation in ('missing','href','visibility','nonvertical','unexpected-offset','style','overflow'):
    altered=copy.deepcopy(causal_current)
    row=altered['rows'][0]
    if mutation=='missing':row['listingCTA']=[]
    elif mutation=='href':row['listingCTA'][0]['href']='/contact?part=2'
    elif mutation=='visibility':row['listingCTA'][0]['visible']=False
    elif mutation=='nonvertical':row['visual'][1]['rect']['width']=102
    elif mutation=='unexpected-offset':row['visual'][1]['rect']['y']+=2
    elif mutation=='style':row['visual'][1]['style']['fontSize']='22px'
    elif mutation=='overflow':row['overflow']=True
    check(bool(h.evaluate_contact_causal(causal_prior,altered)))
# Independent related-only negative controls. The original compare_visuals
# and CTA causal fixtures above retain every original predicate.
def related_row(key,added):
    delta=30 if '1440' in key else 53
    width=430
    def heading(text,y,w=100):
        return {'text':text,'tag':'H3','visible':True,'style':{'fontSize':'20px'},'rect':{'x':0,'y':y,'width':w,'height':20}}
    label='Other available parts' if added else 'Popular Parts Shoppers Also View'
    names=['Synthetic test part 02','Synthetic test part 03','Synthetic test part 04'] if added else ['Synthetic test part 10','Synthetic test part 11','Synthetic test part 12']
    ids=['2','3','4'] if added else ['10','11','12']
    rows=[heading('Upstream',0),heading(label,100,width+(191 if added and '1440' in key else 0))]
    rows += [heading(title,200+i*30+(delta if added else 0)) for i,title in enumerate(names)]
    rows.append(heading('Downstream',400+(delta if added else 0)))
    return {'key':key,'visual':rows,'overflow':False,'listingCTA':[{'href':'/contact?part=1','visible':True,'rect':{'x':0,'y':25,'width':100,'height':47},'marginTop':16,'marginBottom':0}],
        'relatedInventory':{'label':label,'section':{'x':0,'y':90,'width':100,'height':300+(delta if added else 0)},
            'help':{'text':'Suggestions use listed identifiers or catalog categories when available, not confirmed vehicle fitment.','rect':{'x':0,'y':120,'width':100,'height':delta-8},'marginTop':8,'marginBottom':0,'visible':True} if added else None,
            'cards':[{'id':id,'text':title} for id,title in zip(ids,names)]}}
related_prior={'rows':[related_row(k,False) for k in product_keys],'semantic_failures':[],'infrastructure_failures':[]}
related_current={'rows':[related_row(k,True) for k in product_keys]}
check(h.evaluate_related_causal(related_prior,related_current)==[])
for mutation in ('label','ids','help','shift','upstream','cta','style','overflow'):
    altered=copy.deepcopy(related_current);row=altered['rows'][0]
    if mutation=='label':row['relatedInventory']['label']='Wrong'
    elif mutation=='ids':row['relatedInventory']['cards'][0]['id']='9'
    elif mutation=='help':row['relatedInventory']['help']['visible']=False
    elif mutation=='shift':row['visual'][-1]['rect']['y']+=2
    elif mutation=='upstream':row['visual'][0]['rect']['y']+=2
    elif mutation=='cta':row['listingCTA'][0]['href']='/contact?part=2'
    elif mutation=='style':row['visual'][2]['style']['fontSize']='22px'
    elif mutation=='overflow':row['overflow']=True
    check(bool(h.evaluate_related_causal(related_prior,altered)))
for variant in ['baseline','residual-restored']:
    for code in (set(required)|h.RESIDUAL_CODES if variant=='baseline' else h.RESIDUAL_CODES):
        bad=copy.deepcopy(reports);bad[variant]['semantic_failures']=[f for f in bad[variant]['semantic_failures'] if f['code']!=code]
        check(bool(h.evaluate_reports(bad)))
bad=copy.deepcopy(reports);bad['residual-restored']['semantic_failures'].append({'code':'FOOTER'});check(bool(h.evaluate_reports(bad)))
for variant in h.VARIANTS:
    bad=copy.deepcopy(reports);bad[variant]['rows'][0]['visual'].append(copy.deepcopy(bad[variant]['rows'][0]['visual'][0]));check(bool(h.evaluate_reports(bad)))
for variant in reports:
    for mutation in ['missing','duplicate','infra','unknown_key']:
        bad=copy.deepcopy(reports)
        if mutation=='missing':bad[variant]['rows'].pop()
        if mutation=='duplicate':bad[variant]['rows'][-1]=bad[variant]['rows'][0]
        if mutation=='unknown_key':bad[variant]['rows'][0]['key']='unknown'
        if mutation=='infra':bad[variant]['infrastructure_failures']=['blocked request']
        check(bool(h.evaluate_reports(bad)))
bad=copy.deepcopy(reports);bad['candidate']['semantic_failures']=[{'code':'FOOTER'}];check(bool(h.evaluate_reports(bad)))
bad=copy.deepcopy(reports);bad['baseline']['semantic_failures']=[];check(bool(h.evaluate_reports(bad)))
bad=copy.deepcopy(reports);bad['baseline']['semantic_failures'].append({'code':'TARGET_EXPOSED'});check(bool(h.evaluate_reports(bad)))
bad=copy.deepcopy(reports);bad['cart-parent-restored']['semantic_failures']=[];check(bool(h.evaluate_reports(bad)))
bad=copy.deepcopy(reports);bad['cart-parent-restored']['semantic_failures'].append({'code':'FOOTER'});check(bool(h.evaluate_reports(bad)))
check(h.php_diagnostics('[date] 127.0.0.1 [200]: GET /products')==[])
for message in ['PHP Warning: test','PHP Fatal error: test','PHP Deprecated: test','Uncaught Error: test','SQLSTATE[HY000]: test']:
    check(bool(h.php_diagnostics(message)))
for field,value in [('text','changed'),('visible',False),('style',{'fontSize':'40px'}),('rect',{'x':0,'y':0,'width':102,'height':20})]:
    bad=copy.deepcopy(reports);bad['candidate']['rows'][0]['visual'][0][field]=value;check(bool(h.evaluate_reports(bad)))

base={'entries':[{'path':'src/runtime.php','mode':'100644','type':'blob','sha':'base'}]}
tree={'src/runtime.php':{'mode':'100644','type':'blob','sha':'base'}}
tree.update({p:{'mode':'100644','type':'blob','sha':'reviewed'} for p in h.INTEGRATION_PATHS})
tree.update(copy.deepcopy(h.REVIEWED_OVERLAY))
h.verify_tree(base,tree,{});check(True)
for path in h.REVIEWED_OVERLAY:
    for field,value in [("sha","0"*40),("mode","100755"),("type","tree")]:
        bad=copy.deepcopy(tree);bad[path][field]=value;rejected(lambda:h.verify_tree(base,bad,{}))
    bad=copy.deepcopy(tree);del bad[path];rejected(lambda:h.verify_tree(base,bad,{}))
for path,entry in [('src/runtime.php',{'mode':'100644','type':'blob','sha':'drift'}),('tests/unreviewed.php',{'mode':'100644','type':'blob','sha':'new'})]:
    bad=copy.deepcopy(tree);bad[path]=entry;rejected(lambda:h.verify_tree(base,bad,{}))
bad=copy.deepcopy(tree);del bad['src/runtime.php'];rejected(lambda:h.verify_tree(base,bad,{}))
bad=copy.deepcopy(tree);del bad[next(iter(h.INTEGRATION_PATHS))];rejected(lambda:h.verify_tree(base,bad,{}))
bad=copy.deepcopy(tree);bad[next(iter(h.INTEGRATION_PATHS))]['mode']='120000';rejected(lambda:h.verify_tree(base,bad,{}))

# Own temporary synthetic SQLite only; no application source is executed.
with tempfile.TemporaryDirectory(prefix='heading-helper-unit-') as tmp:
    site=Path(tmp);(site/'database').mkdir();database=site/'database/flipandstrip.db'
    with h.fixture_database(database) as db:
        db.execute('CREATE TABLE products(id INTEGER PRIMARY KEY,name TEXT,sku TEXT,created_at TEXT,updated_at TEXT,ebay_item_id TEXT)')
        db.execute('CREATE TABLE orders(id INTEGER PRIMARY KEY)')
        db.execute("INSERT INTO products VALUES(1,'Synthetic test part','TEST-1','2026-09-30','2026-09-30',NULL)")
    h.seed_seller(site)
    with h.fixture_database(database) as db:
        seller=db.execute('SELECT seller_name,feedback_score,positive_feedback_percent FROM ebay_seller_rating_cache WHERE store_name=?',('synthetic-heading-store',)).fetchone()
        check(seller==('Synthetic Heading Seller',123,99.8))
    rejected(lambda:h.seed_seller(site))
    h.seed_recommendations(site)
    with h.fixture_database(database) as db:
        check(db.execute('SELECT count(*) FROM products').fetchone()[0]==40)
        check('created_at' in {row[1] for row in db.execute('PRAGMA table_info(orders)')})
    rejected(lambda:h.seed_recommendations(site))
    seed=site/'seed.sqlite'
    with h.fixture_database(database) as source,h.fixture_database(seed) as target:source.backup(target)
    with h.fixture_database(database) as db:
        db.execute('PRAGMA journal_mode=WAL');db.execute('DELETE FROM products WHERE id>1')
    h.restore_database(seed,database)
    with h.fixture_database(database) as db:check(db.execute('SELECT count(*) FROM products').fetchone()[0]==40)
    (site/'sessions').mkdir();(site/'sessions/sess_synthetic').write_text('synthetic')
    (site/'security.sqlite').write_text('synthetic');(site/'growth.sqlite-wal').write_text('synthetic')
    h.reset_ephemeral_state(site)
    check(not list((site/'sessions').iterdir()) and not (site/'security.sqlite').exists() and not (site/'growth.sqlite-wal').exists())
print(json.dumps({'checks':checks,'passed':True,'scope':'pure identity/report/policy and synthetic SQLite helper tests; no application/browser/server execution'}))
