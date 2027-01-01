"""Real public product + admin credential entry points on disposable fixtures; no provider network."""
from pathlib import Path
import http.cookiejar, json, os, re, shutil, socket, sqlite3, subprocess, tempfile, time
import urllib.request, urllib.error, urllib.parse

ROOT=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='fas-translation-http-') as temp:
    BASE=Path(temp)
    SITE=BASE/'site'
    SITE.mkdir()
    for folder in ['src','admin','includes','public','scripts']:
        shutil.copytree(ROOT/folder,SITE/folder,ignore=shutil.ignore_patterns(
            'config.php','config.local.php','config.production.php','shipping.php','applepay.php',
            'config.json','settings.json','uploads','backups','exports','*.db','*.sqlite','*.log'))
    shutil.copy2(ROOT/'product.php',SITE/'product.php')
    shutil.copy2(ROOT/'src/config/config.example.php',SITE/'src/config/config.php')
    (SITE/'database').mkdir()
    (SITE/'gallery').mkdir()
    private=BASE/'private'
    private.mkdir(mode=0o700)
    sessions=BASE/'sessions'
    sessions.mkdir()
    translationdir=private/'translation'
    setting=translationdir/'settings.json'
    password='Synthetic-translation-admin-123!'
    key='synthetic_translation_fixture_key_abc123'
    hashed=subprocess.check_output(['php','-r','echo password_hash($argv[1], PASSWORD_DEFAULT);',password],text=True)
    dbfile=SITE/'database/flipandstrip.db'
    with sqlite3.connect(dbfile) as db:
        db.executescript((ROOT/'database/schema.sqlite.sql').read_text(encoding='utf-8'))
        db.execute("INSERT INTO admin_users(id,username,email,full_name,password_hash) VALUES(1,'translation-admin','admin@example.invalid','Fixture Admin',?)",[hashed])
        db.execute("INSERT INTO products(id,name,description,sku,price,quantity,is_active,show_on_website,manufacturer,model,condition_name,source,ebay_item_id) VALUES(1,'Synthetic test part','Isolated QA item','TEST-1',100,1,1,1,'Honda','XR123','Used','ebay','123456789012')")
        db.execute("INSERT INTO products(id,name,description,sku,price,quantity,is_active,show_on_website) VALUES(2,'Hidden test part','Private fixture content','TEST-2',200,1,1,0)")
        db.execute("INSERT INTO products(id,name,description,sku,price,quantity,is_active,show_on_website,source,ebay_item_id) VALUES(3,'Another test part','Other QA notes','TEST-3',200,1,1,1,'ebay','123456789013')")
        db.execute("INSERT INTO products(id,name,description,sku,price,quantity,is_active,show_on_website,source) VALUES(4,'Local test part','Local QA notes','TEST-4',200,1,1,1,'manual')")
    subprocess.check_call(['php','-r',r'require $argv[1]; $db=new PDO("sqlite:".$argv[2]); \FAS\Utils\ProductSyncOwnership::install($db);',str(SITE/'src/utils/ProductSyncOwnership.php'),str(dbfile)])
    with sqlite3.connect(dbfile) as db:
        db.execute("DELETE FROM product_sync_ownership WHERE product_id IN (1,3)")
    (SITE/'src/integrations/EbayAPI.php').write_text(r'''<?php namespace FAS\Integrations;
class EbayAPI {
    public function __construct($config) {}
    public function getStoreCategoriesHierarchical(){return [];}
    public function getStoreCategories(){return [];}
}''')
    env={k:v for k,v in os.environ.items() if not k.startswith('FAS_')}
    env['ANALYTICS_IP_GEO_ENABLED']='0'
    env['FAS_SECURITY_DB_PATH']=str(private/'security.sqlite')
    env['FAS_GROWTH_DB_PATH']=str(private/'growth.sqlite')
    env['FAS_TRANSLATION_PRIVATE_DIR']=str(translationdir)
    subprocess.check_call(['php',str(SITE/'scripts/security-maintenance.php'),'init'],env=env,stdout=subprocess.DEVNULL)
    subprocess.check_call(['php',str(SITE/'scripts/security-maintenance.php'),'activate','--verified'],env=env,stdout=subprocess.DEVNULL)
    for rule in ['login_pair','login_account','login_ip','reauth_account','reauth_ip','settings_account','settings_ip']:
        code='require '+repr(str(SITE/'src/security/SecurityStore.php'))+'; $s=\\FAS\\Security\\SecurityStore::open();$s->saveRule($argv[1],100,3600,"enforce","127.0.0.1",1);'
        subprocess.check_call(['php','-r',code,rule],env=env,stdout=subprocess.DEVNULL)
    router=BASE/'router.php'
    router.write_text(r'''<?php
$p=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(preg_match('~^/product/([0-9]+)(?:/[^/]+)?$~',$p,$m)){$_GET['id']=$m[1];require $_SERVER['DOCUMENT_ROOT'].'/product.php';return true;}
return false;
''')
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0)); port=sock.getsockname()[1]
    origin=f'http://127.0.0.1:{port}'
    with (BASE/'server.log').open('w') as log:
        server=subprocess.Popen(['php','-d','disable_functions=mail,curl_exec,curl_multi_exec','-d','session.save_path='+str(sessions),'-S',f'127.0.0.1:{port}','-t',str(SITE),str(router)],env=env,stdout=log,stderr=log)
        class NoRedirect(urllib.request.HTTPRedirectHandler):
            def redirect_request(self,*args): return None
        def client(): return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),NoRedirect)
        admin=client()
        anon=client()
        def request(path,data=None,who=anon,language=None):
            if isinstance(data,dict): data=urllib.parse.urlencode(data).encode()
            headers={'Accept-Language':language} if language else {}
            try: r=who.open(urllib.request.Request(origin+path,data=data,headers=headers),timeout=15)
            except urllib.error.HTTPError as exc: r=exc
            with r: return r.status,dict(r.headers),r.read().decode()
        def csrf(page):
            match=re.search(r'name="csrf_token" value="([^"]+)"',page)
            assert match
            return match[1]
        def check(ok,message):
            if not ok: raise AssertionError(message)
            print('PASS '+message)
        def markup(body):
            return 'data-product-translation' in body
        item='/product/1/synthetic-test-part'
        adminpath='/admin/translation-settings.php'
        try:
            for _ in range(50):
                try: request('/admin/login.php'); break
                except OSError: time.sleep(.1)
            code,_,body=request(item+'?lang=es',language='fr')
            check(code==200 and not markup(body) and 'Synthetic test part' in body and not translationdir.exists(),'No key: real product view has no language control or detection')
            check(request(adminpath)[0]==302,'Anonymous credential form is denied')
            login=request('/admin/login.php',who=admin)[2]
            check(request('/admin/login.php',{'csrf_token':csrf(login),'username':'translation-admin','password':password},admin)[0]==302,'Real active administrator signs in')
            code,headers,page=request(adminpath,who=admin)
            check(code==200 and 'no-store' in headers.get('Cache-Control','') and 'Not configured' in page,'Secure admin key form reports inactive state')
            token=csrf(page)
            fields={'action':'save','provider':'google','enabled':'1','api_key':key,'daily_limit':'10000','monthly_limit':'100000','auto_detect':'1','password':password}
            check(request(adminpath,fields,admin)[0]==403 and not setting.exists(),'CSRF rejects key write')
            check(request(adminpath,{**fields,'csrf_token':token,'password':'wrong'},admin)[0]==200 and not setting.exists(),'Current password is required for key save')
            disabled_fields={k:v for k,v in fields.items() if k not in ('enabled','auto_detect')}
            check(request(adminpath,{**disabled_fields,'csrf_token':token},admin)[0]==303 and not markup(request(item+'?lang=es')[2]),'Saving credentials alone leaves translation disabled')
            token=csrf(request(adminpath,who=admin)[2])
            check(request(adminpath,{**fields,'csrf_token':token},admin)[0]==303 and setting.is_file(),'Real administrator saves key outside the web root')
            code,headers,page=request(adminpath,who=admin)
            check('Enabled for eligible eBay listings' in page and key not in page,'Saved secret is never reflected to administrator')
            code,headers,body=request(item,language='es-MX, en;q=0.1')
            check(code==200 and markup(body) and re.search(r'value="es"[^>]*selected',body) and key not in body,'Configured selector suggests browser language without leaking key')
            check(not (translationdir/'catalog.sqlite').exists(),'Automatic browser preference does not invoke provider or reserve characters')
            check(request(item+'?lang=en',language='es')[0]==200 and not (translationdir/'catalog.sqlite').exists(),'English explicitly selected does not bill')
            check(request(item+'?lang%5B%5D=es')[0]==200 and not (translationdir/'catalog.sqlite').exists(),'Malformed target does not bill')
            # Seed the exact public text with an injected mock in a separate process.
            # The real HTTP endpoint reads this content-keyed result, no network enabled.
            code=r'''require $argv[1]; $s=\FAS\Translation\TranslationSettings::read();
            $t=new \FAS\Translation\ListingTranslation(static fn($k,$l,$q)=>['Título <script>','Notas & detalles']);
            $r=$t->listing($s,'es','Synthetic test part','Isolated QA item');
            if(!$r)exit(1);'''
            subprocess.check_call(['php','-r',code,str(SITE/'src/translation/ListingTranslation.php')],env=env)
            status,headers,translated=request(item+'?lang=es')
            check(status==200 and 'lang="es-x-mtfrom-en"' in translated and 'Título &lt;script&gt;' in translated and 'Notas &amp; detalles' in translated,'Real product renders escaped machine-translated title and notes')
            check('data-google-translation-attribution' in translated and 'google-translate-attribution.png' in translated and 'noindex' in headers.get('X-Robots-Tag',''),'Translated view contains local attribution and is excluded from search indexing')
            check('TEST-1' in translated and 'XR123' in translated and key not in translated,'Product identifiers remain original and key never leaves server')
            code,_,local=request('/product/4/local-test-part?lang=es')
            check(code==200 and not markup(local) and 'Local QA notes' in local,'Local-source fixture stays English')
            code,_,hidden=request('/product/2/hidden-test-part?lang=es',who=admin)
            check(code==200 and not markup(hidden) and 'Private fixture content' in hidden,'Hidden administrator preview is never sent for translation')
            code,_,failed=request('/product/3/another-test-part?lang=es')
            check(code==200 and 'Translation is temporarily unavailable' in failed and 'Another test part' in failed and 'data-google-translation-attribution' not in failed,'Provider-disabled fixture fails safely to English without claiming translation')
            page=request(adminpath,who=admin)[2]
            check(request(adminpath,{'action':'clear','csrf_token':csrf(page),'password':password,'confirm_clear':'1'},admin)[0]==303,'Administrator removes key with password and explicit confirmation')
            code,_,disabled=request(item+'?lang=es',language='es')
            check(code==200 and not markup(disabled) and 'Synthetic test part' in disabled and 'Título' not in disabled,'Removed key hides even cached translations')
        except Exception:
            log.flush()
            print((BASE/'server.log').read_text()[-5000:])
            raise
        finally:
            server.terminate()
            server.wait(timeout=10)
