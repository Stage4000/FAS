"""Disposable storefront fixture. No production database, emails, payments or sync calls."""
from pathlib import Path
import json, os, re, shutil, socket, sqlite3, subprocess, sys, tempfile, time
from datetime import datetime, timezone
import urllib.request, urllib.error

ROOT = Path(__file__).resolve().parents[1]
with socket.socket() as listener:
    listener.bind(("127.0.0.1",0))
    PORT=listener.getsockname()[1]
ORIGIN="http://127.0.0.1:"+str(PORT)
BASE = Path(tempfile.mkdtemp(prefix="fas-seo-presentation-"))
SITE = BASE / "site"
SITE.mkdir()
for folder in ["src", "includes", "public", "api", "scripts"]:
    shutil.copytree(ROOT / folder, SITE / folder, ignore=shutil.ignore_patterns(
        "config.php", "config.local.php", "config.production.php", "uploads", "*.log", "*.db", "*.sqlite"))
for name in ["product.php", "products.php", "index.php", "cart.php", "checkout.php", "google-merchant-feed.php", "contact.php", "about.php"]:
    shutil.copy2(ROOT / name, SITE / name)
shutil.copy2(ROOT / "src/config/config.example.php", SITE / "src/config/config.php")
(SITE / "src/integrations/EbayAPI.php").write_text("""<?php namespace FAS\\Integrations;
class EbayAPI {
    public function __construct($config) {}
    public function getStoreCategoriesHierarchical(){return [];}
    public function getStoreCategories(){return [];}
}
""")
(SITE / "database").mkdir()
(SITE / "gallery").mkdir()
for name in ["logo.png", "FLIPANDSTRIP.COM_d00a_018a.jpg"]:
    if (ROOT / "gallery" / name).is_file():
        shutil.copy2(ROOT / "gallery" / name, SITE / "gallery" / name)
if (ROOT / "gallery/favicons").is_dir():
    shutil.copytree(ROOT / "gallery/favicons", SITE / "gallery/favicons")
# The official keyboard sparse checkout deliberately has no inventory
# photo. Use the same independent synthetic RGB image as the full synthetic
# suite when unavailable, without writing into the checkout or weakening
# responsive-image assertions. An explicitly materialized source is retained.
source_photo=SITE/"gallery/FLIPANDSTRIP.COM_d00a_018a.jpg"
if not source_photo.is_file():
    subprocess.run(["php","-r",
        '$im=imagecreatetruecolor(1280,960); imagefill($im,0,0,imagecolorallocate($im,60,90,120)); imagejpeg($im,$argv[1],90); imagedestroy($im);',
        str(source_photo)],check=True)
shutil.copy2(source_photo, SITE/"gallery/default.jpg")
source="/gallery/FLIPANDSTRIP.COM_d00a_018a.jpg"
with sqlite3.connect(SITE / "database/flipandstrip.db") as db:
    db.executescript((ROOT / "tests/fixtures/security-catalog.sql").read_text())
    # Synthetic saved banner: read-only presentation must replace the historical contact
    # address in visible sanitized HTML without rewriting the saved message.
    db.execute("""CREATE TABLE banners(id INTEGER PRIMARY KEY,message TEXT,bg_color TEXT,text_color TEXT,
        link_url TEXT,link_text TEXT,is_dismissible INTEGER,is_active INTEGER,sort_order INTEGER,
        show_countdown INTEGER,countdown_end TEXT,starts_at TEXT,ends_at TEXT)""")
    legacy_banner = 'Email <a href="mailto:FLIPANDSTRIPCYCLES@GMAIL.COM">FLIPANDSTRIPCYCLES@GMAIL.COM</a>'
    db.execute("INSERT INTO banners VALUES(1,?,'danger','white',NULL,NULL,1,1,0,0,NULL,NULL,NULL)",(legacy_banner,))
    notes="Synthetic QA description, not real product information.\n" + "\n".join(
        "Long fixture note %d. Check visible product details, photos, price, condition and availability." % i for i in range(40))
    db.execute("UPDATE products SET description=?,image_url=?,images=?,model='N/A',condition_name='New with tags'",
               [notes, source, json.dumps([source, "/gallery/default.jpg"])])
    row=dict(zip([r[1] for r in db.execute("PRAGMA table_info(products)")], db.execute("SELECT * FROM products").fetchone()))
    row.update(id=2, name="Synthetic sold out part", sku="TEST-2", quantity=0, model="2203143", condition_name="Used")
    db.execute("INSERT INTO products(%s) VALUES(%s)" % (",".join(row),",".join("?"*len(row))), list(row.values()))
    for pid,photos in [(3,[]),(4,[source]),(5,['']),(6,['   '])]:
        row.update(id=pid,name='Synthetic image case '+str(pid),sku='IMAGE-'+str(pid),quantity=1,image_url='   ' if pid==6 else None,images=json.dumps(photos))
        db.execute("INSERT INTO products(%s) VALUES(%s)" % (",".join(row),",".join("?"*len(row))),list(row.values()))

env=os.environ.copy()
env["FAS_SECURITY_DB_PATH"]=str(BASE / "private/security.sqlite")
env["FAS_GROWTH_DB_PATH"]=str(BASE / "private/growth.sqlite")
env.pop("FAS_TRUSTED_PROXY_CIDRS",None)
build=subprocess.check_output(["php",str(SITE / "scripts/build-responsive-images.php"),"--inventory","--limit=100"],env=env,text=True)
# Independent route mapping for PHP's development server, not production routing.
router=BASE/"router.php"
router.write_text("""<?php
$p=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(preg_match('~^/product/([0-9]+)(?:/[^/]+)?$~',$p,$m)){$_GET['id']=$m[1];require $_SERVER['DOCUMENT_ROOT'].'/product.php';return true;}
if(in_array($p,['/products','/cart','/checkout','/contact'],true)){require $_SERVER['DOCUMENT_ROOT'].$p.'.php';return true;}
if($p==='/without-animation-library'){
    $_SERVER['REQUEST_URI']='/products'; ob_start();require $_SERVER['DOCUMENT_ROOT'].'/products.php';$body=ob_get_clean();
    echo preg_replace('~<script src="https://unpkg.com/aos[^"]+"></script>~','',$body);return true;
}
return false;
""")
log=open(BASE/"server.log","w")
server=subprocess.Popen(["php","-d","disable_functions=mail","-S","127.0.0.1:"+str(PORT),"-t",str(SITE),str(router)],
    env=env,stdout=log,stderr=log,creationflags=getattr(subprocess,"CREATE_NO_WINDOW",0))
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args):return None
client=urllib.request.build_opener(NoRedirect)
def request(path):
    try:r=client.open(ORIGIN+path,timeout=15)
    except urllib.error.HTTPError as e:r=e
    with r:return r.status,dict(r.headers),r.read().decode()
rows=[]
def check(ok,message):
    if not ok:raise AssertionError(message)
    rows.append(message)
def product_schema(body):
    for match in re.findall(r'<script type="application/ld\+json">(.*?)</script>',body,re.S):
        value=json.loads(match)
        for node in value if isinstance(value,list) else [value]:
            if node.get("@type")=="Product":return node
    raise AssertionError("Product schema missing")
try:
    for attempt in range(40):
        if server.poll() is not None:raise RuntimeError("Fixture server did not start")
        try:request("/products");break
        except OSError:time.sleep(.1)
    for surface in ['/index.php','/contact.php','/about.php']:
        status,_,public=request(surface)
        check(status==200,surface+" contact presentation renders")
        check('mailto:support@flipandstrip.com' in public and 'mailto:FLIPANDSTRIPCYCLES@GMAIL.COM' not in public,
              surface+" displays the approved support mailto (not the historical address)")
        banner=re.search(r'<span class="banner-message">(.*?)</span>',public,re.S)
        check(banner and '<a href="mailto:support@flipandstrip.com">support@flipandstrip.com</a>' in banner[1],
              surface+" renders saved banner support label and destination")
        nodes=[]
        for match in re.findall(r'<script type="application/ld\+json">(.*?)</script>',public,re.S):
            val=json.loads(match)
            nodes.extend(val if isinstance(val,list) else [val])
        org=[n for n in nodes if n.get('@type')=='Organization']
        check(len(org)==1 and org[0].get('email')=='support@flipandstrip.com',
              surface+" organization metadata uses the same public address")
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        check(db.execute("SELECT message FROM banners WHERE id=1").fetchone()[0]==legacy_banner,
              "Public presentation never rewrites stored banner data")
    status,headers,body=request("/product/1/synthetic-test-part")
    check(status==200,"Product detail renders")
    check('href="/contact?part=1"' in body and 'Ask about this part' in body,
          "Public in-stock listing includes a contextual contact CTA")
    guide_link='href="/contact#shipping-returns"'
    check(guide_link+' class="d-inline-block mt-1">Shipping and return help</a>' in body,
          "Actual product links to direct shipping and returns help without altering item terms")
    code,_,checkout_help=request('/checkout')
    check(code==200 and guide_link+' class="alert-link">Shipping and return help</a>' in checkout_help,
          "Actual checkout guidance includes direct shipping/return help")
    for page in [body,checkout_help,request('/products')[2]]:
        check(guide_link+' class="text-white-50 text-decoration-none">Shipping and returns</a>' in page,
              "Shared storefront footer provides keyboard-native help link")
    code,_,guide=request('/contact')
    help_section=re.search(r'<section id="shipping-returns"[^>]*>(.*?)</section>',guide,re.S)
    check(code==200 and help_section and guide.count('id="shipping-returns"')==1 and guide.count('id="direct-support"')==1,
          "Shipping and returns help and existing direct support have unique fragment targets")
    check(all(text in help_section[1] for text in ['Rates are calculated at checkout before payment.','Eligible orders may be returned within 30 days.','Returns are not accepted for final-sale listings.','contact us before ordering.','ask about eligibility and next steps for your specific order.']),
          "Help repeats existing terms and invites specific support, not blanket eligibility")
    check('id="direct-support"' in help_section[1] and 'mailto:support@flipandstrip.com' in help_section[1] and 'sms:+14073085294' in help_section[1],
          "Existing direct support channels are included in the help section without a second navigation")
    check(not re.search(r'restock\w* fee|[0-9]+%|return labels?|return shipping (?:is|will be)',help_section[1],re.I),
          "No unsupported fee, label or return shipping procedure introduced")
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        before_policy=db.execute("SELECT * FROM products ORDER BY id").fetchall()
        columns=[r[1] for r in db.execute("PRAGMA table_info(products)")]
        item=dict(zip(columns,db.execute("SELECT * FROM products WHERE id=1").fetchone()))
        item.update(id=6419,sku="FW103 FAS",name="Synthetic final sale policy fixture")
        db.execute("INSERT INTO products(%s) VALUES(%s)"%( ",".join(item), ",".join("?"*len(item))),list(item.values()))
    try:
        code,_,final_page=request('/product/6419/synthetic-final-sale-policy-fixture')
        check(code==200 and 'Returns are not accepted for this item.' in final_page and guide_link in final_page and 'Eligible orders may be returned within 30 days.' not in final_page,
              "Exact own final sale remains item-specific even with general help link")
        with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
            db.execute("UPDATE products SET sku='SYNTHETIC-DRIFT' WHERE id=6419")
        code,_,review_page=request('/product/6419/synthetic-final-sale-policy-fixture')
        check(code==200 and "Contact us to confirm this item's return terms before ordering." in review_page and guide_link in review_page and 'Returns are not accepted for this item.' not in review_page,
              "SKU drift remains review-required; general link cannot substitute eligibility")
    finally:
        with sqlite3.connect(SITE/"database/flipandstrip.db") as db:db.execute("DELETE FROM products WHERE id=6419")
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        check(db.execute("SELECT * FROM products ORDER BY id").fetchall()==before_policy,
              "Help reads do not rewrite inventory")
    def inquiry_snapshot():
        with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
            return db.execute("SELECT * FROM products ORDER BY id").fetchall()
    inquiry_before=inquiry_snapshot()
    # Preserve the existing live contact-only disclosure, including attribution.
    contact_privacy_notice = ('To help prevent spam, we may keep your IP address and approximate country for up to 30 days. '
                              'No device location is requested. <a href="https://db-ip.com">IP Geolocation by DB-IP</a>.')
    status,_,contact=request('/contact?part=1')
    check(contact.count(contact_privacy_notice)==1,
          "Contextual contact retains the exact existing live privacy notice")
    check(status==200 and 'id="part-inquiry-context"' in contact and 'Synthetic test part' in contact
          and 'href="/product/1/synthetic-test-part"' in contact and 'TEST-1' in contact,
          "Actual Contact page resolves visible listing and SKU with return link")
    check('id="subject" name="subject" value="Part question: listing #1 (SKU TEST-1)" required' in contact,
          "Context pre-fills editable subject while preserving required field")
    check('id="message" name="message" rows="5" required></textarea>' in contact
          and 'id="contact-fields" disabled' in contact and 'action="/api/contact-form.php"' in contact,
          "Message stays blank; existing required input and guarded form submit unchanged")
    for query in ['', '?part=999999999', '?part%5B%5D=1', '?part=-1', '?part=1.5', '?part=2']:
        code,_,generic=request('/contact'+query)
        check(generic.count(contact_privacy_notice)==1,
              "Generic and invalid-context Contact retain existing privacy disclosure: "+query)
        check(code==200 and 'id="part-inquiry-context"' not in generic and 'Part question: listing #' not in generic,
              "Generic Contact never discloses invalid, missing or sold-out context: "+query)
    check(inquiry_snapshot()==inquiry_before,"Context GETs do not rewrite listing inventory")
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        original=db.execute("SELECT sku,name,show_on_website,is_active FROM products WHERE id=1").fetchone()
        hostile='<svg id="fixture-inquiry-boundary"> & quote'
        db.execute("UPDATE products SET sku=?,name=? WHERE id=1",(hostile,hostile))
    try:
        hostile_before=inquiry_snapshot()
        status,_,hostile_contact=request('/contact?part=1')
        check(status==200 and 'id="part-inquiry-context"' in hostile_contact
              and hostile not in hostile_contact and '&lt;svg id=&quot;fixture-inquiry-boundary&quot;&gt; &amp; quote' in hostile_contact,
              "Hostile listing identity is escaped in HTML and prefilled subject")
        check(inquiry_snapshot()==hostile_before,"Escaping inquiry context preserves original source identity")
        for field in ['show_on_website','is_active']:
            with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
                db.execute("UPDATE products SET "+field+"=0 WHERE id=1")
            status,_,private=request('/contact?part=1')
            check(status==200 and 'id="part-inquiry-context"' not in private
                  and 'fixture-inquiry-boundary' not in private and 'Part question: listing #' not in private,
                  "Contact withholds nonpublic product identity: "+field)
            with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
                db.execute("UPDATE products SET "+field+"=1 WHERE id=1")
    finally:
        with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
            db.execute("UPDATE products SET sku=?,name=?,show_on_website=?,is_active=? WHERE id=1",original)
    check(inquiry_snapshot()==inquiry_before,"Fixture identity restored after private and hostile cases")
    status,_,body=request("/product/1/synthetic-test-part")
    check(body.index('<h1')<body.index('class="product-gallery"')<body.index('class="product-purchase-column"')<body.index('class="product-details"'),"Mobile DOM prioritizes product identity and purchase controls")
    detail_section=body.split('class="product-details"',1)[1].split('</section>',1)[0]
    check(detail_section.count('Long fixture note ')==40,"All original listing notes retained")
    main=re.search(r'<img [^>]*id="main-product-image"[^>]*>',body,re.S)[0]
    check(all(x in main for x in ['srcset=','width=','height=','loading="eager"','fetchpriority="high"']),"Main image includes responsive options and dimensions, eager priority preserved")
    check('aria-label="Open full-size product photo"' in body and 'href="'+source+'"' in body,"Original photo remains directly accessible")
    check(body.count('class="product-thumbnail ')==2 and 'aria-pressed="true"' in body,"Gallery provides named native buttons with selection state")
    schema=product_schema(body)
    check(schema["offers"]["itemCondition"].endswith("/NewCondition") and "mpn" not in schema,"Schema normalizes explicit new condition and omits placeholder MPN")
    check(schema["image"][0].endswith(source) and "/responsive/" not in schema["image"][0],"Schema retains full quality source image")
    for pid in [3,5,6]:
        status,_,photo_missing=request('/product/'+str(pid)+'/synthetic-image-case-'+str(pid))
        check(status==200 and 'image' not in product_schema(photo_missing),'Missing source photo omits Product image metadata: '+str(pid))
        check('src="/gallery/default.jpg"' in photo_missing,'Visible no-photo fallback remains available: '+str(pid))
    status,_,gallery_only=request('/product/4/synthetic-image-case-4')
    check(status==200 and product_schema(gallery_only)['image']==['https://flipandstrip.com'+source],'Gallery-only source photo remains in Product metadata')
    status,_,sold=request("/product/2/synthetic-sold-out-part")
    check(status==200 and 'Out of stock</span>' in sold and 'In Stock</span>' not in sold,"Sold out page has truthful visible stock badge")
    check(product_schema(sold)["offers"]["availability"].endswith("/OutOfStock"),"Sold out schema agrees with display")
    buy=re.search(r'<button[^>]*product-buy-now[^>]*>',sold,re.S)[0]
    add=re.search(r'<button[^>]*product-detail-add-to-cart[^>]*>',sold,re.S)[0]
    check("disabled" in buy and "disabled" in add,"Sold out detail purchase controls disabled")
    check('href="/contact?part=2"' not in sold,"Sold out detail keeps general support without unavailable inquiry context")
    missing_status,_,missing=request("/product/999999999")
    check(missing_status==404,"Missing products remain 404")
    status,_,catalog=request("/products")
    check(status==200,"Catalog renders")
    for surface,html in [("product",body),("catalog",catalog),("missing product",missing)]:
        check(html.count('<main id="main-content" tabindex="-1">')==1 and html.count('</main>')==1,
              surface+" has one focusable main landmark")
        check(html.index('href="#main-content"')<html.index('<nav class="navbar')<html.index('<main id="main-content"'),
              surface+" skip link precedes repeated navigation and targets content")
        check(html.index('</main>')<html.index('id="newsletter-heading"'),
              surface+" main landmark excludes shared newsletter and footer")
    api=json.loads(request("/api/products.php")[2])
    check("html" in api,"API renders without warnings: "+str(api.get("message","OK")))
    markup=api["html"]
    for surface,b in [("server catalog",catalog),("API catalog",markup),("related products",body)]:
        check('/gallery/responsive/' in b and 'loading="lazy"' in b,surface+" includes responsive lazy images")
        buttons=re.findall(r'<button[^>]*class="[^"]*add-to-cart[^"]*"[^>]*>',b,re.S)
        target=[b for b in buttons if 'data-id="2"' in b]
        if surface=="related products":
            check(not target,"Available related inventory no longer recommends sold out parts")
        else:
            check(target and "disabled" in target[0],surface+" disables sold out purchase")
    status,_,feed=request("/google-merchant-feed.php")
    check(status==200 and "<g:condition>new</g:condition>" in feed,"Feed uses matching new condition")
    check("<g:mpn>N/A</g:mpn>" not in feed and "<g:mpn>2203143</g:mpn>" in feed,"Feed omits placeholders and retains real part number")
    check("/gallery/responsive/" not in feed and source in feed,"Feed retains original source photo")
    check("AOS.init" in request("/without-animation-library")[2],"Animation outage fixture retains guarded initialization")
    # Separate detail-price cases after existing catalog/SEO assertions so historical
    # fixture selection and related-inventory behavior remain independently tested.
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        db.execute("ALTER TABLE products ADD COLUMN website_override_cents")
        cols=[r[1] for r in db.execute("PRAGMA table_info(products)")]
        template=dict(zip(cols,db.execute("SELECT * FROM products WHERE id=1").fetchone()))
        cases=[(7,"INVALID_SYNTHETIC_OVERRIDE",2),(8,-3,0),(9,6599,2),(10,None,2)]
        for pid,override,quantity in cases:
            row=dict(template,id=pid,name="Synthetic detail price "+str(pid),sku="DETAIL-"+str(pid),
                     price=100,sale_price=75,website_override_cents=override,quantity=quantity,free_shipping=1)
            db.execute("INSERT INTO products(%s) VALUES(%s)" % (",".join(row),",".join("?"*len(row))),list(row.values()))
        before=db.execute("SELECT id,price,sale_price,website_override_cents,quantity FROM products WHERE id>=7 ORDER BY id").fetchall()
    for pid,override,quantity in cases:
        path="/product/%d/synthetic-detail-price-%d"%(pid,pid)
        status,_,detail=request(path)
        check(status==200,"Detail price case %d returns complete page"%pid)
        overview=detail.split('class="product-overview"',1)[1].split('</section>',1)[0]
        purchase=detail.split('class="product-purchase-column"',1)[1].split('</section>',1)[0]
        controls=re.findall(r'<(?:button|input)[^>]*(?:product-detail-add-to-cart|product-buy-now|quantity-input|decrease-qty|increase-qty)[^>]*>',purchase,re.S)
        schema=product_schema(detail)
        check(schema["sku"]=="DETAIL-%d"%pid and schema["name"]=="Synthetic detail price %d"%pid,"Identity retained %d"%pid)
        check(schema["image"][0].endswith(source) and 'id="main-product-image"' in detail,"Photos retained %d"%pid)
        check('<link rel="canonical" href="https://flipandstrip.com'+path+'"' in detail,"Canonical path retained %d"%pid)
        check('Long fixture note 0.' in detail and 'Condition' in detail,"Listing details retained %d"%pid)
        check(('In Stock</span>' in overview)==bool(quantity) and ('Out of stock</span>' in overview)==(not quantity),"Truthful stock %d"%pid)
        check(len(controls)==5,"Expected quantity/add/buy controls %d"%pid)
        if pid in [7,8]:
            check('Price unavailable' in overview and '$100.00' not in overview and '$75.00' not in overview and '$0.00' not in overview,"Unavailable price without fallback %d"%pid)
            check('offers' not in schema and 'price' not in schema,"No fabricated structured Offer %d"%pid)
            check(all('disabled' in control and 'data-price=' not in control for control in controls),"No purchasable priced control %d"%pid)
            check('data-shipping-estimator' not in purchase and 'window.FAS_PRODUCT_DATA = ' not in detail,"No price-based estimate or product-price event %d"%pid)
            check('INVALID_SYNTHETIC_OVERRIDE' not in detail and not re.search(r'<meta [^>]*(?:Price: \$0|Price: \$75|Price: \$100)',detail),"Invalid raw/stale metadata absent %d"%pid)
        else:
            expected="65.99" if pid==9 else "75.00"
            check('$'+expected in overview and schema['offers']['price']==expected,"Valid canonical price %d"%pid)
            check(all('disabled' not in control for control in controls) and any('data-price="'+str(float(expected)).rstrip('0').rstrip('.')+'"' in control for control in controls),"Valid controls enabled at canonical price %d"%pid)
            check('data-shipping-estimator' in purchase and 'window.FAS_PRODUCT_DATA = ' in detail,"Valid estimator and product event retained %d"%pid)
            check(schema['offers']['availability'].endswith('/InStock') and 'shippingDetails' in schema['offers'],"Valid availability and free shipping facts retained %d"%pid)
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        check(db.execute("SELECT id,price,sale_price,website_override_cents,quantity FROM products WHERE id>=7 ORDER BY id").fetchall()==before,"Detail rendering never rewrites authoritative price or inventory")
    # Related inventory must not depend on a small recent/popular sample. All
    # rows below are synthetic; public identities, source data and stock stay intact.
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        template=dict(zip([r[1] for r in db.execute("PRAGMA table_info(products)")],
                          db.execute("SELECT * FROM products WHERE id=1").fetchone()))
        template.update(description="Related synthetic fixture notes",manufacturer="Fixture brand",model="EXACT-44",
                        ebay_store_cat1_id=111,ebay_store_cat2_id=112,ebay_store_cat3_id=113,
                        ebay_store_cat1_name="Root fixture",ebay_store_cat2_name="Assembly fixture",
                        ebay_store_cat3_name="Shared leaf name",is_active=1,show_on_website=1,quantity=1,
                        created_at="2024-01-01",website_override_cents=None)
        def related_fixture(pid,**changes):
            item=dict(template,id=pid,sku="REL-%d"%pid,name="Synthetic related %d"%pid,**{})
            item.update(changes)
            db.execute("INSERT INTO products(%s) VALUES(%s)" % (",".join(item),",".join("?" for _ in item)),list(item.values()))
        related_fixture(9100,quantity=0)
        related_fixture(9101)
        related_fixture(9102,model="DIFFERENT")
        related_fixture(9103,model="DIFFERENT",ebay_store_cat1_id=211,ebay_store_cat2_id=212,ebay_store_cat3_id=213,
                        manufacturer="Different brand",created_at="2026-12-02")
        related_fixture(9104,model="DIFFERENT",ebay_store_cat3_id=114)
        related_fixture(9105,quantity=0,created_at="2026-12-03")
        related_fixture(9106,show_on_website=0,created_at="2026-12-03")
        related_fixture(9107,is_active=0,created_at="2026-12-03")
        related_fixture(9108,website_override_cents="invalid",created_at="2026-12-03")
        # More than one bounded SQL page of unusable exact-price candidates.
        for rid in range(9300,9355):
            related_fixture(rid,website_override_cents="invalid",created_at="2026-12-03")
        for rid in range(9200,9225):
            related_fixture(rid,manufacturer="Different brand",model="DIFFERENT",
                            ebay_store_cat1_id=211,ebay_store_cat2_id=212,ebay_store_cat3_id=213,
                            created_at="2026-12-%02d"%(rid-9199))
        related_before=db.execute("SELECT * FROM products ORDER BY id").fetchall()
    status,_,related_detail=request('/product/9100/synthetic-related-9100')
    check(status==200 and product_schema(related_detail)["offers"]["availability"].endswith("/OutOfStock"),
          "Sold reference remains a truthful public out-of-stock listing")
    related_section=related_detail.split('Related Inventory',1)[1].split('</section>',1)[0]
    related_ids=[int(x) for x in re.findall(r'data-id="(\d+)"',related_section)]
    check(related_ids==[9101,9102,9104],
          "Exact source identifier outside recent sample first, followed by deepest shared category ancestry: "+str(related_ids))
    check('Other available parts' in related_section and 'Popular Parts Shoppers Also View' not in related_section
          and "not confirmed vehicle fitment" in related_section,
          "Alternative section describes available inventory, not inferred co-view or compatibility")
    check('data-price=' in related_section and 'Price unavailable' not in related_section and 'Out of stock' not in related_section,
          "Only actually available price-valid alternatives are offered")
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        check(db.execute("SELECT * FROM products ORDER BY id").fetchall()==related_before,"Related inventory never rewrites source rows")
    status,_,repeat_related=request('/product/9100/synthetic-related-9100')
    repeat_ids=[int(x) for x in re.findall(r'data-id="(\d+)"',repeat_related.split('Related Inventory',1)[1].split('</section>',1)[0])]
    check(status==200 and repeat_ids==related_ids,"Related inventory order remains stable on repeated request")
    # An empty available catalog must not fabricate alternatives; the
    # sold reference itself remains visible. Only the disposable fixture is changed.
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        quantities=db.execute("SELECT id,quantity FROM products").fetchall()
        db.execute("UPDATE products SET quantity=0")
    try:
        status,_,empty_related=request('/product/9100/synthetic-related-9100')
        check(status==200 and 'Related Inventory' not in empty_related and product_schema(empty_related)["offers"]["availability"].endswith("/OutOfStock"),
              "No available alternatives: hide section, retain truthful sold reference")
    finally:
        with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
            db.executemany("UPDATE products SET quantity=? WHERE id=?",[(qty,pid) for pid,qty in quantities])
            check(db.execute("SELECT * FROM products ORDER BY id").fetchall()==related_before,"Fixture quantities restored exactly")
    # Source gallery normalization must agree between the actual public card,
    # detail, Product schema and Merchant feed; no remote image is fetched.
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        template=dict(zip([r[1] for r in db.execute("PRAGMA table_info(products)")],
                          db.execute("SELECT * FROM products WHERE id=1").fetchone()))
        upper='HTTPS://example.invalid/Upper.jpg'
        second='https://example.invalid/Second.jpg'
        cases=[
            (9400,None,json.dumps([None,42,{"bad":"not-a-photo"},upper,second]),[upper,second]),
            (9401,upper,json.dumps([second,upper]),[upper,second]),
            (9402,None,json.dumps({"0":upper,"1":second}),[]),
            (9403,source,json.dumps([second,source]),['https://flipandstrip.com'+source,second]),
        ]
        for pid,main,images,expected in cases:
            item=dict(template,id=pid,name='Synthetic photo parity %d'%pid,sku='PHOTO-%d'%pid,
                      quantity=1,image_url=main,images=images,website_override_cents=None)
            db.execute("INSERT INTO products(%s) VALUES(%s)"%(",".join(item),",".join("?" for _ in item)),list(item.values()))
        photo_before=db.execute("SELECT * FROM products ORDER BY id").fetchall()
    import xml.etree.ElementTree as ET
    for pid,main,images,expected in cases:
        status,_,photo_detail=request('/product/%d/synthetic-photo-parity-%d'%(pid,pid))
        check(status==200,"Malformed gallery does not break detail: "+str(pid))
        schema=product_schema(photo_detail)
        main_tag=re.search(r'<img [^>]*id="main-product-image"[^>]*>',photo_detail,re.S)[0]
        hero_href=re.search(r'<a [^>]*href="([^"]+)"[^>]*aria-label="Open full-size product photo"[^>]*>',photo_detail,re.S)
        if expected:
            expected_hero=(source if pid==9403 else expected[0])
            check(hero_href and hero_href[1]==expected_hero and (expected_hero in main_tag or pid==9403),
                  "Detail selected hero is exact valid source "+str(pid))
            absolute_hero=expected[0].replace('HTTPS://','https://',1)
            check('property="og:image" content="'+absolute_hero+'"' in photo_detail,
                  "OG image resolves valid HTTP scheme without inventing local URL "+str(pid))
            schema_order=expected if pid==9400 else list(reversed(expected))
            check(schema['image']==schema_order,
                  "Product schema retains valid original gallery order "+str(pid))
            thumb_order=[source if x=='https://flipandstrip.com'+source else x for x in schema_order]
            thumbs=re.findall(r'<button [^>]*class="product-thumbnail [^"]*"[^>]*>',photo_detail,re.S)
            check([re.search(r'data-full="([^"]+)"',x)[1] for x in thumbs]==thumb_order
                  and len([x for x in thumbs if 'aria-pressed="true"' in x])==1
                  and expected_hero in next(x for x in thumbs if 'aria-pressed="true"' in x),
                  "Gallery order and single selected hero preserved "+str(pid))
            status,_,listing=request('/products?search=PHOTO-%d'%pid)
            card=json.loads(request('/api/products.php?search=PHOTO-%d'%pid)[2])['html']
            for surface,markup in [('catalog',listing),('ajax',card)]:
                target=[x for x in re.findall(r'<button[^>]*add-to-cart[^>]*>',markup,re.S) if 'data-id="%d"'%pid in x]
                check(status==200 and len(target)==1 and 'data-image="'+expected_hero+'"' in target[0],
                      surface+" selects same actual source hero "+str(pid))

        else:
            check('image' not in schema and 'src="/gallery/default.jpg"' in main_tag,
                  "Malformed JSON object is not a gallery; placeholder display only")
    status,_,xml=request('/google-merchant-feed.php')
    check(status==200,"Merchant feed renders malformed galleries without warnings")
    root=ET.fromstring(xml)
    ns={'g':'http://base.google.com/ns/1.0'}
    items={item.findtext('g:id',namespaces=ns):item for item in root.findall('.//item')}
    for pid,main,images,expected in cases:
        item=items.get('PHOTO-%d'%pid)
        if expected:
            check(item is not None and [item.findtext('g:image_link',namespaces=ns)]+[x.text for x in item.findall('g:additional_image_link',ns)]==expected,
                  "Merchant preserves exact selected hero and ordered full source URLs "+str(pid))
            check(item.findtext('g:availability',namespaces=ns)=='in_stock' and item.findtext('g:condition',namespaces=ns)=='new',
                  "Merchant offer identity and availability/condition unchanged "+str(pid))
        else:
            check(item is not None and item.findtext('g:image_link',namespaces=ns)=='https://flipandstrip.com/gallery/default.jpg' and not item.findall('g:additional_image_link',ns),
                  "Legacy no-photo feed fallback retained, not counted as source photo")
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        check(db.execute("SELECT * FROM products ORDER BY id").fetchall()==photo_before,
              "Photo normalization does not modify source catalog")
    # Surrounding whitespace is an input boundary, not part of a source path.
    # Existing catalog cards and feed already trim it. Exercise real detail,
    # schema, both card routes, feed order and unchanged imported source rows.
    trimmed='https://example.invalid/trim.jpg'
    whitespace_cases=[
        (9410,' '+trimmed+' ',json.dumps([second,' '+trimmed+' ']),[second,trimmed],[trimmed,second]),
        (9411,None,json.dumps([None,' ', ' '+trimmed+' ', ' '+second+' ']),[trimmed,second],[trimmed,second]),
        (9412,'  ',json.dumps([None,' ',42]),[],[]),
    ]
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        for pid,main,images,schema_order,feed_order in whitespace_cases:
            item=dict(template,id=pid,name='Synthetic whitespace photo %d'%pid,sku='PHOTO-%d'%pid,
                      quantity=1,image_url=main,images=images,website_override_cents=None)
            db.execute("INSERT INTO products(%s) VALUES(%s)"%(",".join(item),",".join("?" for _ in item)),list(item.values()))
        whitespace_before=db.execute("SELECT * FROM products ORDER BY id").fetchall()
    for pid,main,images,schema_order,feed_order in whitespace_cases:
        status,_,detail=request('/product/%d/synthetic-whitespace-photo-%d'%(pid,pid))
        check(status==200,"Whitespace source detail responds "+str(pid))
        schema=product_schema(detail)
        hero=re.search(r'<a [^>]*href="([^"]+)"[^>]*aria-label="Open full-size product photo"[^>]*>',detail,re.S)
        thumbs=re.findall(r'<button [^>]*class="product-thumbnail [^"]*"[^>]*>',detail,re.S)
        check([re.search(r'data-full="([^"]+)"',x)[1] for x in thumbs]==schema_order,
              "Whitespace boundary preserves original gallery order "+str(pid))
        if feed_order:
            check(hero and hero[1]==trimmed and schema['image']==schema_order
                  and 'property="og:image" content="'+trimmed+'"' in detail,
                  "Detail hero, OG and Product schema agree on trimmed actual URL "+str(pid))
            pressed=[x for x in thumbs if 'aria-pressed="true"' in x]
            check(len(pressed)==1 and trimmed in pressed[0],"Only trimmed displayed hero selected "+str(pid))
        else:
            check(hero and hero[1]=='/gallery/default.jpg' and 'image' not in schema and not thumbs,
                  "Whitespace-only source retains existing placeholder, not a source photo")
        _,_,listing=request('/products?search=PHOTO-%d'%pid)
        cards=json.loads(request('/api/products.php?search=PHOTO-%d'%pid)[2])['html']
        for surface,markup in [('catalog',listing),('ajax',cards)]:
            target=[x for x in re.findall(r'<button[^>]*add-to-cart[^>]*>',markup,re.S) if 'data-id="%d"'%pid in x]
            expected_hero=trimmed if feed_order else '/gallery/default.jpg'
            check(len(target)==1 and 'data-image="'+expected_hero+'"' in target[0],
                  surface+" matches detail whitespace handling "+str(pid))
    status,_,xml=request('/google-merchant-feed.php')
    check(status==200,"Merchant feed renders whitespace fixtures without warnings")
    items={item.findtext('g:id',namespaces=ns):item for item in ET.fromstring(xml).findall('.//item')}
    for pid,main,images,schema_order,feed_order in whitespace_cases:
        item=items.get('PHOTO-%d'%pid)
        expected=feed_order or ['https://flipandstrip.com/gallery/default.jpg']
        check(item is not None and [item.findtext('g:image_link',namespaces=ns)]+[x.text for x in item.findall('g:additional_image_link',ns)]==expected,
              "Merchant stable ID, trimmed lead and ordered source pictures "+str(pid))
        check(item.findtext('g:availability',namespaces=ns)=='in_stock' and item.findtext('g:condition',namespaces=ns)=='new',
              "Whitespace input leaves Merchant offer condition/quantity unchanged "+str(pid))
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        check(db.execute("SELECT * FROM products ORDER BY id").fetchall()==whitespace_before,
              "Whitespace display normalization does not mutate imported rows")
    # Marketplace-only legacy return/payment template and DDU import. The actual
    # product route, structured description and Merchant feed must agree; no DB
    # writes are permitted on read. A separate published description bypasses cleanup.
    template = ("Payment\nShipping\nReturns\nPayPal is the preferred payment method.\n"
                "We ship every day Monday - Friday.\nWe hope you will love your purchase, however if you need to return it, "
                "we have a 30 day return policy. If the item was ordered by mistake or no fault of ours there is a 20 percent "
                "restocking fee.\nPowerful eBay listing templates by 3Dsellers")
    international = (">>> INTERNATIONAL CUSTOMERS , If you decide to use eBay International Standard ShippingPLEASE "
                     "understand eBay international standard delivery is a Delivered Duties Unpaid (DDU) shipping solution—"
                     "buyers won’t pay duties and tax at checkout on eBay, but may have to pay the carrier for duties and tax on delivery.")
    condition = "Synthetic item facts: NO SHIM; includes fixture bracket AB-123."
    carrier = "Shipping Carrier Notice: We reserve the right to add signature required to any order."
    raw = condition + "\n" + template + "\n" + international + "\n" + carrier
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        # This maintained fixture is also imported with --keep by the independent
        # editorial HTTP suite. Preserve its exact row and uninitialized schema.
        prior_row=db.execute("SELECT * FROM products WHERE id=1").fetchone()
        prior_copy_fields=db.execute("SELECT description,source FROM products WHERE id=1").fetchone()
        schema_snapshot=db.execute("SELECT type,name,tbl_name,sql FROM sqlite_master ORDER BY type,name").fetchall()
        check(not any(name.startswith('product_content_') for _,name,_,_ in schema_snapshot),
              "Shared fixture starts marketplace cases with uninitialized editorial storage")
        db.execute("UPDATE products SET description=?,source='ebay' WHERE id=1", (raw,))
        copy_before=db.execute("SELECT * FROM products WHERE id=1").fetchone()
    status,_,detail=request("/product/1/synthetic-test-part")
    details=detail.split('class="product-details"',1)[1].split('</section>',1)[0]
    description=product_schema(detail)["description"]
    status_feed,_,xml=request("/google-merchant-feed.php")
    items={item.findtext('g:id',namespaces=ns):item for item in ET.fromstring(xml).findall('.//item')}
    feed_description=items["TEST-1"].findtext('description')
    check(status==200 and status_feed==200,"Real product and Merchant surfaces render policy copy fixture")
    for surface,content in [('visible notes', details),('Product schema',description),('Merchant feed',feed_description)]:
        check(all(text not in content for text in ['3Dsellers','20 percent restocking fee','checkout on eBay']),
              surface+" removes only attributed marketplace policy blocks")
        check('NO SHIM' in content and 'AB-123' in content and 'signature required' in content,
              surface+" retains item condition and generic shipping notice")
    check(feed_description==description,"Merchant and Product schema descriptions match after marketplace cleanup")
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        check(db.execute("SELECT * FROM products WHERE id=1").fetchone()==copy_before,
              "Actual storefront and feed reading leaves imported row byte-for-byte unchanged")
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        db.execute("UPDATE products SET source='manual' WHERE id=1")
        manual_before=db.execute("SELECT * FROM products WHERE id=1").fetchone()
    status,_,detail=request("/product/1/synthetic-test-part")
    details=detail.split('class="product-details"',1)[1].split('</section>',1)[0]
    status_feed,_,xml=request("/google-merchant-feed.php")
    items={item.findtext('g:id',namespaces=ns):item for item in ET.fromstring(xml).findall('.//item')}
    check(status==200 and status_feed==200 and "3Dsellers" in details and "3Dsellers" in product_schema(detail)["description"]
          and "3Dsellers" in items["TEST-1"].findtext("description"),
          "Actual manual-source product, schema and feed preserve exact new template instead of assuming it was imported")
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        check(db.execute("SELECT * FROM products WHERE id=1").fetchone()==manual_before,
              "Manual source record remains unchanged by storefront/feed reads")
        db.execute("UPDATE products SET source='ebay' WHERE id=1")
        check(db.execute("SELECT * FROM products WHERE id=1").fetchone()==copy_before,
              "Fixture import source restores exact preimage")
    # Deliberately published editorial content is not processed as an import, even
    # if it happens to quote exactly the source template in a reviewed explanation.
    editorial = json.dumps({"description": raw, "seo_title": "Reviewed fixture item",
                            "seo_description": "Reviewed synthetic listing only"}, ensure_ascii=False)
    subprocess.run(["php", "-r",
                    'require $argv[1]; $db=new PDO("sqlite:".$argv[2]); FAS\\Utils\\ProductContent::install($db);',
                    str(SITE/"src/utils/ProductContent.php"), str(SITE/"database/flipandstrip.db")],check=True)
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        db.execute("INSERT INTO product_content_reviews(product_id,draft_json,published_json,updated_at) VALUES(1,?,?,?)",
                   (editorial,editorial,"synthetic"))
    status,_,detail=request("/product/1/synthetic-test-part")
    details=detail.split('class="product-details"',1)[1].split('</section>',1)[0]
    status_feed,_,xml=request("/google-merchant-feed.php")
    items={item.findtext('g:id',namespaces=ns):item for item in ET.fromstring(xml).findall('.//item')}
    check(status==200 and status_feed==200 and "3Dsellers" in details and "3Dsellers" in items["TEST-1"].findtext("description"),
          "Real storefront and feed preserve deliberate published editorial instead of cleaning it")
    with sqlite3.connect(SITE/"database/flipandstrip.db") as db:
        check(db.execute("SELECT published_json FROM product_content_reviews WHERE product_id=1").fetchone()[0] == editorial,
              "Editorial storage remains byte-for-byte unchanged after actual HTTP reads")
        check(db.execute("SELECT * FROM products WHERE id=1").fetchone()==copy_before,
              "Published overlay read still does not mutate imported row")
        # Remove only the two tables this disposable test initialized (and
        # its index, which is deleted with the history table), then restore the
        # prior shared source row before downstream integration tests reuse it.
        db.execute("DROP TABLE product_content_history")
        db.execute("DROP TABLE product_content_reviews")
        db.execute("UPDATE products SET description=?,source=? WHERE id=1",prior_copy_fields)
        check(db.execute("SELECT * FROM products WHERE id=1").fetchone()==prior_row,
              "Marketplace fixture restores exact prior shared inventory row")
        check(db.execute("SELECT type,name,tbl_name,sql FROM sqlite_master ORDER BY type,name").fetchall()==schema_snapshot,
              "Marketplace fixture restores exact uninitialized editorial schema")
    # Real product, schema and feed dispatcher check. The private fixture uses a
    # synthetic product with the exact scoped ID/SKU, not the actual seller's
    # source fields. First demonstrate the production map refuses that drift.
    # Then change only the one rule's pins in the disposable copied SITE (never
    # the checkout) to exercise the exact PHP dispatcher with synthetic evidence.
    import hashlib
    heading_id=5684
    heading_sku='285921563804'
    heading='HARLEY DAVIDSON XL 883 1200 SPORTSTER 04-06 CLUTCH DERBY CHROME COVER # 34742-04'
    replacement_body='Synthetic fixture item; NO SHIM. Broken mount, nonfunctional ignition.\nShipping Carrier Notice: signature required.\n'
    heading_prefix=heading+'\n'
    heading_raw=heading_prefix+replacement_body
    source_path=SITE/'src/utils/Seo.php'
    original_php=source_path.read_bytes()
    source_db=SITE/'database/flipandstrip.db'
    with sqlite3.connect(source_db) as db:
        assert db.execute('SELECT count(*) FROM products WHERE id=? OR sku=?',(heading_id,heading_sku)).fetchone()[0]==0
        heading_row=dict(zip([r[1] for r in db.execute('PRAGMA table_info(products)')],db.execute('SELECT * FROM products WHERE id=1').fetchone()))
        heading_row.update(id=heading_id,sku=heading_sku,name='Synthetic heading fixture',source='ebay',description=heading_raw,model='FIXTURE-HEADING',condition_name='Used',quantity=2,is_active=1,show_on_website=1)
        db.execute('INSERT INTO products(%s) VALUES(%s)'%(','.join(heading_row),','.join('?'*len(heading_row))),list(heading_row.values()))
        heading_before=db.execute('SELECT * FROM products WHERE id=?',(heading_id,)).fetchone()
    def restart_heading_fixture():
        global server
        # Each exact copied source transition gets a fresh PHP process, so
        # hosted opcache/timestamp checks cannot retain stale fixture bytecode.
        server.terminate()
        server.wait(timeout=10)
        server=subprocess.Popen(["php","-d","disable_functions=mail","-S","127.0.0.1:"+str(PORT),"-t",str(SITE),str(router)],
            env=env,stdout=log,stderr=log,creationflags=getattr(subprocess,"CREATE_NO_WINDOW",0))
        for attempt in range(40):
            if server.poll() is not None: raise RuntimeError("Heading fixture server did not start")
            try:
                if request("/products")[0]==200: return
            except OSError: pass
            time.sleep(.1)
        raise RuntimeError("Heading fixture server not ready")
    try:
        def heading_surfaces():
            code,_,body=request('/product/5684/synthetic-heading-fixture')
            check(code==200,'Exact scoped fixture product route renders')
            d=body.split('class="product-details"',1)[1].split('</section>',1)[0]
            schema=product_schema(body)
            fcode,_,feed=request('/google-merchant-feed.php')
            check(fcode==200,'Exact scoped fixture Merchant feed renders')
            item=next(x for x in ET.fromstring(feed).findall('.//item') if x.findtext('g:id',namespaces=ns)==heading_sku)
            return d,schema,item
        before_details,before_schema,before_feed=heading_surfaces()
        check(heading in before_details and heading in before_schema['description'] and heading in before_feed.findtext('description'),
              'Actual production source rules refuse synthetic source snapshot drift')
        source_hash=subprocess.check_output(['php','-r',
            'require $argv[1]; $db=new PDO("sqlite:".$argv[2]); $q=$db->prepare("SELECT * FROM products WHERE id=?");$q->execute([$argv[3]]); echo FAS\\Utils\\ProductContent::sourceHash($q->fetch(PDO::FETCH_ASSOC));',
            str(SITE/'src/utils/ProductContent.php'),str(source_db),str(heading_id)],text=True)
        assert re.fullmatch('[a-f0-9]{64}',source_hash)
        prefix_bytes=heading_prefix.encode()
        rule=("        %d => ['sku'=>'%s','source_hash'=>'%s','prefix_bytes'=>%d,'prefix_sha'=>'%s','heading'=>'%s'],"%
              (heading_id,heading_sku,source_hash,len(prefix_bytes),hashlib.sha256(prefix_bytes).hexdigest(),heading)).encode()
        exact_rule=re.compile(rb"^        5684 => \['sku'=>'285921563804','source_hash'=>'[a-f0-9]{64}','prefix_bytes'=>[0-9]+,'prefix_sha'=>'[a-f0-9]{64}','heading'=>'HARLEY DAVIDSON XL 883 1200 SPORTSTER 04-06 CLUTCH DERBY CHROME COVER # 34742-04'\],$",re.M)
        matches=list(exact_rule.finditer(original_php))
        assert len(matches)==1,'Expected exact one current published rule preimage in disposable copy'
        revised=exact_rule.sub(lambda _:rule,original_php)
        assert revised!=original_php and revised.replace(rule,matches[0].group(0),1)==original_php
        source_path.write_bytes(revised)
        # A separate exact PHP CLI invocation also proves the local test row
        # and source pins agree before restarting the actual HTTP fixture.
        cli_copy=subprocess.check_output(["php","-r",
            'require $argv[1]; $db=new PDO("sqlite:".$argv[2]); $q=$db->prepare("SELECT * FROM products WHERE id=?");$q->execute([$argv[3]]); echo FAS\\Utils\\Seo::sourceStorefrontDescription($q->fetch(PDO::FETCH_ASSOC));',
            str(source_path),str(source_db),str(heading_id)],text=True)
        check(cli_copy==replacement_body,"Independent CLI exact synthetic source/prefix pins preserve full remainder")
        restart_heading_fixture()
        after_details,after_schema,after_feed=heading_surfaces()
        for surface,content in [('product notes',after_details),('Product schema',after_schema['description']),('Merchant',after_feed.findtext('description'))]:
            check(heading not in content,surface+' removes exact unrelated heading')
            check(all(t in content for t in ['NO SHIM','Broken mount','nonfunctional ignition','signature required']),
                  surface+' retains item disclosures')
        check(after_schema['description']==after_feed.findtext('description'),'Actual positive scoped header cleanup agrees across Product schema and feed')
        check({k:v for k,v in before_schema.items() if k!='description'}=={k:v for k,v in after_schema.items() if k!='description'},
              'Actual heading-only cleanup leaves Product schema identity, offer and photos unchanged')
        check([(e.tag,e.text) for e in before_feed if e.tag!='description']==[(e.tag,e.text) for e in after_feed if e.tag!='description'],
              'Actual heading-only cleanup leaves Merchant non-description fields unchanged')
        with sqlite3.connect(source_db) as db:
            check(db.execute('SELECT * FROM products WHERE id=?',(heading_id,)).fetchone()==heading_before,
                  'Actual synthetic positive read leaves every source field unchanged')
            db.execute('UPDATE products SET description=? WHERE id=?',(heading_raw+'Later seller update.',heading_id))
        drift_details,drift_schema,drift_feed=heading_surfaces()
        check(heading in drift_details and heading in drift_schema['description'] and heading in drift_feed.findtext('description'),
              'Changed source snapshot fails closed across all actual public surfaces')
    finally:
        source_path.write_bytes(original_php)
        assert source_path.read_bytes()==original_php
        with sqlite3.connect(source_db) as db:
            db.execute('DELETE FROM products WHERE id=?',(heading_id,))
            assert db.execute('SELECT count(*) FROM products WHERE id=?',(heading_id,)).fetchone()[0]==0
        # Restore the original source process too, including the shared --keep
        # fixture consumed by the independent editorial HTTP acceptance suite.
        restart_heading_fixture()
    if "--policy-browser" in sys.argv:
        subprocess.run(["node",str(ROOT/"tests/keyboard-browser/shipping-return-help-browser.cjs"),ORIGIN],check=True)
    report={"date":datetime.now(timezone.utc).isoformat(),"scope":"local synthetic fixture only","origin":ORIGIN,"checks":len(rows),"passed":rows,"image_builds":[json.loads(l) for l in build.splitlines() if l],
            "fixture":str(BASE),"server_pid":server.pid,"production_verified":False}
    # Preserve the existing local audit report when its directory exists.
    # Hosted keyboard sparse checkout has no audit directory: use the
    # disposable fixture for the file, while the same JSON is printed to CI.
    audit=ROOT/"audit"
    report_path=(audit if audit.is_dir() else BASE)/"seo-presentation-local.json"
    report_path.write_text(json.dumps(report,indent=2)+"\n")
    print(json.dumps(report,indent=2))
except:
    print("Fixture diagnostics:",BASE)
    server.terminate();server.wait(timeout=10)
    raise
finally:
    if "--keep" not in sys.argv:
        server.terminate();server.wait(timeout=10);log.close()
