# Google Cloud Translation for FAS

This initial release establishes a secure, default-off product-detail integration. It does not translate customer accounts, payment/checkout pages, form entries, search terms, order details, or administrative content. The original product record, SEO metadata, canonical URL, schema, prices, part identifiers, and fulfillment rules remain English and unchanged. Future work can extend the same public-content boundary to catalog cards, public navigation, and other storefront pages.

## Configuration and activation

1. Create a Google Cloud project, enable billing and Cloud Translation API, and create a server-side API key for Cloud Translation Basic v2.
2. Restrict the key to the Cloud Translation API and, if the hosting provider confirms a stable outbound IP, restrict the key to that IP. Configure Google Cloud budgets and separate quota controls; budget alerts do not stop usage automatically.
3. As an active FAS administrator, go to **Settings → Translation Settings**. Paste the API key, set daily/monthly character limits, and confirm the current administrator password. The actual key is never shown to a browser after saving. No API call or charge is initiated by saving settings.
4. Confirm a public product page shows a language menu. Select a non-English language deliberately and verify translation and the original-English link with a non-sensitive public product. Browser-language detection is optional, off by default, and only preselects the menu; it never invokes the provider by itself. English selection and unsupported language input never bill.
5. Remove the key from the admin page to immediately disable translation for subsequent requests; invalidate the key independently in Google Cloud if necessary.

By default no selector, browser-language suggestion, translation provider call, or translation tracking cookie exists on the storefront. Only publicly visible individual product details are eligible; hidden admin previews never invoke translation. Settings writes require an active administrator, CSRF token, settings rate limiter and current password. The private settings directory is alongside the web root at `fas-private/translation` (or an operator-configured absolute `FAS_TRANSLATION_PRIVATE_DIR` outside all web roots). It must be owner-only and writable by the PHP service; the key is stored in an owner-only JSON file and never committed. General settings saves do not overwrite it. A broken storage directory causes a closed, English fallback.

## Provider and cost controls

The server calls Google Cloud Translation Basic v2 with a fixed HTTPS endpoint, API key header authentication, explicit source English, supported target enum, NMT model, plain text, no redirects, verified TLS, short timeout, and bounded payload and response size. No user identifier or browsing data is sent. Only the public title and listing notes are sent; original English remains authoritative, and translations are escaped in HTML and identified with machine-translated language markup. Translated variants are noindex, with the original English canonical metadata retained.

Uncached source characters are reserved atomically before the request. Default limits are **100,000 characters per UTC day and 1,000,000 per UTC month**, adjustable only from the administrator page. Requests that may have been billed are never refunded, even if the API times out or returns an error. There are no automatic retries; a five-minute failure cooldown applies to cache misses. These are conservative local usage allowances, not a guarantee of the Google project's bill; the key may be used elsewhere and quota/billing controls should also be configured in Google Cloud.

The content-addressed cache distinguishes exact public source strings and target language, so an eBay sync that changes the displayed text immediately changes the cache key. Repeated unchanged content can use the local translation for 30 days; cache and ledger are stored in a private owner-only SQLite file, bounded to approximately 8 MiB and 2,000 translations. A missing key gates even cache hits. Content greater than 12,000 code points or malformed input remains English rather than truncating important listing notes.

## Attribution and documentation

Translation uses Google Translate via the Cloud Translation API: https://cloud.google.com/translate. The local Google-provided attribution badge is from the official attribution download (https://docs.cloud.google.com/translate/attribution; source archive `https://docs.cloud.google.com/static/translate/images/google-translate-attribution.zip`, asset `png/color-regular@2x.png`, SHA-256 `13ba2624dd65b0bd00b41cf775df73f5a1d6c898c78ea7675485dc8b10715380`), shown only beside actual translated results and linked to Google Translate. Local hosting avoids unnecessary external image requests. Results include the Google warranty disclaimer and an original-English link.

References:
- https://docs.cloud.google.com/translate/docs/reference/rest/v2/translate
- https://docs.cloud.google.com/translate/docs/authentication
- https://docs.cloud.google.com/docs/authentication/api-keys-use
- https://docs.cloud.google.com/translate/attribution
- https://docs.cloud.google.com/translate/markup
- https://cloud.google.com/translate/pricing

## Testing / deployment

`php tests/translation-test.php` uses a synthetic injected provider and tests default-off behavior, settings validation and owner-only paths, parsing, cache invalidation, daily/monthly caps and provider failure handling. `python3 tests/translation-http-test.py` exercises actual admin and product entry points with a synthetic SQLite catalog, private temporary filesystem and provider execution disabled. Neither test makes Google API calls. The full synthetic CI suite discovers both files. Real provider acceptance requires the operator's own key and a controlled post-deployment public listing test; no live activation is assumed from source tests.
