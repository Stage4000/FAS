"""Prepare an explicitly unreviewed, page-number-only search index off-host.

This never approves OCR, installs a sidecar, changes config or publishes a title.
Use exact retained candidates and the same verified protected raster snapshot.
"""
import argparse
import importlib.util
import json
import sys
from pathlib import Path

_spec = importlib.util.spec_from_file_location('fas_review', Path(__file__).with_name('manuals-review-batches.py'))
review = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(review)
ocr = review.ocr


def prepare(private_root, web_root, candidate_root, output_root, manual_id, source_sha, names):
    # Enforce the existing separation / canonical path checks for all inputs.
    private = ocr.canonical_dir(private_root)
    web = ocr.canonical_dir(web_root)
    candidates = ocr.canonical_dir(candidate_root)
    output = ocr.canonical_dir(output_root)
    for i, left in enumerate((private, web, candidates, output)):
        for right in (private, web, candidates, output)[i + 1:]:
            review.need(left != right and left not in right.parents and right not in left.parents, 'Roots must be separate')
    state = review.snapshot(private, manual_id, source_sha)
    pages = [dict(page=r['page'], image_sha256=r['sha256'], candidate_text=None) for r in state['images']]
    seen = set()
    expected = {r['page'] for r in state['rows'] if not r['ocr_approved']}
    for name in names:
        data, _ = review.candidate(candidates, name, state, manual_id, source_sha)
        for row in data['pages']:
            i = row['page']
            review.need(i in expected and i not in seen, 'Unexpected, reviewed or duplicate candidate page')
            seen.add(i)
            # Never use candidate text from a previously reviewed page.
            if row['status'] == 'candidate':
                pages[i-1]['candidate_text'] = row['candidate_text']
    review.need(seen == expected and bool(seen), 'Exact unreviewed page coverage required')
    for row in state['images']:
        review.verify_raster(state['directory'] / review.page_name(row['page']), row, decode=True)
    review.unchanged(state, private, manual_id, source_sha)
    bundle = dict(version=1, state='unreviewed-machine-navigation', manual_id=manual_id,
                  source_sha256=source_sha, view_manifest_sha256=ocr.digest(state['manifest']),
                  image_set_sha256=state['image_set'], pages=pages)
    raw = review.json_bytes(bundle)
    review.need(len(raw) <= ocr.MAX_BUNDLE, 'Machine search index exceeds size limit')
    path = output / f'{manual_id}-{source_sha}.machine-search.json'
    review.exclusive_file(path, raw)
    return dict(manual_id=manual_id, candidate_pages=len(seen), searchable_pages=sum(p['candidate_text'] is not None for p in pages),
                sha256=ocr.digest(raw), source_manifest_sha256=bundle['view_manifest_sha256'], filename=path.name)


def main():
    p = argparse.ArgumentParser(description=__doc__)
    for name in ('private-root', 'web-root', 'candidate-root', 'output-root'):
        p.add_argument('--'+name, required=True, type=Path)
    p.add_argument('--manual-id', required=True, type=int)
    p.add_argument('--source-sha256', required=True)
    p.add_argument('--candidate', required=True, action='append')
    a = p.parse_args()
    try:
        print(json.dumps(prepare(a.private_root, a.web_root, a.candidate_root, a.output_root, a.manual_id, a.source_sha256, a.candidate)))
    except Exception:
        print('Machine search preparation refused; check exact sources, candidates and private output.', file=sys.stderr)
        return 1
    return 0

if __name__ == '__main__':
    sys.exit(main())
