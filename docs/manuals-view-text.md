# Page-only public reader and reviewed text

The public reader requests gated WebP pages, never an original or replacement PDF.
The authenticated administrator PDF reader/download is retained. Both
`manuals.public_enabled` and `manuals.view_pages_enabled` must be boolean `true`;
missing settings fail closed. The existing whole-inventory public hold remains.

Deploying this runtime with both release flags closed does not activate the library.
Before activation, complete the intended inventory, approve each actual
book's content, and verify hosted withdrawal/cache behavior. Local fixtures cannot
establish production CDN behavior or real-manual OCR accuracy.

## Branded reader cover and searchable pages

The public reader initially opens a virtual Workshop Library cover built from
the published catalog metadata, then opens actual source page 1. It is not an
inserted PDF page or a new raster artifact. Source numbering, count, deep links
(`#page=N`), text, outlines and search results continue to use the original
source page numbers. `#cover` explicitly returns to the cover. No source image
or text is fetched merely to display the cover; approved images are requested
only when a source page is opened. The private administrator original preview
has no virtual leaf.

Search is available only for independently reviewed source-page text; a partial
sidecar does not imply full-book indexing. When reviewed text is absent the
reader explains that page images are available but reviewed text has not been
prepared. Do not advertise a visual scan as searchable until its visible,
source-bound OCR has actually been reviewed and installed.

## Private artifact contract

Prepare off-host using Python 3.10+ with the pinned packages in
`scripts/manuals-view-pages-requirements.txt`:

```sh
python scripts/manuals-view-pages.py /private/source.pdf --private-root /private/storage --web-root /site/httpdocs --manual-id 7 --source-sha256 EXACT_SHA256 --max-output-bytes 100000000
```

The writer renders cropped/rotated visible pixels only, at a maximum 1,800px edge,
with fixed WebP quality 88. It refuses decoder diagnostics (even with returned
pixels), repaired PDFs, forms/widgets, annotations, password failures, wrong source
hashes, insufficient measured space/budget and existing page sets. It fully decodes
each WebP and reads its stored hash back. A complete receipt appears only after all
pages pass and the source hash is rechecked. Failure removes only its owned staging
directory; hard-stop locks require inspection before retry. Output has no PDF or
text. Actual fine-print/diagram legibility needs visual acceptance. Filesystem free
space is not subscription quota: independently check fresh billed usage and
archive/extraction/temp/rollback overlap before any host transfer. No host package
installation or transfer is performed by the script.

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

## Offline OCR candidate preparation (not approval)

The optional local candidate generator reads the same exact private visible WebP
rasters that the public page-only viewer serves. It never reads a PDF, extracts
native text, contacts an OCR service, installs a sidecar or publishes a manual.
Run off-host in a private workspace with Python 3.10+, Pillow and an independently
installed local Tesseract executable/language data; **no production package
installation is needed**. Keep the copied raster storage, document root and
candidate staging directory separate, canonical and access-restricted.

Process an explicitly bounded batch of original source page numbers (at most
64 pages per invocation; use smaller batches for dense pages). Example:

```sh
python scripts/manuals-ocr-candidates.py \
  --private-root /private/storage --web-root /site/httpdocs \
  --candidate-root /private/ocr-candidates --manual-id 28 \
  --source-sha256 EXACT_SHA256 --first-page 1 --last-page 32 \
  --language eng --page-timeout-seconds 60 --max-output-bytes 2097152
```

The operator creates the separate private candidate directory first and verifies
its ACL/storage permissions and quota. The script checks the complete ordered
raster receipt, original identity, active reviewed-sidecar digest (if present),
actual selected page bytes/geometry and page-set digest before and after OCR.
It sends decoded RGB pixels alone to the local executable, bounds stdout/text,
each page timeout and candidate budget (max 8 MiB), and fails without committing
a partial candidate on an invalid image, missing engine/data, OCR failure or
receipt change. Existing candidate files are never overwritten. The output
filename identifies the original and exact receipt revision and batch; its
console receipt omits OCR text and source paths. Only selected page image bytes
are read in a batch; other pages' ordered metadata still participates in the
page-set digest. Reconcile any stale revision before continuing.

The private JSON has a distinct `fas-raster-ocr-candidate-v1` schema and
`state: "unreviewed"`, including source page numbers, image hashes, candidate
text, engine/language and current reviewed-text CAS digest. It has no approval
or installer-compatible reviewed page entries. Independently compare each
candidate against the exact visible raster, including orientation, crop,
covered/redacted regions, diagram values, punctuation and part numbers.
`no_text_detected` means the engine returned no useful text, not proof a page is
blank. Correct candidate text or keep the unapproved page null. An operator
must separately attest the reviewed bundle using the schema above, preserving
existing reviewed pages/outline unless independently reviewed for change.
Do not concatenate candidate JSONs, automatically mark OCR approved, infer a
missing page, or transfer private candidates to the web root; the existing
installer rejects this candidate format. After independently reviewed batches,
validate the entire source-bound bundle and its expected active digest before
the existing installation workflow. Test confirmed synthetic phrase-to-page
parity only; real scan OCR accuracy, rights and review remain separate.

## Private offline batch review and assembly

Use the local review helper after generating one or more unreviewed candidate
batches. This is an operator workflow, not an admin/public route. It does not
install a sidecar, change the catalog, contact a service, publish a manual, or
extract PDF/native text. Python 3.10+ and Pillow are required; install PHP CLI
locally as well, so the **actual** `ReviewedViewText` consumer independently
validates the complete assembled bundle before it is staged.

Create separate existing canonical directories for the private raster copy,
candidate JSON, review packages, output bundles, and the document root. They
must not contain one another. On POSIX, the review and output roots must be
owner-only (0700); raster and candidate roots must not be world-accessible. On
Windows use equivalent private ACLs. Keep all files (including browser downloads)
under access-restricted storage; do not put them in a synced/public directory.

Prepare a package from the candidate's exact filename printed by the previous
command (not an absolute path). The package budget is explicit; choose a
smaller batch rather than increasing it beyond 136 MiB:

```sh
python scripts/manuals-review-batches.py prepare \
  --private-root /private/storage --web-root /site/httpdocs \
  --candidate-root /private/ocr-candidates --review-root /private/ocr-review \
  --manual-id 28 --source-sha256 EXACT_SHA256 \
  --candidate EXACT_CANDIDATE_NAME.candidate.json --max-review-bytes 67108864
```

Open the generated private `review-28-…/review.html` directly in a local
browser (file URL; no web server is needed). It displays the exact copied WebP
page next to editable OCR, with next/previous page and original-size zoom.
The package verifies the candidate state and exact current source manifest,
image-set and active reviewed-text digest, checks raster bytes and decoded
geometry, and writes its completion receipt last. It never overwrites an
existing package. A stopped/incomplete package is not valid review evidence.

For each page, independently compare the visible raster and correct the text,
including orientation, covered or redacted areas, diagram labels, numbers and
punctuation. Check the original content rights and any restricted pages before
approving. Choose one explicit decision:

- **Defer:** the page remains unapproved, even if OCR produced text.
- **Approve corrected text:** confirm the exact displayed page after editing.
- **Approve blank:** use only after confirming the visible page has no text.
  Empty OCR is not proof of a blank page.

Already approved pages (including approved blanks) are read-only and preserved;
this helper deliberately does not replace them or edit the existing outline.
Changing an approved page or outline requires a separately reviewed correction
workflow. Enter a bounded reviewer reference and check the separate independent
review attestation. Export decisions using the button, save the
`*.decision.json` file in the private review root, and retain the candidate
and package. Approvals are not automatic; unreviewed pages are deferred by
default. Edits are held in the current tab until export, with no local-storage
persistence. The receipt/attestation documents the operator's explicit action,
not cryptographic proof of who reviewed or of OCR accuracy. A small review
batch reduces the risk of losing unfinished edits.

Assemble multiple non-overlapping decisions **against the same current active
receipt**. Pass an independently obtained active SHA-256, or the literal
`none` for a first sidecar; also provide a separate approval reference.
For example:

```sh
python scripts/manuals-review-batches.py assemble \
  --private-root /private/storage --web-root /site/httpdocs \
  --candidate-root /private/ocr-candidates --review-root /private/ocr-review \
  --output-root /private/reviewed-output --manual-id 28 \
  --source-sha256 EXACT_SHA256 --expected-current-sha EXACT_ACTIVE_SHA256 \
  --approval-reference "Independent review ticket 42" \
  --decision FIRST_REVIEW.decision.json --decision SECOND_REVIEW.decision.json
```

The command rejects stale manifest/active receipts, changed candidates, wrong
or overlapping page hashes, absent attestations, invalid text, unverified
blanks and changes to previously approved pages. It checks all current source
raster hashes/format/geometry one bounded page at a time, the exact copied
review images, and the candidate/package/decision receipts. It builds a
complete ordered bundle with null unprocessed pages, preserves existing
approved text and outline labels/order, and validates it using the actual PHP
consumer. A private `reviewed-28-…/reviewed-text.json` plus
`assembly-receipt.json` is created only after explicit new approval and
validation. The receipt records expected current SHA, decision/candidate
digests, approval reference and counts, never publishes or installs; console
output includes only bounded receipt metadata. No output is written to the
web or source roots. If the active receipt changes, reconcile and redo the
independent review against that new revision rather than changing the expected
digest. The existing separate installer below remains an operator decision;
do not run it until the bundle and intended current original have been verified.

The synthetic test exercises the actual file-only browser editor, export and
assembly with a local PHP parser, existing approvals, approved blank, deferred
page, literal candidate text, stale CAS, tampered raster and wrong/overlapping
decision, without touching real manuals:

```sh
python tests/manuals/review-batch-test.py
```

## Installation and rollback

After independent review, run from the application checkout. For a first active
sidecar (the current view receipt has no reviewed-text digest), use:

```sh
php scripts/manuals-reviewed-text.php ID /private/reviewed-input.json
```

To replace an active sidecar with a different reviewed bundle, prepare it against
the independently verified current receipt and sidecar SHA-256, preserve already
approved strings (including approved blanks) and outline entries unless their
changes are separately reviewed, and pass that exact active digest:

```sh
php scripts/manuals-reviewed-text.php ID /private/reviewed-input.json --expected-current-sha=EXACT_ACTIVE_SHA256
```

The installer checks the current receipt and validates the active sidecar under
its existing lock before permitting a replacement. A missing or stale expected
digest, or corrupt active receipt/sidecar, refuses the replacement without
creating a new backup or changing active bytes. Do not simply retry a stale
bundle with a new digest: reconcile and independently review against the new
active revision first. The digest is a concurrency check, not an OCR accuracy or
review guarantee. An independently reviewed correction can still replace the
active revision with its exact digest. Exact byte-identical repeats need no
expected digest and remain unchanged; if a digest is supplied, it must match.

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
python tests/manuals/view-pages-writer-test.py
```

For ordinary Chrome testing, run the HTTP fixture with `--serve` (requires Pillow).
It prints a loopback URL and waits for stdin commands `withdraw`, `flag-off`, `quit`.
Its hand-authored text matches synthetic visible pixels; it is not real-book OCR
acceptance. Only its owned temporary application/database is changed.

Chrome checks on Nov 29 verified phrase search across lines, page/section navigation,
current-page and unapproved-page text, mobile 390 px layout, real Stop cancellation,
no PDF/PDF.js requests and same-URL reader denial after withdrawal. History event
tests are synthetic; hosted CDN and native persisted restoration remain separate.

The isolated hosted fixture subsequently passed 92 anonymous HTTP checks on production
PHP 8.3.37: 30 warmed GET/HEAD checks, 30 same-URL checks after withdrawal, and 16
checks with each release flag independently disabled. WebP/text/manifest responses
had no-store and expired Expires; anonymous originals denied Range GET/HEAD. Ordinary
Chrome verified the controls and denied the reader on normal Back after withdrawal;
Chrome reported MainResourceHasCacheControlNoStore,
JsNetworkRequestReceivedCacheControlNoStoreResource and BrowsingInstanceNotSwapped,
so native persisted restoration was not exercised. A separate browser also denied it.
DNS resolved to the hosting IP and Age/CF-Cache-Status were absent; no independent
Cloudflare caching assertion is made. The synthetic public directory was retired,
real catalog/configuration were unchanged and the five existing schedules remained.
The fixture used a URL prefix and minimal header/footer; real public activation
still needs acceptance after the intended set is ready. Its initial prefix-builder
include-path error was corrected in two fixture files without changing runtime code.

The new local writer also passed 23 synthetic checks, including actual PHP consumer
readback of its full generated bundle, rotated crop, raster-only page, unchanged
original, no native text extraction, no overwrite, wrong SHA/budget/reserve and
post-pixmap decoder-warning/annotation rejection without a partial candidate. It
does not inherit the acceptance of the separate older cloud writer prototype.

### Optional unreviewed machine navigation
Published manuals retain their exact page images and independent reviewed-text reader. A second, opt-in navigation aid uses local raster OCR to return only possible page numbers, never inferred text excerpts or repair instructions. The UI labels this as unreviewed and warns readers to verify specifications and safety instructions against the actual images. No machine OCR is ever treated as a reviewed page or outline.

Use `scripts/manuals-machine-search.py` off-host with the same protected source root, web root, retained candidate directory and a new separate private output directory. Specify `--manual-id ID --source-sha256 SOURCE` and each exact batch via repeated `--candidate BASENAME`; all unreviewed pages must be covered exactly once, and previously approved pages are excluded. Original image bytes, geometry, source/candidate and current manifest are checked. The generated artifact is private, exclusive, and its receipt reports the exact digest. Run the existing reviewed text checks and synthetic workflow before release. This does not publish or install anything.

A separate authorized operator may copy the output atomically as `machine-search.json` into the corresponding private `view-pages/ID/SOURCE/` directory (not under the web root), preserving owner-only permissions. Only for an already-published/rights-cleared title, explicitly add its exact output digest to the private manuals configuration's `machine_search_receipts` map, keyed by manual ID. Missing configuration, stale manifest, mismatched image set, missing/modified sidecar, disabled publication or unpublished title never expose OCR results. Remove the configuration receipt to disable the feature; replace generated indexes only after verifying the current source. The existing reviewed sidecar, approval references, original files and public publication flags remain unchanged.
