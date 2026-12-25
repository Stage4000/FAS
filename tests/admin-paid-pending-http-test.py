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
        (10,'FIX-LEGACYPAID','completed','paid','Fixture legacy paid'),
    ]
    with sqlite3.connect(dbfile) as db:
        db.executescript((ROOT/'database/schema.sqlite.sql').read_text())
        db.execute("INSERT INTO admin_users(id,username,email,full_name,password_hash) VALUES(1,'fixture-owner','owner@example.invalid','Fixture Owner',?)",(hashed,))
        for id,number,payment,fulfill,name in orders:
            db.execute("""INSERT INTO orders(id,order_number,customer_email,customer_name,subtotal,total_amount,payment_method,payment_status,order_status)
                VALUES(?,?,?,?,10,10,'paypal',?,?)""",(id,number,f'fixture-{id}@example.invalid',name,payment,fulfill))
        db.execute("UPDATE orders SET tracking_number='SYNTHETIC-TRACK' WHERE id=8")
        db.execute("UPDATE orders SET tracking_number=? WHERE id=3",(' \t\n ',))
        for oid,provider,courier,service,charge in [(3,'easyship','Fixture carrier','Ground',700),(6,'free','Free shipping','Free',0)]:
            db.execute("""INSERT INTO order_shipping(order_id,provider,courier_id,courier_name,service_name,
                quoted_cents,currency,quote_hash,quote_expires_at) VALUES(?,?,?, ?,?,?,'USD',?,?)""",
                (oid,provider,'fixture-courier',courier,service,charge,'fixture-quote-hash',1234567890))
    def service_snapshot():
        with sqlite3.connect(dbfile) as db:
            return db.execute('SELECT * FROM order_shipping ORDER BY order_id').fetchall()
    def snapshot():
        with sqlite3.connect(dbfile) as db:
            return db.execute('SELECT * FROM orders ORDER BY id').fetchall()
    original=snapshot()
    original_services=service_snapshot()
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
            check(rows(request(href+'?status=paid')[1])=={'FIX-LEGACYPAID'},'Legacy paid scalar filter remains exact')
            check(rows(request(href+'?status=delivered')[1])=={'FIX-DELIVERED'},'Legacy delivered scalar filter remains exact')
            check(not rows(request(href+'?status=unrecognized')[1]),'Unknown scalar filter returns no orders, not All')
            check(rows(request(href+'?status=paid_pending&search='+urllib.parse.quote('fixture-6@example.invalid'))[1])=={'FIX-PAIDPENDING2'},'Payment filter combines with search')
            empty=request(href+'?status=paid_pending&search=FIX-PROCESSING')[1]
            check(not rows(empty) and 'No orders found' in empty,'No matches preserve empty state')
            check(request(href+'?status%5B%5D=paid_pending&search%5B%5D=x')[0]==200,'Malformed filter does not crash')
            check('for="order-status-filter"' in body and 'id="order-status-filter"' in body and 'for="order-search"' in body,'Accessible labels associated with controls')
            check(snapshot()==original,'All list reads and filters leave every order field unchanged')
            status,body=request(href+'?review=missing_service')
            check(status==200 and rows(body)=={'FIX-PAIDPENDING','FIX-SHIPPED','FIX-LEGACYPAID'},'Paid active orders missing a saved service are independently filterable')
            check(body.count('No saved checkout service</small>')==3 and 'value="missing_service" selected' in body,
                  'Missing service flags and selected review filter, precise wording')
            check(rows(request(href+'?status=pending&review=missing_service')[1])=={'FIX-PAIDPENDING'},
                  'Review filter combines with existing status')
            check(rows(request(href+'?review=missing_service&search=FIX-SHIPPED')[1])=={'FIX-SHIPPED'},
                  'Review filter combines with existing search')
            status,body=request(href+'?review=no_order_tracking')
            check(status==200 and rows(body)=={'FIX-PROCESSING'} and
                  'No order tracking number recorded</small>' in body,
                  'Only paid processing/shipped records without order tracking number get the precise flag')
            check('href="shipping-operations.php"' in body and 'not proof of carrier handoff' in body,
                  'Existing carrier operations link and explicit evidence boundary')
            check(rows(request(href+'?status=shipped&review=no_order_tracking')[1])==set(),
                  'Legacy shipped record with tracking remains excluded from missing-number review')
            detail=request('/admin/order-details.php?id=2')[1]
            check('No checkout service was saved for this order' in detail and 'No order tracking number recorded' not in detail,
                  'Pending detail preserves existing missing-service wording, no false shipment flag')
            detail=request('/admin/order-details.php?id=3')[1]
            check('Fixture carrier — Ground' in detail and 'No order tracking number recorded' in detail,
                  'Processing detail matches saved service and missing order tracking flag')
            check('No order tracking number recorded' not in request('/admin/order-details.php?id=8')[1],
                  'Shipped detail with saved tracking does not show absence')
            check(request(href+'?review%5B%5D=missing_service')[0]==200 and rows(request(href+'?review=unexpected')[1])=={o[1] for o in orders},
                  'Malformed/unknown review filter does not change existing list behavior')
            check(request(href+'?review=missing_service',who=client())[0]==302,
                  'Review routes retain authenticated order access')
            check(snapshot()==original and service_snapshot()==original_services,'All review reads preserve order and saved quote data')
            # Simulate a pre-migration storage state only in this disposable DB.
            with sqlite3.connect(dbfile) as db:
                db.execute('ALTER TABLE order_shipping RENAME TO fixture_saved_services')
            try:
                status,body=request(href+'?review=missing_service')
                check(status==200 and not rows(body) and 'Checkout service storage is unavailable' in body
                      and 'No saved checkout service</small>' not in body,
                      'Unavailable storage cannot pretend that all paid orders are missing a service')
                detail=request('/admin/order-details.php?id=2')[1]
                check('Checkout service storage is unavailable' in detail and 'No checkout service was saved for this order' not in detail,
                      'Detail distinguishes pre-migration storage from a missing saved service')
                check(rows(request(href+'?status=paid_pending')[1])=={'FIX-PAIDPENDING','FIX-PAIDPENDING2'},
                      'Legacy status filters still function without shipping storage')
                with sqlite3.connect(dbfile) as db:
                    check(db.execute("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='order_shipping'").fetchone()[0]==0,
                          'List/detail never initialize missing storage')
            finally:
                with sqlite3.connect(dbfile) as db:
                    db.execute('ALTER TABLE fixture_saved_services RENAME TO order_shipping')
            check(snapshot()==original and service_snapshot()==original_services,'Disposable storage rename restored exact rows')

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
