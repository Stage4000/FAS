# Dormant private intake factory

ShowcaseIntakeRuntime composes existing private repository/quota files and host slot leases into the intake application. The root entry loads the module before evaluating its private bootstrap. No bootstrap/config file is shipped, no database/slot is created, and no intake is enabled. Existing host/bootstrap/privacy/retention/incentive and release gates remain.

A trusted bootstrap returns `ShowcaseIntakeRuntime::compose(config, enabled, identity, clock, capacityGate)`. The exact 15 keys are enforced; all values must be explicitly chosen by deployment, not derived from client fields. The route is fixed to `/showcase.php`. Consent text/version and quota/secret/store budgets require reviewed values. Both enable checks are literal-true. Denied initial enablement avoids all config/storage work. Composition opens and validates existing stores but does not resolve identity, call clock, charge quota or lease a slot. Opened repository permanently denies moderation. No admin authorization is granted to intake.

The factory is invoked before the root starts its secure dedicated session. Only `handle` runs with the active exclusive session lock; identity resolution must defer until then and must use a trusted stable server identity. A rotating session ID alone does not establish a robust per-person limit. Global quota, server decoder/process memory/time budgets and identical immutable private slot files across workers remain required. Slot paths are validated by the existing concurrency implementation when POST executes, not by GET or composition. `capacityGate` is independent strict capacity admission, never a second quota charge. No reverse-proxy/TLS trust changes are provided.

Configuration bounds use existing underlying implementations. Slot/database parent ownership, hardlink/replacement prevention, physical disk quotas and actual production TLS/browser acceptance are still deployment responsibilities. Include/construct never starts sessions, outputs, publishes photos, issues coupons or sends email.

## Verification and reward delivery

The optional sixth argument to `ShowcaseIntakeRuntime::compose` is a private factory that receives the same repository as the intake flow. That repository checks the exact accepted consent when it enrolls a submission for a reward. Provision `ShowcaseRewards::initialize($inventoryDb, $stableRewardSecret)` once with the same SQLite inventory connection checkout uses. Keep the key stable in protected hosting configuration. The private bootstrap can construct the factory as follows.

```php
$rewardFactory = static function (ShowcaseRepository $repository) use (
    $inventoryDb, $stableRewardSecret, $outboxPath, $publicRoots, $clock
): ShowcaseRewards {
    $mailDb = ShowcasePrivateStorage::openRewardOutboxDatabase($outboxPath, $publicRoots);
    $outbox = new ShowcaseRewardOutbox($mailDb, $clock);
    return new ShowcaseRewards($inventoryDb, $repository, $stableRewardSecret, [$outbox, 'enqueue'], $clock);
};
```

Initialize the existing private directory's SQLite outbox with `php scripts/showcase-reward-mail.php init /absolute/private/showcase-reward-mail.sqlite`. Run `php scripts/showcase-reward-mail.php send /absolute/private/showcase-reward-mail.sqlite --deliver` under the same hosting user, with the trusted `FAS_SHOWCASE_MAIL_FROM` and `FAS_SHOWCASE_MAIL_REPLY_TO` settings. Use the identical private path in the bootstrap and the scheduled job. A successful handoff records that PHP accepted the email for transport. An uncertain handoff requires checking the host mail log before any resend. Verification and reward emails are independent of newsletter signup.
