"""Generate bounded, UNREVIEWED local OCR candidates from exact private WebP page sets.

No PDF extraction, network service, approval, sidecar installation or publication.
"""
import argparse
import concurrent.futures
import hashlib
import io
import json
import os
import re
import shutil
import stat
import subprocess
import sys
import tempfile
import time
from pathlib import Path

from PIL import Image

MAX_MANIFEST = 1_048_576
MAX_IMAGE = 2_000_000
MAX_PAGES = 5000
MAX_EDGE = 1800
MAX_PAGE_TEXT = 32768
MAX_BUNDLE = 8 * 1024 * 1024
MAX_BATCH = 64
SCHEMA = 'fas-raster-ocr-candidate-v1'
HEX = re.compile(r'[0-9a-f]{64}\Z')
LANGUAGE = re.compile(r'[A-Za-z0-9_]{1,16}(?:\+[A-Za-z0-9_]{1,16}){0,3}\Z')
FORBIDDEN_TEXT = re.compile(r'[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]')


def digest(raw):
    return hashlib.sha256(raw).hexdigest()


def hash_value(value):
    return isinstance(value, str) and HEX.fullmatch(value) is not None


def integer(value, maximum):
    return type(value) is int and 1 <= value <= maximum


def canonical_dir(value):
    path = Path(value)
    if not path.is_absolute() or path.resolve(strict=True) != path or not path.is_dir():
        raise ValueError('Use an existing absolute canonical non-linked directory')
    return path


def confined_dir(parent, *names):
    directory = parent.joinpath(*names)
    if directory.resolve(strict=True) != directory or not directory.is_dir():
        raise ValueError('Linked or missing raster storage')
    return directory


def read_regular(path, maximum):
    if path.resolve(strict=True) != path:
        raise ValueError('Linked artifact is not allowed')
    flags = os.O_RDONLY | getattr(os, 'O_BINARY', 0) | getattr(os, 'O_NOFOLLOW', 0) | getattr(os, 'O_NONBLOCK', 0)
    fd = os.open(path, flags)
    with os.fdopen(fd, 'rb') as stream:
        before = os.fstat(stream.fileno())
        if not stat.S_ISREG(before.st_mode) or not 0 < before.st_size <= maximum:
            raise ValueError('Invalid artifact size or type')
        raw = stream.read(maximum + 1)
        after = os.fstat(stream.fileno())
        if len(raw) != before.st_size or (before.st_size, before.st_mtime_ns, before.st_ctime_ns) != (
                after.st_size, after.st_mtime_ns, after.st_ctime_ns):
            raise ValueError('Artifact changed while reading')
    if path.resolve(strict=True) != path:
        raise ValueError('Artifact path changed while reading')
    return raw


def unique_object(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise ValueError('Duplicate JSON key in raster receipt')
        result[key] = value
    return result


def load_manifest(directory, manual_id, source_sha):
    raw = read_regular(directory / 'view.json', MAX_MANIFEST)
    manifest = json.loads(raw.decode('utf-8'), object_pairs_hook=unique_object)
    if not isinstance(manifest, dict) or type(manifest.get('version')) is not int or manifest['version'] != 1 or (
            manifest.get('complete') is not True or type(manifest.get('manual_id')) is not int or
            manifest['manual_id'] != manual_id or manifest.get('source_sha256') != source_sha):
        raise ValueError('Incomplete or mismatched raster receipt')
    rows = manifest.get('pages')
    if not isinstance(rows, list) or not 1 <= len(rows) <= MAX_PAGES or (
            type(manifest.get('total_pages')) is not int or manifest['total_pages'] != len(rows)):
        raise ValueError('Invalid raster page count')
    selected = []
    for number, row in enumerate(rows, 1):
        if not isinstance(row, dict) or type(row.get('page')) is not int or row['page'] != number or not (
                integer(row.get('width'), MAX_EDGE) and integer(row.get('height'), MAX_EDGE) and
                integer(row.get('bytes'), MAX_IMAGE) and hash_value(row.get('sha256'))):
            raise ValueError('Invalid ordered raster page record')
        # Metadata paths, native text and other unexpected fields are never used.
        selected.append({key: row[key] for key in ('page', 'width', 'height', 'bytes', 'sha256')})
    active = manifest.get('reviewed_text_sha256')
    if 'reviewed_text_sha256' in manifest and not hash_value(active):
        raise ValueError('Invalid active reviewed-text receipt')
    if active is not None and digest(read_regular(directory / 'reviewed-text.json', MAX_BUNDLE)) != active:
        raise ValueError('Active reviewed-text artifact does not match receipt')
    page_set = digest(''.join(
        f"{row['page']}:{row['width']}:{row['height']}:{row['bytes']}:{row['sha256']}\n"
        for row in selected).encode('utf-8'))
    return raw, selected, page_set, active


def verified_png(directory, row):
    raw = read_regular(directory / f"page-{row['page']:04}-1800.webp", row['bytes'])
    if len(raw) != row['bytes'] or digest(raw) != row['sha256'] or raw[:4] != b'RIFF' or raw[8:12] != b'WEBP':
        raise ValueError('Raster page digest or format differs from receipt')
    # Decode one authenticated image only, not a PDF, a network URL or metadata path.
    with Image.open(io.BytesIO(raw)) as image:
        if image.format != 'WEBP' or image.size != (row['width'], row['height']) or getattr(image, 'n_frames', 1) != 1:
            raise ValueError('Raster page geometry or frame count differs from receipt')
        image.load()
        if image.mode != 'RGB':
            # The page-set writer emits opaque RGB. Refuse unusual alpha/color transforms.
            raise ValueError('Raster is not an opaque RGB page')
        output = io.BytesIO()
        # Pillow can inherit ICC/EXIF metadata when saving a decoded image.
        # Rebuild from the exact RGB pixel bytes, never copy the image.info map.
        with Image.frombytes('RGB', image.size, image.tobytes()) as pixels:
            pixels.save(output, format='PNG')
        return output.getvalue()


def engine_env():
    # Keep required local executable/language/temp configuration, not proxy or credential variables.
    env = {k: os.environ[k] for k in ('PATH', 'LANG', 'LC_ALL', 'LC_CTYPE', 'SYSTEMROOT', 'WINDIR',
                                     'TMP', 'TEMP', 'TMPDIR', 'TESSDATA_PREFIX') if k in os.environ}
    env['OMP_THREAD_LIMIT'] = '1'
    return env


def run_bounded(command, input_bytes, timeout, max_bytes, env):
    # Use an anonymous, bounded input file and drain at most max_bytes + 1
    # stdout bytes. Do not let broken OCR fill RAM/disk, or leak diagnostics.
    with tempfile.TemporaryFile() as input_file:
        input_file.write(input_bytes)
        input_file.seek(0)
        with subprocess.Popen(command, stdin=input_file, stdout=subprocess.PIPE,
                              stderr=subprocess.DEVNULL, env=env) as child:
            with concurrent.futures.ThreadPoolExecutor(max_workers=1) as executor:
                result = executor.submit(child.stdout.read, max_bytes + 1)
                started = time.monotonic()
                try:
                    raw = result.result(timeout=timeout)
                    if len(raw) > max_bytes:
                        raise ValueError('Local OCR output exceeded bounded capture')
                    if child.wait(timeout=max(0, timeout - (time.monotonic() - started))) != 0:
                        raise ValueError('Local OCR process failed')
                except (OSError, ValueError, subprocess.SubprocessError, concurrent.futures.TimeoutError):
                    child.kill()
                    child.wait()
                    raise ValueError('Local OCR failed, timed out or exceeded output bound') from None
    return raw


def local_engine(language, timeout):
    if not LANGUAGE.fullmatch(language) or not integer(timeout, 120):
        raise ValueError('Invalid OCR language or page timeout')
    executable = shutil.which('tesseract')
    if not executable:
        raise ValueError('Local Tesseract is missing; install off-host before preparing candidates')
    executable = str(Path(executable).resolve(strict=True))
    env = engine_env()
    try:
        raw_version = run_bounded([executable, '--version'], b'', min(timeout, 15), 4096, env)
        version = raw_version.splitlines()[0].decode('utf-8', errors='strict')
    except (OSError, ValueError, UnicodeError, IndexError):
        raise ValueError('Local Tesseract version could not be verified') from None
    if not re.fullmatch(r'tesseract [0-9][A-Za-z0-9.+_~-]{0,79}', version):
        raise ValueError('Unexpected local Tesseract version')
    def extract(png):
        # stdin pixels only: never a source PDF, private pathname, or URL.
        return run_bounded([executable, 'stdin', 'stdout', '-l', language, '--psm', '3'],
                           png, timeout, MAX_PAGE_TEXT + 1, env)
    return version, extract


def decoded_text(raw):
    if not isinstance(raw, bytes) or len(raw) > MAX_PAGE_TEXT + 1:
        raise ValueError('OCR page exceeds review text bound or has invalid type')
    # Tesseract may emit one final page separator. No other control bytes may enter a review candidate.
    if raw.endswith(b'\x0c'):
        raw = raw[:-1]
    if len(raw) > MAX_PAGE_TEXT:
        raise ValueError('OCR page exceeds review text bound; review separately')
    value = raw.decode('utf-8', errors='strict')
    if FORBIDDEN_TEXT.search(value):
        raise ValueError('OCR page includes unsupported control characters')
    return value


def prepare(private_root, web_root, candidate_root, manual_id, source_sha, first, last,
            language, timeout, max_output_bytes, engine_factory=local_engine):
    if not integer(manual_id, 999999999999999) or not hash_value(source_sha):
        raise ValueError('Invalid manual identity')
    if not integer(first, MAX_PAGES) or not integer(last, MAX_PAGES) or last < first or last - first + 1 > MAX_BATCH:
        raise ValueError('Choose an explicit ordered batch of 1–64 source pages')
    if not isinstance(language, str) or not LANGUAGE.fullmatch(language) or not integer(timeout, 120):
        raise ValueError('Invalid OCR language or page timeout')
    if not integer(max_output_bytes, MAX_BUNDLE):
        raise ValueError('Choose an explicit output budget no larger than 8 MiB')
    private, web, candidates = map(canonical_dir, (private_root, web_root, candidate_root))
    for left, right in ((private, web), (candidates, web), (candidates, private)):
        if left == right or left.is_relative_to(right) or right.is_relative_to(left):
            raise ValueError('Raster source, candidate staging and document root must be separate private directories')
    directory = confined_dir(private, 'view-pages', str(manual_id), source_sha)
    manifest, rows, page_set, active = load_manifest(directory, manual_id, source_sha)
    if last > len(rows):
        raise ValueError('Candidate range exceeds original source page count')
    manifest_sha = digest(manifest)
    # Deterministic name binds source revision and exact batch; never overwrite.
    target = candidates / f'{manual_id}-{source_sha}-{manifest_sha}-{first:04}-{last:04}.candidate.json'
    if target.exists() or target.is_symlink():
        raise FileExistsError('Candidate already exists; keep existing review evidence')
    if shutil.disk_usage(candidates).free < max_output_bytes:
        raise ValueError('Insufficient measured candidate storage budget')
    version, extract = engine_factory(language, timeout)
    if not isinstance(version, str) or not re.fullmatch(r'tesseract [0-9][A-Za-z0-9.+_~-]{0,79}', version):
        raise ValueError('Invalid OCR engine receipt')
    result = {'candidate_schema': SCHEMA, 'review_required': True, 'state': 'unreviewed',
              'manual_id': manual_id, 'source_sha256': source_sha, 'image_set_sha256': page_set,
              'source_manifest_sha256': manifest_sha, 'active_reviewed_text_sha256': active,
              'total_pages': len(rows), 'batch': {'first': first, 'last': last},
              'engine': {'version': version, 'language': language, 'page_segmentation_mode': 3}, 'pages': []}
    batch = rows[first - 1:last]
    for row in batch:
        value = decoded_text(extract(verified_png(directory, row)))
        result['pages'].append({'page': row['page'], 'image_sha256': row['sha256'],
                                'status': 'candidate' if value.strip() else 'no_text_detected',
                                'candidate_text': value})
        if len(json.dumps(result, ensure_ascii=False, separators=(',', ':')).encode('utf-8')) + 1 > max_output_bytes:
            raise ValueError('Candidate exceeds selected output budget; use a smaller reviewed batch')
    # Recheck source receipt, active text digest and selected actual pixels before committing.
    again, _, _, _ = load_manifest(directory, manual_id, source_sha)
    if again != manifest:
        raise ValueError('Source receipt changed during OCR; reconcile and start a new batch')
    for row in batch:
        verified_png(directory, row)
    if canonical_dir(candidates) != candidates or confined_dir(private, 'view-pages', str(manual_id), source_sha) != directory:
        raise ValueError('Source or candidate directory changed during OCR')
    final_manifest, _, _, _ = load_manifest(directory, manual_id, source_sha)
    if final_manifest != manifest:
        raise ValueError('Source receipt changed during final readback')
    raw = (json.dumps(result, ensure_ascii=False, separators=(',', ':')) + '\n').encode('utf-8')
    if len(raw) > max_output_bytes or shutil.disk_usage(candidates).free < len(raw):
        raise ValueError('Candidate exceeds measured output budget')
    # Atomic exclusive link prevents overwriting another reviewer’s candidate. A
    # hard stop may leave a private pending file; no approved receipt is touched.
    fd, pending_name = tempfile.mkstemp(prefix='.ocr-candidate-', dir=candidates)
    pending = Path(pending_name)
    try:
        with os.fdopen(fd, 'wb') as output:
            if output.write(raw) != len(raw):
                raise ValueError('Incomplete private candidate write')
            output.flush()
            os.fsync(output.fileno())
        if digest(read_regular(pending, max_output_bytes)) != digest(raw):
            raise ValueError('Candidate readback differs')
        os.link(pending, target)
    finally:
        pending.unlink(missing_ok=True)
    # Console receipt intentionally excludes OCR strings, source paths and review capability.
    return {'manual_id': manual_id, 'source_sha256': source_sha, 'image_set_sha256': page_set,
            'source_manifest_sha256': manifest_sha, 'first_page': first, 'last_page': last,
            'candidate_file': target.name, 'candidate_sha256': digest(raw), 'bytes': len(raw),
            'state': 'unreviewed', 'review_required': True}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--private-root', required=True, type=Path)
    parser.add_argument('--web-root', required=True, type=Path)
    parser.add_argument('--candidate-root', required=True, type=Path)
    parser.add_argument('--manual-id', required=True, type=int)
    parser.add_argument('--source-sha256', required=True)
    parser.add_argument('--first-page', required=True, type=int)
    parser.add_argument('--last-page', required=True, type=int)
    parser.add_argument('--language', required=True)
    parser.add_argument('--page-timeout-seconds', type=int, default=60)
    parser.add_argument('--max-output-bytes', required=True, type=int)
    args = parser.parse_args()
    try:
        receipt = prepare(args.private_root, args.web_root, args.candidate_root, args.manual_id, args.source_sha256,
                          args.first_page, args.last_page, args.language, args.page_timeout_seconds, args.max_output_bytes)
        print(json.dumps(receipt, indent=2))
    except (OSError, ValueError, UnicodeError, Image.DecompressionBombError):
        # Avoid surfacing arbitrary OCR strings, filenames or private path details.
        print('Private OCR candidate generation failed; validate source binding, local engine, batch and storage. No approval was made.', file=sys.stderr)
        sys.exit(1)
