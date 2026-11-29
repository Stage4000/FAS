# Page-only public reader and reviewed text

The public reader requests gated WebP pages, never an original or replacement PDF.
The authenticated administrator PDF reader/download is retained. Both
`manuals.public_enabled` and `manuals.view_pages_enabled` must be boolean `true`;
missing settings fail closed. The existing whole-inventory public hold remains.

This branch is a release candidate, not authorization to activate public visibility.
Before activation, complete the page writer/intended inventory, approve each actual
book's content, and verify hosted withdrawal/cache behavior. Local fixtures cannot
establish production CDN behavior or real-manual OCR accuracy.

## Private artifact contract

An accepted page set lives outside the document root at
`STORAGE/view-pages/ID/ORIGINAL_SHA256/`. `view.json` version 1 contains boolean
`complete: true`, integer `manual_id`/`total_pages`, `source_sha256`, and ordered
`pages` records (`page`, `width`, `height`, `bytes`, `sha256`). Each fixed filename
is `page-NNNN-1800.webp`. The reader checks regular files, exact hashes, byte sizes,
WebP format and geometry; arbitrary metadata paths are ignored. Maximums are 5,000
pages, 1,800 pixels per edge, 2,000,000 bytes per image and 1 MiB per receipt.

Optional `reviewed-text.json` must have this shape:

```json
{
  "version": 1,
  "manual_id": 7,
  "source_sha256": "64 lowercase hex characters",
  "image_set_sha256": "canonical page-set SHA-256",
  "approval": "reviewed-raster-ocr-v1",
  "approval_reference": "Private review record identifying reviewer and evidence",
  "pages": [
    {"page": 1, "image_sha256": "exact page image hash", "ocr_approved": true, "text": "Text checked against the visible page."},
    {"page": 2, "image_sha256": "exact page image hash", "ocr_approved": false, "text": null}
  ],
  "outline": [{"approved": true, "page": 1, "title": "Introduction"}]
}
```

Include every page in exact order. Generate candidate OCR from the **same visible
rasters** and review it before setting approval. Never populate it from native PDF
text: native hidden/off-crop text is not evidence of visible page content. Approval
is an operator attestation, not a machine accuracy guarantee. Unapproved pages have
null text and no search results. Review section labels and numeric destinations
separately. The approval reference stays private; links/actions are never exported.

The page-set digest is SHA-256 over UTF-8 lines with a final newline:
`page:width:height:bytes:sha256\n` for each ordered page. Text limits: 32 KiB per page,
8 MiB per bundle, 500 outline entries and 200 UTF-8 bytes per section title.

## Installation and rollback

After independent review, run from the application checkout:

```sh
php scripts/manuals-reviewed-text.php ID /private/reviewed-input.json
```

The CLI binds to the catalog's current original, validates the complete page set
and text receipt, and checks every image. It retains a private `.text-backup-*`
directory with the old receipt and any previous sidecar, stages exclusive temporary
files, and installs the hash-bearing `view.json` last. Exact repeats leave artifacts
unchanged. It never creates approvals, runs OCR, publishes or alters release flags.
Run with the existing storage owner's permissions. Do not run concurrent page-set
replacement; the text installer locks only other text installs.

For rollback, keep public flags closed, restore the previous text file (if any)
and restore the backup `view.json` last. With no previous sidecar, the old receipt
omits its hash and disables text. Originals/catalog data are unchanged. Interrupted
installation may temporarily disable optional text; validated images remain usable.

## Requests and verification

`manuals/text.php?id=ID` accepts exactly one of `page=N`, `q=QUERY` or `outline=1`.
GET/HEAD repeat publication and both flag checks. Text responses are no-store with
expired Expires/nosniff, have bounded JSON and expose no private paths or original.
Search is literal, Unicode case folded and whitespace normalized; it returns at
most 50 page excerpts. There is no whole-book text endpoint. Withdrawal prevents
future requests, but cannot revoke content a visitor already captured.

```sh
php tests/manuals/view-text-test.php
node tests/manuals/view-text-source-test.mjs
node tests/manuals/view-text-reader-test.cjs
python tests/manuals/view-text-http-test.py
```

For ordinary Chrome testing, run the HTTP fixture with `--serve` (requires Pillow).
It prints a loopback URL and waits for stdin commands `withdraw`, `flag-off`, `quit`.
Its hand-authored text matches synthetic visible pixels; it is not real-book OCR
acceptance. Only its owned temporary application/database is changed.

Chrome checks on Nov 29 verified phrase search across lines, page/section navigation,
current-page and unapproved-page text, mobile 390 px layout, real Stop cancellation,
no PDF/PDF.js requests and same-URL reader denial after withdrawal. History event
tests are synthetic; hosted CDN and native persisted restoration remain separate.
