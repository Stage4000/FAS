"""Synthetic end-to-end acceptance for offline review, explicit decisions and assembly."""
import copy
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

from PIL import Image, ImageDraw

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / 'scripts/manuals-review-batches.py'
spec = importlib.util.spec_from_file_location('fas_ocr', ROOT / 'scripts/manuals-ocr-candidates.py')
ocr = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ocr)
checks = 0
SOURCE = 'ab' * 32
ID = 28
# The isolated hosted runner supplies its pinned PHP 8.3 executable. Make
# the CLI's normal PATH resolution use that exact binary, not an unrelated
# default PHP installation. Local operators can simply put PHP on PATH.
PHP = Path(os.environ.get('FAS_TEST_PHP') or shutil.which('php') or '').resolve(strict=True)
assert PHP.is_file(), 'Local PHP CLI required'
php_path = None
if os.name == 'posix' and os.environ.get('FAS_TEST_PHP') and PHP.name != 'php':
    php_path = tempfile.TemporaryDirectory(prefix='fas-review-php-path-')
    (Path(php_path.name) / 'php').symlink_to(PHP)
    os.environ['PATH'] = php_path.name + os.pathsep + os.environ['PATH']


def check(condition, label):
    global checks
    assert condition, label
    checks += 1


def raw_json(value):
    return (json.dumps(value, ensure_ascii=False, separators=(',', ':')) + '\n').encode('utf-8')


def image(text):
    picture = Image.new('RGB', (420, 560), 'white')
    if text:
        ImageDraw.Draw(picture).text((28, 70), text, fill='black')
    buffer = io.BytesIO()
    picture.save(buffer, 'WEBP', lossless=True)
    return buffer.getvalue()


def tree_snapshot(root):
    return {str(p.relative_to(root)): p.read_bytes() for p in root.rglob('*') if p.is_file()}


def cli(*args, allowed=True):
    result = subprocess.run([sys.executable, str(SCRIPT), *map(str, args)], capture_output=True, timeout=45)
    if allowed:
        assert result.returncode == 0, result.stderr.decode(errors='replace')
        return json.loads(result.stdout)
    check(result.returncode != 0, 'invalid operation refused')
    check(not result.stdout, 'no private text or misleading success receipt on failure')
    return result


def fixture(folder, active=True):
    roots = {}
    for name in ('storage', 'web', 'candidates', 'reviews', 'outputs'):
        directory = folder / name
        directory.mkdir(mode=0o700)
        roots[name] = directory
    directory = roots['storage'] / 'view-pages' / str(ID) / SOURCE
    directory.mkdir(parents=True)
    pages = []
    for number, text in enumerate(('Existing verified text', '', 'SYNTHETIC corrected text', '', 'Review later'), 1):
        raw = image(text)
        (directory / f'page-{number:04}-1800.webp').write_bytes(raw)
        pages.append({'page': number, 'width': 420, 'height': 560, 'bytes': len(raw), 'sha256': ocr.digest(raw)})
    manifest = {'version': 1, 'complete': True, 'manual_id': ID, 'source_sha256': SOURCE,
                'total_pages': len(pages), 'pages': pages}
    old = None
    if active:
        old = {'version': 1, 'manual_id': ID, 'source_sha256': SOURCE,
               'image_set_sha256': ocr.digest(''.join(f"{p['page']}:{p['width']}:{p['height']}:{p['bytes']}:{p['sha256']}\n" for p in pages).encode()),
               'approval': 'reviewed-raster-ocr-v1', 'approval_reference': 'Previous independent ticket',
               'pages': [{'page': p['page'], 'image_sha256': p['sha256'],
                          'ocr_approved': i < 2, 'text': ('Existing verified text' if i == 0 else '') if i < 2 else None}
                         for i, p in enumerate(pages)],
               'outline': [{'page': 1, 'title': 'Synthetic introduction', 'approved': True}]}
        old_bytes = raw_json(old)
        manifest['reviewed_text_sha256'] = ocr.digest(old_bytes)
        (directory / 'reviewed-text.json').write_bytes(old_bytes)
    (directory / 'view.json').write_bytes(raw_json(manifest))
    return roots, directory, manifest, old


def generated(roots, first, last, texts):
    iterator = iter(texts)
    def fake_engine(language, timeout):
        return 'tesseract 5.5.0', lambda png: next(iterator).encode('utf-8')
    return ocr.prepare(roots['storage'], roots['web'], roots['candidates'], ID, SOURCE, first, last,
                       'eng', 30, 500000, engine_factory=fake_engine)['candidate_file']


def common(roots):
    return ['--private-root', roots['storage'], '--web-root', roots['web'],
            '--candidate-root', roots['candidates'], '--review-root', roots['reviews'],
            '--manual-id', ID, '--source-sha256', SOURCE]


def prepare(roots, candidate, budget=600000, allowed=True):
    return cli('prepare', *common(roots), '--candidate', candidate, '--max-review-bytes', budget, allowed=allowed)


def assemble(roots, decisions, expected, reference='Independent approval ticket 42', allowed=True):
    args = ['assemble', *common(roots), '--output-root', roots['outputs'],
            '--expected-current-sha', expected, '--approval-reference', reference]
    for name in decisions:
        args += ['--decision', name]
    return cli(*args, allowed=allowed)


def private_permissions(root):
    if os.name == 'posix':
        check(all(stat.S_IMODE(p.stat().st_mode) & 0o077 == 0 for p in root.rglob('*')),
              'new review and output artifacts are private owner-only')


with tempfile.TemporaryDirectory(prefix='fas-private-review-') as folder:
    roots, directory, manifest, old = fixture(Path(folder).resolve())
    source_before = tree_snapshot(roots['storage'])
    first = generated(roots, 1, 3, ['Previous OCR', 'Wrong blank guess', 'OCR error </script><script>window.injected=true</script>'])
    second = generated(roots, 4, 5, ['', 'Review later'])
    candidate_before = tree_snapshot(roots['candidates'])
    # Prepare from the real candidate generator, not a fabricated reviewed bundle.
    prepare(roots, first, budget=1, allowed=False)
    check(not list(roots['reviews'].iterdir()), 'failed preparation leaves no review package')
    one, two = prepare(roots, first), prepare(roots, second)
    check(one['state'] == two['state'] == 'review_required' and not one['installed'] and not two['published'],
          'preparation cannot approve, install or publish')
    prepare(roots, first, allowed=False)
    check(len(list(roots['reviews'].iterdir())) == 2, 'review packages never overwritten')
    packages = [roots['reviews'] / value['review_package'] for value in (one, two)]
    for package in packages:
        receipt = json.loads((package / 'review-receipt.json').read_bytes())
        for row in receipt['pages']:
            name = f"page-{row['page']:04}-1800.webp"
            check((package / name).read_bytes() == (directory / name).read_bytes(), 'review page is exact source raster')
    # Test the actual local browser interface, its exported decisions and CLI assembly.
    browser = subprocess.run(['node', str(ROOT / 'tests/manuals/review-batch-browser-test.cjs'),
                              *map(str, packages), str(roots['reviews'])],
                             capture_output=True, timeout=45)
    assert browser.returncode == 0, browser.stderr.decode(errors='replace')
    print(browser.stdout.decode().strip())
    decisions = [p.name + '.decision.json' for p in packages]
    first_decision = json.loads((roots['reviews'] / decisions[0]).read_bytes())
    second_decision = json.loads((roots['reviews'] / decisions[1]).read_bytes())
    check([x['decision'] for x in first_decision['pages']] == ['preserve', 'preserve', 'approve_text'],
          'browser decisions never replace existing reviewed pages')
    check(first_decision['pages'][2]['text'] == 'SYNTHETIC corrected text', 'corrected not raw candidate')
    check([x['decision'] for x in second_decision['pages']] == ['approve_blank', 'defer'],
          'blank approval distinct from deferred pages')
    expected = manifest['reviewed_text_sha256']

    def reject_variant(mutator, label, base=first_decision):
        altered = copy.deepcopy(base)
        mutator(altered)
        file = roots['reviews'] / 'invalid.decision.json'
        file.write_bytes(raw_json(altered))
        output_before = tree_snapshot(roots['outputs'])
        assemble(roots, [file.name], expected, allowed=False)
        check(tree_snapshot(roots['outputs']) == output_before, label)
        file.unlink()

    reject_variant(lambda d: d.update(attested=False), 'missing independent attestation leaves no output')
    reject_variant(lambda d: d.update(reviewer_reference=''), 'missing reviewer reference refused')
    reject_variant(lambda d: d['pages'][2].update(reviewed_visible_raster=False), 'explicit raster review required')
    reject_variant(lambda d: d['pages'][2].update(page=2), 'wrong page number rejected')
    reject_variant(lambda d: d['pages'][2].update(image_sha256='0'*64), 'wrong raster hash rejected')
    reject_variant(lambda d: d['pages'][2].update(text=''), 'empty text cannot masquerade as approval')
    reject_variant(lambda d: d['pages'][2].update(text='x\x00y'), 'control bytes rejected')
    reject_variant(lambda d: d['pages'][2].update(text='é'*17000), 'UTF-8 byte bound enforced')
    reject_variant(lambda d: d['pages'][0].update(decision='approve_text', reviewed_visible_raster=True, text='Overwrite'),
                   'already approved page cannot be overwritten')
    reject_variant(lambda d: d['pages'][0].update(decision='approve_blank', reviewed_visible_raster=True, text=''),
                   'prior text cannot be erased')
    reject_variant(lambda d: d['pages'][0].update(text='smuggled'), 'preserved page cannot carry submitted text')
    reject_variant(lambda d: d['pages'][1].update(decision='approve_text', reviewed_visible_raster=True, text='Not blank'),
                   'prior approved blank preserved')
    reject_variant(lambda d: d['pages'][0].update(decision='approve_blank', text='not blank'),
                   'blank approval cannot carry text', second_decision)
    reject_variant(lambda d: d['pages'][1].update(text='smuggled candidate'), 'deferred text rejected', second_decision)
    reject_variant(lambda d: d['pages'].pop(), 'incomplete decision list rejected')
    reject_variant(lambda d: d.update(review_receipt_sha256='0'*64), 'wrong review receipt rejected')
    reject_variant(lambda d: d.update(candidate_sha256='0'*64), 'wrong candidate digest rejected')
    reject_variant(lambda d: d.update(active_reviewed_text_sha256=None), 'stale active receipt rejected')
    reject_variant(lambda d: d['pages'][2].update(decision='defer', reviewed_visible_raster=False, text=None),
                   'no approved pages creates no bundle')
    file = roots['reviews'] / 'candidate-only.decision.json'
    file.write_bytes((roots['candidates'] / first).read_bytes())
    assemble(roots, [file.name], expected, allowed=False)
    file.unlink()
    duplicate = roots['reviews'] / 'duplicate.decision.json'
    duplicate.write_bytes((roots['reviews'] / decisions[0]).read_bytes())
    assemble(roots, [decisions[0], duplicate.name], expected, allowed=False)
    duplicate.unlink()
    assemble(roots, decisions, 'none', allowed=False)
    assemble(roots, decisions, '0'*64, allowed=False)
    assemble(roots, decisions, expected, reference='', allowed=False)
    # Wrong source pixels, receipt or active text cannot be repaired by approver input.
    raster = directory / 'page-0003-1800.webp'
    original_raster = raster.read_bytes()
    raster.write_bytes(image('Wrong visible text'))
    assemble(roots, decisions, expected, allowed=False)
    raster.write_bytes(original_raster)
    package_raster = packages[0] / raster.name
    package_raster.write_bytes(image('Wrong package image'))
    assemble(roots, decisions, expected, allowed=False)
    package_raster.write_bytes(original_raster)
    active_file = directory / 'reviewed-text.json'
    original_active = active_file.read_bytes()
    active_file.write_bytes(original_active + b' ')
    assemble(roots, decisions, expected, allowed=False)
    active_file.write_bytes(original_active)
    receipt_file = directory / 'view.json'
    original_receipt = receipt_file.read_bytes()
    receipt_file.write_bytes(original_receipt + b' ')
    assemble(roots, decisions, expected, allowed=False)
    receipt_file.write_bytes(original_receipt)
    candidate_path = roots['candidates'] / first
    original_candidate = candidate_path.read_bytes()
    candidate_path.write_bytes(original_candidate + b' ')
    assemble(roots, decisions, expected, allowed=False)
    candidate_path.write_bytes(original_candidate)
    # Unselected corrupted source page also refuses entire independently validated bundle.
    unselected = directory / 'page-0005-1800.webp'
    original_unselected = unselected.read_bytes()
    unselected.write_bytes(image('Different deferred page'))
    assemble(roots, [decisions[0]], expected, allowed=False)
    unselected.write_bytes(original_unselected)
    check(not list(roots['outputs'].iterdir()), 'all invalid attempts leave no staged output')
    receipt = assemble(roots, decisions, expected)
    output = roots['outputs'] / receipt['output_package']
    bundle = json.loads((output / 'reviewed-text.json').read_bytes())
    audit = json.loads((output / 'assembly-receipt.json').read_bytes())
    check(receipt['independent_consumer_validated'] and not receipt['installed'] and not receipt['published'],
          'actual PHP consumer validation without installation')
    check(bundle['pages'][:2] == old['pages'][:2] and bundle['outline'] == old['outline'],
          'previously approved strings, approved blank and outline preserved exactly')
    check(bundle['pages'][2]['text'] == 'SYNTHETIC corrected text' and bundle['pages'][2]['ocr_approved'],
          'explicit corrected text reaches approved bundle')
    check(bundle['pages'][3]['text'] == '' and bundle['pages'][3]['ocr_approved'],
          'independently verified blank approved')
    check(bundle['pages'][4]['text'] is None and not bundle['pages'][4]['ocr_approved'],
          'deferred page remains null')
    check(audit['expected_current_sha'] == expected and audit['active_reviewed_text_sha256'] == expected
          and audit['reviewed_text_sha256'] == ocr.digest((output / 'reviewed-text.json').read_bytes()),
          'assembly receipt binds exact active CAS and final reviewed bundle')
    check(audit['new_approved_pages'] == 2 and audit['total_approved_pages'] == 4
          and len(audit['decision_receipts']) == 2, 'partial batches merge without losing prior approvals')
    check([d['approved_page_numbers'] for d in audit['decision_receipts']] == [[3], [4]],
          'assembly audit identifies exact newly approved page numbers')
    # Independently consume the final bundle with the production search model.
    validator = ROOT / 'src/manuals/ReviewedViewText.php'
    consumer = subprocess.run([str(PHP), '-r',
        r' require $argv[1]; $data=json_decode(stream_get_contents(STDIN),true,16,JSON_THROW_ON_ERROR); '
        r'$v=\FAS\Manuals\ReviewedViewText::fromJson($data["bundle"],28,$data["source"],$data["images"]); '
        r'echo json_encode([$v->page(1),$v->page(4),$v->search("SYNTHETIC corrected text"),$v->search("Review later"),$v->outline()],JSON_THROW_ON_ERROR);',
        str(validator)],input=raw_json({'bundle':(output/'reviewed-text.json').read_text(),
            'source':SOURCE,'images':manifest['pages']}),capture_output=True,timeout=20)
    assert consumer.returncode == 0, consumer.stderr.decode(errors='replace')
    old_text, blank, found, deferred, outline = json.loads(consumer.stdout)
    check(old_text == 'Existing verified text' and blank == '' and [r['page'] for r in found['matches']] == [3]
          and deferred['matches'] == [] and outline == [{'page':1,'title':'Synthetic introduction'}],
          'actual reader search finds only the approved corrected text and preserves the outline')
    outputs_before = tree_snapshot(roots['outputs'])
    assemble(roots, decisions, expected, allowed=False)
    check(tree_snapshot(roots['outputs']) == outputs_before, 'existing assembled package never overwritten')
    check(tree_snapshot(roots['storage']) == source_before and tree_snapshot(roots['candidates']) == candidate_before,
          'source receipt, rasters, existing reviewed text and raw candidates remain byte unchanged')
    check(not list(roots['web'].iterdir()), 'no generated file enters web root')
    private_permissions(roots['reviews'] / one['review_package'])
    private_permissions(output)
    # Refuse candidate/decision roots inside web and unsafe basename traversal.
    cli('prepare', *common({**roots, 'reviews': roots['web']}),
        '--candidate', first, '--max-review-bytes', 600000, allowed=False)
    cli('prepare', *common(roots), '--candidate', '../' + first, '--max-review-bytes', 600000, allowed=False)
    if os.name == 'posix':
        link = roots['reviews'] / 'linked.decision.json'
        link.symlink_to(roots['reviews'] / decisions[0])
        assemble(roots, [link.name], expected, allowed=False)
        link.unlink()

# First active revision: explicit none CAS; untouched pages remain unapproved.
with tempfile.TemporaryDirectory(prefix='fas-private-review-first-') as folder:
    roots, directory, manifest, _ = fixture(Path(folder).resolve(), active=False)
    source_before = tree_snapshot(roots['storage'])
    candidate = generated(roots, 3, 3, ['SYNTHETIC unreviewed text'])
    prepared = prepare(roots, candidate)
    package = roots['reviews'] / prepared['review_package']
    package_receipt = (package / 'review-receipt.json').read_bytes()
    binding = json.loads(package_receipt)
    # Simulate independently edited JSON for an unattended local CLI consumer;
    # the real browser export was already exercised end to end above.
    decision = {key: binding[key] for key in ('candidate_file', 'candidate_sha256', 'manual_id',
        'source_sha256', 'source_manifest_sha256', 'image_set_sha256', 'active_reviewed_text_sha256')}
    decision.update(decision_schema='fas-raster-review-decisions-v1', review_package=package.name,
        review_receipt_sha256=ocr.digest(package_receipt), reviewer_reference='Synthetic reviewer',
        attestation=('I independently compared each approved text or approved blank '
                     'against the exact visible raster and corrected it where needed.'), attested=True,
        pages=[{'page': 3, 'image_sha256': manifest['pages'][2]['sha256'], 'decision': 'approve_text',
                'reviewed_visible_raster': True, 'text': 'SYNTHETIC corrected text'}])
    file = roots['reviews'] / 'first.decision.json'
    file.write_bytes(raw_json(decision))
    assemble(roots, [file.name], '0'*64, allowed=False)
    receipt = assemble(roots, [file.name], 'none')
    bundle = json.loads((roots['outputs'] / receipt['output_package'] / 'reviewed-text.json').read_bytes())
    check(sum(p['ocr_approved'] for p in bundle['pages']) == 1 and len(bundle['pages']) == 5,
          'first review supports partial complete-bundle assembly')
    check(tree_snapshot(roots['storage']) == source_before and not (directory / 'reviewed-text.json').exists(),
          'first assembly never installs a sidecar')

# A synthetic long manual validates operational scale without using real-book data.
with tempfile.TemporaryDirectory(prefix='fas-private-review-long-') as folder:
    base = Path(folder).resolve()
    roots = {}
    for name in ('storage', 'web', 'candidates', 'reviews', 'outputs'):
        roots[name] = base / name
        roots[name].mkdir(mode=0o700)
    directory = roots['storage'] / 'view-pages' / str(ID) / SOURCE
    directory.mkdir(parents=True)
    raster = Image.new('RGB', (90, 120), 'white')
    ImageDraw.Draw(raster).text((3, 12), 'Synthetic', fill='black')
    buffer = io.BytesIO()
    raster.save(buffer, 'WEBP', lossless=True)
    pixels = buffer.getvalue()
    images = []
    for number in range(1, 533):
        (directory / f'page-{number:04}-1800.webp').write_bytes(pixels)
        images.append({'page': number, 'width': 90, 'height': 120, 'bytes': len(pixels), 'sha256': ocr.digest(pixels)})
    manifest = {'version': 1, 'complete': True, 'manual_id': ID, 'source_sha256': SOURCE,
                'total_pages': 532, 'pages': images}
    (directory / 'view.json').write_bytes(raw_json(manifest))
    source_before = tree_snapshot(roots['storage'])
    name = generated(roots, 1, 64, ['Synthetic'] * 64)
    prepared = prepare(roots, name)
    package = roots['reviews'] / prepared['review_package']
    receipt_raw = (package / 'review-receipt.json').read_bytes()
    binding = json.loads(receipt_raw)
    decision = {key: binding[key] for key in ('candidate_file', 'candidate_sha256', 'manual_id',
        'source_sha256', 'source_manifest_sha256', 'image_set_sha256', 'active_reviewed_text_sha256')}
    decision.update(decision_schema='fas-raster-review-decisions-v1', review_package=package.name,
        review_receipt_sha256=ocr.digest(receipt_raw), reviewer_reference='Synthetic long-manual reviewer',
        attestation=('I independently compared each approved text or approved blank '
                     'against the exact visible raster and corrected it where needed.'), attested=True,
        pages=[{'page': number, 'image_sha256': images[number-1]['sha256'],
                'decision': 'approve_text' if number == 64 else 'defer',
                'reviewed_visible_raster': number == 64, 'text': 'Synthetic' if number == 64 else None}
               for number in range(1, 65)])
    decision_file = roots['reviews'] / 'long.decision.json'
    decision_file.write_bytes(raw_json(decision))
    result = assemble(roots, [decision_file.name], 'none')
    package_out = roots['outputs'] / result['output_package']
    bundle = json.loads((package_out / 'reviewed-text.json').read_bytes())
    check(len(bundle['pages']) == 532 and sum(p['ocr_approved'] for p in bundle['pages']) == 1
          and bundle['pages'][63]['text'] == 'Synthetic'
          and bundle['pages'][531]['text'] is None,
          '64-page review batch can stage partial approval in a 532-page complete bundle')
    check(tree_snapshot(roots['storage']) == source_before and not (directory/'reviewed-text.json').exists(),
          'large synthetic manual source remains unchanged')

print('PASS private raster review and assembly:', checks, 'checks')
if php_path is not None:
    php_path.cleanup()
