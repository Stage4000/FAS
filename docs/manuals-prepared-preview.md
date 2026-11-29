# Optional private indexed previews

Some scanned PDFs interleave a flat page tree with large image streams. PDF.js
validates the final page before opening, which can fetch nearly the whole book
despite working byte ranges. An optional operator-prepared PDF adds counted page
index nodes. It is used only by the authenticated admin reader. The original
download, catalog file identity, publication state and public routes are unchanged.

Offline preparation uses Python and pypdf (tested with the bundled 6.21.4):

```text
python scripts/manuals-index-preview.py original.pdf reviewed-preview.pdf
```

The output must be new. The source is never modified. Password-protected, signed
and form PDFs are refused. The supported empty-user-password RC4-128 format keeps
the source encryption and permission flags; other encrypted formats are refused.
The preparation checks all page geometry, rotation, count, size
and source integrity. Before installation, compare rendered pages and exercise the
actual PDF.js reader with logged partial transfers. A metadata rewrite alone does
not solve this layout problem. Do not infer content completeness from this repair.

After checking current billed headroom and temporary-copy overlap while retaining
the operating reserve, stage the reviewed output outside every web root. Install
using the existing production PHP CLI:

```text
php scripts/manuals-prepared-preview.php 6 /private/staging/reviewed-preview.pdf
```

The installer verifies the original, makes an immutable private preview copy, and
atomically creates a small source-bound manifest in the existing manuals storage.
Its filename includes both the immutable storage key and source hash, so two
separate uploads of identical PDF bytes keep independent optional previews.
No schema or configuration change is required. Exact retries reuse the same copy;
different replacements are refused. An uncertain copy is preserved for operator
review. The disk check does not substitute for the hosting subscription quota.

The reader uses `admin/manuals-file.php?id=6&preview=1`, applying the same active
administrator authorization, complete-file integrity, range framing, attachment
and no-store protections. Download PDF and its no-script fallback still use the
original route. A missing manifest uses the original; a malformed or mismatched
record fails closed. Public delivery is unchanged and remains subject to the
separate page-only viewer and full-inventory release gates.

Rollback: restore the three changed entry-point/template files from their release
backup. The optional class/script may remain unused. Preserve the preview and its
manifest until the operator reviews retention; never alter the original or its
catalog identity as part of rollback.
