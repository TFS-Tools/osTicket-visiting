# Visiting Presence (osTicket plugin)

This plugin shows who has a ticket or task open. It shows round avatar
bubbles at the right edge of the page.

Version: 1.0.6. Needs osTicket 1.18 and MySQL or MariaDB.

## Install
1. Copy this folder to `include/plugins/osticket-visiting/`.
2. In the admin panel, go to Manage > Plugins. Install and enable the plugin.
   Enabling creates the tables `visiting_presence` and `visiting_tab`.
3. Open the plugin settings and check the options.

Uninstalling the plugin deletes both tables.

## Settings
| Setting | Default | Meaning |
|---|---|---|
| Enable Visiting Presence | on | Switch the plugin on or off. |
| Heartbeat Interval | 5 | Seconds between updates. Allowed: 3 to 30. |
| Show Your Own Bubble | on | Show your own avatar in the stack. |
| Show Bubbles to Agents Only | on | Hide the bubbles from end users. |

## How it works
- Each open tab sends a heartbeat to the server at the set interval.
- The server saves the viewer and returns the other current viewers.
- A viewer disappears when the tab closes (leave request) or after a time-out
  of at least 90 seconds.
- A "fence" number stops a late heartbeat from adding back a tab that left.

## Files
| File | Purpose |
|---|---|
| `plugin.php` | Plugin data (ID, version). |
| `config.php` | Admin settings. |
| `class.VisitingPlugin.php` | Main class. Adds CSS and JavaScript to pages and catches the AJAX calls. |
| `class.VisitingPresence.php` | Database tables, actor lookup, access checks. |
| `ajax.visiting.php` | AJAX controller for heartbeat and leave. |
| `heartbeat.php`, `leave.php` | Backup endpoints that load osTicket directly. |
| `assets/visiting.js`, `assets/visiting.css` | Browser code and style. |
| `.htaccess`, `web.config` | Let the backup endpoints work on Apache and IIS. |

## Endpoints
The browser tries these URLs in order:
1. `ajax.php?__visiting=heartbeat` (or `leave`)
2. `ajax.php/visiting/heartbeat` (or `leave`)
3. `heartbeat.php` (or `leave.php`) in the plugin folder

## Known limits
- The plugin folder must be named `osticket-visiting` for the backup URL to
  work if osTicket cannot find the path itself.
- `leave` changes data with a GET request. It uses the secret tab ID, not a
  login.

See `CHANGELOG.md` for the version history.
