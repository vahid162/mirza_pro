# Mirza Pro 0.9.8.1

Maintenance release for deployments on the 0.9.8 branch.

- Settle each eligible new purchase and its referral credit in the same SQL transaction, with a unique invoice ledger. Applies to bot wallet, linked payments and Mini App purchases. No historic commission backfill.
- Recheck account identity, service ownership and current limits before automated removal. Hold uncertain deletions for operator review. Only send a success notice after verified removal.
- Verify scheduled backup writes and the Telegram document receipt. A failed transfer leaves one private pending snapshot for investigation and reports a cron error.
- Include the earlier wallet payment, receipt, Stars retry and interrupted order recovery corrections.

## Upgrade from 0.9.8

Back up and verify the current database and bot files first. Stage the hosting ZIP privately. Verify its SHA-256 checksum. Retain the configured config.php, language overrides, caches, locks and pending queues. Keep the existing PDO host, explicit TCP port if configured, database name and credentials. Exclude install/ from live upgrades. Keep the existing CLI dispatcher.

Pause requests to this bot and drain running jobs. With the preserved config.php in the staged application, run the following once using the application PHP CLI. This creates only the empty referral_commissions table. The --print-sql option prints the same statement for a database operator. If the table already exists, review its schema before proceeding.

```sh
php db/upgrade-0.9.8.1.php --apply
```

Activate the staged files, verify the web and CLI connect to the intended database, then check webhook health, cron, wallets and pending orders. For code rollback, keep the current database and its ledger. Never overwrite new activity from an older dump. Reconcile any orders in review against panel and payment evidence before acting.

The scheduled backup uses a private directory under the PHP CLI temporary directory. Inspect last-sent.json for the most recent verified delivery. Investigate pending.sql privately. Temporary storage can be cleared on reboot. Retain independent backups.
