# Mirza Pro 0.9.6

Webhook authentication now requires the Telegram secret header. URLs with a secret query alone no longer work. Coordinate registration and code activation during a short maintenance window. Use the clean index.php URL with secret_token matching the stored setting. Rotate any webhook secret previously written to logs. Use the registration code in table.php from a trusted deployment environment if needed. Refresh existing reseller code from vpnbot/update and run php table.php --register-agent-webhooks before resuming those bots.

Panel actions validate the session and CSRF token. The Mini App verifies signed login freshness and stores a digest of a six-hour session token. Admin and Mini App users may need to sign in again. Sensitive payloads are omitted from change, API and browser logs. Bot error and change logs rotate at 5 MiB, retaining four prior segments inside storage. No database schema change from 0.9.5.

Use the hosting ZIP and verify its SHA-256 file. Preserve config.php, runtime storage, queues and language overrides. Exclude install/ from running sites. Keep the existing CLI dispatcher. Back up files and MySQL and test recovery before switching. Upgrades from earlier than Mirza Pro 0.9.5 also require the 0.9.5 database migration.
