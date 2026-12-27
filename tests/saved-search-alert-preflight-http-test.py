"""Existing inventory-lead capture boundary. Disposable local API, no mail/provider calls."""
from pathlib import Path
import json, os, shutil, socket, sqlite3, subprocess, tempfile, time, urllib.request, urllib.error

ROOT=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='fas-inventory-alert-preflight-') as temp:
    base=Path(temp);site=base/'site';site.mkdir()
    for folder in ('src','includes','api','scripts'):
        shutil.copytree(ROOT/folder,site/folder,ignore=shutil.ignore_patterns(
            'config.php','config.local.php','config.production.php','applepay.php','shipping.php',
            'uploads','backups','exports','*.db','*.sqlite','*.log'))
    shutil.copy2(ROOT/'src/config/config.example.php',site/'src/config/config.php')
    (site/'database').mkdir();database=site/'database/flipandstrip.db'
    with sqlite3.connect(database) as db:
        db.executescript((ROOT/'database/schema.sqlite.sql').read_text())
        table_names=tuple(r[0] for r in db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name"))
    def ordinary_snapshot():
        with sqlite3.connect(database) as db:
            return {name:db.execute('SELECT * FROM "'+name+'"').fetchall() for name in table_names}
    before=ordinary_snapshot()
    env={k:v for k,v in os.environ.items() if not k.startswith('FAS_')}
    env.update(FAS_SECURITY_DB_PATH=str(base/'security.sqlite'),FAS_GROWTH_DB_PATH=str(base/'growth.sqlite'))
    subprocess.check_call(['php',str(site/'scripts/security-maintenance.php'),'init'],env=env,stdout=subprocess.DEVNULL)
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    origin='http://127.0.0.1:'+str(port)
    with (base/'server.log').open('w') as log:
        server=subprocess.Popen(['php','-d','disable_functions=mail,curl_exec,curl_multi_exec',
            '-S','127.0.0.1:'+str(port),'-t',str(site)],env=env,stdout=log,stderr=log)
        def request(data=None):
            raw=None if data is None else json.dumps(data).encode()
            req=urllib.request.Request(origin+'/api/saved-search.php',data=raw,headers={'Content-Type':'application/json','Origin':origin})
            try:r=urllib.request.urlopen(req,timeout=8)
            except urllib.error.HTTPError as error:r=error
            with r:return r.status,json.loads(r.read())
        def leads():
            with sqlite3.connect(database) as db:
                if not db.execute("SELECT 1 FROM sqlite_master WHERE type='table' AND name='saved_search_leads'").fetchone():
                    return []
                db.row_factory=sqlite3.Row
                return [dict(row) for row in db.execute('SELECT * FROM saved_search_leads ORDER BY id')]
        try:
            for _ in range(50):
                try:
                    status,_=request();break
                except OSError:time.sleep(.1)
            else:raise RuntimeError('Local fixture unavailable')
            assert status==405 and not leads()
            data={'email':'fixture-inventory@example.invalid','url':'/products?search=PART-123',
                'search':'PART-123','manufacturer':'Fixture Make','model':'PART-123','no_results':True}
            status,result=request(data)
            assert status==422 and result['success'] is False and not leads()
            status,result=request(dict(data,consent=False))
            assert status==422 and result['success'] is False and not leads()
            accepted=dict(data,consent=True)
            for _ in range(2):
                status,result=request(accepted)
                assert status==200 and result['success'] is True
            rows=leads()
            assert len(rows)==2 and rows[0]['email']==rows[1]['email']==data['email']
            assert rows[0]['search_url']==rows[1]['search_url']==data['url']
            assert rows[0]['id']!=rows[1]['id'],'Current endpoint captures leads, not deduplicated alert jobs'
            assert not any(k in rows[0] for k in ('consent_version','verified_at','send_state','sent_at','dedupe_key'))
            hostile=dict(accepted,url='https://example.invalid/not-a-storefront-link')
            status,result=request(hostile)
            assert status==200 and result['success'] is True
            assert leads()[-1]['search_url']==hostile['url'],'Existing lead URL is untrusted text, not a safe outgoing link'
            assert ordinary_snapshot()==before,'Lead capture must not alter existing catalog, order or other data'
            with sqlite3.connect(database) as db:
                new_tables=set(r[0] for r in db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"))-set(table_names)
            assert new_tables=={'saved_search_leads'},new_tables
            assert not (base/'growth.sqlite').exists(),'Inventory request must not create newsletter/growth queue'
            print('PASS real inventory lead boundary: required consent, duplicate capture, untrusted URL, no newsletter/send state or inventory writes; no actual mail')
        finally:
            server.terminate();server.wait(timeout=5)
