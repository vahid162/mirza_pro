# Mirza Pro 0.9.11

- Return zero for empty reports, keep legacy closed sales and exclude unsettled states from successful service revenue.
- Check QR capacity in bytes and use text or a document for oversized links. Resolve image paths independently of the web or CLI working directory.
- Expire bot conversation drafts atomically without overwriting newer input. A 60-minute policy was tested. Preserve the configured timeout, including zero for disabled. Payment, support and admin flows are exempt. No database or cron migration.

Use the hosting ZIP and verify its SHA-256 file. Preserve config.php, runtime storage, queues and language overrides. Exclude install/ from running sites. Keep the existing CLI dispatcher. Back up files and MySQL and test recovery before switching. Upgrades from earlier than Mirza Pro 0.9.5 also require the 0.9.5 database migration.
