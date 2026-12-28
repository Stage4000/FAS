"""Authenticated actual analytics report, synthetic existing event shapes only."""
from pathlib import Path
import http.cookiejar, os, re, shutil, socket, sqlite3, subprocess, tempfile, time
import urllib.error, urllib.parse, urllib.request
from html.parser import HTMLParser

ROOT=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='fas-checkout-friction-report-') as temp:
    base=Path(temp);site=base/'site';site.mkdir()
    for folder in ('src','admin','includes','scripts','public'):
        shutil.copytree(ROOT/folder,site/folder,ignore=shutil.ignore_patterns(
            'config.php','config.local.php','config.production.php','applepay.php','shipping.php',
            'config.json','settings.json','uploads','backups','exports','*.db','*.sqlite','*.log'))
    shutil.copy2(ROOT/'src/config/config.example.php',site/'src/config/config.php')
    (site/'database').mkdir();dbfile=site/'database/flipandstrip.db'
    password='Synthetic-admin-only-123'
    hashed=subprocess.check_output(['php','-r','echo password_hash($argv[1],PASSWORD_DEFAULT);',password],text=True)
    with sqlite3.connect(dbfile) as db:
        db.executescript((ROOT/'database/schema.sqlite.sql').read_text())
        db.execute("INSERT INTO admin_users(id,username,email,full_name,password_hash) VALUES(1,'fixture-owner','owner@example.invalid','Fixture Owner',?)",(hashed,))
    env={k:v for k,v in os.environ.items() if not k.startswith('FAS_')}
    env.update(FAS_SECURITY_DB_PATH=str(base/'security.sqlite'),ANALYTICS_IP_GEO_ENABLED='0')
    subprocess.check_call(['php',str(site/'scripts/security-maintenance.php'),'init'],env=env,stdout=subprocess.DEVNULL)
    seed=base/'seed.php'
    seed.write_text(r'''<?php
require $argv[1].'/src/config/Database.php';
require $argv[1].'/src/utils/Analytics.php';
$db=\FAS\Config\Database::getInstance()->getConnection();
$a=new \FAS\Utils\Analytics($db);
$server=['REMOTE_ADDR'=>'127.0.0.1','HTTP_HOST'=>'fixture.invalid','HTTP_USER_AGENT'=>'Synthetic fixture'];
$event=static fn($type,$step,$name,$page='/checkout')=>['event_type'=>$type,'event_name'=>$name,
    'checkout_step'=>$step,'page_path'=>$page,'page_url'=>'https://fixture.invalid'.$page,'payment_provider'=>'paypal'];
$events=[
 'fixture-repeat'=>[
    $event('checkout_start','checkout_start','checkout_start'),
    $event('shipping_rate_requested','shipping_calculation_started','shipping_rate_requested'),
    $event('shipping_rates_returned','shipping_rates_returned','shipping_rates_returned'),
    $event('shipping_rates_returned','shipping_rates_returned','shipping_rates_returned'),
    $event('shipping_calculation_failed','shipping_calculation_failed','shipping_calculation_failed'),
    $event('payment_error','payment_error','payment_error'),
    $event('payment_error','payment_error','payment_error')],
 'fixture-second'=>[
    $event('shipping_rates_returned','shipping_rates_returned','shipping_rates_returned','/checkout.php'),
    $event('shipping_calculation_invalid','shipping_calculation_invalid','shipping_calculation_invalid'),
    $event('payment_cancelled','payment_cancelled','payment_cancelled','/checkout.php'),
    $event('payment_cancelled','payment_cancelled','payment_cancelled','/checkout.php')],
 'fixture-other-page'=>[
    $event('shipping_calculation_failed','shipping_calculation_failed','shipping_calculation_failed','/products'),
    $event('payment_error','payment_error','payment_error','/contact')],
 'fixture-mismatched'=>[
    $event('payment_error','other_step','payment_error'),$event('payment_error','payment_error','other_name'),
    $event('shipping_rates_returned','other_step','shipping_rates_returned')],
 'fixture-admin'=>[
    $event('shipping_rates_returned','shipping_rates_returned','shipping_rates_returned'),
    $event('payment_error','payment_error','payment_error')],
 'fixture-old'=>[$event('payment_error','payment_error','payment_error')],
];
foreach($events as $sid=>$items){
    $a->recordBatch(['session_id'=>$sid,'visitor_id'=>'visitor-'.$sid,'events'=>$items],$server);
}
$db->exec("UPDATE analytics_sessions SET is_admin_session=1 WHERE session_id='fixture-admin'");
$db->exec("UPDATE analytics_events SET created_at='2000-01-01 00:00:00' WHERE session_id='fixture-old'");
''')
    subprocess.check_call(['php','-d','disable_functions=mail,curl_exec,curl_multi_exec',str(seed),str(site)],env=env)
    def raw_snapshot():
        with sqlite3.connect(dbfile) as db:
            return db.execute('SELECT * FROM analytics_events ORDER BY id').fetchall(),db.execute('SELECT * FROM analytics_sessions ORDER BY session_id').fetchall()
    before=raw_snapshot()
    with sqlite3.connect(dbfile) as db:
        shapes=db.execute("SELECT event_type,event_name,checkout_step,page_path FROM analytics_events WHERE session_id='fixture-repeat' AND checkout_step='payment_error'").fetchall()
        assert shapes==[('custom_event','payment_error','payment_error','/checkout')]*2,shapes
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    origin='http://127.0.0.1:'+str(port)
    class NoRedirect(urllib.request.HTTPRedirectHandler):
        def redirect_request(self,*args):return None
    def client():return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),NoRedirect)
    admin=client()
    def request(path,data=None,who=admin):
        raw=None if data is None else urllib.parse.urlencode(data).encode()
        try:r=who.open(urllib.request.Request(origin+path,data=raw),timeout=20)
        except urllib.error.HTTPError as error:r=error
        with r:return r.status,r.read().decode()
    class Activity(HTMLParser):
        def __init__(self,body):
            super().__init__();self.rows=[];self.cell=None;self.row=[];self.feed(body)
        def handle_starttag(self,tag,attrs):
            if tag=='tr':self.row=[]
            if tag=='td':self.cell=''
        def handle_data(self,data):
            if self.cell is not None:self.cell+=data
        def handle_endtag(self,tag):
            if tag=='td' and self.cell is not None:self.row.append(self.cell.strip());self.cell=None
            if tag=='tr' and len(self.row)==2:self.rows.append(self.row)
    with (base/'server.log').open('w') as log:
        server=subprocess.Popen(['php','-d','disable_functions=mail,curl_exec,curl_multi_exec',
            '-S','127.0.0.1:'+str(port),'-t',str(site)],env=env,stdout=log,stderr=log)
        try:
            for _ in range(100):
                try:request('/admin/login.php');break
                except OSError:time.sleep(.05)
            else:raise RuntimeError('Fixture failed startup')
            path='/admin/analytics.php?days=30'
            assert request(path,who=client())[0]==302
            token=re.search(r'name="csrf_token" value="([^"]+)"',request('/admin/login.php')[1])[1]
            assert request('/admin/login.php',{'csrf_token':token,'username':'fixture-owner','password':password})[0]==302
            status,body=request(path)
            assert status==200
            activity=body.split('Checkout Activity</h5>',1)[1].split('</table>',1)[0]
            counts=dict(Activity(activity).rows)
            expected={'Checkout started':'1','Shipping requested':'1','Shipping rates returned (tracked)':'2',
                'Shipping calculation invalid (tracked)':'1','Shipping calculation failed (tracked)':'1',
                'Shipping selected':'0','Payment error callback (tracked)':'1','Payment cancelled callback (tracked)':'1',
                'Coupon attempted':'0','Purchase completed (tracked)':'0'}
            assert counts==expected,(counts,expected)
            assert 'not a sequenced checkout cohort' in activity and 'differences do not prove checkout failure' in activity
            assert '<section class="checkout-diagnostics border rounded p-2 mb-3 small" aria-label="Related checkout diagnostics">' in activity
            assert '</section>' in activity
            assert '.checkout-diagnostics a:focus-visible' in body
            assert '[data-theme="dark"] .checkout-diagnostics a' in body
            assert 'conversion' not in activity.split('<table',1)[1] and '%' not in activity
            for label in ['PayPal Buttons','returned shipping response may have no rates','required browser fields were missing','zero callbacks do not establish zero failures','not distinct buyer sessions','reports refresh independently']:
                assert label in activity,label
            for days in [7,30,90]:
                status,report=request('/admin/analytics.php?days='+str(days))
                assert status==200
                panel=report.split('Checkout Activity</h5>',1)[1].split('</table>',1)[0]
                assert dict(Activity(panel).rows)==expected
                for area in ['checkout','paypal','shipping']:
                    href='error-monitor.php?days='+str(days)+'&amp;area='+area
                    assert panel.count(href)==1,(days,area)
                    assert request('/admin/'+href.replace('&amp;','&'))[0]==200,(days,area)
                assert 'reports refresh independently' in panel
            # Invalid and omitted UI windows retain their existing 30-day default;
            # the cutoff fix does not add unsupported monitor ranges.
            for path in ['/admin/error-monitor.php','/admin/error-monitor.php?days=invalid',
                         '/admin/error-monitor.php?days=0','/admin/error-monitor.php?days=365',
                         '/admin/analytics.php','/admin/analytics.php?days=invalid','/admin/analytics.php?days=1']:
                status,default_report=request(path)
                assert status==200,(path,status)
                select=re.search(r'<select[^>]*name="days"[^>]*>(.*?)</select>',default_report,re.S)
                assert select and re.search(r'<option value="30"\s+selected\b',select[1]),path
            status,report=request('/admin/analytics.php?days=365')
            assert status==200
            panel=report.split('Checkout Activity</h5>',1)[1].split('</table>',1)[0]
            assert dict(Activity(panel).rows)==expected
            assert 'does not support this 365-day window' in panel and 'Missing diagnostic data is not zero failures' in panel
            assert panel.count('error-monitor.php?days=90')==1 and 'error-monitor.php?days=365' not in panel
            assert 'reports refresh independently' not in panel
            assert 'checkout steps where shoppers leave before buying' not in report
            assert raw_snapshot()==before,'Report must not change input event/session rows'
            print('PASS actual authenticated report: exact existing shipping/callback events, distinct sessions, other-page/name/step/admin/old exclusion; no new tracking')
        except Exception:
            print((base/'server.log').read_text()[-3000:]);raise
        finally:
            server.terminate();server.wait(timeout=5)
