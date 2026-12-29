# Contact form spam diagnostics

This is advisory only. It does not auto-block visitors, add fields to email, or capture device location, message data, cookies, or user agents. It stores a UTC day, server-verified address, approximate country code (when known), outcome and counter for valid-shaped attempts reaching Turnstile or mail transport. No outbound IP lookups are made. The existing trusted-proxy policy applies: do not add a proxy CIDR until the edge is verified to overwrite its client-IP header.

## Previously reviewed operating procedure (not activation authority)

Restoring source does not provision, activate or enlarge collection. Keep the existing approved private directory, retention, sender and recipient choices unchanged; never copy private configuration, real records or the country database into Git. Any change to collection needs separate approval.



- Deploy only the contact page, handler and helper after verifying each live file's base. Requires PHP 8.2+ with SQLite3 and a subscription-private directory outside the document root. Do not deploy SQLite data in Git or into httpdocs.
- Prepare access-restricted `fas-private/contact-spam` (0700) as the site's runtime user. Confirm the runtime user sees real client IPs through the web-server stack.
- Obtain [DB-IP Country Lite CSV.gz](https://db-ip.com/db/download/ip-to-country-lite), verify the publisher's checksum and run `php scripts/contact-country-data.php input.csv.gz country.next.sqlite3`. Inspect the import output and install the successfully built file as `country.sqlite3` (0600) in the private directory. Refresh it from the publisher as needed, using atomic replacement. Installing the database enables collection when Turnstile is on.
- With the same PHP binary and account, run `php scripts/contact-country-data.php --prune` daily through an existing maintenance mechanism. The handler also prunes at each recorded attempt; the maintenance step ensures expiration during quiet periods. Keep this ephemeral diagnostics directory out of long-retention backups. Do not enable live collection until the maintenance step is in place.
- For an investigation, use restricted server-side access to events.sqlite3. The data never appears in any public endpoint, email, or admin browser screen. Country codes are estimates, not a person's physical location. Disable logging by removing the country database; separately delete or expire any retained events.

Country lookup source: [DB-IP Country Lite](https://db-ip.com/db/download/ip-to-country-lite), CC BY 4.0. Import converts IPv4/IPv6 ranges to indexed SQLite hex; only country code is used. No copy of the dataset is distributed in the repository.
