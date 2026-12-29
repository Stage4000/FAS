# Merchant feed checks

The dynamic feed is `/google-merchant-feed.php`. Its source data and Merchant
Center approval status are separate: a valid XML document does not prove that
Google approved an item, and a local finding does not establish the reason for
a Merchant Center disapproval.

## Read-only check

Save a copy of the public feed outside the repository, then run:

```sh
python3 scripts/check-merchant-feed.py /path/to/feed.xml
```

The Python 3 script uses only the standard library. It reads a local RSS file,
prints JSON, makes no network calls, and does not change inventory, the feed,
or Google settings. Keep generated reports outside the public web root and
out of commits.

Checks are intentionally limited to:

- Missing IDs, IDs longer than 50 characters, and duplicate IDs
- MPN values longer than 70 characters
- Description text referring to the eBay shipping calculator, flagged for
  editorial review rather than automatically removed

Exit codes: `0` means these error checks passed (review warnings may remain),
`1` means source errors were found, and `2` means the file could not be read
or parsed as RSS. This is not a complete Merchant specification validator.
The report always marks Merchant Center status as `not_checked`.


## Optional saved landing-page parity

Separately capture authorized, public product HTML and the corresponding feed
at a documented comparable time; this checker never performs those requests.
Store the snapshot bundle outside the repository and public web root. Build a
local JSON manifest from **reviewed** Merchant stable offer IDs and exact
canonical landing URLs, not the source SKU, title, numeric product ID guessed
from row order, or a provider response that maps ambiguously. Example:

```json
{
  "version": 1,
  "snapshots": [
    {"id": "FAS-P6331", "url": "https://flipandstrip.com/product/6331/example", "status": 200, "html_file": "page-6331.html"},
    {"id": "UNAVAILABLE-EXAMPLE", "url": "https://flipandstrip.com/product/5/example", "status": 404, "html_file": null}
  ]
}
```

Use real verified URLs and IDs when assembling the manifest; the example
slugs are illustrative, not actual mapping evidence. HTML files must be
ordinary local `.html`/`.htm` files below the manifest directory, not symlinks
or traversals. Missing, non-200, malformed, duplicate, one-to-many or
canonical-inconsistent evidence is reported separately; no page is fetched
and no ID is reminted. A snapshot with no feed item is counted as unmatched,
not proof of hidden inventory or another specific cause.

```sh
python3 scripts/check-merchant-feed.py /path/to/feed.xml --page-snapshots /path/to/manifest.json
```

The additional `page_parity` object compares exactly one public Product with
one Offer and an exact canonical and offer URL. It checks effective sale vs
regular price (strict decimal, no binary rounding), currency, normalized
availability and item condition, plus the displayed full-size primary photo
as corroborated by Open Graph and Product schema photo evidence. A sixth
field, `primary_price_text`, compares the feed's effective **USD** price with
the separately parsed server-rendered primary amount in the one exact FAS
product-overview section. It requires one current plain-text price span,
strictly grouped US-dollar cents, and no nested, hidden or crossed-out
primary markup, including semantic strike ancestors, explicit strike-through
classes/inline styles, and duplicate-attribute ambiguity in its ancestry.
The sale's struck-through original and prices in unrelated
sections are not primary evidence. Missing or duplicate overview/span,
malformed markup, explicit unavailable text and a non-USD feed are not
guessed; `primary_price_evidence` identifies missing, ambiguous, invalid,
unavailable or currency-not-comparable states. This text check is independent
of the existing five fields, including structured Offer price and currency;
a differing primary amount is reported even when all five match.

It records per-field `match`, `mismatch`, or `not_checked`, and distinguishes
ambiguous identity from incomplete evidence. This is a static saved HTML
source check, not a browser computed-style or user-visible screenshot
verification. Explicit hiding is rejected, but resolved stylesheet, viewport,
dynamic rendering and actual current deployment remain separate acceptance
checks. No-photo placeholders, invalid price or multiple offers do not
constitute positive parity. Different known
conditions (including a page `DamagedCondition` vs feed `used`) remain visible
for review; no automatic source or business-policy correction is inferred.
The report intentionally omits snapshot HTML, filesystem paths, image URLs,
raw displayed price text and unrelated personal data; only stable feed IDs,
statuses and field results are emitted by the new section. Existing feed lint output remains unchanged.

When this optional comparison is requested, exit `0` means all observed feed
items have complete matching page evidence, `1` means existing lint errors or
a verified field mismatch (even if other evidence is incomplete), `2` means
unreadable/invalid input or manifest, and `3` means incomplete or ambiguous
parity without a verified mismatch. Unknown evidence does not count as
matching. The report still does not establish Google account approval,
processing, warnings, or actual current deployment. Compare the appropriate
saved dates and review legitimate intentional feed substitutions before any
separate authorized editing. Never upload the report publicly.

## Complete identifiers only

`ProductCondition::merchantMpn()` omits an MPN that exceeds Google's
70-character limit. It does not truncate the number or pick an arbitrary
number from a list. The same helper is used by the feed and Product JSON-LD,
so those surfaces remain consistent. Original source values remain unchanged
for review. The product's feed ID, name, price, stock, and canonical URL are
not changed by this guard.

Omission avoids submitting an invalid field; it does not certify that the
item lacks an assigned part number or that Google will approve the listing.
Verify the correct complete MPN from the actual item or manufacturer source
and correct the inventory field through the existing product-edit workflow.
Do not declare `identifier_exists=no` merely because the MPN is missing.

## Duplicate ID corrections

Do not automatically renumber the catalog or use the feed's row order to
choose a winner. Google associates item history with a stable ID.

1. Find all product URLs associated with the duplicate in the JSON report.
2. Check which product the existing Merchant Center item represents and
   compare the original inventory/SKU records.
3. Preserve that product's established ID. Verify and assign the correct
   unique source identifier to the other product, or plan an explicit
   per-product feed-ID mapping if the source SKU cannot be changed safely.
4. Rebuild and recheck the feed, then verify Google's next processing result.

### Unresolved duplicate guard

The builder now returns an explicit collision receipt with the conflicting offer
ID and every contributing internal product ID, irrespective of row order. It
does not discard, rename or edit any item. An authenticated Merchant Feed Health
report lists the affected products with direct edit links and marks the feed
blocked even when some other rows pass local checks. If an unresolved collision
exists, the RSS route returns a generic retryable HTTP 503 instead of advertising
ambiguous duplicate IDs or silently removing either offer. The public error does
not expose catalog diagnostic details; the server log and authenticated report
contain the needed internal IDs.

This is a whole-feed availability tradeoff: an unresolved duplicate blocks a
fresh download until the mapping is reviewed and resolved. Do not deploy the
guard by itself to a feed with a known unresolved collision. It does not imply
that Merchant Center will retain prior item history during an outage, or that
an ID mapping is authorized. Correct identities and verify a full new unique
feed before deployment, and monitor the next actual Merchant processing result.
An unknown future collision must be resolved promptly; do not bypass the guard
with row-order winner selection or dynamic ID reminting.

### Reviewed source correction: December 28, 2026

In the later read-only public feed snapshot (SHA-256
`67f2e76622d35158e3c533ff6ef7e7387017c43a7794ff419fa4198b3439f499`),
680 rows contained 679 unique IDs. The new duplicate ID `10412 FAS` was
assigned to two distinct in-stock offers: product 6563 (Suzuki right cowling,
MPN 94490-02H20-YBA, regular $309.95 / sale $269.66) and product 6564
(Kawasaki Acerbis front fender, MPN 2449500006, regular $29.95 / sale $26.06).
Neither appeared under that offer ID in the immediately preceding 678-row
snapshot; no preceding offer ID had disappeared. This does not establish all
historical Merchant Center ownership.

The source correction assigns permanent feed-only IDs `FAS-P6563` and `FAS-P6564`,
following the existing explicit mapping pattern without selecting a winner.
The verified correct Merchant account’s exact active Product ID filter returned
no result for 10412 FAS (account’s last shown update midnight Dec. 28; 678 approved
products). The previous existing permanent FAS-P6331 was actively approved.
Broader archived history and future ingest are not verified. This exact mapping is authorized for source-only correction. Do not deploy, submit a feed, or infer Google
processing from that acceptance. No source SKU, manufacturer
identifier, price, availability, canonical link or unrelated offer ID should
change. The isolated 678→680 regression compares by canonical URL (the shared
preimage ID is not a safe key), preserves every prior offer payload, verified
lead-image substitution and ordered additional images, and proves both newly
mapped offers survive. No current feed-keyed image adjustment is lost or inherited
under the old or new IDs. Recheck the entire live feed for uniqueness before any
release, and read back Google's next processing result afterward.

### Reviewed ambiguous collision: October 9, 2026

The public feed and historical listing evidence both assign `10196 FAS` to
two different records. Neither establishes which product owns any existing
Merchant history. With the decision to proceed without guessing ownership,
`MerchantFeedBuilder` permanently maps these internal product IDs:

- Product `6331` (Alpinestars helmet): `FAS-P6331`
- Product `6333` (Honda axle): `FAS-P6333`

These are feed identities, not corrected business SKUs or manufacturer part
numbers. Inventory data, displayed SKU, Product JSON-LD SKU, product URLs,
prices, availability, and every other product's feed ID remain unchanged.
Feed IDs need to identify an offer uniquely; they need not replace its source
SKU. The product-page template emits one Product with one Offer; its canonical
and schema offer URLs remain unchanged. Verify that the live pages still use
that single-product structure before deployment. The mapping also applies to
single-item feed previews. Google's structured-data guidance requires matching SKU or GTIN
when multiple offers appear on one landing page; reassess these identities
before introducing variants or multiple offers on either affected page.

Tradeoff: retire the ambiguous `10196 FAS` feed ID rather than choose a winner
from row order, internal ID age, or a guessed SKU. The two mapped products may
be treated as new offers and lose continuity with that ambiguous Merchant
history. This does not prove which product Google previously associated with
the ID or resolve any account-level disapproval. Google processing and any
campaign or supplemental-data references to the old ID still need review.

Keep these mappings when an item is sold, temporarily hidden, relisted under
the same internal record, or its source SKU is corrected. Never recalculate
them from the currently visible catalog or remove them merely because only
one duplicate is visible. Check proposed IDs against the complete feed before
release, and continue the duplicate-ID check after inventory updates. Future
collisions require their own reviewed correction; no bulk automatic
renumbering is performed.

Before release, retain a fresh rollback copy outside the web root and compare
the pending Plesk Git diff with the reviewed commit. For this change, only
`src/utils/MerchantFeedBuilder.php` changes runtime behavior. After the pull,
check the live feed has unique IDs, both intended mappings, the same URLs and
unchanged non-ID fields. If deployment causes a problem, restore the backed-up
runtime file and verify the rollback. Do not call repository publication a
production release.

## Test and release

```sh
php tests/merchant-identifier-test.php
php tests/merchant-feed-id-test.php
python3 tests/merchant-feed-check-test.py
```

The identifier test uses synthetic product data and the real feed/schema
builders without connecting to a database. It covers ASCII and Unicode
boundaries, omitted values, preservation of valid identifiers, and unchanged
source data, IDs, and prices.

Before deployment, back up `src/utils/ProductCondition.php`,
`src/utils/MerchantFeedBuilder.php`, and `src/utils/Seo.php`. Deploy those three
matching runtime files together; keep scripts and tests outside the public
deployment. Check the fresh public feed and sampled Product JSON-LD after
release. If the runtime change causes a deployment issue, restore the three
backed-up files together and repeat the checks. Repository publication alone does not verify
production deployment.

## Official references

- [Google Merchant ID requirements](https://support.google.com/merchants/answer/6324405)
- [Google Merchant structured-data matching](https://support.google.com/merchants/answer/7331077)
- [Google Merchant MPN requirements](https://support.google.com/merchants/answer/6324482)
- [Google identifier-exists requirements](https://support.google.com/merchants/answer/6324478)
