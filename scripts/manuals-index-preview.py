"""Prepare an optional private PDF preview; never modify the source PDF."""
import argparse
import hashlib
import json
import secrets
from pathlib import Path

from pypdf import PdfReader, PdfWriter
from pypdf.generic import ArrayObject, DictionaryObject, NameObject, NumberObject


def prepare(source: Path, output: Path) -> dict:
    if source.is_symlink() or not source.is_file() or not 0 < source.stat().st_size <= 400 * 1024 * 1024:
        raise ValueError("Choose a regular PDF no larger than 400 MiB.")
    source_hash = hashlib.sha256(source.read_bytes()).hexdigest()
    reader = PdfReader(source, strict=True)
    encryption = None
    if reader.is_encrypted:
        if not reader.decrypt(''):
            raise ValueError("Password-protected PDFs need separate review.")
        encryption = reader.trailer['/Encrypt']
        if encryption.get('/Filter') != '/Standard' or encryption.get('/V') != 2 or encryption.get('/R') != 3 or encryption.get('/Length') != 128:
            raise ValueError("This PDF encryption format needs separate review.")
    if any(key in reader.trailer['/Root'] for key in ('/AcroForm', '/Perms')):
        raise ValueError("Form or signed PDFs need separate review.")
    writer = PdfWriter()
    writer.clone_document_from_reader(reader)
    pages = list(writer.pages)
    if not pages:
        raise ValueError("The PDF has no pages.")
    root_ref = writer.root_object.raw_get('/Pages')
    children = []
    # PDF.js validates the final page before opening. Counted index nodes let it
    # skip image-interleaved leaf dictionaries instead of fetching the whole file.
    for page in pages:
        node = DictionaryObject({
            NameObject('/Type'): NameObject('/Pages'),
            NameObject('/Parent'): root_ref,
            NameObject('/Kids'): ArrayObject([page.indirect_reference]),
            NameObject('/Count'): NumberObject(1),
        })
        node_ref = writer._add_object(node)
        page[NameObject('/Parent')] = node_ref
        children.append(node_ref)
    root = root_ref.get_object()
    root[NameObject('/Kids')] = ArrayObject(children)
    root[NameObject('/Count')] = NumberObject(len(pages))
    if encryption is not None:
        # Preserve the source's encryption and permission flags. The original
        # owner credential is neither requested nor copied into the preview.
        # This is a new derivative; do not reuse a legacy text-encoded file ID.
        writer._ID = None
        writer.encrypt('', owner_password=secrets.token_urlsafe(32), algorithm='RC4-128', permissions_flag=reader.user_access_permissions)
    with output.open('xb') as target:
        writer.write(target)
    check = PdfReader(output, strict=True)
    if encryption is not None:
        if not check.is_encrypted or not check.decrypt('') or check.user_access_permissions != reader.user_access_permissions:
            raise ValueError("The prepared PDF changed encryption permissions; do not install it.")
    if len(check.pages) != len(pages) or output.stat().st_size > 400 * 1024 * 1024:
        raise ValueError("The prepared PDF failed its page-count or size check; do not install it.")
    for before, after in zip(reader.pages, check.pages):
        if tuple(before.mediabox) != tuple(after.mediabox) or tuple(before.cropbox) != tuple(after.cropbox) or before.rotation != after.rotation:
            raise ValueError("The prepared PDF changed page geometry; do not install it.")
    if hashlib.sha256(source.read_bytes()).hexdigest() != source_hash:
        raise ValueError("The source changed during preparation; do not install this preview.")
    return {
        'pages': len(pages),
        'original': {'bytes': source.stat().st_size, 'sha256': source_hash},
        'preview': {'bytes': output.stat().st_size, 'sha256': hashlib.sha256(output.read_bytes()).hexdigest()},
        'encryption_permissions_preserved': encryption is not None,
        'acceptance': 'Geometry checked. Render comparison and real PDF.js range acceptance are still required.',
    }


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('source', type=Path)
    parser.add_argument('output', type=Path)
    args = parser.parse_args()
    print(json.dumps(prepare(args.source, args.output), indent=2))
