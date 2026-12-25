# Easyship verified parcel acceptance (source-only preflight)

## Current evidence and limitation

The shipping-rate and estimate endpoints load catalog measurements from the server. The legacy Easyship client nevertheless sends one 10 × 10 × 10 inch carton, with the combined actual weight of the line quantities, to its rates request and legacy shipment builder. Product dimensions are not used for this legacy carton. This is a source observation, not proof of what a historical customer was quoted or what was physically packed.

Run `tests/easyship-measurement-baseline-test.py` in a disposable loopback-only environment. It exercises actual Easyship request serialization with a mock HTTP recipient, synthetic credentials/addresses, one compact and one awkward part with equal weight, and a mixed-quantity cart. The 7.85 result and label identity are fixture values; no real rate, purchase, shipment or label is created. A future packed-measurement change must deliberately update the known-gap assertions rather than erase the receipt.

## Acceptance before changing the quote calculation

1. Inventory the actual packing method and photograph or record *packed*, not bare-product, length, width, height and weight for at least one typical compact part and one awkward/heavy part. Verify inches and pounds, packaging allowance, quantity-to-carton assignment, multi-origin behavior and carton count. The existing direct-carrier implementation treats verified measurements as one carton per unit; this is not evidence that the legacy Easyship packing method does the same.
2. Using synthetic fixtures with those verified measurements, compare exact provider request payloads for one unit, multiple units, a mixed free-shipping/paid-shipping cart and incomplete measurements. Preserve every item, quantity, package edge and weight; never treat a missing dimension as a verified 10-inch carton. Define an explicit approved fallback or unavailable outcome for incomplete data; do not silently change existing live checkout pricing as a diagnostic.
3. After separate authorization, compare Easyship and the intended carrier's **read-only rate** results for the same verified packed cartons, origin, destination, service, units and eligibility. Match service identifiers and currency. Do not buy a label to prove a rate. Treat provider cost adjustments and packaging decisions separately.
4. Record original selected carrier/service, timestamp, quote identifier and original provider amount in the review evidence; distinguish that amount from the amount charged to the customer, and from a later carrier adjustment or label purchase. A later label or its carton cannot prove the original quote used those dimensions.
5. In a disposable checkout and admin fixture, prove chosen-service identity persists through browser-first/webhook-first settlement, including captured orders awaiting fulfillment, without duplicate payment, email, stock changes, label purchase or real carrier traffic. Reject mismatched or missing identifiers before claiming parity.

Do not enable a new calculation or change pricing, routing, labels, or provider configuration until verified measurements, matching request/response proof, and the operator's rollout approval exist.
