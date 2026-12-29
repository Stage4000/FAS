# Showcase reward checkout (dormant source integration)

The reviewed reward is 5% of effective merchandise, after individual and site-wide
sales (using the same canonical price and explicit website-price override as
checkout); shipping is not discounted. Half-up integer cents apply. Only a single
coupon can be submitted. Private allocation still issues one immutable candidate
per separately verified email, with the existing 30-day issuance-relative expiry.
This checkout integration intentionally supports **only explicitly configured
single-use, verified-email-bound allocations**: all other caps, bearer binding,
unverified/withdrawn/rejected or expired candidates fail closed. The checkout flag,
actual issuance and delivery remain off; gallery and the cancelled monthly draw
are not implemented here.

## Start, hold, reconcile

The example configuration contains only `showcase_reward_checkout.enabled=false`.
Before any separately authorized staging activation, establish three distinct
existing SQLite files: accepted-photo source, proof/allocation ledger, commerce.
Use the existing private file, directory, backup and reviewed consent controls.
Both private files must be canonical non-linked paths outside *all* public roots;
configure every public root, a private source/proof path, the same private
verification secret, and explicit `max_redemptions=1`, `redemption_binding=verified_email`.
Do not put the secret or paths in public source. Verify existing SQLite native
types, foreign keys and durable journaling. The operator-only
`php scripts/showcase-reward-reservations.php --initialize` is an explicit
additive commerce migration; no customer request initializes storage. Do not
enable configuration without independent approval, backup and realistic staging
acceptance. The flag is not an authorization to allocate or deliver rewards.

Coupon preview reprices supplied product identities/quantities and verifies the
buyer-held capability and confirmed email, but writes no order/reservation.
Classic checkout and both PayPal wallet factories authenticate the same private
allocation, with the source then proof then commerce writer lock. The local
order/items and reservation commit together before provider use. The unique
issuance/order constraints prevent independent checkout sessions from holding
the same allocation twice. An immutable digest binds the order, buyer, method,
merchandise and shipping totals and line quantities/prices. Only a provider-
verified capture consumes it, under the same transaction as the order and
inventory update; captured inventory review consumes as well, without
fulfillment. The ordinary coupon-table usage mechanism is unchanged. Raw
reward capabilities are not stored in commerce orders, attempts, or reward
reservation rows; checkout summary and coupon analytics use nonsecret labels.

Disable new checkout use immediately by restoring the example flag to false.
This does not invalidate already reserved payments or stop their recovery.
Pending, aborted, expired-after-reservation, failed or indeterminate attempts
remain held, not automatically released. A classic create interrupted before
the provider is reached remains held too; a retry is not permission to create
a second order. The existing wallet same-attempt recovery uses its immutable
request and session binding. No scheduler, refund, release, reissue, QR, or
actual email is added. Never infer a right to release the allocation from elapsed
time, loss of a browser tab, a missing local response, a carrier failure,
a declined callback, or a later refund.

For private review, run `php scripts/showcase-reward-reservations.php --review ORDER_ID`
against the authorized commerce file. It returns the order payment/fulfillment
state, reservation state/timestamps and capture fingerprint, not the buyer
email, reward capability, verification secret or raw capture reference. Use
the existing verified order/provider receipt to reconcile pending or review
states; releasing or replacing a reward is outside this source release. A
captured order with changed identity/amount/lines enters existing payment
verification error handling; do not charge again. Source/proof and commerce
locks are sequential distinct databases, not a distributed transaction:
a failure after commerce commit but before a private read transaction returns
may leave a valid reservation without a customer response. The hold is
intentional; reconcile the original receipt instead of reissuing.

## Proof and outstanding operations

`tests/showcase-reward-checkout-http-test.py` uses a generated synthetic photo,
separate SQLite source/proof/commerce databases and the actual coupon, classic,
Apple Pay and Google Pay HTTP routes. Only provider clients are replaced by
local fixtures; no network provider/real payment/mail is accessed. It covers
default-off and explicit policy, deadline, wrong/unverified buyer, mixed sale
pricing, stale totals, cross-wallet duplicate and concurrent reservation,
pending and captured receipts, idempotency, abandonment, captured inventory
review, ordinary coupons and redacted review. The existing coupon UI lifecycle
fixture verifies capability redaction. Existing private allocation and proof
negative controls remain required.

Actual private storage/secret configuration, authorized staged eligibility,
real sender/recipient delivery and operational review/rollback, and a separate
decision on abandoned/failed/refunded reservation release remain outstanding.
Do not apply actual deployment or activate the existing intake, sender, reward,
gallery or drawing on the strength of synthetic tests.
