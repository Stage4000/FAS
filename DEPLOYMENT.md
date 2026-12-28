# Deployment and update guide

This document describes the source boundary and the evidence an operator must
establish before a release. A GitHub merge, passing tests, or the existence of
a Plesk account does not establish that deployment is manual or automatic, that
a particular host is the release target, or that the source is deployed there.
Do not use this document as authorization to deploy, initialize a live database,
change hosting or credentials, enable a provider, or send messages.

## Current source and private state

The repository contains source and example configuration, not an initialized
production database or private configuration:

- `src/config/config.example.php` is a template; the current
  `src/config/Database.php` requires the operator's `src/config/config.php` and
  uses its configured SQLite path.
- `database/schema.sqlite.sql` is the tracked schema. The ordinary local
  `database/flipandstrip.db` and `src/config/config.php` are ignored and
  untracked in this checkout. A private deployment may use a different
  configured database path.
- Actual configuration, databases and attached/private ledgers, session data,
  credentials and environment files, uploaded originals/pages/images, logs,
  caches, backups and exports are runtime or private state. Keep them out of
  source commits and release payloads. Inspect the actual target's ignore and
  protected-data boundaries without disclosing values.

Git ignore rules do not protect data from a deployment tool, a file copy, a
future tracked-file change, an initialization script or operator error.
Index flags are not a backup or a deployment safety boundary. Never assume
an unrestricted pull, mirror, reset, or synchronization will preserve
configuration, databases, uploaded files or locally installed overlays.

## New isolated installation only

This section is for a separately authorized **new, empty installation**. It is
not an update or rollback procedure for an existing site.

1. Review the exact approved source revision, requirements and target. Prepare
   a private operator-owned configuration from the example with verified values
   and a new, nonexistent SQLite path. Do not overwrite an existing config.
   Keep provider access, optional delivery and tracking disabled during
   isolated acceptance.
2. With the intended new config and **verified absent database path**, the
   source initializer creates the SQLite tables:

   ```sh
   php database/init-sqlite.php
   ```

   The initializer can prompt to **delete** an existing database. If it detects
   an existing file, abort; never confirm recreation on an existing system.
   Do not run the initializer as an upgrade or migration.
3. For the freshly initialized database only, supply the first administrator
   username, email and password privately through the supported environment
   values `FAS_INITIAL_ADMIN_USERNAME`, `FAS_INITIAL_ADMIN_EMAIL` and
   `FAS_INITIAL_ADMIN_PASSWORD`. There is no default password. Do not echo,
   commit or share real credentials. The CLI creates an initial admin only when
   one does not already exist:

   ```sh
   php admin/init-admin.php
   ```

4. Use a verified serving configuration and least-privilege identities for the
   application and its intended private writable locations. Confirm protected
   files cannot be served publicly. Do not grant broad recursive or world
   write permissions to resolve an access error. Confirm the precise account,
   directory and intended operation first.
5. Complete isolated authentication, storefront/admin and data-state fixtures
   with synthetic data. Real payment, shipping, eBay, mail, tracking or public
   activation requires its own approved setup and acceptance.

## Existing installation: release preflight

Do not perform an existing-site update until the operator has approved an
exact release scope and all of the following are verified for that target.
Unknown coupling, target identity, preimage, backup or rollback is a stop
condition, not an invitation to guess or perform a blanket file update.

- **Target and deployment coupling:** identify the actual serving host,
  document root, deployed source version, release process and any external
  Git/Plesk hook, scheduler or automatic deployment trigger. Establish whether
  a source push or merge can change live behavior, and whether a contemplated
  action is separately authorized for that target. GitHub acceptance workflows
  test source; their success does not prove the external deployment behavior.
- **Exact preimages and overlays:** compare the current target's relevant file
  identities to the approved reviewed source and selected changes. Inventory
  locally installed or separately deployed files, routing, shared header/footer,
  configuration and protected data. Preserve existing blog/manual routes,
  private assets and integration overlays. Do not replace an entire tree or
  overwrite newer local files merely because they differ from Git. Hold on an
  unexplained mismatch until its owner approves the exact resolution.
- **Storage and security:** verify actual metered hosting quota headroom,
  filesystem bytes/inodes, relevant temporary/original/generated/backup
  locations, upload/proxy limits, runtime account and required private
  permissions. Keep operating and rollback reserve; do not infer free capacity
  from an advertised plan or a different mount. Verify private routes/ACLs,
  current runtime and required configuration without printing credentials.
- **Fresh consistent backup and restore proof:** before changes, identify all
  affected databases (including private SQLite ledgers and journals/WAL where
  applicable), protected files, immutable originals/assets and local
  configuration. Use a verified transaction-consistent backup method, such as
  the SQLite backup mechanism, or an explicitly approved quiesced-writer
  procedure that accounts for every relevant writer and attached store.
  An ordinary copy of a database while it is being written is not a verified
  backup. Retain protected file preimages and hashes separately from the release,
  with enough headroom to restore. Validate the actual new backup by restoring
  a disposable isolated copy, checking integrity and foreign keys, relevant
  records/assets, and an application smoke test. A historical successful restore
  does not prove the current backup is usable.
- **Exact migration and rollback:** review any named additive schema changes
  against the current verified schema and protected storage. Do not recreate,
  repair or automatically initialize mismatched live state. Define source
  preimages, the authorized rollback procedure and how to preserve live writes
  since any backup. Include explicit ownership of old/new jobs and durable
  delivery receipts, especially unknown/accepted outcomes. A source rollback
  must not reset data, resurrect withdrawn content, or replay historical
  notifications. A full database restore is a separate consequential action,
  not a routine code rollback.

## Controlled update and acceptance

Only after these gates and separate applicable approval, use the verified
release mechanism for the exact intended target and reviewed files. This
guide does not assume a deployment command or configure a host. Isolate and
test the exact source next to the current verified preimages, retain a release
and rollback record, and keep configuration, user data and locally owned
assets outside source replacement. If a migration is required, apply only its
approved explicit schema scope with the fresh backup/rollback plan.

Run a synthetic staging acceptance with disposable stores and mock providers,
keeping all real outbound effects disabled. Verify actual target file hashes,
approved changes and unchanged protected areas after a separately authorized
rollout; confirm the correct serving process and any needed operator-controlled
cache/reload behavior. Check authentication and relevant routes, public/private
boundaries, shared storefront/admin navigation, current saved data and existing
job behavior. Do not infer real delivery, provider, payment or fulfillment
acceptance from source tests.

For feature-specific boundaries consult the exact current source and reviewed
notes, including [manuals reader](docs/manuals-system.md),
[paid-order notice](docs/paid-order-notice-preflight.md),
[inventory alerts](docs/inventory-alert-one-time-preflight.md),
[Showcase verification](docs/showcase-reward-verification-preflight.md),
[growth and confirmations](docs/growth.md), and [Google Pay](docs/google-pay.md).
Older milestone notes may describe previous runtime behavior; reconcile
against the verified actual source and host before applying anything.
A separately approved real acceptance step may still be needed; source checks
alone are not permission to enable a disabled feature.

Existing confirmation, paid-order, inventory-alert and carrier/tracking jobs may
have independent owners and historical records. Verify actual ownership, cutoff,
private binding, approved destination and receipt reconciliation before any
separately approved change. Do not schedule, start, stop, resend or replay jobs
based on this source guide. Keep tracking disabled as directed by the owner.

If post-release evidence differs, stop additional changes and use the verified
rollback plan for the affected source preimages. Preserve live orders, current
consent, private records, data and immutable assets. Do not drop a ledger,
delete an unreferenced file, restart an unknown attempt, or restore over newer
writes merely to make the code revision look clean. Confirm the operator's
explicit recovery authority and exact state after rollback; record any unknown
result without claiming successful deployment or rollback.
