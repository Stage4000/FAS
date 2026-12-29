"""Assemble independently reviewed raster text off-host; never install or publish.

Prepare a private, offline browser review package from an exact candidate. Assemble
only explicitly reviewed decisions, conditional on the current raster/active receipt.
"""
import argparse
import hashlib
import importlib.util
import io
import json
import os
import re
import shutil
import stat
import subprocess
import sys
from pathlib import Path

from PIL import Image

# Reuse the candidate generator's exact receipt, path, size and text boundaries.
_spec = importlib.util.spec_from_file_location(
    'fas_ocr_candidates', Path(__file__).with_name('manuals-ocr-candidates.py'))
ocr = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(ocr)

PACKAGE_SCHEMA = 'fas-raster-review-package-v1'
DECISION_SCHEMA = 'fas-raster-review-decisions-v1'
ATTESTATION = ('I independently compared each approved text or approved blank '
               'against the exact visible raster and corrected it where needed.')
MAX_DECISIONS = 128
MAX_REVIEW_BYTES = 136 * 1024 * 1024  # 64 bounded WebP pages + review interface
SAFE_NAME = re.compile(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,249}\Z')
CANDIDATE_NAME = re.compile(r'[1-9][0-9]{0,14}-[a-f0-9]{64}-[a-f0-9]{64}-[0-9]{4}-[0-9]{4}\.candidate\.json\Z')
PHP_VALIDATOR = r"""
require $argv[1];
$packet = json_decode(stream_get_contents(STDIN), true, 20, JSON_THROW_ON_ERROR);
\FAS\Manuals\ReviewedViewText::fromJson(
    $packet['bundle'], $packet['id'], $packet['source'], $packet['images']);
echo "validated\n";
"""


class ReviewError(ValueError):
    """An operator-facing refusal consisting only of a fixed safe message."""


def need(condition, message='Invalid review artifact'):
    if not condition:
        raise ReviewError(message)


def json_bytes(data):
    return (json.dumps(data, ensure_ascii=False, separators=(',', ':')) + '\n').encode('utf-8')


def reject_constant(_):
    raise ValueError('Invalid JSON constant')


def parse(raw):
    try:
        return json.loads(raw.decode('utf-8'), object_pairs_hook=ocr.unique_object,
                          parse_constant=reject_constant)
    except RecursionError:
        raise ReviewError('Review JSON is nested too deeply') from None


def keys(value, expected):
    return isinstance(value, dict) and set(value) == set(expected)


def safe_text(value, maximum, *, nonempty=False):
    return (isinstance(value, str) and len(value.encode('utf-8')) <= maximum
            and not ocr.FORBIDDEN_TEXT.search(value) and (not nonempty or bool(value.strip())))


def bounded_name(value, ending):
    need(isinstance(value, str) and SAFE_NAME.fullmatch(value) and value.endswith(ending),
         'Use a safe artifact basename, not a path')
    return value


def roots(private_root, web_root, candidate_root, review_root, output_root=None):
    values = [private_root, web_root, candidate_root, review_root]
    if output_root is not None:
        values.append(output_root)
    values = [ocr.canonical_dir(v) for v in values]
    for i, left in enumerate(values):
        for right in values[i + 1:]:
            need(left != right and not left.is_relative_to(right) and not right.is_relative_to(left),
                 'Source, web, candidate, review and output roots must be separate directories')
    # Owner-only writable review and output roots avoid leaking edited text or
    # visible pages. Windows operators must use an equivalent private ACL.
    if os.name == 'posix':
        for directory in values[3:]:
            need(stat.S_IMODE(directory.stat().st_mode) & 0o077 == 0,
                 'Review and output roots must be owner-only (chmod 700)')
        for directory in (values[0], values[2]):
            need(stat.S_IMODE(directory.stat().st_mode) & 0o007 == 0,
                 'Raster and candidate roots must not be world-accessible')
    return values


def validate_php(raw, id_, source_sha, images):
    """Independent consumer validation, with no application config or installer."""
    executable = shutil.which('php')
    need(executable is not None, 'Install local PHP CLI for independent reviewed-text validation')
    validator = Path(__file__).resolve().parent.parent / 'src/manuals/ReviewedViewText.php'
    need(validator.is_file() and not validator.is_symlink(), 'Missing reviewed-text consumer')
    packet = json_bytes({'bundle': raw.decode('utf-8'), 'id': id_,
                         'source': source_sha, 'images': images})
    # A bounded, local pure parser only. Never expose source strings or errors
    # from its exception handling on the console.
    try:
        response = ocr.run_bounded([str(Path(executable).resolve(strict=True)), '-n', '-r',
                                    PHP_VALIDATOR, str(validator)], packet, 30, 64, ocr.engine_env())
    except (OSError, ValueError, subprocess.SubprocessError):
        raise ReviewError('Independent reviewed-text validation did not complete or refused the bundle') from None
    need(response == b'validated\n', 'Independent reviewed-text consumer returned an invalid receipt')


def snapshot(private, id_, source_sha):
    need(ocr.integer(id_, 999999999999999) and ocr.hash_value(source_sha), 'Invalid manual identity')
    directory = ocr.confined_dir(private, 'view-pages', str(id_), source_sha)
    raw, images, image_set, active = ocr.load_manifest(directory, id_, source_sha)
    rows = [{'page': row['page'], 'image_sha256': row['sha256'],
             'ocr_approved': False, 'text': None} for row in images]
    outline = []
    if active is not None:
        active_raw = ocr.read_regular(directory / 'reviewed-text.json', ocr.MAX_BUNDLE)
        need(ocr.digest(active_raw) == active, 'Active reviewed text changed')
        validate_php(active_raw, id_, source_sha, images)
        current = parse(active_raw)
        # Keep the exact approved strings (including approved blanks), approved
        # flags, and outline order. Do not carry unknown metadata into a bundle.
        rows = [{'page': row['page'], 'image_sha256': row['image_sha256'],
                 'ocr_approved': row['ocr_approved'], 'text': row.get('text')}
                for row in current['pages']]
        outline = [{'page': entry['page'], 'title': entry['title'], 'approved': True}
                   for entry in current.get('outline', [])]
    return {'directory': directory, 'manifest': raw, 'images': images, 'image_set': image_set,
            'active': active, 'rows': rows, 'outline': outline}


def unchanged(state, private, id_, source_sha):
    directory = ocr.confined_dir(private, 'view-pages', str(id_), source_sha)
    raw, _, _, _ = ocr.load_manifest(directory, id_, source_sha)
    need(directory == state['directory'] and raw == state['manifest'],
         'Source or active reviewed receipt changed; start a new independent review')


def verify_raster(path, row, *, decode):
    raw = ocr.read_regular(path, row['bytes'])
    need(len(raw) == row['bytes'] and ocr.digest(raw) == row['sha256']
         and raw[:4] == b'RIFF' and raw[8:12] == b'WEBP', 'Page bytes differ from raster receipt')
    with Image.open(io.BytesIO(raw)) as image:
        need(image.format == 'WEBP' and image.size == (row['width'], row['height'])
             and getattr(image, 'n_frames', 1) == 1 and image.mode == 'RGB',
             'Wrong raster geometry, format or color mode')
        if decode:
            image.load()
    return raw


def page_name(page):
    return f'page-{page:04}-1800.webp'


def candidate(candidates, name, state, id_, source_sha):
    need(isinstance(name, str) and CANDIDATE_NAME.fullmatch(name), 'Invalid candidate basename')
    raw = ocr.read_regular(candidates / name, ocr.MAX_BUNDLE)
    data = parse(raw)
    expected = ('candidate_schema', 'review_required', 'state', 'manual_id', 'source_sha256',
                'image_set_sha256', 'source_manifest_sha256', 'active_reviewed_text_sha256',
                'total_pages', 'batch', 'engine', 'pages')
    need(keys(data, expected) and data['candidate_schema'] == ocr.SCHEMA
         and data['review_required'] is True and data['state'] == 'unreviewed'
         and type(data['manual_id']) is int and data['manual_id'] == id_
         and data['source_sha256'] == source_sha and data['image_set_sha256'] == state['image_set']
         and data['source_manifest_sha256'] == ocr.digest(state['manifest'])
         and data['active_reviewed_text_sha256'] == state['active']
         and type(data['total_pages']) is int and data['total_pages'] == len(state['images']),
         'Candidate does not match the exact current source and active receipt')
    batch = data['batch']
    need(keys(batch, ('first', 'last')), 'Invalid candidate batch')
    first, last = batch['first'], batch['last']
    need(ocr.integer(first, len(state['images'])) and ocr.integer(last, len(state['images']))
         and first <= last and last - first + 1 <= ocr.MAX_BATCH, 'Invalid candidate range')
    need(name == f"{id_}-{source_sha}-{ocr.digest(state['manifest'])}-{first:04}-{last:04}.candidate.json",
         'Candidate filename does not bind its receipt')
    engine = data['engine']
    need(keys(engine, ('version', 'language', 'page_segmentation_mode'))
         and isinstance(engine['version'], str)
         and re.fullmatch(r'tesseract [0-9][A-Za-z0-9.+_~-]{0,79}', engine['version'])
         and isinstance(engine['language'], str) and ocr.LANGUAGE.fullmatch(engine['language'])
         and type(engine['page_segmentation_mode']) is int and engine['page_segmentation_mode'] == 3,
         'Invalid candidate engine receipt')
    pages = data['pages']
    need(isinstance(pages, list) and len(pages) == last - first + 1, 'Incomplete candidate batch')
    for row, image in zip(pages, state['images'][first - 1:last]):
        need(keys(row, ('page', 'image_sha256', 'status', 'candidate_text'))
             and type(row['page']) is int and row['page'] == image['page']
             and row['image_sha256'] == image['sha256'] and safe_text(row['candidate_text'], ocr.MAX_PAGE_TEXT)
             and row['status'] == ('candidate' if row['candidate_text'].strip() else 'no_text_detected'),
             'Invalid candidate page or text binding')
    return data, ocr.digest(raw)


def package_receipt(data, sha, name, state):
    return {'package_schema': PACKAGE_SCHEMA, 'candidate_file': name, 'candidate_sha256': sha,
            'manual_id': data['manual_id'], 'source_sha256': data['source_sha256'],
            'image_set_sha256': data['image_set_sha256'],
            'source_manifest_sha256': data['source_manifest_sha256'],
            'active_reviewed_text_sha256': state['active'], 'total_pages': data['total_pages'],
            'batch': data['batch'], 'pages': [
                {'page': row['page'], 'image_sha256': row['image_sha256'],
                 'already_approved': state['rows'][row['page'] - 1]['ocr_approved']}
                for row in data['pages']]}


def exclusive_file(path, raw):
    # Existing private artifacts must never be replaced.
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | getattr(os, 'O_BINARY', 0), 0o600)
    with os.fdopen(fd, 'wb') as out:
        need(out.write(raw) == len(raw), 'Incomplete private write')
        out.flush()
        os.fsync(out.fileno())
    need(ocr.read_regular(path, len(raw)) == raw, 'Private artifact readback differs')


def create_package(root, name, artifacts, final_name, final_raw, before_commit):
    """Exclusive directory, private staged files, receipt written last.

    A killed run may leave an incomplete private directory. It is never treated
    as complete and is not overwritten by another run.
    """
    need(ocr.canonical_dir(root) == root, 'Output directory changed')
    directory = root / name
    directory.mkdir(mode=0o700)
    try:
        need(ocr.canonical_dir(directory) == directory, 'Private package directory changed')
        for filename, raw in artifacts:
            exclusive_file(directory / filename, raw)
        before_commit()
        exclusive_file(directory / final_name, final_raw)
    except BaseException:
        # This directory was created exclusively by this process. Never remove a
        # pre-existing package or follow a substituted directory link.
        if directory.is_dir() and not directory.is_symlink() and directory.resolve() == directory:
            shutil.rmtree(directory)
        raise
    return directory


def prepare_review(private_root, web_root, candidate_root, review_root, id_, source_sha,
                   name, max_review_bytes):
    private, _, candidates, reviews = roots(private_root, web_root, candidate_root, review_root)
    need(ocr.integer(max_review_bytes, MAX_REVIEW_BYTES), 'Select a bounded review-package byte budget')
    state = snapshot(private, id_, source_sha)
    data, sha = candidate(candidates, name, state, id_, source_sha)
    receipt = package_receipt(data, sha, name, state)
    receipt_raw = json_bytes(receipt)
    package = f'review-{id_}-{sha}'
    page_rows = []
    total = len(receipt_raw)
    for row in data['pages']:
        image = state['images'][row['page'] - 1]
        total += image['bytes']
        page_rows.append({**row, 'width': image['width'], 'height': image['height'],
                          'already_approved': state['rows'][row['page'] - 1]['ocr_approved'],
                          'approved_text': state['rows'][row['page'] - 1]['text']})
    document = review_html({'receipt': receipt, 'receipt_sha256': ocr.digest(receipt_raw),
                            'review_package': package, 'attestation': ATTESTATION,
                            'pages': page_rows})
    total += len(document)
    need(total <= max_review_bytes and shutil.disk_usage(reviews).free >= total,
         'Review package exceeds measured private storage budget')
    def artifacts():
        for row in data['pages']:
            image = state['images'][row['page'] - 1]
            yield page_name(row['page']), verify_raster(state['directory'] / page_name(row['page']), image, decode=True)
        yield 'review.html', document
    def final_check():
        unchanged(state, private, id_, source_sha)
        _, again = candidate(candidates, name, state, id_, source_sha)
        need(again == sha, 'Candidate changed during preparation')
        for row in data['pages']:
            image = state['images'][row['page'] - 1]
            verify_raster(state['directory'] / page_name(row['page']), image, decode=False)
        unchanged(state, private, id_, source_sha)
    directory = create_package(reviews, package, artifacts(), 'review-receipt.json', receipt_raw, final_check)
    return {'review_package': directory.name, 'review_receipt_sha256': ocr.digest(receipt_raw),
            'manual_id': id_, 'first_page': data['batch']['first'], 'last_page': data['batch']['last'],
            'bytes': total, 'state': 'review_required', 'installed': False, 'published': False}


def review_decision(reviews, candidates, decision_name, state, id_, source_sha):
    raw = ocr.read_regular(reviews / bounded_name(decision_name, '.decision.json'), ocr.MAX_BUNDLE)
    decision = parse(raw)
    expected = ('decision_schema', 'review_package', 'review_receipt_sha256', 'candidate_file',
                'candidate_sha256', 'manual_id', 'source_sha256', 'source_manifest_sha256',
                'image_set_sha256', 'active_reviewed_text_sha256', 'reviewer_reference',
                'attestation', 'attested', 'pages')
    need(keys(decision, expected) and decision['decision_schema'] == DECISION_SCHEMA
         and type(decision['manual_id']) is int and decision['manual_id'] == id_
         and decision['source_sha256'] == source_sha and decision['image_set_sha256'] == state['image_set']
         and decision['source_manifest_sha256'] == ocr.digest(state['manifest'])
         and decision['active_reviewed_text_sha256'] == state['active']
         and decision['attestation'] == ATTESTATION and decision['attested'] is True
         and safe_text(decision['reviewer_reference'], 200, nonempty=True),
         'Missing independent review attestation or stale decision receipt')
    data, sha = candidate(candidates, decision['candidate_file'], state, id_, source_sha)
    need(decision['candidate_sha256'] == sha and decision['review_package'] == f'review-{id_}-{sha}',
         'Decision belongs to a different candidate')
    package = ocr.confined_dir(reviews, decision['review_package'])
    receipt_raw = ocr.read_regular(package / 'review-receipt.json', ocr.MAX_MANIFEST)
    expected_receipt = json_bytes(package_receipt(data, sha, decision['candidate_file'], state))
    need(receipt_raw == expected_receipt and decision['review_receipt_sha256'] == ocr.digest(receipt_raw),
         'Review package receipt does not match independently verified inputs')
    pages = decision['pages']
    need(isinstance(pages, list) and len(pages) == len(data['pages']), 'Decision must account for every batch page')
    approved = []
    for edited, original in zip(pages, data['pages']):
        page = original['page']
        image = state['images'][page - 1]
        active_row = state['rows'][page - 1]
        need(keys(edited, ('page', 'image_sha256', 'decision', 'reviewed_visible_raster', 'text'))
             and type(edited['page']) is int and edited['page'] == page
             and edited['image_sha256'] == image['sha256'], 'Wrong or reordered reviewed page')
        # Verify that the package held these exact raster pixels and the current
        # source still agrees, independent of the reviewer's exported file.
        verify_raster(package / page_name(page), image, decode=True)
        status = edited['decision']
        if active_row['ocr_approved']:
            need(status == 'preserve' and edited['reviewed_visible_raster'] is False and edited['text'] is None,
                 'This workflow never replaces previously approved pages')
        elif status == 'defer':
            need(edited['reviewed_visible_raster'] is False and edited['text'] is None,
                 'Deferred text must not enter an approved bundle')
        else:
            need(edited['reviewed_visible_raster'] is True
                 and ((status == 'approve_text' and safe_text(edited['text'], ocr.MAX_PAGE_TEXT, nonempty=True))
                      or (status == 'approve_blank' and edited['text'] == '')),
                 'Explicit raster review and corrected text or explicit blank approval are required')
            approved.append({'page': page, 'image_sha256': image['sha256'],
                             'ocr_approved': True, 'text': edited['text']})
    return approved, [row['page'] for row in pages], {
        'decision_file': decision_name, 'decision_sha256': ocr.digest(raw),
        'candidate_file': decision['candidate_file'], 'candidate_sha256': sha,
        'review_receipt_sha256': decision['review_receipt_sha256'],
        'reviewer_reference': decision['reviewer_reference'], 'approved_pages': len(approved),
        'approved_page_numbers': [row['page'] for row in approved]}


def assemble(private_root, web_root, candidate_root, review_root, output_root, id_, source_sha,
             decision_names, expected_current_sha, approval_reference):
    private, _, candidates, reviews, outputs = roots(
        private_root, web_root, candidate_root, review_root, output_root)
    need(isinstance(decision_names, list) and 1 <= len(decision_names) <= MAX_DECISIONS
         and len(set(decision_names)) == len(decision_names), 'Choose a bounded set of distinct review decisions')
    need(expected_current_sha == 'none' or ocr.hash_value(expected_current_sha),
         'Specify the observed active SHA-256 or explicit none')
    need(safe_text(approval_reference, 500, nonempty=True), 'A separate approval reference is required')
    state = snapshot(private, id_, source_sha)
    need(state['active'] == (None if expected_current_sha == 'none' else expected_current_sha),
         'The active review digest has changed; reconcile rather than reusing a stale decision')
    # Keep the assembly bounded even with many large decision inputs.
    seen = set()
    approved_count = 0
    audit = []
    decision_bytes = 0
    rows = [row.copy() for row in state['rows']]
    for name in decision_names:
        bounded_name(name, '.decision.json')
        decision_path = reviews / name
        need(decision_path.resolve(strict=True) == decision_path, 'Linked review decision')
        decision_bytes += decision_path.stat().st_size
        need(decision_bytes <= 3 * ocr.MAX_BUNDLE, 'Review decision inputs exceed bounded assembly budget')
        changes, pages, record = review_decision(reviews, candidates, name, state, id_, source_sha)
        need(not seen.intersection(pages), 'Overlapping decision batches must be reconciled')
        seen.update(pages)
        for row in changes:
            rows[row['page'] - 1] = row
        approved_count += len(changes)
        audit.append(record)
    need(approved_count > 0, 'No new explicitly approved pages; no bundle created')
    # Check the full current raster set bytes, format and geometry before making
    # a reviewed bundle. Decode was required for every presented review image;
    # the full-set pass reads one bounded page at a time.
    for image in state['images']:
        verify_raster(state['directory'] / page_name(image['page']), image, decode=False)
    bundle = {'version': 1, 'manual_id': id_, 'source_sha256': source_sha,
              'image_set_sha256': state['image_set'], 'approval': 'reviewed-raster-ocr-v1',
              'approval_reference': approval_reference, 'pages': rows, 'outline': state['outline']}
    raw = json_bytes(bundle)
    need(len(raw) <= ocr.MAX_BUNDLE, 'Complete reviewed text exceeds installer bundle bound')
    validate_php(raw, id_, source_sha, state['images'])
    sha = ocr.digest(raw)
    receipt = {'receipt_schema': 'fas-offline-reviewed-assembly-v1', 'manual_id': id_,
               'source_sha256': source_sha, 'source_manifest_sha256': ocr.digest(state['manifest']),
               'active_reviewed_text_sha256': state['active'], 'expected_current_sha': expected_current_sha,
               'image_set_sha256': state['image_set'], 'reviewed_text_sha256': sha,
               'approval_reference': approval_reference, 'decision_receipts': audit,
               'new_approved_pages': approved_count,
               'total_approved_pages': sum(row['ocr_approved'] for row in rows),
               'preserved_outline_entries': len(state['outline']),
               'independent_consumer_validated': True, 'installed': False, 'published': False}
    receipt_raw = json_bytes(receipt)
    need(shutil.disk_usage(outputs).free >= len(raw) + len(receipt_raw), 'Insufficient private output storage')
    def final_check():
        unchanged(state, private, id_, source_sha)
        # Recheck decision and candidate bytes after validation, not just paths.
        for record in audit:
            need(ocr.digest(ocr.read_regular(reviews / record['decision_file'], ocr.MAX_BUNDLE))
                 == record['decision_sha256'], 'Review decision changed during assembly')
            data, digest = candidate(candidates, record['candidate_file'], state, id_, source_sha)
            need(digest == record['candidate_sha256'], 'Candidate changed during assembly')
            package = ocr.confined_dir(reviews, f'review-{id_}-{digest}')
            package_raw = ocr.read_regular(package / 'review-receipt.json', ocr.MAX_MANIFEST)
            need(ocr.digest(package_raw) == record['review_receipt_sha256'], 'Review package changed during assembly')
            for row in data['pages']:
                verify_raster(package / page_name(row['page']), state['images'][row['page'] - 1], decode=False)
        for image in state['images']:
            verify_raster(state['directory'] / page_name(image['page']), image, decode=False)
        unchanged(state, private, id_, source_sha)
    directory = create_package(outputs, f'reviewed-{id_}-{sha}', [('reviewed-text.json', raw)],
                               'assembly-receipt.json', receipt_raw, final_check)
    return {'output_package': directory.name, 'reviewed_text_sha256': sha,
            'manual_id': id_, 'new_approved_pages': approved_count,
            'total_approved_pages': receipt['total_approved_pages'],
            'expected_current_sha': expected_current_sha,
            'independent_consumer_validated': True, 'installed': False, 'published': False}


def review_html(data):
    # Data is parsed from inert JSON, never interpolated as markup or script.
    payload = json.dumps(data, ensure_ascii=True, separators=(',', ':')).replace('<', '\\u003c').replace('>', '\\u003e').replace('&', '\\u0026')
    return (REVIEW_HTML.replace('@@REVIEW_DATA@@', payload)).encode('utf-8')


REVIEW_HTML = r"""<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src 'self' file:; style-src 'unsafe-inline'; script-src 'unsafe-inline'; connect-src 'none'; form-action 'none'; base-uri 'none'; object-src 'none'">
<title>Private manual text review</title><style>
:root{color-scheme:light dark;--paper:#fff;--ink:#172234;--sub:#4b5a6b;--line:#cad4df;--panel:#f2f6fa;--accent:#205a91;--good:#12623e}
@media(prefers-color-scheme:dark){:root{--paper:#17202a;--ink:#edf4fa;--sub:#afc0d2;--line:#465568;--panel:#212d3b;--accent:#8bc5ff;--good:#85ddae}}
*{box-sizing:border-box}body{margin:0;background:var(--paper);color:var(--ink);font:16px/1.5 system-ui,sans-serif}
header,main,footer{max-width:1450px;margin:auto;padding:1rem 1.4rem}header{border-bottom:1px solid var(--line)}h1{font-size:clamp(1.35rem,3vw,2rem);margin:0}h2{font-size:1.1rem;margin:.25rem 0}p{margin:.5rem 0}small,.sub{color:var(--sub)}
nav,.actions{display:flex;align-items:center;gap:.65rem;flex-wrap:wrap;margin:1rem 0}
button,select,input,textarea{font:inherit;color:inherit}button,select,input[type=text]{min-height:44px;border:1px solid var(--line);background:var(--panel);border-radius:.5rem;padding:.55rem .75rem}button:not(:disabled){cursor:pointer}button:disabled{opacity:.55}button:focus-visible,input:focus-visible,select:focus-visible,textarea:focus-visible{outline:3px solid var(--accent);outline-offset:2px}
.primary{background:var(--accent);color:var(--paper);font-weight:700;border-color:var(--accent)}.grid{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(0,1fr);gap:1rem}
section{border:1px solid var(--line);border-radius:.8rem;padding:1rem;background:var(--panel);min-width:0}figure{margin:0;overflow:auto;max-height:78vh;background:var(--paper);border:1px solid var(--line);border-radius:.5rem}img{display:block;width:100%;height:auto;object-fit:contain}figure.zoom img{width:auto;max-width:none}figcaption{padding:.5rem;overflow-wrap:anywhere}
textarea{width:100%;min-height:20rem;resize:vertical;border:1px solid var(--line);padding:.75rem;border-radius:.5rem;background:var(--paper);line-height:1.5}
fieldset{border:1px solid var(--line);border-radius:.5rem;padding:.75rem;margin:.8rem 0}legend{font-weight:600}label{display:block;margin:.4rem 0}input[type=checkbox],input[type=radio]{min-width:18px;min-height:18px;vertical-align:middle;margin-right:.5rem}#progress{font-weight:700;color:var(--good)}#status{min-height:1.5em;color:var(--sub)}#reviewer{width:min(100%,36rem)}[hidden]{display:none!important}
@media(max-width:800px){.grid{grid-template-columns:1fr}header,main,footer{padding:.8rem}figure{max-height:none}textarea{min-height:14rem}}
</style></head><body><header><h1>Private manual text review</h1><p class="sub">Offline, exact raster only. Candidate OCR is never approval. Nothing is installed or published.</p><p id="identity"></p></header>
<main><nav aria-label="Review pages"><button id="prev" type="button">Previous page</button><label for="page-select">Source page</label><select id="page-select"></select><button id="next" type="button">Next page</button><span id="progress" aria-live="polite"></span></nav>
<div class="grid"><section aria-labelledby="raster-heading"><h2 id="raster-heading">Exact visible raster</h2><button type="button" id="zoom" aria-pressed="false">Zoom to original size</button><figure id="raster"><img id="page-image" alt=""><figcaption id="image-info"></figcaption></figure><p id="image-state" role="status"></p></section>
<section aria-labelledby="text-heading"><h2 id="text-heading">Review text</h2><p id="candidate-status"></p><label for="text">Correct the visible text</label><textarea id="text" spellcheck="false"></textarea><p id="text-count" class="sub"></p>
<fieldset id="choices"><legend>Decision for this page</legend><label><input type="radio" name="choice" value="defer" checked>Defer — not approved</label><label><input type="radio" name="choice" value="approve_text">Approve corrected text</label><label><input type="radio" name="choice" value="approve_blank">Approve blank — independently verified no text</label></fieldset><p id="decision-note" class="sub"></p>
<label id="page-review"><input type="checkbox" id="reviewed">I examined this exact visible page and confirmed this decision.</label><p id="preserved" hidden>Already approved in the active receipt; this page is preserved and cannot be edited here.</p></section></div>
<footer><h2>Export independent review</h2><p>Deferred pages remain unapproved; previously approved pages and outline are preserved. Changes remain in this browser tab until exported.</p>
<label for="reviewer">Reviewer reference (ticket or name/date; not a password)</label><input id="reviewer" type="text" maxlength="200" autocomplete="off">
<label><input type="checkbox" id="attested"><span id="attestation"></span></label><div class="actions"><button class="primary" id="download" type="button" disabled>Export review decisions</button><span id="status" role="status"></span></div></footer>
</main><script type="application/json" id="review-data">@@REVIEW_DATA@@</script>
<script>
'use strict';
const input=JSON.parse(document.getElementById('review-data').textContent);
const receipt=input.receipt, pages=input.pages, by=id=>document.getElementById(id), enc=new TextEncoder();
const states=pages.map(p=>({text:p.already_approved?p.approved_text:p.candidate_text,choice:p.already_approved?'preserve':'defer',reviewed:false,loaded:false}));
const byteLength=t=>enc.encode(t).length, badText=t=>/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/.test(t);
const validText=t=>typeof t==='string'&&byteLength(t)<=32768&&!badText(t)&&t.trim()!=='';
const approved=s=>s.choice==='approve_text'||s.choice==='approve_blank';
const complete=s=>!approved(s)||(s.loaded&&s.reviewed&&(s.choice==='approve_blank'||validText(s.text)));
let index=0, generation=0;
const options=[...document.querySelectorAll('input[name=choice]')];
by('identity').textContent='Manual '+receipt.manual_id+' · original pages '+receipt.batch.first+'–'+receipt.batch.last+' of '+receipt.total_pages;
by('attestation').textContent=input.attestation;
for(const p of pages){const option=document.createElement('option');option.value=String(p.page);option.textContent='Page '+p.page;by('page-select').append(option);}
function update(){
 const s=states[index], count=states.filter(x=>approved(x)&&complete(x)).length;
 by('progress').textContent=count+' explicitly reviewed · '+states.filter(x=>x.choice==='preserve').length+' preserved · '+states.filter(x=>x.choice==='defer').length+' deferred';
 by('text-count').textContent=byteLength(s.text)+' / 32768 UTF-8 bytes';
 by('decision-note').textContent=s.choice==='approve_blank'?'A blank approval discards all candidate text. Confirm only if the visible page truly has no text.':s.choice==='defer'?'Deferred text is not exported or approved.':s.choice==='approve_text'?'Confirm the corrected text against this exact visible page.':'';
 by('reviewed').disabled=!approved(s)||!s.loaded||s.choice==='approve_text'&&!validText(s.text);
 const ref=by('reviewer').value;
 const ready=count>0&&states.every(complete)&&by('attested').checked&&ref.trim()!==''&&byteLength(ref)<=200&&!badText(ref);
 by('download').disabled=!ready;
 by('status').textContent=ready?'Ready to export private decisions.':'Review at least one page, resolve incomplete approvals and attest independently.';
}
function show(i){
 index=i;const token=++generation,p=pages[i],s=states[i],image=by('page-image');
 s.loaded=false;
 by('page-select').value=String(p.page);by('prev').disabled=i===0;by('next').disabled=i===pages.length-1;
 by('candidate-status').textContent=p.status==='no_text_detected'?'OCR returned no useful text. This does not establish that the page is blank.':'Unreviewed candidate; compare and correct against the raster.';
 by('text').value=s.text;by('text').readOnly=p.already_approved;by('choices').hidden=p.already_approved;by('page-review').hidden=p.already_approved;by('preserved').hidden=!p.already_approved;
 for(const choice of options)choice.checked=choice.value===s.choice;
 by('reviewed').checked=s.reviewed;by('image-info').textContent='Page '+p.page+' · '+p.width+' × '+p.height+' · SHA-256 '+p.image_sha256;
 by('image-state').textContent='Verifying displayed raster geometry…';
 image.alt='Exact raster for original source page '+p.page;image.src='page-'+String(p.page).padStart(4,'0')+'-1800.webp';
 image.decode().then(()=>{if(token!==generation)return;s.loaded=image.naturalWidth===p.width&&image.naturalHeight===p.height;by('image-state').textContent=s.loaded?'Raster loaded. Compare all visible text.':'Raster geometry differs; do not approve.';if(!s.loaded){s.reviewed=false;by('reviewed').checked=false;by('attested').checked=false;}update();}).catch(()=>{if(token!==generation)return;s.loaded=false;s.reviewed=false;by('reviewed').checked=false;by('attested').checked=false;by('image-state').textContent='Raster could not load; approval is disabled.';update();});
 update();
}
by('prev').addEventListener('click',()=>show(index-1));by('next').addEventListener('click',()=>show(index+1));
by('page-select').addEventListener('change',()=>show(pages.findIndex(p=>String(p.page)===by('page-select').value)));
by('zoom').addEventListener('click',()=>{const zoom=by('raster').classList.toggle('zoom');by('zoom').setAttribute('aria-pressed',String(zoom));by('zoom').textContent=zoom?'Fit page to panel':'Zoom to original size';});
by('text').addEventListener('input',()=>{const s=states[index];s.text=by('text').value;s.reviewed=false;by('reviewed').checked=false;by('attested').checked=false;update();});
for(const option of options)option.addEventListener('change',()=>{const s=states[index];s.choice=option.value;s.reviewed=false;by('reviewed').checked=false;by('attested').checked=false;update();});
by('reviewed').addEventListener('change',()=>{states[index].reviewed=by('reviewed').checked;by('attested').checked=false;update();});
by('reviewer').addEventListener('input',()=>{by('attested').checked=false;update();});by('attested').addEventListener('change',update);
by('download').addEventListener('click',()=>{
 update();if(by('download').disabled)return;
 const result={decision_schema:'fas-raster-review-decisions-v1',review_package:input.review_package,review_receipt_sha256:input.receipt_sha256,candidate_file:receipt.candidate_file,candidate_sha256:receipt.candidate_sha256,manual_id:receipt.manual_id,source_sha256:receipt.source_sha256,source_manifest_sha256:receipt.source_manifest_sha256,image_set_sha256:receipt.image_set_sha256,active_reviewed_text_sha256:receipt.active_reviewed_text_sha256,reviewer_reference:by('reviewer').value,attestation:input.attestation,attested:true,pages:pages.map((p,i)=>({page:p.page,image_sha256:p.image_sha256,decision:states[i].choice,reviewed_visible_raster:approved(states[i])&&states[i].reviewed,text:states[i].choice==='approve_text'?states[i].text:states[i].choice==='approve_blank'?'':null}))};
 const url=URL.createObjectURL(new Blob([JSON.stringify(result)+'\n'],{type:'application/json'})),a=document.createElement('a');a.href=url;a.download=input.review_package+'.decision.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),2000);
 by('status').textContent='Decision export requested. Save it in the private review root; nothing has been installed.';
});
show(0);
</script></body></html>
"""


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    common = argparse.ArgumentParser(add_help=False)
    for name in ('private-root', 'web-root', 'candidate-root', 'review-root'):
        common.add_argument('--' + name, required=True, type=Path)
    common.add_argument('--manual-id', required=True, type=int)
    common.add_argument('--source-sha256', required=True)
    sub = parser.add_subparsers(dest='command', required=True)
    prepare = sub.add_parser('prepare', parents=[common], help='Create a private offline review package')
    prepare.add_argument('--candidate', required=True)
    prepare.add_argument('--max-review-bytes', type=int, required=True)
    assembly = sub.add_parser('assemble', parents=[common], help='Validate reviewed decisions and stage a complete bundle')
    assembly.add_argument('--output-root', type=Path, required=True)
    assembly.add_argument('--decision', action='append', required=True)
    assembly.add_argument('--expected-current-sha', required=True, help='Observed SHA-256 or explicit none')
    assembly.add_argument('--approval-reference', required=True)
    args = parser.parse_args()
    try:
        shared = (args.private_root, args.web_root, args.candidate_root, args.review_root)
        if args.command == 'prepare':
            receipt = prepare_review(*shared, args.manual_id, args.source_sha256,
                                      args.candidate, args.max_review_bytes)
        else:
            receipt = assemble(*shared, args.output_root, args.manual_id, args.source_sha256,
                               args.decision, args.expected_current_sha, args.approval_reference)
        print(json.dumps(receipt, indent=2))
    except ReviewError as error:
        print('Private review refused: ' + str(error) + '. Nothing was installed or published.', file=sys.stderr)
        return 1
    except (OSError, ValueError, UnicodeError, Image.DecompressionBombError):
        print('Private review refused; verify exact source/active receipt, independent decisions, '
              'directory confinement and local validation. Nothing was installed or published.', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
