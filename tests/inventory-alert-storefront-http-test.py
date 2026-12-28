"""Real catalog full-page and AJAX default-off scoped opt-in; inert fixture, no actual mail/provider."""
from pathlib import Path
import json,os,sys,shutil,socket,sqlite3,subprocess,tempfile,time,urllib.error,urllib.request,urllib.parse
ROOT=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='fas-inventory-alert-storefront-') as tmp:
    base=Path(tmp);site=base/'site';site.mkdir();mode=base/'mode';mode.write_text('off');private=base/'operator.php'
    private.write_text('<?php file_put_contents(__DIR__."/unexpected-load", "loaded"); throw new RuntimeException("A GET must never load this bootstrap");')
    # The keyboard sparse checkout has only the runtime entry/API and presentation paths.
    for folder in ['src','includes','public','api']:
        shutil.copytree(ROOT/folder,site/folder,ignore=shutil.ignore_patterns('config.php','config.local.php','config.production.php','uploads','*.log','*.db','*.sqlite'))
    for name in ['products.php']:
        shutil.copy2(ROOT/name,site/name)
    (site/'src/config/config.php').write_text("<?php return ['database'=>['path'=>__DIR__.'/../../database/flipandstrip.db'],'site'=>['url'=>'http://127.0.0.1','timezone'=>'UTC'],'ebay'=>['store_name'=>''],'google_analytics'=>['enabled'=>false],'tawk'=>['enabled'=>false],'turnstile'=>['enabled'=>false]];")
    (site/'src/integrations/EbayAPI.php').write_text(r'''<?php namespace FAS\Integrations;
    class EbayAPI { public function __construct($config) {} public function getStoreCategoriesHierarchical(){return [
     ['id'=>'100','name'=>'Fixture category','children'=>[['id'=>'101','name'=>'Child','children'=>[]]]],
     ['id'=>'200','name'=>'Other','children'=>[['id'=>'201','name'=>'Child','children'=>[]]]]];}
     public function getStoreCategories(){return [];} }
    ''')
    (site/'database').mkdir();dbfile=site/'database/flipandstrip.db'
    with sqlite3.connect(dbfile) as db:
        db.executescript((ROOT/'tests/fixtures/security-catalog.sql').read_text())
        db.execute("CREATE TABLE banners(id INTEGER PRIMARY KEY,message TEXT,bg_color TEXT,text_color TEXT,link_url TEXT,link_text TEXT,is_dismissible INTEGER,is_active INTEGER,sort_order INTEGER,show_countdown INTEGER,countdown_end TEXT,starts_at TEXT,ends_at TEXT)")
        db.execute("UPDATE products SET manufacturer='Fixture Make',ebay_store_cat1_id='100',ebay_store_cat2_id='101',model='EXISTS123' WHERE id=1")
        before=db.execute('SELECT * FROM products ORDER BY id').fetchall()
    (site/'gallery').mkdir();subprocess.run(['php','-r', '$im=imagecreatetruecolor(16,16); imagejpeg($im,$argv[1]); imagedestroy($im);',str(site/'gallery/default.jpg')],check=True)
    # Catalog loaders may read local configuration only; trusted test state is not a request field.
    env={k:v for k,v in os.environ.items() if not k.startswith('FAS_')}
    env.update(FAS_SECURITY_DB_PATH=str(base/'private/security.sqlite'),FAS_GROWTH_DB_PATH=str(base/'private/growth.sqlite'),FAS_TEST_MODE=str(mode),FAS_TEST_BOOT=str(private))
    router=base/'router.php';router.write_text(r'''<?php
    $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);$mode=trim(file_get_contents(getenv('FAS_TEST_MODE')));
    if($mode!=='insecure')$_SERVER['HTTPS']='on';
    putenv('FAS_INVENTORY_ALERT_STOREFRONT='.($mode==='off'?'0':'1'));
    putenv('FAS_INVENTORY_ALERT_BOOTSTRAP='.($mode==='missing'?'/does-not-exist.php':getenv('FAS_TEST_BOOT')));
    if($path==='/products'){require $_SERVER['DOCUMENT_ROOT'].'/products.php';return true;}
    return false;''')
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    origin=f'http://127.0.0.1:{port}'
    with (base/'server.log').open('w') as log:
        server=subprocess.Popen(['php','-d','disable_functions=mail,curl_exec,curl_multi_exec','-S',f'127.0.0.1:{port}','-t',str(site),str(router)],env=env,stdout=log,stderr=log)
        try:
            def request(params,ajax=False):
                path='/api/products.php' if ajax else '/products';query=urllib.parse.urlencode(params,doseq=True)
                with urllib.request.urlopen(origin+path+'?'+query,timeout=10) as r:
                    raw=r.read().decode();assert r.status==200
                return json.loads(raw)['html'] if ajax else raw
            query={'manufacturer':'Fixture Make','search':'MISSING-123'}
            for _ in range(50):
                try:request(query);break
                except OSError:time.sleep(.1)
            else:raise RuntimeError((base/'server.log').read_text())
            checks=0
            def check(ok,message):
                global checks
                if not ok:raise AssertionError(message+'\n'+(base/'server.log').read_text()[-2500:])
                checks+=1
            def check_pair(params,expected,legacy=True):
                for ajax in [False,True]:
                    body=request(dict(params,**({'include_sidebar':'1'} if ajax else {})),ajax)
                    check(('data-inventory-alert-form' in body)==expected,'Exact opt-in availability '+str(params)+' '+str(ajax))
                    check(('data-saved-search-notify method' in body)==legacy,'Legacy capture only when appropriate')
                    if expected:
                        check('data-manufacturer="fixture make"' in body and 'data-search="missing123"' in body and 'fieldset disabled' in body and 'No promotional subscription.' in body,'Exact rendered scope and native no-JS fallback')
            for setting in ['off','insecure','missing']:
                mode.write_text(setting);check_pair(query,False);check('inventory-alert-request.js' not in request(query),'No assets unless explicitly enabled')
            mode.write_text('on');check_pair(query,True,False)
            pos=request(query);check(pos.count('/public/js/inventory-alert-request.js')==1 and pos.count('/public/css/inventory-alert-request.css')==1,'One local asset pair on full entry')
            check('inventory-alert-request.js' in request({}),'Load assets for subsequent eligible AJAX when starting broad')
            check_pair({'manufacturer':'Fixture Make','search':'MISSING-123','cat1':'100','cat2':'101'},True,False)
            for ajax in [False,True]:
                b=request(dict(query,cat1='100',cat2='101'),ajax);check('data-cat1="100"' in b and 'data-cat2="101"' in b,'Exact server-derived taxonomy preserved')
            for invalid in [{'search':'MISSING-123'},dict(query,model='some other model'),dict(query,category='motorcycle'),dict(query,show_hidden='1'),dict(query,cat1='100',cat2='201'),dict(query,cat1='999'),dict(query,unrecognized='value'),dict(query,search='oil/filter')]:
                check_pair(invalid,False)
            check_pair({'manufacturer':'Fixture Make','search':'EXISTS123'},False,False)
            with sqlite3.connect(dbfile) as db:
                check(db.execute('SELECT * FROM products ORDER BY id').fetchall()==before,'Catalog source records unchanged')
                check(not db.execute("SELECT 1 FROM sqlite_master WHERE type='table' AND name IN ('saved_search_leads','inventory_alert_requests')").fetchall(),'GET/AJAX do not create lead or alert table')
            check(not (base/'unexpected-load').exists(),'Catalog never executes private runtime bootstrap')
            check(not (base/'private/growth.sqlite').exists(),'No newsletter activity from catalog GET')
            print(f'PASS {checks} real full-page/AJAX storefront checks; no provider, invite, data write or actual activation.',flush=True)
            if '--browser' in sys.argv:
                mode.write_text('on')
                subprocess.run(['node',str(ROOT/'tests/keyboard-browser/inventory-alert-storefront-browser.cjs'),origin],check=True)
                check(not (base/'unexpected-load').exists(),'Browser catalog never loads private runtime')

        finally:
            server.terminate();server.wait(timeout=5)
