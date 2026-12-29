# Mirza Pro 0.9.8.2

Maintenance update for the 0.9.8.1 release line.

- Returning through an invitation link opens the normal menu without a misleading referral warning. An eligible, visible duration picker remains usable. Existing referral and purchase records stay intact.
- Record new referrals, their counters and membership reports atomically. Claim enabled membership gifts and credit both wallets together. Skip inconsistent legacy attributions. Display current referral counts on the bot, user detail screen and Mini App.
- Give users a clear message when no trial is available and offer a purchase path when enabled. Filter unavailable durations, distinguish similarly named periods and support custom day counts.
- Fix empty service and renewal menus, pagination across eligible invoices and stale renewal actions. Load only the fields needed for one page and one extra row.

## Upgrade from 0.9.8.1

Back up and verify the database and application first. Verify the hosting ZIP checksum and stage it privately. Keep the existing config.php, database connection, language overrides, queues, locks, caches and CLI dispatcher. Exclude install/ from the live tree. Pause only the bot, wait for its current work to finish, swap the staged code, and verify webhook, purchase menus and scheduled tasks. No schema migration, historical credits or reassignment of existing referrals are included. Keep the previous application available for rollback and preserve any new transactions.

Earlier deployments must complete the 0.9.8.1 database upgrade before installing this update.
