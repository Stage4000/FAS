# Website price ownership and checkout parity

This source reconciliation restores the existing pricing feature from the reviewed
historical branch `feat/website-pricing-candidate-20261111` (feature commit
`58f69567dfbdf553edf86b0e3d6b4847306638c4`; exact currency follow-up
`556c7d87011547b5f9f248cd3be0862f578d8966`) onto current main. The live
WebsitePrice implementation has the same historical blob
`8008ca7881578730c9bc74bd575246b7d9112add`. The current main already contains
shared effective-price presentation, invalid override handling, structured Offer,
feed, shipping and canonical classic/wallet/marketing price consumers. Those
current improvements, current text/photo/quantity ownership, verification,
security and the dormant Showcase reward are retained, not replaced by the old
branch. No live migration, deployment, eBay/provider request, real product price
change, actual order, QR, coupon issuance or notification is part of this work.

## Existing approved pricing policy

- Existing eBay-linked products may have an explicit positive USD website unit
  override, integer cents 1–99,999,999. Decimal input accepts at most two places;
  do not infer or default absent currency, round unsupported precision, or
  silently migrate existing products.
- The override is the exact website merchandise unit price before shipping
  and independently eligible coupons. It bypasses product/site sales without
  deleting the saved individual sale. Products without overrides follow the
  established lowest effective sale price; switching back applies the latest
  recorded eBay USD base immediately and restores the ordinary sale rules.
- At least one verified successful USD source observation is required before
  changing price ownership. New valid imported observations and inventory
  writes are in one SQLite transaction; an invalid non-USD/unknown price fails
  the item update rather than inventing USD. The GetItem retry accepts the actual Trading scalar decimal and the older nested value envelope; current price precedes StartPrice. Current independent title and
  description protection and stock handling remain. Existing orders never
  change; bulk stale inventory discounts do not overwrite active overrides.
- The existing authenticated product editor now offers the separate price
  action behind its existing login and CSRF checks. Explicit confirmation and
  current full product/source/history snapshot are required. The old general
  price fields cannot modify an imported price when storage is ready; incomplete
  storage is unavailable, not permission to bypass the separate control.

## Existing approved cart and wallet policy

The existing cart price review script records a versioned USD acceptance
overlay bound to the exact persisted cart string. Restore the missing ShoppingCart
hydration path: it applies only independently validated item IDs and original
cents to the exact same saved base; any interleaving cart edits invalidate it.
No acceptance replaces a cart or discards unrelated metadata. Malformed saved
cart strings and unavailable storage retain the existing fail-safe handling.

The current shared wallet UI already sends displayed unit prices as decimal
strings. New Apple/Google attempts now require the same explicit amount for each
item and consistent duplicates, not merely aggregate expected total. Comparing
each line under the commerce writer transaction avoids offsetting changed
prices being accepted at equal totals. Provider use remains after local commit;
both existing legacy request hashes and the newer unit-bound attempt hashes
recover the original saved amount. Exact mismatches cannot start a new order.
The Showcase reward remains explicitly disabled unless separately configured
and is applied to the effective merchandise amount, including an explicit
override; it does not discount shipping or stack other coupons.

## Merchant legacy routing

The verified installed webroot uses a dynamic route for the old
`google-merchant-feed.txt` URL and has no static file. Restore that exact
rewrite before Apache's existing-file bypass, remove only the exact tracked
historical static snapshot (blob `45e79144c3d088a6f388b22479ec97317a8cfe46`),
and leave the current dynamic feed controller and its price/condition/image
logic unchanged. A synthetic PHP routing test and finite source controls
prove the route and absence of stale content; they do not assert Apache/CDN
configuration remotely. No merchant-account feed or image settings are changed.

## Explicit maintenance and operational holds

`php scripts/install-website-prices.php [--check] --database /explicit/existing/file.sqlite`
requires an explicit existing SQLite file and never creates a database or uses
application config. The existing validated installer adds only the nullable
cents column, observation/history/meta tables, and marker, with no inferred
price source. It acquires a writer, uses zero SQLite busy wait and at most three
complete attempts in a monotonic retry window; unconfirmed rollback/timeout
restoration requires manual readback. The bound is not native DDL/fsync time.
`--check` opens READONLY. Never apply installer or force retries on production
without separately authorized backup, exact current schema, reviewed restored
snapshot and rollback plan. Existing production storage/source observations
must not be overwritten by source reconciliation.

Synthetic original and current acceptance: 54 price ownership, 19 SQLite
installation, 20 actual authenticated-adapter price HTTP/legacy feed, 86
cart cross-tab, 19 Trading and 26 retry currency, strict wallet amount/legacy
recovery tests, duplicate/capture/merchant notice and reward regressions.
Current behavior is tested on disposable generated inventory and local mocked
provider only. Actual live price consistency was independently audited by
the release owner; current source acceptance does not establish authorization
for a new price, source sync, migration or deployment.
