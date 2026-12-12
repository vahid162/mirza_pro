# Mirza Pro 1.0.0

- Add a read-only Persian health page at panel/health.php for authenticated administrators. Check the last cron runs and durations, outstanding receipts, uncertain deliveries, pending payment and transfer states, aggregate Telegram counters, and missing panels. No raw gateway responses, tokens or customer records appear on this page.
- Check getWebhookInfo within the existing on-hold job at most every 15 minutes. Retain only result flags, counts and timestamps. Display in-panel alerts and keep external notifications off.
- The backup badge requires an external restore check to write the Unix timestamp verified_at to storage/verified_backup.json. Missing or stale evidence is shown as such. This release adds no scheduler entry, external monitoring service or schema change.
- Upgrade in order and allow a full monitoring interval between deployments. Never roll back across a payment claim or an unresolved panel write without reconciliation.

Use the hosting ZIP and verify its SHA-256 file. Preserve config.php, runtime storage, queues and language overrides. Exclude install/ from running sites. Keep the existing CLI dispatcher. Back up files and MySQL and test recovery before switching. Upgrades from earlier than Mirza Pro 0.9.5 also require the 0.9.5 database migration.
