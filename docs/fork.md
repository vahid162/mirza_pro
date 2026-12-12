# Maintaining Mirza Pro

Mirza Pro 0.9.5 brings upstream commit e4b7f8f9c6f9c5ac89dbb4f791a8825429c714b7 into the custom fork. Compare against the actual upstream ancestor, since earlier tags in the two repositories do not represent the same code.

## Before merging an upstream tag

1. Branch from the deployed fork revision, verify the upstream tag, inspect its release notes, and review schema and payment changes before merging.
2. Keep the subdirectory-aware Mini App, web panel assets, restricted PHP scheduler and its single existing CLI dispatcher. Keep renewal ownership checks, safe byte formatting, and preservation of payment-linked drafts. Review changes in both reseller templates separately.
3. Scheduled invoice deletion is intentionally disabled. Never silently enable it as a side effect of pulling an upstream job list.
4. Run the offline suite with php tests/run.php. Syntax-check the PHP files and browser modules. Use a disposable MySQL copy with isolated database privileges, dummy credentials and outbound requests blocked for database tests.
5. Check every original business row, wallet balance, payment relation, setting and default against a fresh snapshot. Validate migrations twice and rehearse a reverse switch. Avoid live charges, sends and service changes in smoke tests.
6. Publish from the versioned source and verify the signed-in operator's release artifact against its SHA-256 digest. Reject unexpected paths, runtime files, credentials and modified templates.
7. Save a fresh backup and confirm a restore before switching. Drain requests, hold both scheduler locks, preserve runtime state and configuration, and check the new version locally before opening. Monitor actual webhook status and natural cron cycles.

## Recovery

Revert application code with its compatible database. Keep new runtime files and accepted writes. Check the webhook, secret and bot-specific route as one unit. Never overwrite post-cutover payments with an older snapshot. A database restore requires an explicit reconciliation of any writes since the backup.
