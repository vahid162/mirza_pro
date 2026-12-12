# Mirza Pro 0.9.9

- Filter missing, inactive and ambiguous panels before allocating at most 30 notification checks. Rotate between eligible panels. Record retry times separately from successful reads, with bounded backoff.
- Require confirmed panel reads before changing invoice states. Keep uncertain mutations visible for review and preserve invoice history.
- Leave reservations intact during unvalidated discount previews and reject expired contexts.
- Record job duration, last success, last failure and two weeks of daily counts in the existing private dispatcher status. No schema change, new cron line or data deletion.

Use the hosting ZIP and verify its SHA-256 file. Preserve config.php, runtime storage, queues and language overrides. Exclude install/ from running sites. Keep the existing CLI dispatcher. Back up files and MySQL and test recovery before switching. Upgrades from earlier than Mirza Pro 0.9.5 also require the 0.9.5 database migration.
