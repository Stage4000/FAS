# Optional product translation (not enabled)
Spanish is the first supported language. Product-listing controls use manually maintained copy; no static site copy, customer data, legal notices, checkout, forms or manuals are sent to translation services. The initial scope is the product detail page; catalog-wide static localization is separate work.

Only public active eBay-imported listings with verified ownership storage, no local ownership history and no published editorial override qualify. Existing listings with ownership history remain English pending trustworthy source provenance. The original English listing remains authoritative. Unconfigured, disabled, unsupported, or failing requests render English.

In admin settings, the owner may configure a Cloudflare Workers AI account and restricted API token, or Google Cloud Translation Basic v2 API key. No provider is preselected, saving credentials does not contact the provider, and the separate enable checkbox must remain off until the owner approves the provider and billing. The Cloudflare candidate uses the M2M100 model and fixed API URL; see https://developers.cloudflare.com/workers-ai/models/m2m100-1.2b/ . No real provider request has been exercised by synthetic tests.

The settings and content cache live outside the document root, are owner-only, and the credential is not echoed. Local reservations count uncached input characters before calls, including failures. These limits are not a monetary ceiling: Cloudflare also bills output tokens and account-wide usage can vary. Cache keys include provider, language and source text. A browser preference may preselect a language only after explicit activation; it never automatically contacts a provider. A visitor must submit the language option. No translation is indexed.

Deploy only after hosted source checks pass, confirm a writable protected private directory, and leave the provider disabled until the business decision and separate acceptance are complete.
