# Mirza Pro 0.9.7

This release validates Marzban token, TLS and response data, retries eligible reads at most once and never repeats ambiguous panel writes. Missing panels and incomplete link or node responses are handled without reporting success. Verify trusted HTTPS certificates and working panel credentials before updating.

Transfers require a fresh single-use quote. The bot checks destination creation before switching the invoice or removing the old account. Interrupted or uncertain moves retain a review record in service_other. Check location_transfer and change_location pending markers before manual intervention. Same-endpoint moves and unsupported manual or stock-mutating drivers are refused. Reselect the destination for any old transfer buttons.

This release depends on the header-authenticated webhook setup introduced in Mirza Pro 0.9.6. No new schema migration is required from 0.9.6.

Use the hosting ZIP and verify its SHA-256 file. Preserve config.php, runtime storage, queues and language overrides. Exclude install/ from running sites. Keep the existing CLI dispatcher. Back up files and MySQL and test recovery before switching. Upgrades from earlier than Mirza Pro 0.9.5 also require the 0.9.5 database migration.
