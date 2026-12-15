# RENCILLE All-in-One Inventory Management System

Inventory system for **RENCILLE COMPUTER AND CELLPHONE REPAIR**: cellphone parts, computer parts, CCTV and Piso WiFi items
with stock, prices, phone-model compatibility, alerts, reports and backups. It runs on the shop's own Windows computer with
XAMPP, works without the internet, and answers only to that computer.

**Status:** Phases 2 to 9 are approved. Phase 10 (final testing, security review and deployment package) waits for the
owner's review.

| Document | For |
|---|---|
| [docs/INSTALLATION.md](docs/INSTALLATION.md) | installing it, checking it, moving it to another computer, updating it |
| [docs/USER-GUIDE.md](docs/USER-GUIDE.md) | daily use in plain language |
| [docs/PLAN.md](docs/PLAN.md) | the approved system plan |
| [docs/DATABASE.md](docs/DATABASE.md) | the approved database design |
| [docs/TESTING.md](docs/TESTING.md) | what was tested, how, and with which results |

## In short

- **Requirements:** Windows, XAMPP in `C:\xampp` with PHP 8 and **MariaDB 10.11** (the only tested server; setup refuses any
  other, and MySQL 8 has not been verified).
- **Install:** copy this folder to `C:\xampp\htdocs\rencille`, start MySQL and Apache, double-click `tools\setup.bat`, open
  http://localhost/rencille and create the administrator. `docs/INSTALLATION.md` has every step and what each message means.
- **Accounts:** one administrator (full control) and any number of staff accounts, each with only the permissions the
  administrator gives it (Staff Accounts page; every permission is checked on the server). See `docs/USER-GUIDE.md`.
- **Built with:** PHP (PDO, no framework), MariaDB, Bootstrap 5.3.9 and Bootstrap Icons 1.13.2 (stored in `assets\`).
- **Private:** `app\config.php` (made by setup, with two random passwords), the backups, item pictures, expense receipts, logs and
  sessions stay on the computer they were made on. They are not in this repository or in the deployment package.

## Folders

| Folder | Contents | Reachable from the browser |
|---|---|---|
| `app\` | configuration and program code | no |
| `database\` | `schema.sql`, `seed.sql`, `migrations\` | no |
| `tools\` | `setup.bat`, `install-db.php`, `reset-password.bat`, `backup.bat` | no |
| `storage\` | backups, item pictures, expense receipts, logs, sessions (made on this computer) | no |
| `tests\` | automated tests (developers only) | no |
| `docs\` | installation, user guide, plan, database design, test record, screenshots | no |
| `assets\` | stylesheets, scripts, icons, logo (Bootstrap 5.3.9 and Bootstrap Icons 1.13.2 stored here, no internet needed) | yes |
| `expenses\` | business expenses and cash outflow (owner's withdrawals kept apart); receipts sent only to logins allowed to see expenses | yes, with login |
| `staff\` | staff accounts and their permissions (administrator; staff with Manage Staff Accounts: add accounts, details and passwords only) | yes, with login |
| `catalog\` | the retail page for customers: pictures, descriptions, availability and retail prices, never capital prices or profit; in staff mode (administrator, or staff with the Retail Page permissions) also stock on hand and Stock Out (`catalog\stock-out.php` needs the login and its permissions) | yes, without login (Stock Out: with login) |

The whole system is reachable only from this computer (`Require local`).

## For developers: tests

With MariaDB running, from Git Bash:

```
bash tests/run-phase2.sh     # Phase 2: database, installer, restore design, web server rules
bash tests/run-phase3.sh     # Phase 3: login, dashboard, settings (needs Google Chrome or Microsoft Edge)
bash tests/run-phase4.sh     # Phase 4: items and categories (needs Google Chrome or Microsoft Edge)
bash tests/run-phase5.sh     # Phase 5: phone models and compatible parts (needs Google Chrome or Microsoft Edge)
bash tests/run-phase6.sh     # Phase 6: prices, price history and totals (needs Google Chrome or Microsoft Edge)
bash tests/run-phase7.sh     # Phase 7: stock in, stock out, adjust, movement history, alerts (needs Google Chrome or Microsoft Edge)
bash tests/run-phase8.sh     # Phase 8: search and reports (needs Google Chrome or Microsoft Edge)
bash tests/run-phase9.sh     # Phase 9: backup and restore (needs Google Chrome or Microsoft Edge)
bash tests/run-phase10.sh    # Phase 10: security review, every page in Chrome and Edge, the deployment ZIP
```

Run them one at a time, never two at once. The Phase 3 to 10 gates run the pages on a temporary Apache on 127.0.0.1:8099 in test mode (its own test database,
sessions and log in a temporary folder) and in a headless browser; screenshots go to
`tests/results/runs/<run>/screenshots/`. XAMPP's Apache on port 80 and its logs are not touched.

`php tests/make-deployment.php <new file.zip>` builds the deployment ZIP for the shop's computer.

How the tests protect everything else on the server:

- **Only what a run created is ever removed.** Each run keeps a registry (`tests/results/runs/<run>/registry.json`),
  signed with the run's own key (`registry.key`, next to it). Before a test creates a database, account, file or
  folder, it claims the name there. When it creates the resource, it records the resource's identity: an NTFS file
  ID, a hash of an account's password hash, or a hash of a test role's random marker, never a time. Cleanup
  removes a resource only if its identity still matches a record. A name that merely looks like a test name
  (`rencille_test…`) is never deleted, and neither is a resource that existed before. If an identity cannot be
  read reliably (not a local NTFS drive, a link or junction, an account without a password, a role without its
  marker), nothing is removed.
- **Test scripts create and remove only through the registry:** `php tests/test-run.php create-dir`, `create-file`,
  `create-database`, `create-account`, `create-role` and `install`, then `release` or `tests/cleanup.php`.
- **Name collisions stop the run.** If something with one of the test names already exists and this run did not
  create it, the run stops before any test starts. Nothing is registered and nothing is deleted. Rename or remove
  that thing yourself first.
- **Nothing else may change.** The gate takes a snapshot of every other database and every account before the
  run and compares it afterwards. One more database is guarded by name (`unrelated_guard_fixture`, a neutral
  name no project uses; `RENCILLE_GUARD_DB=<name>` guards another one): if it exists, it must be unchanged; if it does
  not exist (as now), it must still not exist. The tests never create it.
- **No fixed passwords.** Every suite makes the passwords of its test administrator at random (`test_password()` in
  `tests/lib.php`) and keeps them in memory only.

The script's exit status is 0 only if every suite passed, nothing the run created is left, and nothing else
changed. If a run was interrupted, remove what it created with
`php tests/cleanup.php --registry=tests/results/runs/<run>/registry.json` (its `registry.key` must still be next to it).
`bash tests/gate-selftest.sh` proves the gate's own pass/fail decisions.
