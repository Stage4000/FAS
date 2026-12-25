"""Actual authenticated order list using disposable SQLite and no merchant traffic."""
from pathlib import Path
import http.cookiejar
import os
import re
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
CHECKS = 0

def check(ok, message):
    global CHECKS
    if not ok:
        raise AssertionError(message)
    CHECKS += 1

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None

with tempfile.TemporaryDirectory(prefix='fas-paid-pending-http-') as temp:
    base = Path(temp)
    site = base/'site'
    site.mkdir()
    for folder in ('src','admin','includes','scripts'):
        shutil.copytree(ROOT/folder, site/folder, ignore=shutil.ignore_patterns(
            'config.php','config.local.php','config.production.php','applepay.php','shipping.php',
            'config.json','settings.json','uploads','backups','exports','*.db','*.sqlite','*.log'))
    shutil.copy2(ROOT/'src/config/config.example.php',site/'src/config/config.php')
    (site/'database').mkdir()
    dbfile=site/'database/flipandstrip.db'
    password='Fixture-test-only-123'
    hashed=subprocess.check_output(['php','-r','echo password_hash($argv[1], PASSWORD_DEFAULT);',password],text=True)
    orders=[
        (1,'FIX-UNPAID','pending','pending','Fixture unpaid'),
        (2,'FIX-PAIDPENDING','completed','pending','Fixture paid pending'),
        (3,'FIX-PROCESSING','completed','processing','Fixture processing'),
        (4,'FIX-REFUNDED','refunded','cancelled','Fixture refunded'),
        (5,'FIX-CANCELLED','failed','cancelled','Fixture cancelled'),
        (6,'FIX-PAIDPENDING2','completed','pending','<Fixture paid second>'),
        (7,'FIX-COMPLETE','completed','completed','Fixture completed'),
        (8,'FIX-SHIPPED','completed','shipped','Fixture shipped'),
        (9,'FIX-DELIVERED','completed','delivered','Fixture delivered'),
    ]
    with sqlite3.connect(dbfile) as db:
        db.executescript((ROOT/'database/schema.sqlite.sql').read_text())
        db.execute("INSERT INTO admin_users(id,username,email,full_name,password_hash) VALUES(1,'fixture-owner','owner@example.invalid','Fixture Owner',?)",(hashed,))
        for id,number,payment,fulfill,name in orders:
            db.execute("""INSERT INTO orders(id,order_number,customer_email,customer_name,subtotal,total_amount,payment_method,payment_status,order_status)
                VALUES(?,?,?,?,10,10,'paypal',?,?)""",(id,number,f'fixture-{id}@example.invalid',name,payment,fulfill))
    def snapshot():
        with sqlite3.connect(dbfile) as db:
            return db.execute('SELECT * FROM orders ORDER BY id').fetchall()
    original=snapshot()
    env={k:v for k,v in os.environ.items() if not k.startswith('FAS_')}
    env['FAS_SECURITY_DB_PATH']=str(base/'security.sqlite')
    subprocess.check_call(['php',str(site/'scripts/security-maintenance.php'),'init'],env=env,stdout=subprocess.DEVNULL)
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    origin=f'http://127.0.0.1:{port}'
    with (base/'server.log').open('w') as log:
        server=subprocess.Popen(['php','-d','disable_functions=mail,curl_exec,curl_multi_exec',
                '-S',f'127.0.0.1:{port}','-t',str(site)],env=env,stdout=log,stderr=log)
        def client():
            return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),NoRedirect)
        admin=client()
        def request(path,data=None,who=admin):
            body=None if data is None else urllib.parse.urlencode(data).encode()
            try: response=who.open(urllib.request.Request(origin+path,data=body),timeout=15)
            except urllib.error.HTTPError as error: response=error
            with response:
                return response.status,response.read().decode()
        def rows(body):
            return set(re.findall(r'<strong>(FIX-[A-Z0-9]+)</strong>',body))
        try:
            for _ in range(100):
                try:
                    request('/admin/login.php')
                    break
                except OSError:
                    time.sleep(.05)
            href='/admin/orders.php'
            check(request(href,who=client())[0]==302,'Anonymous user redirected before order data')
            login=request('/admin/login.php')[1]
            token=re.search(r'name="csrf_token" value="([^"]+)"',login)[1]
            check(request('/admin/login.php',{'csrf_token':token,'username':'fixture-owner','password':password})[0]==302,'Real admin sign-in')
            status,body=request(href)
            check(status==200 and rows(body)=={o[1] for o in orders},'All orders unchanged')
            check('href="orders.php?status=paid_pending"' in body and re.search(r'>\s*2 paid; fulfillment pending',body),'Pending card shows exact paid subset count and navigation')
            check(body.count('Paid — fulfillment pending')==3,'Only two paid/Pending rows plus filter label')
            check('&lt;Fixture paid second&gt;' in body,'Synthetic customer name stays escaped')
            status,body=request(href+'?status=paid_pending')
            check(status==200 and rows(body)=={'FIX-PAIDPENDING','FIX-PAIDPENDING2'},'Only completed payment and pending fulfillment match')
            check('value="paid_pending" selected' in body and 'Review the order details before shipping.' in body,'Selected filter and safe review guidance visible')
            check('order-details.php?id=2' in body and 'order-details.php?id=6' in body,'Actual corresponding order detail links preserved')
            detail_status, detail=request('/admin/order-details.php?id=2')
            check(detail_status==200 and 'Paid — fulfillment pending.' in detail and
                  'Reconcile the existing payment before requesting another.' in detail,
                  'Paid/Pending detail shows safe review guidance before fulfillment actions')
            check('Reconcile the existing payment before requesting another.' not in request('/admin/order-details.php?id=3')[1],
                  'Processing detail has no pending-review notice')
            check('Reconcile the existing payment before requesting another.' not in request('/admin/order-details.php?id=1')[1],
                  'Unpaid detail does not misrepresent payment as recorded')
            check(rows(request(href+'?status=pending')[1])=={'FIX-UNPAID','FIX-PAIDPENDING','FIX-PAIDPENDING2'},'Existing Pending filter remains inclusive')
            check(rows(request(href+'?status=processing')[1])=={'FIX-PROCESSING'},'Processing filter unchanged')
            check(rows(request(href+'?status=completed')[1])=={'FIX-COMPLETE'},'Completed filter unchanged')
            check(rows(request(href+'?status=cancelled')[1])=={'FIX-REFUNDED','FIX-CANCELLED'},'Cancellation filter unchanged')
            check(rows(request(href+'?status=shipped')[1])=={'FIX-SHIPPED'},'Legacy shipped scalar filter remains exact')
            check(rows(request(href+'?status=delivered')[1])=={'FIX-DELIVERED'},'Legacy delivered scalar filter remains exact')
            check(not rows(request(href+'?status=unrecognized')[1]),'Unknown scalar filter returns no orders, not All')
            check(rows(request(href+'?status=paid_pending&search='+urllib.parse.quote('fixture-6@example.invalid'))[1])=={'FIX-PAIDPENDING2'},'Payment filter combines with search')
            empty=request(href+'?status=paid_pending&search=FIX-PROCESSING')[1]
            check(not rows(empty) and 'No orders found' in empty,'No matches preserve empty state')
            check(request(href+'?status%5B%5D=paid_pending&search%5B%5D=x')[0]==200,'Malformed filter does not crash')
            check('for="order-status-filter"' in body and 'id="order-status-filter"' in body and 'for="order-search"' in body,'Accessible labels associated with controls')
            check(snapshot()==original,'All list reads and filters leave every order field unchanged')
            # Authorized status changes use an enumerated transition value. Both
            # rendered text and persisted state remain safe for historical values.
            detail_path='/admin/order-details.php?id=2'
            token=re.search(r'name="csrf_token" value="([^"]+)"',request(detail_path)[1])[1]
            payload={'action':'update_status','csrf_token':token,'order_status':'processing'}
            check(request(detail_path,payload,who=client())[0]==302 and snapshot()==original,
                  'Anonymous status changes still require admin sign-in')
            check(request(detail_path,{'action':'update_status','order_status':'processing'})[0]==403 and snapshot()==original,
                  'Missing CSRF still rejects status changes without mutation')
            bad='<span data-fixture="unsafe">legacy</span>'
            status,body=request(detail_path,{**payload,'order_status':bad})
            check(status==422 and 'Choose a valid order status' in body and snapshot()==original,
                  'Authenticated unknown status rejected without persistence')
            status,_=request(detail_path,{'action':'update_status','csrf_token':token,'order_status[]':'processing'})
            check(status==422 and snapshot()==original,'Malformed array status cannot persist')
            with sqlite3.connect(dbfile) as db:
                db.execute('UPDATE orders SET order_status=?,payment_status=?,payment_method=? WHERE id=6',(bad,bad,bad))
            historic=snapshot()
            for surface in (href, '/admin/order-details.php?id=6'):
                status,body=request(surface)
                check(status==200 and bad not in body and '&lt;span data-fixture=&quot;unsafe&quot;&gt;legacy&lt;/span&gt;' in body,
                      surface+' escapes historical status markup')
            body=request('/admin/order-details.php?id=6')[1]
            check('Choose a valid status' in body and 'value="" selected disabled' in body,
                  'Unknown historical status has no misleading default action')
            check(snapshot()==historic,'Rendering of historical statuses never rewrites them')
            for target in ['processing','paid','shipped','delivered','completed','cancelled','pending']:
                before=snapshot()
                status,body=request(detail_path,{**payload,'order_status':target})
                after=snapshot()
                check(status==200 and 'Order status updated successfully' in body,'Legitimate existing status remains accepted: '+target)
                expected=[list(row) for row in before]
                with sqlite3.connect(dbfile) as db:
                    columns=[col[1] for col in db.execute('PRAGMA table_info(orders)')]
                expected[1][columns.index('order_status')]=target
                check(after==[tuple(row) for row in expected],'Only requested order status changes: '+target)
            print('Verified authenticated order status boundary and safe historical display')
            print(f'PASS {CHECKS} authenticated paid/Pending order list assertions')
        except Exception:
            print((base/'server.log').read_text()[-6000:])
            raise
        finally:
            server.terminate()
            server.wait(timeout=5)
