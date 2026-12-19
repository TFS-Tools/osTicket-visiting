# Changelog

## 1.0.6

### Fixed
- A new install with no saved settings no longer starts disabled. A missing
  setting now uses its default (on).
- A setting that an admin switched off (stored as an empty value) now stays
  off. Before, "Show Your Own Bubble" and "Agents Only" turned back on.
- `heartbeat.php` and `leave.php` no longer cause a "cannot redeclare
  function" error if osTicket already defines the login functions.
- Each heartbeat no longer runs two `CREATE TABLE` statements. The plugin now
  checks with `SHOW TABLES` first.

### Changed
- New tables use the `utf8mb4` character set, so names with emoji can be
  saved. Existing tables stay as they are.

## 1.0.5 and earlier
- First versions. No changelog was kept.
