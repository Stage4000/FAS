"""Canonical product pricing through real catalog, AJAX, sale collection and homepage.

Disposable stock/config only; all HTTP requests use loopback. The suite runs in
a network namespace without external access.
"""
from pathlib import Path
import json, os, re, shutil, socket, sqlite3, subprocess, tempfile, time
from urllib.request import urlopen
from urllib.error import HTTPError
from decimal import Decimal

ROOT = Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='fas-catalog-prices-') as fixture:
    BASE = Path(fixture)
    SITE = BASE / 'site'
    SITE.mkdir()
    DB = SITE / 'database/flipandstrip.db'
    assert DB.resolve().is_relative_to(BASE.resolve())
    assert not DB.resolve().is_relative_to(ROOT.resolve())
    for name in ['src', 'includes', 'public', 'api']:
        shutil.copytree(ROOT / name, SITE / name, ignore=shutil.ignore_patterns(
            'config.php','config.local.php','config.production.php','*.db','*.log','uploads','__pycache__'))
    for page in ['products.php','index.php']:
        shutil.copy2(ROOT / page, SITE / page)
    config = (ROOT / 'src/config/config.example.php').read_text()
    assert config.count("'enabled'   => false") == 1
    assert config.count("'value'     => 0,") == 1
    config_path = SITE / 'src/config/config.php'
    config_path.write_text(config)
    (SITE / 'database').mkdir()
    # Never invoke the upstream category service in a rendering fixture.
    (SITE / 'src/integrations/EbayAPI.php').write_text(r'''<?php namespace FAS\Integrations;
class EbayAPI {
 public function __construct($config) {}
 public function getStoreCategoriesHierarchical(){return [];}
 public function getStoreCategories(){return [];}
}
''')
    expected = {}
    with sqlite3.connect(DB) as db:
        db.executescript((ROOT / 'tests/fixtures/security-catalog.sql').read_text())
        db.execute('DELETE FROM products')
        db.execute('ALTER TABLE products ADD COLUMN website_override_cents INTEGER')
        for i in range(1,31):
            # Sale/override variants span both catalog pages. Keep unique dates
            # so the existing creation/search ordering has a deterministic oracle.
            sale, override = [(None,None),(75,None),(90,None),(75,9500),(None,12500),(75,6599)][i%6]
            expected[i] = (sale,override)
            db.execute("""INSERT INTO products(id,name,description,sku,price,sale_price,website_override_cents,
                category,manufacturer,model,quantity,is_active,show_on_website,free_shipping,
                image_url,images,source,created_at,updated_at)
                VALUES(?,?,?,?,100,?,?,'motorcycle','Honda','XR',1,1,1,0,?,'[]','manual',?,?)""",
                (i,'Synthetic rotor '+str(i),'Fixture rotor','TEST-'+str(i),sale,override,
                 'https://example.invalid/photo-'+str(i)+'.jpg',f'2026-11-{i:02d}',f'2026-11-{i:02d}'))
        db.execute("UPDATE products SET show_on_website=0 WHERE id=1")
        db.execute("UPDATE products SET is_active=0 WHERE id=2")
        db.execute("UPDATE products SET manufacturer='Yamaha' WHERE id=3")
        db.execute("UPDATE products SET model='XL' WHERE id=4")
        db.execute("UPDATE products SET name='Synthetic seal', description='Fixture seal' WHERE id=5")
    router = BASE / 'router.php'
    router.write_text("<?php if(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)==='/products'){require $_SERVER['DOCUMENT_ROOT'].'/products.php';return true;}return false;")
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0))
        port = sock.getsockname()[1]
    origin = 'http://127.0.0.1:'+str(port)
    env = dict(os.environ,FAS_SECURITY_DB_PATH=str(BASE/'security.sqlite'),FAS_GROWTH_DB_PATH=str(BASE/'growth.sqlite'),
               ANALYTICS_IP_GEO_ENABLED='0')
    checks = 0
    def check(ok,message):
        global checks
        assert ok,message
        checks += 1
    def get(path):
        assert path.startswith('/') and not path.startswith('//')
        with urlopen(origin+path,timeout=10) as response:
            assert response.geturl().startswith(origin+'/')
            body=response.read().decode()
        return json.loads(body)['html'] if path.startswith('/api/products.php?') else body
    def cards(rendered):
        result={}
        for part in rendered.split('class="card product-card')[1:]:
            button=re.search(r'<button class="btn btn-danger w-100 add-to-cart"[^>]*>',part,re.S)
            if not button: continue
            attrs=dict(re.findall(r'data-([\w-]+)="([^"]*)"',button.group(0)))
            price=re.search(r'<span class="product-price[^"]*">\s*\$([\d,.]+)</span>',part)
            pid=int(attrs['id'])
            if price is None:
                check('Price unavailable' in part and re.search(r'\bdisabled\b',button.group(0)) is not None,
                      'Unavailable price must leave an explicitly disabled card')
                check('price' not in attrs and 'bg-danger product-badge' not in part and
                      'text-decoration-line-through ms-1' not in part,'Invalid price or false sale advertised')
                check(pid not in result and re.search(r'href="/product/'+str(pid)+r'/[^"]+"',part) is not None,
                      'Unavailable product ID/link changed')
                result[pid]=(None,None,False,False,attrs['image'])
                continue
            check(re.search(r'href="/product/'+str(pid)+r'/[^"]+"',part) is not None,'Canonical card link does not match product identity')
            check(pid not in result,'Card identity duplicated')
            result[pid]=(Decimal(price.group(1).replace(',','')),Decimal(attrs['price']),
                         'bg-danger product-badge' in part,'text-decoration-line-through ms-1' in part,attrs['image'])
        return result
    def verify(rendered, ids, active, label, invalid=()):
        result=cards(rendered)
        check(list(result)==ids,label+' card IDs or stable ordering changed: '+str(list(result)))
        for pid,(shown,cart,badge,strike,image) in result.items():
            if pid in invalid:
                check(shown is None and cart is None,label+' invalid row advertised a price')
                check(image==f'https://example.invalid/photo-{pid}.jpg',label+' unavailable image changed')
                continue
            sale, override = expected[pid]
            effective = Decimal(override)/100 if override is not None else min(100,sale or 100,80 if active else 100)
            on_sale = override is None and effective<100
            check(shown==effective and cart==effective,label+f' ID {pid}: {shown}/{cart} vs {effective}')
            check(badge==on_sale and strike==on_sale,label+f' ID {pid}: false sale styling')
            check(image==f'https://example.invalid/photo-{pid}.jpg',label+' image identity changed')
        return result
    with (BASE/'server.log').open('w') as log:
        server=subprocess.Popen(['php','-S','127.0.0.1:'+str(port),'-t',str(SITE),str(router)],env=env,stdout=log,stderr=log)
        try:
            for attempt in range(50):
                try:
                    get('/products');break
                except OSError:time.sleep(.1)
            else:raise RuntimeError('Loopback fixture not ready')
            visible=list(range(30,2,-1))
            for active in [False,True]:
                config_path.write_text(config if not active else config.replace("'enabled'   => false","'enabled'   => true").replace("'value'     => 0,","'value'     => 20,"))
                for endpoint in ['/products?','/api/products.php?']:
                    for query in ['', 'search=rotor&manufacturer=Honda&model=XR&']:
                        for page in [1,2]:
                            rendered=get(endpoint+query+'page='+str(page))
                            match_ids=visible if not query else [i for i in visible if i not in {3,4,5}]
                            check(f'{len(match_ids)} products found' in rendered,'Filtered count changed')
                            if query:
                                check(re.search(r'<option value="Honda"[^>]*selected',rendered) is not None,'Selected manufacturer facet changed')
                                check(re.search(r'<option value="XR"[^>]*selected',rendered) is not None,'Selected model facet changed')
                            verify(rendered,match_ids[(page-1)*24:page*24],active,endpoint+query+str(page))
                    on_sale=[i for i in visible if expected[i][1] is None and (active or expected[i][0] is not None)]
                    rendered=get(endpoint+'collection=sale')
                    check(f'{len(on_sale)} products found' in rendered,'Sale count does not follow catalog price policy')
                    verify(rendered,on_sale,active,endpoint+'sale')
                home=get('/index.php')
                # The homepage's three 8-card ranked/fallback sections use
                # the shared merchandising card; validate each actual card.
                verify(home,visible[:24],active,'homepage')
            # Two malformed stored overrides in an otherwise valid catalog.
            # Keep the complete product card with image/link but no purchasable
            # price, and never treat it as an eligible sale.
            with sqlite3.connect(DB) as db:
                db.execute("UPDATE products SET website_override_cents='invalid-price-do-not-display' WHERE id=29")
                db.execute("UPDATE products SET website_override_cents=0 WHERE id=24")
            invalid={29,24}
            for endpoint in ['/products?','/api/products.php?']:
                for page in [1,2]:
                    rendered=get(endpoint+'page='+str(page))
                    check('28 products found' in rendered and 'invalid-price-do-not-display' not in rendered,'Invalid row count/visibility or raw input disclosure')
                    verify(rendered,visible[(page-1)*24:page*24],True,endpoint+'invalid',invalid)
                filtered=get(endpoint+'search=rotor&manufacturer=Honda&model=XR&page=1')
                verify(filtered,[i for i in visible if i not in {3,4,5}][:24],True,endpoint+'invalid-filtered',invalid)
                on_sale=[i for i in visible if expected[i][1] is None and i not in invalid]
                sold=get(endpoint+'collection=sale')
                check(f'{len(on_sale)} products found' in sold,'Invalid override appeared in sale count')
                verify(sold,on_sale,True,endpoint+'invalid-sale',invalid)
            verify(get('/index.php'),visible[:24],True,'homepage-invalid',invalid)
            expected[29]=(expected[29][0],'invalid-price-do-not-display');expected[24]=(expected[24][0],0)
            with sqlite3.connect(DB) as db:
                check(dict((i,(s,o)) for i,s,o in db.execute('SELECT id,sale_price,website_override_cents FROM products'))==expected,
                      'Rendering changed source price rows')
            # Real saved-cart price check distinguishes a known invalid stored price
            # from a failed lookup. Existing public stock and valid price shape stay exact.
            def saved_price(pid):
                try:
                    response = urlopen(origin+'/api/product-check.php?id='+str(pid),timeout=10)
                except HTTPError as error:
                    response = error
                with response:
                    body = response.read().decode()
                    check('invalid-price-do-not-display' not in body,'Price lookup exposed raw override')
                    return response.status,json.loads(body)
            for pid in (29,24):
                status,body=saved_price(pid)
                check(status==200 and body=={'exists':True,'active':True,'unit_price_cents':None,'price_available':False},'Known unavailable price preserves true stock '+str(pid))
            with sqlite3.connect(DB) as db:
                db.execute('UPDATE products SET quantity=0 WHERE id=24')
                before=db.execute('SELECT id,price,sale_price,website_override_cents,quantity,is_active,show_on_website FROM products ORDER BY id').fetchall()
            status,body=saved_price(24)
            check(status==200 and body=={'exists':True,'active':False,'unit_price_cents':None,'price_available':False},'Unavailable out-of-stock price retains truthful stock')
            for pid in (1,2,3,6,9,10,11):
                sale,override=expected[pid]
                amount=int(override) if override is not None else int(min(100,sale or 100,80)*100)
                status,body=saved_price(pid)
                check(status==200 and body=={'exists':True,'active':pid not in (1,2),'unit_price_cents':amount},'Valid response price and visibility unchanged '+str(pid))
            check(saved_price(999999)==(200,{'exists':False,'active':False}),'Missing product response unchanged')
            with sqlite3.connect(DB) as db:
                check(db.execute('SELECT id,price,sale_price,website_override_cents,quantity,is_active,show_on_website FROM products ORDER BY id').fetchall()==before,'Saved-cart checking never changes source price, stock or visibility')
                db.execute('ALTER TABLE products RENAME TO synthetic_offline_products')
            try:
                status,body=saved_price(9)
                check(status==500 and body=={'error':'Internal server error'},'Actual unavailable database is not misclassified as a known unavailable price')
            finally:
                with sqlite3.connect(DB) as db:
                    db.execute('ALTER TABLE synthetic_offline_products RENAME TO products')
            print(f'PASS {checks} catalog price HTTP assertions; no external data or provider traffic.')
        finally:
            server.terminate()
            server.wait(timeout=10)
