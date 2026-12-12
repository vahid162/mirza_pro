# Mirza Pro 0.9.5

This release integrates [Mirzabot 0.9.5](https://github.com/mahdiMGF2/mirzabot/releases/tag/0.9.5). The previous Mirza Pro 0.9.3 was based on upstream 0.9. Upstream and fork version numbers have different histories.

## Upgrade carefully

- **A database migration is required when upgrading from Mirza Pro 0.9.3.** Pause this bot and its dispatcher, back up files and MySQL, and verify recovery on a separate database. Use the hosting ZIP and verify its SHA-256 checksum. Preserve the existing config.php, runtime storage, language overrides, queues and locks. Keep install/ off the live site.
- Run the upstream table.php migration once from a trusted environment before serving requests. This also updates Telegram webhook and report topics. If you already manage those separately, use db/bootstrap.php for the database portion and verify the existing registration and secret yourself. Check migration logs and validate data before opening traffic.
- Settings move from four legacy tables to config. Several tables are renamed and panel names now compare exactly. After migration, reverting source files alone is insufficient. Preserve any newer orders and reconcile them before restoring an older database.
- Update reseller copies from vpnbot/update where applicable. Review potentially misclassified services with the CLI restore_disabledn.php dry run before making any correction.
- Use PHP 8.5.12 or later in the 8.5 series with the required extensions and matching CLI. Check the existing dispatcher rather than installing a second cron.

## Changes

Smart renewal, product bulk editing, precise panel matching, discount reservations and optional session expiry are included. Session expiry is off by default. A missing panel during renewal is handled without touching the service, and the webhook respects PHP's configured memory ceiling.

The fork retains renewal validation, Mini App and web panel subdirectory support, restricted PHP cron handling, diagnostic panel scan failures, and payment history protection. Scheduled deletion of abandoned orders remains disabled. Monitor abandoned discount reservations until expiry handling is separated from deletion.

See [fork integration notes](docs/fork.md) for validation and upstream merge guidance.
