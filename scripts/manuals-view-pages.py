"""Prepare private page-only WebPs. No PDF output, native text extraction or publication."""
import argparse
import hashlib
import io
import json
import shutil
import tempfile
from pathlib import Path

import pymupdf as fitz
from PIL import Image

MAX_SOURCE = 400 * 1024 * 1024
MAX_IMAGE = 2_000_000
MAX_PAGES = 5000
RESERVE = 1024 * 1024 * 1024


def digest(path):
    value = hashlib.sha256()
    with path.open('rb') as stream:
        for block in iter(lambda: stream.read(1024 * 1024), b''): value.update(block)
    return value.hexdigest()


def diagnostics():
    warning = fitz.TOOLS.mupdf_warnings(reset=True)
    if warning:
        raise ValueError('PDF decoder diagnostics require separate source review: ' + warning[:500])


def prepare(source, private_root, web_root, manual_id, expected_sha, budget):
    source, private_root, web_root = map(Path, (source, private_root, web_root))
    if manual_id < 1 or manual_id > 999999999999999 or len(expected_sha) != 64 or any(c not in '0123456789abcdef' for c in expected_sha):
        raise ValueError('Invalid manual identity')
    if source.is_symlink() or not source.is_file() or not 0 < source.stat().st_size <= MAX_SOURCE:
        raise ValueError('Choose a regular PDF no larger than 400 MiB')
    root, web = private_root.resolve(strict=True), web_root.resolve(strict=True)
    if not root.is_dir() or not web.is_dir() or root == web or root.is_relative_to(web):
        raise ValueError('Output must be a private directory outside the document root')
    if private_root.absolute() != root or web_root.absolute() != web:
        raise ValueError('Use canonical non-symlink storage paths')
    if budget <= 0 or shutil.disk_usage(root).free < budget + RESERVE:
        raise ValueError('Insufficient measured filesystem budget plus 1 GiB reserve')
    original_sha = digest(source)
    if original_sha != expected_sha:
        raise ValueError('Original SHA-256 mismatch')
    parent = root/'view-pages'/str(manual_id)
    for directory in (root/'view-pages', parent):
        if directory.exists() or directory.is_symlink():
            if directory.is_symlink() or directory.resolve() != directory or not directory.is_dir():
                raise ValueError('Linked output directory is not allowed')
        else:directory.mkdir(mode=0o700)
    target = parent/original_sha
    if target.exists() or target.is_symlink():
        raise FileExistsError('Existing page set must be verified separately, never replaced')
    lock_path = parent/('.'+original_sha+'.lock')
    staging = None
    # Exclusive lock ownership is intentionally retained by a hard process stop.
    with lock_path.open('xb') as lock:
        try:
            lock.write(b'private page generation\n');lock.flush()
            staging = Path(tempfile.mkdtemp(prefix='.'+original_sha+'.pending-', dir=parent))
            diagnostics()
            with fitz.open(source) as document:
                diagnostics()
                if document.needs_pass and not document.authenticate(''):
                    raise ValueError('Password-protected source needs separate review')
                if document.is_repaired or document.is_form_pdf or not 1 <= document.page_count <= MAX_PAGES:
                    raise ValueError('Repaired, interactive or invalid PDF needs separate review')
                records, total = [], 0
                for index in range(document.page_count):
                    page = document.load_page(index)
                    if page.first_annot is not None or page.first_widget is not None:
                        raise ValueError('Annotated pages require separate visual review')
                    rect = page.rect
                    if rect.is_empty or rect.is_infinite or not 0 < max(rect.width, rect.height):
                        raise ValueError('Invalid page geometry')
                    scale = (1800 - 0.000001) / max(rect.width, rect.height)
                    pixels = page.get_pixmap(matrix=fitz.Matrix(scale, scale), colorspace=fitz.csRGB, alpha=False, annots=False)
                    diagnostics()  # A returned pixmap does not excuse decoder warnings.
                    if not 0 < pixels.width <= 1800 or not 0 < pixels.height <= 1800:
                        raise ValueError('Rendered page exceeds the accepted geometry')
                    image = Image.frombytes('RGB', (pixels.width, pixels.height), pixels.samples)
                    buffer = io.BytesIO()
                    image.save(buffer, format='WEBP', quality=88, method=6)
                    raw = buffer.getvalue()
                    with Image.open(io.BytesIO(raw)) as check:
                        check.load()
                        if check.format != 'WEBP' or check.size != image.size:
                            raise ValueError('WebP decoder geometry mismatch')
                    if not 0 < len(raw) <= MAX_IMAGE:
                        raise ValueError('Page exceeds the image byte cap; do not silently lower quality')
                    total += len(raw)
                    if total + 1024 * 1024 > budget or shutil.disk_usage(root).free < len(raw) + RESERVE:
                        raise ValueError('Page set exceeds the measured output budget/reserve')
                    path = staging/f'page-{index+1:04}-1800.webp'
                    with path.open('xb') as output:output.write(raw)
                    if digest(path) != hashlib.sha256(raw).hexdigest():
                        raise ValueError('Page write readback mismatch')
                    records.append({'page':index+1,'width':pixels.width,'height':pixels.height,'bytes':len(raw),'sha256':digest(path)})
                diagnostics()
            if digest(source) != original_sha:
                raise ValueError('Original changed during rendering')
            receipt = {'version':1,'complete':True,'manual_id':manual_id,'source_sha256':original_sha,'total_pages':len(records),'pages':records}
            raw = (json.dumps(receipt, indent=2)+'\n').encode()
            if len(raw) > 1024 * 1024 or total + len(raw) > budget:
                raise ValueError('Receipt exceeds accepted size/budget')
            with (staging/'view.json').open('xb') as output:output.write(raw)
            if target.exists() or target.is_symlink():raise FileExistsError('Page set appeared during preparation')
            staging.rename(target);staging = None
            return {'manual_id':manual_id,'source_sha256':original_sha,'pages':len(records),'image_bytes':total,'manifest_bytes':len(raw),'manifest_sha256':digest(target/'view.json')}
        finally:
            if staging is not None:
                # Never recursively remove an unchecked/computed workspace path.
                resolved = staging.resolve()
                if resolved.parent != parent or not resolved.name.startswith('.'+original_sha+'.pending-'):
                    raise RuntimeError('Unexpected temporary path; manual cleanup required')
                shutil.rmtree(resolved)
            lock.close()
            lock_path.unlink()


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('source', type=Path)
    parser.add_argument('--private-root', required=True, type=Path)
    parser.add_argument('--web-root', required=True, type=Path)
    parser.add_argument('--manual-id', required=True, type=int)
    parser.add_argument('--source-sha256', required=True)
    parser.add_argument('--max-output-bytes', required=True, type=int)
    args = parser.parse_args()
    print(json.dumps(prepare(args.source,args.private_root,args.web_root,args.manual_id,args.source_sha256,args.max_output_bytes),indent=2))
