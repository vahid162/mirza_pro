# Mirza Pro 0.9.8

- Claim each verified payment once, binding the provider, amount, owner and pending order. Keep uncertain results in review for reconciliation. Never retry a panel write on timeout.
- Store the Stars quote at creation. Unpaid Stars links created before this change need a fresh checkout. Validate receipt ownership and prevent duplicate decisions.
- Reserve a discount with its order and release it exactly once on a confirmed failure. Protect wallet renewals, gifts and add-ons from duplicate debits. Preserve transaction history during maintenance.
- Review processing, fulfilling and review states against gateway and panel records before manual settlement. No database migration or new cron entry.

Use the hosting ZIP and verify its SHA-256 file. Preserve config.php, runtime storage, queues and language overrides. Exclude install/ from running sites. Keep the existing CLI dispatcher. Back up files and MySQL and test recovery before switching. Upgrades from earlier than Mirza Pro 0.9.5 also require the 0.9.5 database migration.
