"""Synthetic private raster OCR candidate and fail-closed review boundary checks."""
import base64
import hashlib
import importlib.util
import io
import json
import os
import shutil
import stat
import subprocess
import sys
import tempfile
from pathlib import Path
from unittest.mock import patch

from PIL import Image, ImageDraw, ImageFont

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('ocr_candidates', ROOT / 'scripts/manuals-ocr-candidates.py')
ocr = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ocr)
checks = 0


def check(predicate, label):
    global checks
    assert predicate, label
    checks += 1


def refuses(action, label):
    try:
        action()
    except (ValueError, OSError, UnicodeError):
        check(True, label)
        return
    raise AssertionError('Unexpected acceptance: ' + label)


def write_manifest(path, receipt):
    path.write_text(json.dumps(receipt, separators=(',', ':')), encoding='utf-8')


def image_bytes(text=None):
    image = Image.new('RGB', (900, 1200), 'white')
    if text:
        draw = ImageDraw.Draw(image)
        # Only used in optional local Tesseract integration, no hosted font dependency.
        draw.text((50, 200), text, font=ImageFont.truetype('DejaVuSans-Bold.ttf', 56), fill='black')
    buf = io.BytesIO()
    image.save(buf, format='WEBP', lossless=True)
    return buf.getvalue()


def snapshot(directory):
    return {p.name: p.read_bytes() for p in directory.iterdir() if p.is_file()}


def fake_engine(language, timeout):
    def extract(png):
        with Image.open(io.BytesIO(png)) as image:
            check(image.format == 'PNG' and image.size == (900, 1200) and image.mode == 'RGB',
                  'only decoded bound raster pixels reach OCR')
        return b'Synthetic candidate OCR\n'
    return 'tesseract 5.5.0', extract


# Synthetic, locally generated generic sRGB ICC profile. Use fixed bytes rather
# than a platform-specific ImageCms dependency in the hosted fixture.
ICC = base64.b64decode(
    'AAACTGxjbXMEQAAAbW50clJHQiBYWVogB+oADAAdAAEAFQAlYWNzcEFQUEwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAPbWAAEAAAAA0y1sY21zAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAALZGVzYwAAAQgAAAA2Y3BydAAAAUAAAABMd3RwdAAAAYwAAAAUY2hhZAAAAaAAAAAsclhZWgAAAcwAAAAUYlhZWgAAAeAAAAAUZ1hZWgAAAfQAAAAUclRSQwAAAggAAAAgZ1RSQwAAAggAAAAgYlRSQwAAAggAAAAgY2hybQAAAigAAAAkbWx1YwAAAAAAAAABAAAADGVuVVMAAAAaAAAAHABzAFIARwBCACAAYgB1AGkAbAB0AC0AaQBuAABtbHVjAAAAAAAAAAEAAAAMZW5VUwAAADAAAAAcAE4AbwAgAGMAbwBwAHkAcgBpAGcAaAB0ACwAIAB1AHMAZQAgAGYAcgBlAGUAbAB5WFlaIAAAAAAAAPbWAAEAAAAA0y1zZjMyAAAAAAABDEIAAAXe///zJQAAB5MAAP2Q///7of///aIAAAPcAADAblhZWiAAAAAAAABvoAAAOPUAAAOQWFlaIAAAAAAAACSfAAAPhAAAtsNYWVogAAAAAAAAYpcAALeHAAAY2XBhcmEAAAAAAAMAAAACZmYAAPKnAAANWQAAE9AAAApbY2hybQAAAAAAAwAAAACj1wAAVHsAAEzNAACZmgAAJmYAAA9c')
with tempfile.TemporaryDirectory(prefix='fas-ocr-pixel-metadata-') as folder:
    directory=Path(folder).resolve()
    image=Image.new('RGB',(90,120),'#a0c040')
    ImageDraw.Draw(image).rectangle((4,8,50,72), fill='#173eaa')
    exif=Image.Exif();exif[270]='SYNTHETIC_PRIVATE_DESCRIPTION'
    buf=io.BytesIO()
    image.save(buf,'WEBP',lossless=True,icc_profile=ICC,exif=exif,xmp=b'<synthetic>private</synthetic>')
    raw=buf.getvalue()
    path=directory/'page-0001-1800.webp';path.write_bytes(raw)
    row={'page':1,'width':90,'height':120,'bytes':len(raw),'sha256':ocr.digest(raw)}
    with Image.open(io.BytesIO(raw)) as source:
        source.load()
        check(source.info.get('icc_profile')==ICC and source.getexif().get(270)=='SYNTHETIC_PRIVATE_DESCRIPTION' and
              source.info.get('xmp')==b'<synthetic>private</synthetic>', 'actual bound raster fixture contains ICC/EXIF/XMP metadata')
        pixels=source.tobytes()
    png_bytes=ocr.verified_png(directory,row)
    with Image.open(io.BytesIO(png_bytes)) as png:
        png.load()
        check(png.format=='PNG' and png.mode=='RGB' and png.size==(90,120) and png.tobytes()==pixels,
              'decoded RGB pixels, geometry and color unchanged')
        check(not png.info and not png.getexif(), 'no ICC, EXIF, XMP or other source metadata in PNG sent to OCR')
    check(path.read_bytes()==raw, 'bound original WebP bytes unchanged after metadata stripping')


with tempfile.TemporaryDirectory(prefix='fas-ocr-candidate-') as folder:
    root = Path(folder).resolve()
    private, web, candidates = (root / name for name in ('private', 'web', 'candidates'))
    for d in (private, web, candidates):
        d.mkdir(mode=0o700)
    source_sha = hashlib.sha256(b'disposable synthetic source identity, no PDF').hexdigest()
    directory = private / 'view-pages' / '28' / source_sha
    directory.mkdir(parents=True)
    rows = []
    for n in (1, 2):
        raw = image_bytes()
        (directory / f'page-{n:04}-1800.webp').write_bytes(raw)
        rows.append({'page': n, 'width': 900, 'height': 1200, 'bytes': len(raw), 'sha256': ocr.digest(raw),
                     'native_pdf_text': 'OFF_CROP_HIDDEN_MARKER', 'path': '/not-an-approved-path'})
    receipt = {'version': 1, 'complete': True, 'manual_id': 28, 'source_sha256': source_sha, 'total_pages': 2, 'pages': rows}
    manifest = directory / 'view.json'
    write_manifest(manifest, receipt)
    original = snapshot(directory)
    run = lambda **kw: ocr.prepare(
        kw.get('private', private), kw.get('web', web), kw.get('candidates', candidates),
        kw.get('id', 28), kw.get('sha', source_sha), kw.get('first', 1), kw.get('last', 1),
        kw.get('language', 'eng'), kw.get('timeout', 10), kw.get('budget', 100_000),
        kw.get('engine', fake_engine))
    result = run()
    target = candidates / result['candidate_file']
    raw = target.read_bytes()
    parsed = json.loads(raw)
    check(result['state'] == 'unreviewed' and result['review_required'] is True and 'candidate_text' not in result,
          'console receipt contains only private candidate identity')
    check(parsed['candidate_schema'] == ocr.SCHEMA and parsed['review_required'] is True and parsed['state'] == 'unreviewed',
          'candidate has explicit unreviewed distinct contract')
    check(parsed['manual_id'] == 28 and parsed['source_sha256'] == source_sha and parsed['total_pages'] == 2,
          'document identity, source count retained')
    page_set = ocr.digest(''.join(f"{x['page']}:{x['width']}:{x['height']}:{x['bytes']}:{x['sha256']}\n" for x in rows).encode())
    check(parsed['image_set_sha256'] == page_set and parsed['source_manifest_sha256'] == ocr.digest(original['view.json']),
          'shares PHP ordered image-set digest and exact source revision')
    check(parsed['batch'] == {'first': 1, 'last': 1} and parsed['pages'] == [
        {'page': 1, 'image_sha256': rows[0]['sha256'], 'status': 'candidate', 'candidate_text': 'Synthetic candidate OCR\n'}],
        'explicit batch original source page, private unreviewed text')
    check('version' not in parsed and 'approval' not in parsed and 'approval_reference' not in parsed and
          'ocr_approved' not in parsed['pages'][0] and 'text' not in parsed['pages'][0],
          'not an installer-compatible reviewed sidecar')
    check(b'OFF_CROP_HIDDEN_MARKER' not in raw and b'/not-an-approved-path' not in raw, 'arbitrary native text/path ignored')
    check(snapshot(directory) == original and not (directory / 'reviewed-text.json').exists(), 'original rasters and receipt unchanged')
    check(result['candidate_sha256'] == ocr.digest(raw) and result['bytes'] == len(raw), 'exact candidate readback')
    if os.name == 'posix':
        check(stat.S_IMODE(target.stat().st_mode) == 0o600, 'private candidate file permissions')
    refuses(run, 'already-existing candidate refused')
    check(target.read_bytes() == raw, 'prior candidate not overwritten')
    # Every subsequent invalid test uses an empty explicit separate staging root.
    other = root / 'other'
    other.mkdir()
    wrong = lambda **kw: run(candidates=other, **kw)
    refuses(lambda: wrong(id=True), 'boolean manual ID refused')
    refuses(lambda: wrong(id=29), 'unknown source record refused')
    refuses(lambda: wrong(sha='0'*64), 'wrong source hash refused')
    refuses(lambda: wrong(first=0), 'page zero refused')
    refuses(lambda: wrong(last=65), 'unbounded batch refused')
    refuses(lambda: wrong(last=3), 'range outside original count refused')
    refuses(lambda: wrong(first=True), 'boolean page refused')
    refuses(lambda: wrong(language='eng --psm 1'), 'argument injection refused')
    refuses(lambda: wrong(timeout=121), 'timeout bound')
    refuses(lambda: wrong(budget=ocr.MAX_BUNDLE+1), 'oversized output budget refused')
    refuses(lambda: wrong(budget=100), 'actual aggregate budget refusal')
    refuses(lambda: run(candidates=web), 'web root output refused')
    refuses(lambda: run(candidates=private), 'active source root output refused')
    nested = private / 'nested'
    nested.mkdir()
    refuses(lambda: run(candidates=nested), 'nested source storage output refused')
    check(not list(other.iterdir()), 'failures never commit partial candidate')
    # A legitimate blank page is still explicitly unreviewed.
    blank = wrong(first=2, last=2, engine=lambda *_: ('tesseract 5.5.0', lambda _: b'\n\x0c'))
    blank_row = json.loads((other / blank['candidate_file']).read_bytes())['pages'][0]
    check(blank_row['status'] == 'no_text_detected' and blank_row['candidate_text'] == '\n' and blank_row['page'] == 2,
          'blank page not silently approved or fabricated')
    (other / blank['candidate_file']).unlink()
    for bad in (b'x' * (ocr.MAX_PAGE_TEXT + 2), b'\x00', b'\x0cinside', b'\xff', 'not bytes'):
        refuses(lambda bad=bad: wrong(engine=lambda *_: ('tesseract 5.5.0', lambda _: bad)), 'invalid/oversize OCR bytes refused')
    refuses(lambda: wrong(engine=lambda *_: ('unknown engine', lambda _: b'text')), 'invalid engine receipt refused')
    refuses(lambda: wrong(engine=lambda *_: (_ for _ in ()).throw(ValueError('simulated OCR failure'))), 'engine failure has no partial candidate')
    # Existing valid active reviewed text is checked, never copied into candidate or altered.
    active = directory / 'reviewed-text.json'
    reviewed = {'version': 1, 'manual_id': 28, 'source_sha256': source_sha, 'image_set_sha256': page_set,
                'approval': 'reviewed-raster-ocr-v1', 'approval_reference': 'Synthetic review only',
                'pages': [{'page': n+1, 'image_sha256': row['sha256'], 'ocr_approved': False, 'text': None}
                          for n, row in enumerate(rows)], 'outline': []}
    active.write_text(json.dumps(reviewed))
    active_digest = ocr.digest(active.read_bytes())
    receipt['reviewed_text_sha256'] = active_digest
    write_manifest(manifest, receipt)
    frozen = snapshot(directory)
    candidate = wrong(last=2)
    active_candidate = json.loads((other / candidate['candidate_file']).read_bytes())
    check(active_candidate['active_reviewed_text_sha256'] == active_digest and
          active_candidate['source_manifest_sha256'] == ocr.digest(frozen['view.json']),
          'candidate binds exact active review CAS digest without approving/replacing it')
    check([x['page'] for x in active_candidate['pages']] == [1, 2] and snapshot(directory) == frozen,
          'complete batch retains ordered original pages and active artifacts')
    (other / candidate['candidate_file']).unlink()
    active.write_bytes(active.read_bytes() + b' ')
    refuses(wrong, 'corrupt active sidecar refused')
    active.write_bytes(frozen['reviewed-text.json'])
    def changed_receipt(_png):
        manifest.write_bytes(frozen['view.json'] + b' ')
        return b'valid text'
    refuses(lambda: wrong(engine=lambda *_: ('tesseract 5.5.0', changed_receipt)), 'receipt changed while OCR in flight refused')
    manifest.write_bytes(frozen['view.json'])
    page1 = directory / 'page-0001-1800.webp'
    def changed_image(_png):
        page1.write_bytes(frozen[page1.name][:-1] + b'!')
        return b'valid text'
    refuses(lambda: wrong(engine=lambda *_: ('tesseract 5.5.0', changed_image)), 'image changed after OCR refused on second exact hash check')
    page1.write_bytes(frozen[page1.name])
    page1.write_bytes(frozen[page1.name][:-1] + b'!')
    refuses(wrong, 'actual corrupted image bytes refused')
    page1.write_bytes(frozen[page1.name])
    changed = json.loads(frozen['view.json'])
    changed['pages'][0]['width'] = 899
    write_manifest(manifest, changed)
    refuses(wrong, 'actual image geometry mismatch refused')
    changed['pages'][0]['width'] = 900
    changed['pages'][0]['page'] = 2
    write_manifest(manifest, changed)
    refuses(wrong, 'invalid source page order refused')
    manifest.write_bytes(frozen['view.json'].replace(b'"version":1', b'"version":1,"version":1'))
    refuses(wrong, 'ambiguous receipt duplicate key refused')
    manifest.write_bytes(frozen['view.json'])
    if os.name == 'posix':
        renamed = directory / 'hidden-image.webp'
        page1.rename(renamed)
        page1.symlink_to(renamed)
        refuses(wrong, 'linked raster refused even if hash matches')
        page1.unlink()
        renamed.rename(page1)
        link = root / 'linked-candidate'
        link.symlink_to(other, target_is_directory=True)
        refuses(lambda: run(candidates=link), 'linked staging root refused')
    check(not list(other.iterdir()), 'all invalid runs leave no candidate or pending output')
    check(snapshot(directory) == frozen, 'all source readbacks preserve exact active artifact')
    # The actual PHP authority rejects the deliberately non-installable schema.
    php = os.getenv('FAS_TEST_PHP') or shutil.which('php')
    if php:
        script = r'''require $argv[1].'/src/manuals/ReviewedViewText.php';$r=json_decode(file_get_contents($argv[2]),true);
try {\FAS\Manuals\ReviewedViewText::fromJson(file_get_contents($argv[3]),28,$argv[4],$r['pages']);exit(2);}catch(\UnexpectedValueException $e){exit(0);}'''
        check(subprocess.run([php, '-r', script, str(ROOT), str(manifest), str(target), source_sha],
                             capture_output=True).returncode == 0, 'actual PHP reviewed authority rejects candidate')
    else:
        print('Local PHP not present; hosted PHP authority rejection still required.')
    # Actual local bounded process capture is separately exercised without Tesseract/mock shell.
    check(ocr.run_bounded([sys.executable, '-c', 'import sys;sys.stdout.buffer.write(b"ok")'], b'', 5, 2, os.environ) == b'ok',
          'real bounded stdout capture')
    refuses(lambda: ocr.run_bounded([sys.executable, '-c', 'import sys;sys.stdout.buffer.write(b"x"*100000)'], b'', 5, 10, os.environ),
            'real oversized subprocess stdout refused')
    refuses(lambda: ocr.run_bounded([sys.executable, '-c', 'import time;time.sleep(4)'], b'', 1, 10, os.environ),
            'real subprocess timeout refuses')
    if '--real-tesseract' in sys.argv:
        # Only synthesized, high-contrast workshop text; no source PDF or external OCR.
        pixels = image_bytes('VISIBLE WORKSHOP NOTES')
        page1.write_bytes(pixels)
        receipt['pages'][0]['bytes'] = len(pixels)
        receipt['pages'][0]['sha256'] = ocr.digest(pixels)
        receipt.pop('reviewed_text_sha256')
        write_manifest(manifest, receipt)
        # Fresh candidate root for exact new source revision.
        r = wrong(engine=ocr.local_engine)
        actual = json.loads((other / r['candidate_file']).read_bytes())
        check('VISIBLE WORKSHOP NOTES' in actual['pages'][0]['candidate_text'].upper() and actual['review_required'],
              'actual local Tesseract recognizes synthetic visible text without approval')
        check(ocr.digest(page1.read_bytes()) == receipt['pages'][0]['sha256'], 'actual OCR preserves approved raster bytes')
        print('Actual local Tesseract synthetic visible text passed; not real manual OCR accuracy.')

print(f'{checks} private OCR candidate boundary checks passed; no actual manuals, approval or publication.')
