"""Exercise actual authenticated preview routes in a disposable local PHP fixture."""
from pathlib import Path
from http.cookiejar import CookieJar
import hashlib
import json
import os
import secrets
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
OUT = Path(tempfile.mkdtemp(prefix='fas-prepared-preview-http-'))
PHP = os.environ.get('FAS_TEST_PHP', 'php')
env = {**os.environ, 'FAS_SECURITY_DB_PATH': str(OUT/'security.sqlite')}
subprocess.run([sys.executable, '-X', 'utf8', str(ROOT/'tests/manuals/prepare-fixture.py'), str(OUT)], env=env, check=True, stdout=subprocess.DEVNULL)
site = OUT/'site'
(site/'scripts').mkdir()
shutil.copy2(ROOT/'scripts/manuals-prepared-preview.php', site/'scripts/manuals-prepared-preview.php')
source = (OUT/'synthetic-workshop.pdf').read_bytes()
prepared = source + b'\n% Private indexed preview fixture\n'
(OUT/'prepared.pdf').write_bytes(prepared)
command = [PHP, str(site/'scripts/manuals-prepared-preview.php'), '1', str(OUT/'prepared.pdf')]
receipt = json.loads(subprocess.check_output(command, env=env))
assert receipt['status'] == 'installed'
assert json.loads(subprocess.check_output(command, env=env))['status'] == 'reused'
port = 20000 + secrets.randbelow(30000)
base = f'http://127.0.0.1:{port}'
cookies = CookieJar()
client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cookies))

def read(path, **kwargs):
    return client.open(urllib.request.Request(base+path, **kwargs), timeout=10)

with (OUT/'server.log').open('w') as log:
    server = subprocess.Popen([PHP, '-d', 'display_errors=0', '-d', 'session.save_path='+str(OUT/'sessions'), '-S', f'127.0.0.1:{port}', '-t', str(site)], env=env, stdout=log, stderr=log)
    try:
        for _ in range(100):
            try:
                with read('/admin/manuals-file.php?id=1&preview=1') as response:
                    assert '/admin/login.php' in response.url
                break
            except urllib.error.HTTPError as exc:
                # The minimal fixture intentionally has no login-page template.
                assert '/admin/login.php' in exc.url
                break
            except OSError:
                time.sleep(.05)
        else:
            raise RuntimeError('Local fixture did not start.')
        with read('/fixture-login.php') as response:
            assert response.status == 200
        with read('/admin/manuals-preview.php?id=1') as response:
            html = response.read().decode()
            assert 'data-pdf-url="/admin/manuals-file.php?id=1&amp;preview=1"' in html
            assert 'href="/admin/manuals-file.php?id=1" download' in html
        with read('/admin/manuals-file.php?id=1&preview=1') as response:
            assert response.read() == prepared
            assert response.headers['ETag'] == '"'+receipt['preview']['sha256']+'"'
            assert response.headers['Cache-Control'] == 'private, no-store'
        with read('/admin/manuals-file.php?id=1&preview=1', headers={'Range':'bytes=5-24'}) as response:
            assert response.status == 206 and response.read() == prepared[5:25]
            assert response.headers['Content-Range'] == f'bytes 5-24/{len(prepared)}'
        with read('/admin/manuals-file.php?id=1&preview=1', method='HEAD') as response:
            assert response.headers['Content-Length'] == str(len(prepared)) and not response.read()
        with read('/admin/manuals-file.php?id=1') as response:
            assert response.read() == source
            assert response.headers['ETag'] == '"'+hashlib.sha256(source).hexdigest()+'"'
        # The optional selection parameter is ignored by the separate public route.
        with urllib.request.urlopen(base+'/manuals/file.php?id=1&preview=1', timeout=10) as response:
            assert response.read() == source
        print('PASS real PHP authorization, preview/original separation, exact retry, ETag, range, HEAD and no-store behavior')
    finally:
        server.terminate()
        server.wait(timeout=10)
print('Synthetic evidence:', OUT)
