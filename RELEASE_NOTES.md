# Mirza Pro 0.9.10

- Save broadcast cursors and in-flight markers under private storage. A confirmed 429 defers work for retry_after. An interrupted or uncertain send stays held for review, without blind redelivery. A cancellation does not interrupt an already running call.
- Limit dispatcher work, preserve pending legacy recipients and separately track failures. Old unsubmitted broadcast drafts may need to be selected again. Preserve storage/.broadcast on backup and rollback. Use the same PHP user for the site and CLI.
- Confirm delivery before setting reminder flags. Respect disabled on-hold reminders, keep read-only health checks, and retain aggregate counters for 168 hourly buckets.
- Payment events can be redelivered after a busy lock. Database settlement claims prevent duplicate credits. No database or cron migration.

Use the hosting ZIP and verify its SHA-256 file. Preserve config.php, runtime storage, queues and language overrides. Exclude install/ from running sites. Keep the existing CLI dispatcher. Back up files and MySQL and test recovery before switching. Upgrades from earlier than Mirza Pro 0.9.5 also require the 0.9.5 database migration.
