"""HTTP fixture/router contract only, not browser evidence. Requires loopback URL."""
from pathlib import Path
import http.cookiejar
import json
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

fixture=Path(sys.argv[1]).resolve();base=sys.argv[2];php=sys.argv[3]
assert re.fullmatch(r'http://127\.0\.0\.1:[0-9]+',base)
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args):return None
client=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),NoRedirect)
checks=0

def req(path,method='GET'):
    try:r=client.open(urllib.request.Request(base+path,method=method,data=b'' if method=='POST' else None),timeout=5)
    except urllib.error.HTTPError as e:r=e
    with r:return r.status,dict(r.headers),r.read()

def check(condition,label):
    global checks
    assert condition,label;checks+=1;print('PASS '+label)

def control(op):check(subprocess.check_output([php,str(fixture/'control.php'),op],text=True)=='ok','CLI fixture control '+op)

assert not (fixture/'site/fixture-config-reload.php').exists() and not (fixture/'config-reload-key').exists(),'No reload helper/credential in reader fixture'
for route in ['/fixture-config-reload.php','/database.sqlite','/fixture.sqlite','/src/config/config.php','/admin/auth.php','/private/','/control.php','/router.php','/admin/products.php','/api/ebay-sync.php']:
    check(req(route)[0]==404,'Unlisted route denied '+route)
check(req('/fixture-config-reload.php','POST')[0]==404,'Reader router rejects reload POST')
check(req('/fixture-login.php')[0]==405,'Synthetic login requires POST')
check(req('/manuals/')[0]==200,'Catalog renders with actual repository')
ids=json.loads((fixture/'ids.json').read_text())
public_page='/manuals/page.php?id=1&page=1&size=1800'
status,headers,body=req('/manuals/view.php?id=1')
check(status==200 and b'data-view-manual-id="1"' in body and b'data-pdf-url' not in body,'Actual public page-only reader markup')
check(req('/manuals/view-manifest.php?id=1')[0]==200,'Approved public viewer manifest served')
status,headers,body=req(public_page)
check(status==200 and headers.get('Content-Type')=='image/webp' and body.startswith(b'RIFF') and body[8:12]==b'WEBP','Actual approved public WebP served')
for ident in ids.values():
    status,headers,body=req(f'/manuals/file.php?id={ident}')
    check(status==404 and not body.startswith(b'%PDF-') and not headers.get('Accept-Ranges'),'Public original never served '+str(ident))
    if ident!=ids['book']:
        check(req(f'/manuals/view.php?id={ident}')[0]==404,'Missing approval blocks public viewer '+str(ident))
check(req('/public/js/manual-reader.mjs')[1].get('Content-Type')=='application/javascript','Reader module MIME')
check(req('/public/vendor/pdfjs-6.5.438/pdf.worker.mjs')[1].get('Content-Type')=='application/javascript','Actual PDF worker MIME')
check(req('/admin/manuals-preview.php?id=1')[0]==302,'Anonymous private preview denied')
check(req('/fixture-login.php','POST')[0]==200,'Synthetic login uses actual AdminAuth')
for ident in ids.values():
    status,headers,body=req(f'/admin/manuals-preview.php?id={ident}')
    check(status==200 and b'data-pdf-url' in body,'Authenticated PDF preview '+str(ident))
    status,headers,body=req(f'/admin/manuals-file.php?id={ident}')
    check(status==200 and body.startswith(b'%PDF-'),'Authenticated synthetic PDF bytes '+str(ident))
    check('attachment' in headers.get('Content-Disposition','') and 'no-store' in headers.get('Cache-Control',''),'Safe private download headers '+str(ident))
try:
    control('revoke-session');check(req('/admin/manuals-file.php?id=1')[0]==403,'Revoked actor cannot fetch private bytes')
finally:control('restore-session')
check(req('/fixture-login.php','POST')[0]==200,'Login after actor restored')
check(req('/fixture-logout.php','POST')[0]==200,'Synthetic session logout')
check(req('/admin/manuals-file.php?id=1')[0]==302,'Logged-out session cannot fetch private bytes')
try:
    control('withdraw-rights')
    check(req('/manuals/view.php?id=1')[0]==404,'Withdrawn rights hide reader')
    check(req(public_page)[0]==404,'Withdrawn rights block approved page bytes')
    check(req('/manuals/file.php?id=1')[0]==404,'Withdrawn rights do not expose originals')
finally:control('restore-rights')
check(req(public_page)[0]==200,'Republishing restores approved page bytes')
check(req('/manuals/file.php?id=1')[0]==404,'Republishing never restores public PDF originals')
print(f'{checks} synthetic fixture HTTP checks passed. No browser launched.')
