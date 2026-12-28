"""Editorial integration checks use disposable inventory, credentials and no external writes."""
from pathlib import Path
import contextlib, html, http.cookiejar, importlib.util, io, json, re, shutil, sqlite3, subprocess, sys
import urllib.request, urllib.error, urllib.parse
from datetime import datetime, timezone

ROOT=Path(__file__).resolve().parents[1]
sys.dont_write_bytecode = True
keep="--keep" in sys.argv
# Reuse the maintained storefront fixture and its regression checks.
sys.argv.append("--keep")
spec=importlib.util.spec_from_file_location("presentation_fixture",ROOT/"tests/seo-presentation-http-test.py")
fixture=importlib.util.module_from_spec(spec)
with contextlib.redirect_stdout(io.StringIO()):
    spec.loader.exec_module(fixture)
sys.argv.pop()
SITE,BASE,ORIGIN=fixture.SITE,fixture.BASE,fixture.ORIGIN
shutil.copytree(ROOT/"admin",SITE/"admin",ignore=shutil.ignore_patterns(
    "config.php","config.json","settings.json","backups","exports","*.db","*.sqlite","*.log"))
# The dashboard's unrelated reporting tables are outside this fixture.
(SITE/"admin/index.php").write_text("<?php header('Location: product-quality.php', true, 303);")
dbfile=SITE/"database/flipandstrip.db"
password=subprocess.check_output(["php","-r",'echo password_hash("Local-test-only",PASSWORD_DEFAULT);'],text=True)
with sqlite3.connect(dbfile) as db:
    # The reused SEO fixture has already exercised its placeholder MPN. Give this
    # independent editorial fixture a real synthetic source identifier for the fitment queue.
    db.execute("UPDATE products SET model=? WHERE id=1",["SYNTHETIC-MPN-ONE"])
    db.execute("CREATE TABLE admin_users(id INTEGER PRIMARY KEY,username TEXT,password_hash TEXT,email TEXT,role TEXT,is_active INTEGER,last_login TEXT)")
    db.execute("INSERT INTO admin_users VALUES(9001,'content-fixture',?,'fixture@example.invalid','admin',1,NULL)",[password])

def client():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),fixture.NoRedirect)
admin=client()
def request(path,data=None,who=admin):
    if isinstance(data,dict):data=urllib.parse.urlencode(data).encode()
    req=urllib.request.Request(ORIGIN+path,data=data)
    try:r=who.open(req,timeout=15)
    except urllib.error.HTTPError as e:r=e
    with r:return r.status,dict(r.headers),r.read().decode()
rows=[]
def check(ok,message):
    if not ok:raise AssertionError(message)
    rows.append(message)
def field(body,name):
    return html.unescape(re.search(r'name="'+name+r'" value="([^"]*)"',body)[1])
def editor():
    status,headers,body=request("/admin/product-content.php?id=1")
    return body,{"csrf_token":field(body,"csrf_token"),"revision":field(body,"revision"),"source_hash":field(body,"source_hash")}
def post(payload):
    return request("/admin/product-content.php?id=1",payload)
path="/product/1/synthetic-test-part"
copy={"description":"Synthetic test part. "+("Verified fixture-only product details. "*8).strip(),
      "seo_title":"Reviewed fixture part | Flip and Strip",
      "seo_description":"Isolated review of the synthetic part, its included pieces and condition."}
try:
    check(request("/admin/product-content.php?id=1")[0]==302,"Anonymous editor redirects to login")
    csrf=field(request("/admin/login.php")[2],"csrf_token")
    check(request("/admin/login.php",{"username":"content-fixture","password":"Local-test-only","csrf_token":csrf})[0]==302,"Synthetic active admin signs in")
    status,headers,body=request("/admin/product-content.php?id=1")
    check(status==200 and '<fieldset disabled' in body and "private, no-store" in headers["Cache-Control"],"Uninitialized editor is read-only and private")
    check("NEW-backup.sqlite" in body,"Editor initialization hint requires a new private backup")
    body,tokens=editor()
    check(post({**tokens,**copy,"action":"draft"})[0]==503,"Direct POST cannot bypass uninitialized read-only editor")
    for payload in [None,{"command":"init"}]:
        check(request("/scripts/product-content-maintenance.php",payload)[0]==404,"Maintenance script cannot run over HTTP")
    with sqlite3.connect(dbfile) as db:
        check(db.execute("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE 'product_content_%'").fetchone()[0]==0,"HTTP reads and rejected writes never initialize editorial storage")
    check(request(path)[0]==200 and request("/google-merchant-feed.php")[0]==200,"Uninitialized storefront and feed remain available")
    backup_dir=BASE/"editorial-backups"
    backup_dir.mkdir(mode=0o700)
    backup=backup_dir/"before-init.sqlite"
    result=subprocess.check_output(["php",str(SITE/"scripts/product-content-maintenance.php"),"preflight"],env=fixture.env,text=True)
    check(json.loads(result)["installed"] is False,"CLI preflight confirms uninitialized storage without installing it")
    subprocess.check_call(["php",str(SITE/"scripts/product-content-maintenance.php"),"init",str(backup)],env=fixture.env,stdout=subprocess.DEVNULL)
    with sqlite3.connect(backup) as db:
        check(db.execute("PRAGMA integrity_check").fetchone()[0]=="ok" and db.execute("SELECT COUNT(*) FROM sqlite_master WHERE name LIKE 'product_content_%'").fetchone()[0]==0,"Verified private snapshot contains pre-initialization inventory")
    body,tokens=editor()
    check("<fieldset disabled" not in body,"Initialized editor allows drafts")
    check(post({**tokens,**copy,"action":"draft","csrf_token":"bad"})[0]==403,"Draft rejects invalid CSRF")
    check(post({**tokens,**copy,"action":"draft"})[0]==303,"Draft saves with CSRF")
    check(copy["description"] not in request(path)[2],"Draft is absent from public page")
    check("Draft only" in editor()[0],"Draft state shown")
    body,tokens=editor()
    check(post({**tokens,**copy,"action":"publish"})[0]==422,"Publication requires item verification")
    check(post({**tokens,**copy,"action":"publish","verified":"1"})[0]==403,"Publication requires password reauthentication")
    check(post({**tokens,**copy,"action":"publish","verified":"1","password":"incorrect"})[0]==403,"Wrong password cannot publish")
    check(post({**tokens,**copy,"action":"publish","verified":"1","password":"Local-test-only"})[0]==303,"Verified content publishes after reauthentication")
    body=request(path)[2]
    schema=fixture.product_schema(body)
    check(copy["description"] in body and "Long fixture note 0" not in body,"Reviewed description replaces public source notes")
    check(schema["description"]==copy["description"] and len(schema["description"])>160,"Schema carries complete reviewed description")
    check("<title>"+copy["seo_title"]+"</title>" in body and copy["seo_description"] in body,"Search overrides appear in page metadata")
    feed=request("/google-merchant-feed.php")[2]
    check(copy["description"] in feed,"Feed matches published description")
    check('https://flipandstrip.com/product/1/synthetic-test-part' in body,"Review preserves canonical URL")
    with sqlite3.connect(dbfile) as db:
        check("Long fixture note 0" in db.execute("SELECT description FROM products WHERE id=1").fetchone()[0],"Source text is preserved in inventory")
        check(db.execute("SELECT COUNT(*) FROM orders").fetchone()[0]==0,"Review does not create orders")
    # Evidence-bound facts reuse the review record and exact item identity.
    evidence_claims={
        "verified_fitment":"Synthetic 2024 model variant A only",
        "included_components":"Synthetic hardware included",
        "missing_components":"Synthetic retaining clip missing",
        "visible_damage":"Synthetic scratch < 2 mm",
        "fitment_evidence":"PRIVATE FITMENT REFERENCE FIXTURE-001",
        "condition_evidence":"PRIVATE CONDITION PHOTO FIXTURE-002",
    }
    visible_claims=[evidence_claims[k] for k in ("verified_fitment","included_components","missing_components")]
    private_references=[evidence_claims[k] for k in ("fitment_evidence","condition_evidence")]
    from xml.etree import ElementTree as ET
    def feed_items(value):
        return [ET.tostring(item) for item in ET.fromstring(value).findall("./channel/item")]
    feed_before=feed_items(feed)
    public_before=request(path,who=client())[2]
    def fitment_queue_includes_fixture():
        status,headers,quality=request("/admin/product-quality.php?issue=fitment_review&search=SYNTHETIC-MPN-ONE")
        check(status==200 and "private, no-store" in headers["Cache-Control"],"Fitment review queue remains authenticated and private")
        return 'product-content.php?id=1' in quality
    check(fitment_queue_includes_fixture(),"Legacy MPN and description alone still require fitment review")
    check('id="reviewed-listing-facts"' not in public_before,"Legacy MPN/condition never become verified evidence claims")
    body,tokens=editor()
    partial={**copy,"verified_fitment":evidence_claims["verified_fitment"]}
    check(post({**tokens,**partial,"action":"draft"})[0]==303,"Incomplete evidence-bound draft may be saved privately")
    check(evidence_claims["verified_fitment"] in editor()[0] and all(value not in request(path,who=client())[2] for value in visible_claims),
          "Private claim draft is not emitted")
    check(fitment_queue_includes_fixture(),"Private draft alone does not clear the fitment review queue")
    body,tokens=editor()
    check(post({**tokens,**partial,"action":"publish","verified":"1","verified_evidence":"1"})[0]==422,"Fitment publication requires its documented reference")
    missing_condition={**copy,**evidence_claims,"condition_evidence":""}
    check(post({**tokens,**missing_condition,"action":"publish","verified":"1","verified_evidence":"1"})[0]==422,"Condition and included/missing claims require their documented reference")
    malformed={**copy,**evidence_claims};malformed.pop("fitment_evidence")
    check(post({**tokens,**malformed,"fitment_evidence[]":"synthetic","action":"draft"})[0]==422,"Evidence fields reject array input")
    check(post({**tokens,**copy,**evidence_claims,"fitment_evidence":"<script>alert(1)</script>","action":"draft"})[0]==422,
          "Private evidence also rejects HTML")
    check(post({**tokens,**copy,**evidence_claims,"condition_evidence":"x"*1001,"action":"draft"})[0]==422,
          "Private evidence has a bounded length")
    check(post({**tokens,**copy,**evidence_claims,"action":"publish","verified":"1"})[0]==422,"Evidence claims require explicit additional attestation")
    check(post({**tokens,**copy,**evidence_claims,"action":"publish","verified":"1","verified_evidence":"1","csrf_token":"bad"})[0]==403,
          "Evidence claim publication still needs CSRF")
    check(post({**tokens,**copy,**evidence_claims,"action":"publish","verified":"1","verified_evidence":"1"})[0]==303,
          "Evidence claims publish through existing authenticated verified editor")
    evidence_page=request(path,who=client())[2]
    check('id="reviewed-listing-facts"' in evidence_page and 'Verified fitment' in evidence_page and 'Reviewed item notes' in evidence_page,
          "Public reviewed facts separated from original part number and description")
    check(all(value in evidence_page for value in visible_claims) and "Synthetic scratch &lt; 2 mm" in evidence_page,
          "Public reviewed claims are exact escaped statements")
    check(all(value not in evidence_page for value in private_references),"Private evidence references never appear in public HTML")
    check(not fitment_queue_includes_fixture(),"Published source-current, documented fitment clears only the fitment review queue")
    # Before synthetic requests that deliberately type the fixture reference as a
    # query, verify that publishing/reading the reviewed record never logs it.
    fixture_log=(BASE/"server.log").read_text()
    check(all(value not in fixture_log and urllib.parse.quote_plus(value) not in fixture_log for value in private_references),
          "Evidence publication and readback do not write private references into PHP logs")
    with sqlite3.connect(dbfile) as db:
        history=json.dumps(db.execute("SELECT * FROM product_content_history ORDER BY id").fetchall())
        check(all(value not in history for value in private_references),"Editorial audit contains only review metadata, never evidence references")
    check(fixture.product_schema(evidence_page)==schema, "Product schema remains exact, with no added unverified feed claims")
    for query in ["PRIVATE FITMENT REFERENCE FIXTURE-001","PRIVATE CONDITION PHOTO FIXTURE-002","Synthetic 2024 model variant A only"]:
        result=request("/products?"+urllib.parse.urlencode({"search":query}),who=client())
        check(result[0]==200 and "0 products found" in result[2],"Evidence and new facts do not alter storefront search matching")
    evidence_feed=request("/google-merchant-feed.php",who=client())[2]
    check(feed_items(evidence_feed)==feed_before and all(value not in evidence_feed for value in private_references+visible_claims),
          "All Merchant item output stays exact; private references and evidence claims are not added to feed")
    with sqlite3.connect(dbfile) as db:
        sku=db.execute("SELECT sku FROM products WHERE id=1").fetchone()[0]
        claim_review=db.execute("SELECT revision,published_json FROM product_content_reviews WHERE product_id=1").fetchone()
        check(all(json.loads(claim_review[1])[k]==value for k,value in evidence_claims.items()),
              "Documented evidence retained only in the separate review record")
        db.execute("UPDATE products SET sku='' WHERE id=1")
    try:
        check('id="reviewed-listing-facts"' not in request(path,who=client())[2], "Identity change immediately withholds evidence-bound claims")
        check(fitment_queue_includes_fixture(),"Missing SKU restores review queue with the concealed current source claims")
        _,fresh_tokens=editor()
        check(post({**fresh_tokens,**copy,**evidence_claims,"action":"publish","verified":"1","verified_evidence":"1"})[0]==422,
              "Missing SKU cannot establish an evidence-bound publication")
        with sqlite3.connect(dbfile) as db:
            check(db.execute("SELECT revision,published_json FROM product_content_reviews WHERE product_id=1").fetchone()==claim_review,
                  "Rejected identity publication does not mutate prior review")
    finally:
        with sqlite3.connect(dbfile) as db:
            db.execute("UPDATE products SET sku=? WHERE id=1",[sku])
    check('id="reviewed-listing-facts"' in request(path,who=client())[2],"Exact current source snapshot re-exposes its already reviewed claims")
    check(not fitment_queue_includes_fixture(),"Restoring the exact reviewed source clears its fitment warning again")
    body,tokens=editor()
    draft={**copy,"description":"Private replacement draft."}
    check(post({**tokens,**draft,"action":"draft"})[0]==303,"Further draft saves without withdrawing publication")
    check(copy["description"] in request(path)[2] and "Private replacement draft." not in request(path)[2],"Public page retains published revision")
    check('id="reviewed-listing-facts"' in request(path,who=client())[2],"Unpublished replacement draft does not withdraw reviewed facts")
    check(not fitment_queue_includes_fixture(),"A replacement private draft does not conceal published current fitment")
    check(post({**tokens,**draft,"action":"draft"})[0]==409,"Stale revision cannot overwrite another editor")
    check(post({**tokens,**copy,**evidence_claims,"action":"publish","verified":"1","verified_evidence":"1"})[0]==409,
          "Stale revision cannot publish evidence-bound claims")
    body,tokens=editor()
    with sqlite3.connect(dbfile) as db:db.execute("UPDATE products SET description='Changed synthetic source after import' WHERE id=1")
    status,_,conflict=post({**tokens,**copy,"action":"publish","verified":"1"})
    check(status==409 and field(conflict,"source_hash")==tokens["source_hash"],"Changed source rejects publication and preserves stale token")
    status,_,conflict=post({**tokens,**copy,**evidence_claims,"action":"publish","verified":"1","verified_evidence":"1"})
    check(status==409 and field(conflict,"source_hash")==tokens["source_hash"],"Changed source also rejects evidence publication and preserves stale token")
    check("Source changed" in editor()[0] and copy["description"] in request(path)[2],"Source changes flag review while preserving published corrections")
    stale_page=request(path,who=client())[2]
    check('id="reviewed-listing-facts"' not in stale_page and all(value not in stale_page for value in visible_claims+private_references), "Changed source leaves legacy published description but withholds all evidence-bound facts")
    quality=request("/admin/product-quality.php?issue=source_changed")[2]
    check("Synthetic test part" in quality and "Review content" in quality,"Quality dashboard exposes changed-source review")
    check(fitment_queue_includes_fixture(),"Stale published evidence returns to the fitment review queue")
    body,tokens=editor()
    check(post({**tokens,**copy,"action":"withdraw"})[0]==422,"Withdrawal requires explicit confirmation")
    check(post({**tokens,**copy,"action":"withdraw","confirm_withdraw":"1"})[0]==303,"Withdrawal returns to source on explicit request")
    check("Changed synthetic source after import" in request(path)[2] and copy["seo_title"] not in request(path)[2],"Withdrawal clears description and metadata overrides")
    check('id="reviewed-listing-facts"' not in request(path,who=client())[2],"Withdrawal removes any previously published evidence-bound facts")
    check(fitment_queue_includes_fixture(),"Withdrawn evidence again requires review")
    body,tokens=editor()
    invalid_status,_,invalid_body=post({**tokens,"description":"<script>alert(1)</script>","action":"draft"})
    check(invalid_status==422 and "&lt;script&gt;alert(1)&lt;/script&gt;" in invalid_body,"HTML content is rejected and escaped text remains available for correction")
    check(post({**tokens,"description":"x"*5001,"action":"draft"})[0]==422,"Description size is bounded")
    for role,active in [("viewer",1),("admin",0)]:
        with sqlite3.connect(dbfile) as db:db.execute("UPDATE admin_users SET role=?,is_active=? WHERE id=9001",[role,active])
        check(request("/admin/product-content.php?id=1")[0]==403 and post({**tokens,**copy,"action":"draft"})[0]==403,"Inactive or non-admin account cannot read or write reviews")
        check(post({**tokens,**copy,**evidence_claims,"action":"publish","verified":"1","verified_evidence":"1"})[0]==403,
              "Inactive or non-admin account also cannot publish evidence-bound facts")
    with sqlite3.connect(dbfile) as db:db.execute("UPDATE admin_users SET role='admin',is_active=1 WHERE id=9001")
    body,tokens=editor()
    check(post({**tokens,**copy,"action":"publish","verified":"1"})[0]==403,"Access revocation clears previous password confirmation")
    check(post({**tokens,**copy,"action":"publish","verified":"1","password":"Local-test-only"})[0]==303,"Restored administrator can confirm password again")
    check(copy["description"] in request(path,who=client())[2] and 'id="reviewed-listing-facts"' not in request(path,who=client())[2],
          "Legacy authorized publication does not create evidence-bound claims")
    # Independently revoke the freshly established confirmation and exercise
    # the evidence workflow, rather than reusing the legacy confirmation.
    with sqlite3.connect(dbfile) as db:db.execute("UPDATE admin_users SET role='viewer' WHERE id=9001")
    check(request("/admin/product-content.php?id=1")[0]==403,"Evidence reauth fixture revokes current administrative access")
    with sqlite3.connect(dbfile) as db:db.execute("UPDATE admin_users SET role='admin',is_active=1 WHERE id=9001")
    body,tokens=editor()
    check(post({**tokens,**copy,**evidence_claims,"action":"publish","verified":"1","verified_evidence":"1"})[0]==403,
          "Access revocation clears previous password confirmation for evidence publication")
    check(post({**tokens,**copy,**evidence_claims,"action":"publish","verified":"1","verified_evidence":"1","password":"Local-test-only"})[0]==303,
          "Restored administrator can confirm password again before evidence publication")
    with sqlite3.connect(dbfile) as db:
        valid=db.execute("SELECT published_json FROM product_content_reviews WHERE product_id=1").fetchone()[0]
        db.execute("UPDATE product_content_reviews SET published_json='corrupt' WHERE product_id=1")
    check(request(path)[0]==503 and request("/google-merchant-feed.php")[0]==503,"Corrupt editorial storage fails retriably without exposing stale source as reviewed")
    editor_status,_,editor_body=request("/admin/product-content.php?id=1")
    check(editor_status==503 and "<fieldset disabled" in editor_body,"Corrupt review storage disables editor mutations")
    status,headers,queue=request("/admin/product-quality.php?issue=editorial_unavailable")
    check(status==200 and 'private, no-store' in headers.get("Cache-Control","") and "Editorial evidence unavailable" in queue
          and 'product-content.php?id=1' in queue,"Corrupt item is explicitly flagged in authenticated quality queue instead of taking it down")
    check('product-content.php?id=3' not in queue,"Unavailable filter excludes unrelated inventory")
    check('Field completeness unavailable' in queue and 'excluded from the average' in queue,"Unknown editorial score cannot be represented by completeness percent")
    status,headers,all_queue=request("/admin/product-quality.php")
    check(status==200 and 'product-content.php?id=1' in all_queue and 'product-content.php?id=3' in all_queue,
          "Other quality-review work stays available alongside isolated corrupt record")
    check('product-content.php?id=1' not in request("/admin/product-quality.php?issue=ready")[2],
          "Corrupt editorial record cannot enter ready filter")
    with sqlite3.connect(dbfile) as db:
        check(db.execute("SELECT published_json FROM product_content_reviews WHERE product_id=1").fetchone()[0]=='corrupt',
              "Quality review never repairs, withdraws or publishes corrupt content")

    with sqlite3.connect(dbfile) as db:
        draft=db.execute("SELECT draft_json FROM product_content_reviews WHERE product_id=1").fetchone()[0]
        db.execute("UPDATE product_content_reviews SET published_json=?,draft_json='corrupt-draft' WHERE product_id=1",[valid])
    check(request(path)[0]==200 and request("/google-merchant-feed.php")[0]==200,"Corrupt private draft does not alter valid published output")
    check(request("/admin/product-content.php?id=1")[0]==503,"Invalid private draft keeps individual editor unavailable")
    status,headers,queue=request("/admin/product-quality.php?issue=editorial_unavailable")
    check(status==200 and 'product-content.php?id=1' in queue and 'Field completeness unavailable' in queue,
          "Corrupt private draft is explicitly review-required even when public content is intact")
    with sqlite3.connect(dbfile) as db:
        db.execute("UPDATE product_content_reviews SET draft_json=? WHERE product_id=1",[draft])
    check(request(path)[0]==200,"Restored storage recovers storefront")
    check('product-content.php?id=1' not in request("/admin/product-quality.php?issue=editorial_unavailable")[2],
          "Valid restored editorial evidence clears only the unavailable filter")
    with sqlite3.connect(dbfile) as db:
        event_columns=[r[1] for r in db.execute("PRAGMA table_info(product_content_history)")]
        check(event_columns==["id","product_id","revision","action","actor_id","created_at"],"Review activity excludes passwords, request bodies and tokens")
    # Review-only flag for current storefront policy language, never an edit.
    with sqlite3.connect(dbfile) as db:
        db.execute("UPDATE products SET name='Policy wording fixture',description='Fixture part. A 20% restocking fee applies.' WHERE id=3")
        db.execute("UPDATE products SET name='Ordinary wording fixture',description='We are restocking the warehouse. Shipping label on the box.' WHERE id=4")
        db.execute("UPDATE products SET name='Label wording fixture',description='Fixture part. Use your own shipping label.' WHERE id=5")
        wording_before=db.execute("SELECT * FROM products ORDER BY id").fetchall()
        review_before=db.execute("SELECT * FROM product_content_reviews ORDER BY product_id").fetchall()
    check(request("/admin/product-quality.php?issue=policy_copy_review",who=client())[0]==302,"Anonymous policy-review queue requires login")
    status,headers,quality=request("/admin/product-quality.php?issue=policy_copy_review")
    check(status==200 and 'private, no-store' in headers.get('Cache-Control','') and 'noindex' in headers.get('X-Robots-Tag',''),"Policy-review queue is authenticated and private")
    check('Shipping / return wording review' in quality and 'product-content.php?id=3' in quality and 'product-content.php?id=5' in quality,
          "Policy review filter exposes exact flagged listing editor links")
    check('product-content.php?id=4' not in quality,"Ordinary inventory wording is not flagged")
    check('20% restocking fee applies.' in request('/product/3/policy-wording-fixture',who=client())[2],"Queue does not change current storefront wording or make a fee decision")
    with sqlite3.connect(dbfile) as db:
        check(db.execute("SELECT * FROM products ORDER BY id").fetchall()==wording_before and
              db.execute("SELECT * FROM product_content_reviews ORDER BY product_id").fetchall()==review_before,
              "Read-only queue does not edit catalog or published review records")
    # Staff quality dashboard must report canonical stored image evidence, not
    # cast malformed JSON into bogus thumbnails or resolve relative paths under /admin.
    with sqlite3.connect(dbfile) as db:
        photo_original=db.execute("SELECT name,image_url,images FROM products WHERE id=3").fetchone()
    photo_path="/admin/product-quality.php?search=Photo+quality+fixture"
    for primary,gallery,missing,src in [
        (" ", json.dumps([{}, [] , 9, True, " "]), True, None),
        ("", json.dumps({"0":"/gallery/fixture-ignored.png"}), True, None),
        ("", json.dumps([" gallery/fixture-real.png ", {"x":"ignored"}, None, "/gallery/fixture-real.png"]), False, "/gallery/fixture-real.png"),
        (" gallery/fixture-primary.png ", json.dumps([" /gallery/fixture-primary.png ", "https://example.invalid/fixture-second.png"]), False, "/gallery/fixture-primary.png"),
    ]:
        with sqlite3.connect(dbfile) as db:
            db.execute("UPDATE products SET name='Photo quality fixture',image_url=?,images=? WHERE id=3",(primary,gallery))
            before_photo=db.execute("SELECT * FROM products WHERE id=3").fetchone()
        status,headers,quality=request(photo_path)
        check(status==200 and "private, no-store" in headers["Cache-Control"],"Photo quality evidence stays private")
        entry=re.search(r'<span class="quality-product-thumb">(.*?)</span>',quality,re.S)
        check(entry is not None and ((src is None and '<img' not in entry[1]) or (src is not None and 'src="'+src+'"' in entry[1])),
              "Thumbnail uses only genuine normalized source string evidence; no malformed entries")
        status,headers,photo_missing=request(photo_path+"&issue=photos")
        check(status==200 and ("product-content.php?id=3" in photo_missing)==missing,"Missing Photos uses canonical genuine source records")
        with sqlite3.connect(dbfile) as db:
            check(db.execute("SELECT * FROM products WHERE id=3").fetchone()==before_photo,"Quality report does not rewrite imported photo references")
    with sqlite3.connect(dbfile) as db:
        db.execute("UPDATE products SET name=?,image_url=?,images=? WHERE id=3",photo_original)
    report={"date":datetime.now(timezone.utc).isoformat(),"scope":"local synthetic inventory","checks":len(rows),"passed":rows,"origin":ORIGIN,"fixture":str(BASE),"server_pid":fixture.server.pid,"production_verified":False}
    (ROOT/"audit/seo-content-local.json").write_text(json.dumps(report,indent=2)+"\n")
    print(json.dumps(report,indent=2))
except:
    fixture.server.terminate();fixture.server.wait(timeout=10)
    print("Fixture diagnostics:",BASE)
    raise
finally:
    if not keep:
        fixture.server.terminate();fixture.server.wait(timeout=10)
