# RENCILLE IMS — Test record

## Phase 10: final testing, security review and deployment package (2026-12-14)

**Environment:**
- Same PC, versions and safety rules as Phase 9: MariaDB 10.11.16 on 127.0.0.1 (started by me for the tests), PHP 8.5.12, Google Chrome and Microsoft Edge (both headless, with their own temporary profiles), temporary XAMPP Apaches on 127.0.0.1:8099 and :8098. The owner's Apache (port 80) was not running and was not used.
- `setup.bat` was **not** run for the real system; there is no `app/config.php`; the real `rencille` database was not created; no other database, account or privilege was changed (every gate compares the whole server before and after). The deployment ZIP's `setup.bat` ran only in unpacked copies whose template named a test database.

**How to run:** with MariaDB running, from Git Bash: `bash tests/run-phase10.sh` (about 7 minutes). Exit status 0 means the gate passed. `RENCILLE_DEPLOY_ZIP=<file>` tests that ZIP instead of building one. `PHASE10_SUITES="SEC"` (or `SWEEP`, `DEP`) runs one suite as a development run (exit 2, never a gate result).

### Final gate run: PASS (`tests/results/phase10-gate.out`, run `20261214-121154-7a36e0`)

| Suite | What | Result |
|---|---|---|
| SEC | The security review as tests, over **every** page; Check data; page times with large data | **42 / 42** |
| SWEEP | Every page in Chrome (360, 768, 1280, 1920 px) and Edge (360, 1280 px), dark and light, 796 page views, with the Phase 3 K checks; the keyboard alone | **816 / 816** |
| DEP | The final deployment ZIP (SHA-256 `e78a294b12902b5c…`): unpacked, its own `setup.bat`, normal mode, a day's work, backup, restore on a second unpacked copy, forgotten password, update, lost `config.php` | **39 / 39** |
| Gate | Resources left after cleanup: 0. Other databases, accounts and privilege tables unchanged; `app/config.php` absent before and after; `storage/sessions`, `storage/backups` and the app log untouched | **PASS** |

### Security review

| Area | What was checked | Result |
|---|---|---|
| Authentication | Every page without a login, read and sent to (SEC2): login page, 401 or "already set up", nothing of the shop shown. Every page file asks for the login itself (SEC1). Passwords: `password_hash`/`password_verify` with a dummy hash for unknown names; lock after 5 wrong attempts; First-time setup closes itself (also in the ZIP, DEP3) | No finding |
| Sessions | An ID chosen by someone else is replaced; a new ID at login; the old one is worthless; logout ends it on the server, also for a copy of the cookie; `HttpOnly`, `SameSite=Strict`, limited to `/rencille/` (SEC9) | No finding |
| CSRF | Every page × no token, wrong token, token as a list, foreign `Origin`, cross-site request (SEC3): all 403, nothing changed. Logout only by its form | No finding |
| XSS | A text that would become an element or attribute, stored in every text column, shown by every page (SEC5), sent in every address parameter (SEC6) and every form field (SEC7): always plain text. No script builds HTML from text. Content policy `'self'` only, on every answer | No finding |
| SQL injection | 13,248 requests with 9 hostile values in 31 parameters of every page, and 1,431 sent forms (SEC6, SEC7): no server error, no database message, no delay from `SLEEP(3)`. Every place where the code builds SQL was read: fixed text and placeholders only | No finding |
| File access | 40 private addresses and other spellings (`%2e`, `::$DATA`, 8.3 names, capitals, trailing dots): refused. No folder listings. Backup pages open only files with a backup name (SEC8) | **1 finding, fixed:** files inside a hidden folder such as `.git/` were not covered by the rule for hidden files |
| Restore uploads | 7 files that are not backups: refused, nothing kept (SEC10); 25 kinds of bad backups in Phase 9 (F, G) | No finding |
| Headers | `Content-Security-Policy`, `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `Cross-Origin-Opener-Policy`, `Cache-Control: no-store` on 73 answers, also errors and redirects (SEC4) | No finding |
| Code | No `eval`, commands, `unserialize`, weak random numbers; no outside address in any page, script or style (SEC1) | No finding |
| Robustness | All of the above without a PHP message in the log | **1 small finding, fixed:** Settings wrote a PHP warning when it received a list instead of a word |

### Checklist of PLAN.md Section 13 on fresh installations

Every suite of every gate starts with a fresh installation by the real installer, on a test database.

| Part | Suites | Result in the final gates |
|---|---|---|
| A Login, security | U, W, K (Phase 3); SEC; DEP | PASS |
| B Categories, C Items | I, V, B (Phase 4) | PASS |
| D Compatibility | P, Q, X (Phase 5) | PASS |
| E Prices | L, H, Y (Phase 6) | PASS |
| F Stock, G Alerts and history | S, J, Z (Phase 7) | PASS |
| H Search, I Reports | M, N, O (Phase 8) | PASS |
| J Backup and restore | F, G, T (Phase 9); DEP6 | PASS |
| K Interface | K, B, X, Y, Z, O, T; SWEEP (every page) | PASS |

### Definition of Done (PLAN.md Section 15)

| Point | State |
|---|---|
| 1 All 18 modules | Done, phases 2 to 10 |
| 2 Section 13 on a fresh install | Done, table above |
| 3 Quantities, prices, codes, triggers agree | Done: also after 1,431 hostile forms (SEC7), with 100,000 movements (SEC12), and in both copies of the ZIP (DEP); the owner can check it at any time (Check data) |
| 4 Security review without open findings | Done: 2 findings, both fixed |
| 5 Offline, all widths, both themes, no console errors | Done: SWEEP; nothing is loaded from outside |
| 6 `setup.bat` on a clean XAMPP PC; a backup restores on another | Done with two unpacked copies on this PC (DEP2, DEP6). A second real computer was not available |
| 7 User guide | Done: `docs/USER-GUIDE.md` |
| 8 Shop PC, administrator, first real backup | **Open: the owner's steps**, `docs/INSTALLATION.md` |

### Page times (SEC12, under 1 second)

10,011 items, 100,023 movements, 50,013 price rows, 2,085 phone models and 40,061 links, through the temporary web server, median of 3. 57 addresses; the slowest:

| Page | Time |
|---|---|
| `/reports/prices.php?from=&to=&category=1&source=stock_in` | 783 ms |
| `/reports/movements.php?from=&to=&category=1&type=stock_out` | 758 ms |
| `/reports/compatibility.php` | 716 ms |
| `/reports/compatibility.php?show=without` | 557 ms |
| `/stock/movements.php?q=PF-00077` | 488 ms |
| `/reports/parts-profit.php` | 484 ms |
| `/stock/movements.php?category=1&type=stock_out` | 470 ms |
| `/prices/history.php?category=1&source=stock_in` | 446 ms |
| `/index.php` | 222 ms |
| `/items/index.php` | 62 ms |
| `/stock/movements.php` | 71 ms |
| `/settings/check.php` | 429 ms |

### Found and fixed in Phase 10

**In the application:**
1. **Hidden folders** (`.htaccess`): `.git/config` and the like would have been served if such a folder had ever been put into the web folder. None was there. They are now refused, also as `%2egit`.
2. **Slow searches with a full database:** Movement History with a search word or category that matches many items, together with a type or reason, took up to 12 s, a category with a type 2.5 s, and Price History with a search word and a source 6 s (100,000 movements, 50,000 price rows). The earlier page tests used searches that match few items. The database went through the items one by one and jumped around in the large table, which XAMPP's small cache (16 MB) does not hold. The queries now name the order (`STRAIGHT_JOIN`): first the movements or prices, then their items. Same rows in the same order (compared for 11 filters of the movements; the suites of Phases 6 and 8 check both lists), and no page is over 1 second.
3. **Keyboard focus** was invisible on the theme switch, the user menu and the small note and remove buttons.
4. **Settings:** the PHP warning in the table above. The page itself answered correctly.
5. **Movement History at 1280 px:** with the longest texts and the largest amounts the forms accept, the table was 3 px too wide for its card, but only with some dates and times, above all those from 10:00 to 12:59, which are one digit longer. Suite Z had always run earlier in the day. The first run of the final gates, after noon, found it. Measured on a test database: 967 px with "9:52 AM", 973 px with "12:08 PM", 977 px with the widest date of the year; 970 px are available. The item column may now be 1 rem narrower from 1200 px on (`app.css`), so the widest date needs 961 px. Other rows move by 1 to 3 px.

**In the documents:** the README said that the two database accounts must be deleted if `config.php` is lost. That is not necessary: setup gives them new passwords (DEP8). `docs/INSTALLATION.md` says so.

**In the new tests** (none was an application fault): wrong form and parameter names, log lines of deliberately refused forms, the 4 parts of a date field, a wrong name for the phone menu, and table statistics missing right after pouring in test data directly. After a real restore of that size the same searches were fast at once (measured: item search 0.1 to 0.2 s, 3 to 60 s after the restore).

**A stopped development run** of DEP left two test accounts whose passwords setup had changed, so the run's registry no longer recognized them and refused to delete anything. The random passwords in that run's own copy opened both accounts, which proved that the run had made them. I removed exactly these two, and the registry removed the rest. The server was compared with the snapshot from before: unchanged.

`tests/results/phase10-found-during-development.out` lists the runs.

### Regression: the Phase 9 to 2 gates
Run once on the final code, one after another, after the Phase 10 gate. The fingerprint of all code files was the same before and after the nine gates (`dc978e153acbe0a3…`).

**First attempt:** Phases 10, 9 and 8 passed, then suite Z of Phase 7 found number 5 above (199 of 200) and the run stopped, as designed (`tests/results/phase10-attempt1-*.out`). After the fix the deployment ZIP was built again and **all nine gates were run again from the start**. The results here are from that run.

**Three test files of earlier phases were changed** (no check was removed or made easier): `tests/web-lib.php` (reads the forms of a page), `tests/browser-lib.php` (keyboard, choice of browser) and `tests/phase7-browser.php` (the check of number 5 now always uses the widest date, so the hour of the run does not matter).

- **Phase 9 gate:** **PASS** (`tests/results/phase9-regression-after-phase10.out`, run `20261214-121824-cee5c0`): F 92, G 61, T 58.
- **Phase 8 gate:** **PASS** (`tests/results/phase8-regression-after-phase10.out`, run `20261214-122043-665907`): M 67, N 75, O 198.
- **Phase 7 gate:** **PASS** (`tests/results/phase7-regression-after-phase10.out`, run `20261214-122145-ea75d5`): S 173, J 238, Z 200.
- **Phase 6 gate:** **PASS** (`tests/results/phase6-regression-after-phase10.out`, run `20261214-122303-d699bc`): L 142, H 107, Y 112.
- **Phase 5 gate:** **PASS** (`tests/results/phase5-regression-after-phase10.out`, run `20261214-122357-96a9ed`): P 160, Q 194, X 224.
- **Phase 4 gate:** **PASS** (`tests/results/phase4-regression-after-phase10.out`, run `20261214-122532-520ffb`): I 197, V 139, B 191.
- **Phase 3 gate:** **PASS** (`tests/results/phase3-regression-after-phase10.out`, run `20261214-122630-0ff725`): U 97, W 160, K 84.
- **Phase 2 gate:** **PASS** (`tests/results/gate-phase2-regression-after-phase10.out`, run `20261214-122719-1aa9a4`): R 158, A 171, B 115, C 113, D 38 (33 of 33 mutations caught), E 28.

### Repository cleanup before GitHub (2026-12-14)

Asked for by the owner after checking the Phase 10 packages. **No application file was changed:** the deployment ZIP built from the cleaned project is byte for byte the one delivered (SHA-256 `e78a294b12902b5c…`).

- **No fixed passwords in the tests.** `test_password()` in `tests/lib.php` makes each password of a test administrator at random (`random_bytes`) when a suite first needs it. It stays in that suite's memory and is never written to a file. Passwords that must be refused for their length are plain repeated letters or digits.
- **The guard by name** now uses a neutral name, `unrelated_guard_fixture`, in all nine gates, the gate self-test and the design gate. Its rules are the same: present must be unchanged, absent must stay absent. The comparison of the **whole server** (every other database, every account, the privilege tables) was not changed, so every real database is still protected, whatever its name.
- **Documents:** references to an unrelated project removed; the outdated status lines of `docs/DATABASE.md` and `docs/PHASE5_CORRECTIONS.md` corrected.
- **Found by the repeated tests:** PHP keeps `config.php` in memory and looks for a changed file at most every 2 seconds. The check of a lost `config.php` (DEP8) sometimes logged in sooner and met the old database password. It now waits 3 seconds. For the shop this means at most 2 seconds of "database not reachable" right after that repair.

| Test | Result |
|---|---|
| Design gate with the new guard name (`docs/design-tests/run-db-tests.sh`) | **PASS:** 115 and 113 checks, 6 of 6 deliberate faults caught |
| Its negative tests (`gate-negative.sh`): guard database created, changed or dropped, leftovers, name collisions | **18 of 18** |
| Self-test of the gate (`tests/gate-selftest.sh`): the same cases, an unrelated database changed, a complete real run with decoys | **19 of 19** |

All nine gates were run again on the cleaned code, one after another (fingerprint `902336ea5bd139b4…` before and after). The Phase 2 gate is the complete real run inside the self-test; no code file changed between it and the others, so it was not run twice:

| Gate | Run | Result |
|---|---|---|
| Phase 10 | `20261214-150411-3fc619` | **PASS:** SEC 42, SWEEP 816, DEP 39 |
| Phase 9 | `20261214-151229-c53af0` | **PASS:** F 92, G 61, T 58 |
| Phase 8 | `20261214-151449-ed3a10` | **PASS:** M 67, N 75, O 198 |
| Phase 7 | `20261214-151553-45c445` | **PASS:** S 173, J 238, Z 200 |
| Phase 6 | `20261214-151724-19c349` | **PASS:** L 142, H 107, Y 112 |
| Phase 5 | `20261214-151819-5cf537` | **PASS:** P 160, Q 194, X 224 |
| Phase 4 | `20261214-151956-8dcaf5` | **PASS:** I 197, V 139, B 191 |
| Phase 3 | `20261214-152057-a52b8e` | **PASS:** U 97, W 160, K 84 |
| Phase 2 | `20261214-145055-5fe68b` | **PASS:** R 158, A 171, B 115, C 113, D 38 (33 of 33 mutations caught), E 28 |

### Accepted limits
- Anybody who can use the shop's computer can open XAMPP's phpMyAdmin, because XAMPP's `root` account has no password. RENCILLE does not change XAMPP. `docs/INSTALLATION.md` advises a Windows password.
- The connection is plain `http` on this computer only. No other device can connect, so there is nothing on a network to read.
- A backup file is not encrypted: it must be kept private. The user guide says so.
- An item name of 150 letters **without any space** makes the dashboard's two lists of recent changes scroll sideways inside their own box. Names with spaces wrap, and the page itself never scrolls sideways. Left as approved.

### Not tested in Phase 10
- **The real installation, a second physical computer, and another device trying to connect** (`Require local`): these need the shop and are in the owner's checklist.
- **Firefox and Safari, real phones, screen readers, a real printer.**

---

## Phase 9: backup and restore (2026-12-14)

**Environment:**
- Same PC, versions and safety rules as Phase 8: MariaDB 10.11.16 on 127.0.0.1 (started by me for the tests), PHP 8.5.12, Google Chrome (headless), a temporary XAMPP Apache on 127.0.0.1:8099 in test mode. The owner's Apache (port 80) was not running and was not used.
- `setup.bat` was **not** run for the real system; there is no `app/config.php`; the real `rencille` database was not created; no other database, account or privilege was changed (every gate compares the whole server before and after).
- **Every restore ran on test databases** (`rencille_test`, `rencille_test_x`), with backup files in the run's own temporary folder. `storage/backups` of the project was never written to (the gate compares it). **No database change.**

**How to run:** with MariaDB running, from Git Bash: `bash tests/run-phase9.sh`. Exit status 0 means the gate passed. Output goes to `tests/results/runs/<run>/`: `F.out`, `G.out`, `T.out` and `screenshots/`. `PHASE9_SUITES="F"` (or `G`, `T`) runs one suite as a development run (exit 2, "DEV RUN", never a gate result).

### Final gate run: PASS (`tests/results/phase9-gate.out`, run `20261214-094901-a6a243`)

| Suite | What | Result |
|---|---|---|
| F | The real `BackupService` on two test databases: the file, identical restores, 25 kinds of bad files, 10 failures at every stage, a lost database connection, 7 processes **really killed by Windows** half-way, item codes over several restores, rights and triggers after every restore, the lock, a backup while the shop is working, older versions, `tools\backup.bat`, large data | **92 / 92** |
| G | Every page through the temporary web server, like a browser **with JavaScript off**: login and form token, create, download, reminder, upload, the word RESTORE, a complete restore with logout, a failed and an interrupted restore, delete, history, refused paths, page times with large data, no PHP errors | **61 / 61** |
| T | The pages in headless Chrome at 360, 768, 1280 and 1920 px, dark and light, with the Phase 3 K checks (no sideways scroll, no browser errors, contrast WCAG AA, labels and names, one `h1`); a backup, its download, the file chooser and a complete restore by clicking and typing | **58 / 58** |
| Gate | Resources left after cleanup: 0. Other databases, accounts and privilege tables unchanged; `app/config.php` absent before and after; `storage/sessions`, `storage/backups` and the app log untouched | **PASS** |

### Checklist J (PLAN.md Section 13)

| ID | Where | Result |
|---|---|---|
| J1 Create | F, G3, T2 | File with header, date and checksum in the backup folder; the download is the same file byte for byte; the last backup date is updated, also inside the backup. No triggers, rights or database passwords in it. Three quick clicks make one backup |
| J2 Change, restore | F, G5, T5 | Every table (structure, counters, rows), trigger, account and right identical to the moment of the backup. Restoring the safety backup brings the changed data back exactly. **On a second database: all 13 tables identical** ("done when" of PLAN.md Phase 9) |
| J3 Bad files | F, G6 | 25 kinds refused by the page, the upload and the restore alike, before anything is touched: not a backup, cut short, edited, newer version, and files with a **recomputed checksum** holding `CREATE DATABASE`, `USE`, `DROP TRIGGER`, `GRANT`, other tables, comments MariaDB would run, a second statement or a query on a data line, a changed or missing table |
| J4 Failures half-way | F, G7, G8 | A bad row, doubled rows, a row pointing to nothing, and failures at the first table, with all tables dropped, in the data, before the triggers, while merging codes and at the very end: the data from before is back exactly. The same after a lost connection and after killed processes, through the next page opened |
| J5 Without RESTORE | F, G4, T4 | Nothing, small letters, other words: refused at the field, nothing changed |
| J6 Reminder | G2, G3, G ("J6"), T1 | Banner before the first backup and after N days, with a link; gone after a backup; follows the setting |
| J7 Item codes | F, G5 | Oldest, newer, oldest backup again: every code ever used stays reserved, also deleted ones, in any case, with its first item's name; automatic numbering skips them |
| J8 Rights | F | After every restore, good or failed: 4 triggers owned by the maintenance account; the daily account's rights exactly as designed and tried out; accounts and passwords unchanged |

**Prototype scenarios (DATABASE.md Section 11.2):** all run again on the real service. One is now stopped earlier: a second statement on a data line is refused by the check of the file instead of failing in the database.

### Large data

10,000 items and 100,000 movements:
- a backup through the page takes 1.0 s (a file of 18.6 MB), a restore with its checks and safety backup 6.2 s.
- **Memory:** at most 12 MB for a backup or a restore of this size; files are read and written line by line.
- **One consistent moment:** while a backup was being written, another process kept booking stock (319 movements before the file was finished). None of them is in the file, and in the restored copy every quantity equals the sum of its movements.

| Page | Time |
|---|---|
| Backup & Restore | 54 ms |
| Confirm a restore (reads and checks the whole file) | 193 ms |
| Confirm deleting a backup | 39 ms |
| Dashboard | 177 ms |

### Found and fixed during Phase 9

**In the application** (found by reading the new code again before the final gates; 1 and 4 now have a test in F and G, 3 was checked once by hand after the gates, 2 has no test):
1. If the computer stopped half-way through a restore **and** the system files were updated before the next page was opened, the safety backup would have been put back without the update and then rejected. It is now updated as well.
2. If a virus scanner held the note about a running restore for a moment, it could have stayed after a good restore, and the next page would have undone that restore. Removing it is now tried for 3 seconds.
3. `tools\reset-password.bat` could have set a password in the middle of a restore, or failed after a power cut. During a restore it now refuses; after a crash it first puts the data back, like every page (run `20261214-101115-983a19`, `reset-tool.out`: both as expected).
4. "change" next to the reminder days opened the wrong Settings tab.

**In the new tests** (none was an application fault): wrong names of an array key and a method, a comparison made after the test itself had moved the counters, a closed database connection used again, client objects and file states remembered from before a restore, one wrong expected count, and one wrong expected version in a message.

**An interrupted mutation run:** during development I stopped suite D of Phase 2 with a time limit of 9 minutes (it needs more), so it could not clean up. The next gate's preflight refused to start, as designed. Of 28 leftovers, 25 were proven by that run's signed registry. Two accounts and one file had been made in the last second and were not recorded yet; the random passwords in that run's own folder opened both accounts, which proved that the run had made them. I then removed exactly these 28. The server was compared with the snapshot of an earlier run: unchanged.

`tests/results/phase9-found-during-development.out` lists the runs; each run folder keeps its full outputs.

### Regression: the Phase 8, 7, 6, 5, 4, 3 and 2 gates
Run once on the final Phase 9 code, one after another, after the Phase 9 gate. A fingerprint of all code files was the same before and after the eight gates (`73af3807a711efd9…`).

**Three test files of earlier phases were changed:**
- `tests/install-test.php`, A13: it expected setup to refuse an update of a database with items "until backups exist (Phase 9)". It now expects the approved behaviour (DATABASE.md Section 8 step 6): a backup first, then the update; and no update at all when no backup can be made.
- `tests/web-lib.php`: one new function that sends a file. `tests/phase3-web.sh`: for suite G only, PHP's own message about a file over the size limit is not counted as an error, because G sends one on purpose.

Results:
- **Phase 8 gate:** **PASS** (`tests/results/phase8-regression-after-phase9.out`, run `20261214-095122-644e7f`): M 67, N 75, O 198.
- **Phase 7 gate:** **PASS** (`tests/results/phase7-regression-after-phase9.out`, run `20261214-095224-a16215`): S 173, J 238, Z 200.
- **Phase 6 gate:** **PASS** (`tests/results/phase6-regression-after-phase9.out`, run `20261214-095339-520f23`): L 142, H 107, Y 112.
- **Phase 5 gate:** **PASS** (`tests/results/phase5-regression-after-phase9.out`, run `20261214-095431-9fd24d`): P 160, Q 194, X 224.
- **Phase 4 gate:** **PASS** (`tests/results/phase4-regression-after-phase9.out`, run `20261214-095605-be5050`): I 197, V 139, B 191.
- **Phase 3 gate:** **PASS** (`tests/results/phase3-regression-after-phase9.out`, run `20261214-095704-b5ffa0`): U 97, W 160, K 84.
- **Phase 2 gate:** **PASS** (`tests/results/gate-phase2-regression-after-phase9.out`, run `20261214-095755-94d2c2`): R 158, A 171, B 115, C 113, D 38 (33 of 33 mutations caught), E 28.

### Notes
- **Killed processes** stand for a power cut: Windows ends the program at once, no PHP code runs afterwards. A real power cut can also lose data MariaDB has not written yet; the note and the safety backup are forced to the disk (fsync) before the first table is dropped.
- **Screenshots:** only the named essential ones, in `docs/screenshots/phase9/`.
- **Test password:** made at random by each suite and kept in its memory only (`test_password()` in `tests/lib.php`), since the repository cleanup of Phase 10. The runs recorded here still used a fixed text, for test databases that were deleted at the end of each run.

### Not tested in Phase 9
- **A real power cut, a full disk, the real installation, other browsers, screen readers:** the code paths for a full disk exist (no file is kept, nothing is changed) but the disk was not filled.

---

## Phase 8: search and inventory reports (2026-12-14)

**Environment:**
- Same PC, versions and safety rules as Phase 7: MariaDB 10.11.16 on 127.0.0.1 (started by me for the tests), PHP 8.5.12, Google Chrome (headless), a temporary XAMPP Apache on 127.0.0.1:8099 in test mode. The owner's Apache (port 80) was not running and was not used.
- `setup.bat` was **not** run; there is no `app/config.php`; the real `rencille` database was not created; no other database, account or privilege was changed (every gate compares the whole server before and after).
- Phase 8 was built on the approved Phase 7 code with its documentation corrections. **No database change.**

**How to run:** with MariaDB running, from Git Bash: `bash tests/run-phase8.sh`. Exit status 0 means the gate passed. Output goes to `tests/results/runs/<run>/`: `M.out`, `N.out`, `O.out` and `screenshots/`. `PHASE8_SUITES="M"` (or `N`, `O`) runs one suite as a development run (exit 2, "DEV RUN", never a gate result).

### Final gate run: PASS (`tests/results/phase8-gate.out`, run `20261214-083814-97c3f3`)

| Suite | What | Result |
|---|---|---|
| M | The search and the reports through the services, on a fresh test database, as the daily account: every search field, words, reasons, filters and sorts; R1–R7 against hand calculations and against the dashboard, the item list and the alerts; "reports only read" (a scan of the report and search files) | **67 / 67** |
| N | Every page through the temporary web server, like a browser **with JavaScript off**: login, the search with its reasons and its message for no results, R1–R7 with figures, filters and print header, HTML in names and notes shown as text, bad parameters, page times with large data, no PHP errors | **75 / 75** |
| O | The search results and all report pages in headless Chrome at 360, 768, 1280 and 1920 px, dark and light, with the Phase 3 K checks (no sideways scroll, no browser errors, contrast WCAG AA, labels and names, one `h1`); no report table is cut off; the filters used like a person; checklist I5 for every report; the longest names, notes and amounts | **198 / 198** |
| Gate | Resources left after cleanup: 0. Other databases, accounts and privilege tables unchanged; `app/config.php` absent before and after; `storage/sessions` and the app log untouched | **PASS** |

### Checklist H (PLAN.md Section 13)

| ID | Test | Where | Result |
|---|---|---|---|
| H1 | Search by part of name, code, brand, model number, specifications | M1 | Found; also by description, compatibility notes and registered phone models (brand, model, other names), as M13 says. `%`, `_` and `\` are ordinary text |
| H2 | "samsung a12 lcd" | M2, N2, O1 | Only items matching all words: the LCD registered for the Galaxy A12, although its own text has neither "samsung" nor "a12" |
| H3 | "iphone 11" | M3, N2, O1 | "Compatible with Apple iPhone 11 — registered". A part that only mentions a model in its text is never called registered |
| H4 | Filters and sorts | M4, N2 | Correct and combinable with a search |
| H5 | No results | M4, N2, O1 | "No items match these filters. Nothing was found for “…”", with a hint and a link to all items |

### Checklist I

| ID | Test | Where | Result |
|---|---|---|---|
| I1 | R1 totals | M5 | Equal to hand totals, the dashboard and the item list footer |
| I2 | R4 for a date range | M7, N3 | Only movements in the range, both end days included; in/out totals correct; over all dates units in − units out = units on hand |
| I3 | R6 | M7, N3 | Σ (price charged − cost) × units for sold and used in repair only; this month equals the dashboard |
| I4 | R7 | M8, N3 | Models with their parts, models without a part, and cellphone parts without a model |
| I5 | Print preview of every report, dark mode on | O4 | White paper, business header with title, filters and print date, no menus or buttons, every column within A4 margins (717 px), **every text readable (contrast measured)**, and a real A4 PDF by Chrome |

### Page times (N5, PLAN.md Section 3: under 1 second)

With about 10,000 items (2,700 cellphone parts), 100,000 movements (40,000 of them sales in this month), 2,000 phone models and 40,000 registered links, median of 3:

| Page | Time |
|---|---|
| Item search: by brand, model, other name, several words, nothing found (5 searches) | 288–479 ms |
| Item list without a search | 83 ms |
| Reports page | 9 ms |
| R1 Inventory Valuation | 79 ms |
| R2 Stock Status: a category / all | 54–118 ms |
| R3 Reorder List | 96 ms |
| R4 Stock Movements: all dates / one day (10,000 movements) | 256–313 ms |
| R5 Price Changes | 145 ms |
| R6 Recorded Parts Profit | 459 ms |
| R7 Phone Compatibility: everything / parts without a model | 121–272 ms |
| Dashboard | 197 ms |

Report pages that list 5,000 rows are 2 to 6 MB; the time is the server's, not the browser's drawing.

### Found and fixed during Phase 8

**In the application:**
1. **Printing from dark mode gave white text on white paper** (O4, run `20261214-083346-d536e5`). The tables of a printout were almost empty. **This also affected two approved pages: Movement History (Phase 7) and Price History (Phase 6)**; their tests had checked the colour of the paper but not of the text. One print-only block at the end of `assets/css/app.css` now gives every printout the light theme's colours; screens do not change. O4 measures all seven reports and both older pages.
2. **R6 Recorded Parts Profit took 15.2 s with 40,000 sales** (N5, run `20261214-082620-0068b7`). MariaDB read the sales item by item. The query now reads the sales once, then their items. The first fix was not enough (5.0 s, run `20261214-082831-e59a39`); the plans and times of four forms were then measured on the same data.
3. **R7 Phone Compatibility took 1.2 s with 40,000 links** (same run). It now reads the models first, then only the parts of the models it lists.
4. **The message for no results** was first reworded, which would have broken an approved Phase 4 check (found by reading the earlier tests before the final gates). The approved sentence is kept and the search hint follows it.

**In the new tests** (none was an application fault): five R4 checks joined neighbouring table cells ("3132" instead of "3 13 2"); one check expected the item list at 768 px never to scroll inside its box. That list is 23 px wider than its box at 768 px with or without the new reasons (since Phase 7's stock buttons), so it was not changed; the check now compares the width with and without the reasons.

`tests/results/phase8-found-during-development.out` lists these runs; each run folder keeps its full outputs.

### Regression: the Phase 7, 6, 5, 4, 3 and 2 gates
Run once on the final Phase 8 code, one after another, after the Phase 8 gate. **No test of an earlier phase was changed.** A fingerprint of all code files was the same before and after the seven gates (`ec58ba480ff7ed23…`).
- **Phase 7 gate:** **PASS** (`tests/results/phase7-regression-after-phase8.out`, run `20261214-083916-c9fb8f`): S 173, J 238, Z 200.
- **Phase 6 gate:** **PASS** (`tests/results/phase6-regression-after-phase8.out`, run `20261214-084032-e0074d`): L 142, H 107, Y 112.
- **Phase 5 gate:** **PASS** (`tests/results/phase5-regression-after-phase8.out`, run `20261214-084124-486dd0`): P 160, Q 194, X 224.
- **Phase 4 gate:** **PASS** (`tests/results/phase4-regression-after-phase8.out`, run `20261214-084259-35e08c`): I 197, V 139, B 191.
- **Phase 3 gate:** **PASS** (`tests/results/phase3-regression-after-phase8.out`, run `20261214-084358-f06d6a`): U 97, W 160, K 84.
- **Phase 2 gate:** **PASS** (`tests/results/gate-phase2-regression-after-phase8.out`, run `20261214-084447-ad489c`): R 158, A 171, B 115, C 113, D 38 (33 of 33 mutations caught), E 28.

### Notes
- **Screenshots:** the gate keeps only the named essential ones; a page view that fails always keeps its picture. They are in `docs/screenshots/phase8/`.
- **Limit of 5,000 rows:** a report lists and prints at most 5,000 rows and says so; its totals always cover all rows (N5).
- **Test password:** made at random by each suite and kept in its memory only (`test_password()` in `tests/lib.php`), since the repository cleanup of Phase 10. The runs recorded here still used a fixed text, for test databases that were deleted at the end of each run.

### Not tested in Phase 8
- **The real installation, other browsers, screen readers and keyboard-only use:** as in Phases 3–7.
- **Real paper:** layout, colours and page counts were checked; the PDFs were not looked at page by page.

---

## Phase 7: stock management and history (2026-12-13 to 2026-12-14)

**Environment:**
- Same PC, versions and safety rules as Phase 6: MariaDB 10.11.16 on 127.0.0.1 (started by me for the tests), PHP 8.5.12, Google Chrome 158 (headless), a temporary XAMPP Apache on 127.0.0.1:8099 in test mode. The owner's Apache (port 80) was not running and was not used.
- `setup.bat` was **not** run; there is no `app/config.php`; the real `rencille` database was not created; no other database, account or privilege was changed (every gate compares the whole server before and after).
- Phase 7 was built on the approved Phase 6 code. **No database change** (no migration; `database/*.sql` and `docs/DATABASE.md` unchanged).
- Between two development runs, while no test was running, the development session ended and the MariaDB process this work had started was killed with it. It was started again the same way on 2026-12-14. MariaDB repaired its files itself (normal after a hard stop); the databases and accounts were the same as before, `CHECK TABLE` on the privilege tables gave OK, and no test database was left over.

**How to run:** with MariaDB running, from Git Bash: `bash tests/run-phase7.sh`. Exit status 0 means the gate passed. Output goes to `tests/results/runs/<run>/`: `S.out`, `J.out`, `Z.out` and `screenshots/`. `PHASE7_SUITES="S"` (or `J`, `Z`) runs one suite as a development run (exit 2, "DEV RUN", never a gate result).

### Final gate run: PASS (`tests/results/phase7-gate.out`, run `20261214-074935-e91c01`)

| Suite | What | Result |
|---|---|---|
| S | The services directly, on a fresh test database, as the daily account: the weighted average against hand calculations, checklists F1–F11 and G1–G5, form checks, one-time tokens, simultaneous saves in separate processes, "one gatekeeper" for stock and prices (a scan of all 117 PHP files), the database's own checks, the Phase 4 and 6 rules with real movements | **173 / 173** |
| J | Every new page through the temporary web server, like a browser **with JavaScript off**: login and CSRF, the plan's three workflows, refusals (422 with a message at each field), two tabs at the same moment, Movement History with every filter, Alerts, bad addresses and parameters, page and query times with 10,014 items and 100,050 movements, no PHP errors | **238 / 238** |
| Z | Every new or changed page in headless Chrome at 360, 768, 1280 and 1920 px, dark and light, with the Phase 3 K checks (no sideways scroll, no browser errors, contrast WCAG AA, labels and names, one `h1`); the search and the "Before and after" figures while typing; the forms with the system's scripts blocked; Print and the print layout within real A4 margins; the longest names, references and notes; two approved Phase 5 pages that share the stylesheet | **200 / 200**, 136 screenshots (141 files in the folder: also two PDFs and three print views) |
| Gate | Resources left after cleanup: 0. Other databases (2), accounts (7) and privilege tables unchanged; the guarded database absent before and after; `app/config.php` absent before and after; `storage/sessions` and the app log untouched | **PASS** |

### Checklist F (PLAN.md Section 13): where each item is tested

| ID | Test | Where | Result |
|---|---|---|---|
| F1 | Stock In 5 at same cost | S2, J5 | 3 → 8; one movement; capital unchanged; no price row |
| F2 | 3 @ ₱1,200 + 5 @ ₱1,250 | S2, J4, Z2 | Capital ₱1,231.25; one price row, source `stock_in`, linked to the movement, retail unchanged; the movement keeps the batch cost ₱1,250.00. Also: nothing on hand (capital becomes the batch cost); an average that rounds to the old capital (no price row); the largest amounts exactly (S1) |
| F3 | Stock Out 2 sold at ₱1,800 | S3, J7, Z3 | 8 → 6; ₱1,800.00 charged and ₱1,231.25 cost saved; recorded parts profit ₱1,137.50. Used in repair: ₱1,500 gives ₱268.75. Below capital (₱1,000): allowed with a warning, −₱231.25. Defective, returned to supplier, lost: no price saved even if one was typed. Dashboard this month: ₱1,175.00 over 4 units |
| F4 | More than on hand | S4, J7 | Refused at Review and again when saving (altered form); nothing written |
| F5 | The last unit in two tabs at once | S9, J8 | Separate processes (3 runs) and through the pages (2 runs): one saved, the other refused, 0 on hand, exactly one stock-out |
| F6 | Double click, refresh, Back and send again | S8, S9, J5, J7, J8, J9 | Recorded once for all three forms, also when both copies arrive together; the second copy says "already sent … recorded once" |
| F7 | Adjust to counted 6 from 7 | S5, J9, Z4 | One adjustment of −1 (7 → 6), reason and notes kept |
| F8 | No change / no reason / stock changed in another tab | S5, J9 | Each refused with its message, at Review and at Confirm; nothing written; the stale form is shown again with the new stock and the typed count |
| F9 | Future date | S6, J6 | Refused, with the message at the date; also before 2000, dates that do not exist, other formats |
| F10 | Movement history filters; item tab | S10, J10, J12, Z6 | Every filter gives exactly the database's rows; each movement starts where the one before ended |
| F11 | For every item: quantity = Σ `quantity_change` | S16, J16 | True for all items (78 after suite S, 10,014 after suite J); every item's movements form one unbroken chain. This is the phase's "Done when" |

### Checklist G

| ID | Test | Where | Result |
|---|---|---|---|
| G1 | Quantity falls to the item's level | S12, J11 | Low; the sidebar badge, the dashboard cards and the Alerts tabs agree |
| G2 | Quantity 0 | S12, J11 | Out of stock |
| G3 | Item level empty; default changed in Settings | S12, J11 | The status follows the new default, and back |
| G4 | Level 0 | S12, J11 | Only out of stock, never low |
| G5 | Archived item | S12, J11 | Not in the alerts |

**Also tested:**
- **At the same moment** (S9): a stock-in and a stock-out; a stock-out and an adjustment opened with the old stock (refused as stale); Archive against Stock In in both orders (an archived item never gets stock, D4); one token sent for two different items.
- **Price history and the one-gatekeeper rule** (S13, S16, J16): prices are written only by `PriceService`, quantities and movements only by `InventoryService`. Stock In and Change price write to the same price history; a stock-in row never changes the retail price; every item's prices equal its newest price row. No code changes or deletes a movement, except the opening stock of an item deleted under D4.
- **The database still refuses wrong rows without the services** (S14): a sale without a price, a price for a reason that is not a sale, an adjustment without notes, stock below zero, stock for an archived item, a stock-in price row that changes the retail price or has no movement.
- Every new page needs a login (J1; the JSON search answers 401); every stock form refuses a POST without the right CSRF token (J13); bad ids and parameters never give an error page (J14); names, notes and references with HTML are shown as text.
- **Without JavaScript** (J, Z5): the item search, Preview (Stock In), Review and Confirm (Stock Out, Adjust) all work.
- **Printing** (Z7): the header with business name, filters and print date; all 9 columns fit within A4 margins (717 px); two PDFs printed by Chrome are in the screenshots folder.
- **Screenshots:** all are in `tests/results/runs/20261214-074935-e91c01/screenshots/`; a selection is in `docs/screenshots/phase7/`. File names are `<page>-<width>-<theme>.png`.

### Page times (J15, PLAN.md Section 3: under 1 second)

With 10,014 items and 100,050 stock movements (added in 4.0 s), through the temporary web server, median of 3:

| Page | Time |
|---|---|
| Movement History: first page / page 4,002 (the last) / 100 per page, page 500 | 103 / 230 / 161 ms |
| Movement History: search `perf item 77` / a category / a subcategory with a type / type and reason / a date range / one item | 156 / 158 / 309 / 161 / 122 / 86 ms |
| Alerts: out of stock / low stock / low stock, page 100 | 26 / 44 / 45 ms |
| Stock In / Stock Out / Adjust / item search | 31 / 10 / 30 / 29–35 ms |
| Saving a stock in | 25 ms |
| Item page / item list / dashboard | 87 / 85 / 210 ms |

### The dashboard's "Recent stock movements" query (asked for in the Phase 7 authorization)

| Query | Plan | Time |
|---|---|---|
| Old (Phase 3), plan MariaDB chose on this data | movements newest first by primary key, 10 rows, then their items | 0.2 ms |
| Old, made to read the items first | all items, then their movements; temporary table and sort of all 100,050 movements | 372 ms (445–459 ms in the development runs) |
| New | the newest 10 movements first, then their items | 0.3 ms |

- On this data the old query was **not** slow. It could be: which of its two plans runs depends on MariaDB's table statistics, and the slow plan matches Phase 4's 439 ms dashboard (and is what happened to the price query in Phase 6).
- The new form cannot use the slow plan. All three give the same 10 rows in the same order (S15, J15).
- Each other dashboard query takes at most 42 ms, except "recorded parts profit this month": 135 ms with 40,007 sales in the month (see Notes).

### Found and fixed during Phase 7

**In the application:**
1. **A form sent again got the wrong message** (found by reading the code before suite J's first run). Sending an already saved Adjust form again said "the stock changed", and a stock-out of the last unit said "out of stock". **Nothing was ever saved twice**, but the message would have made the owner think somebody else changed the stock. The three pages now look the one-time token up first (`StockPage::leaveIfSent()`); J8 and J9 test it.
2. **An approved Phase 5 page would have changed its look** (found by comparing the stylesheets, not by a test). The new confirmation page used the class name `confirm-list`, which the Delete model and Delete brand pages already use. Renamed to `stock-confirm`; a comparison of all new class names with the approved stylesheet and views found no other case; Z8b now checks both approved pages.
3. **Dashboard at 360 px:** the new Stock in button column pushed the status badge out of sight (Z, run `20261214-074323-dd30e3`). The column now shows from 576 px; long names wrap.
4. **Movement History at 1280 px with the largest amounts:** reference and notes were out of sight (same run). Below 1400 px they are now shown under the item.
5. **Movement History on paper:** within real A4 margins the table was 832 px wide in 717 px, so reference and notes would have been cut off (run `20261214-074657-5bd30c`; the check was new). Smaller type and wrapping text columns in print. The approved Price History page was measured the same way: it fits.
6. **Seen in the screenshots:** "weighted average (D2)" showed an internal code to the owner; the path at the top repeated the page's own name. Both removed.

**In the new tests** (none was an application fault): in S two wrong hand values, a wrong category name and an assumption about which of two racing saves wins (runs `20261213-142014-8952f1`, `20261213-142112-a29d1c`); in J (runs `20261213-143654-6666f0`, 9 failures, and `20261213-144007-c276b7`, 1 failure) counts that included the test's own opening movement or a filter link, expected texts with other capitals or escaping, a settings object that kept an old value; in Z a number field that cannot hold spaces.

**One check was relaxed after it failed** (approved by the owner on 2026-12-14, provided the page stays within the one second of PLAN.md Section 3; it takes 210 ms): J15 first allowed each dashboard query 100 ms. "Recorded parts profit this month" took 160 ms. It is an older query and not part of the requested change; the limit for this one query is now 500 ms. All others keep 100 ms.

`tests/results/phase7-found-during-development.out` lists these runs; each run folder keeps its full outputs.

### Regression: the Phase 6, 5, 4, 3 and 2 gates
Run on the final Phase 7 code, one after another (never at the same time), after the Phase 7 gate. **No test of an earlier phase was changed.** A fingerprint of all code files was the same before and after the six gates (`faa64a203916b6ca…`).
- **Phase 6 gate:** **PASS** (`tests/results/phase6-regression-after-phase7.out`, run `20261214-075051-e497aa`): L 142, H 107, Y 112.
- **Phase 5 gate:** **PASS** (`tests/results/phase5-regression-after-phase7.out`, run `20261214-075144-2319f5`): P 160, Q 194, X 224.
- **Phase 4 gate:** **PASS** (`tests/results/phase4-regression-after-phase7.out`, run `20261214-075320-1b99a1`): I 197, V 139, B 191.
- **Phase 3 gate:** **PASS** (`tests/results/phase3-regression-after-phase7.out`, run `20261214-075420-5e1008`): U 97, W 160, K 84.
- **Phase 2 gate:** **PASS** (`tests/results/gate-phase2-regression-after-phase7.out`, run `20261214-075509-b1f108`): R 158, A 171, B 115, C 113, D 38 (33 of 33 mutations caught), E 28.

### Notes
- **"Recorded parts profit this month"** reads each of the month's sales. The test puts 40,007 sales into one month, far more than a repair shop makes; the dashboard still loads in 210 ms. A covering index would make it faster, but that is a database change and was not authorized.
- **Limits:** the app allows at most 999,999 units per movement and on hand (the item form's limit since Phase 4). `docs/DATABASE.md` Section 1 said 1,000,000 per movement; corrected on 2026-12-14.
- **Late entries:** a movement can be dated in the past, but it counts from the moment it is saved. "Before → after", the average cost and the cost stored with a stock-out follow the order of saving, not the date. The date filters and the monthly parts profit use the day the stock moved. Rule and example: `docs/DATABASE.md` Section 4.
- **Test password:** made at random by each suite and kept in its memory only (`test_password()` in `tests/lib.php`), since the repository cleanup of Phase 10. The runs recorded here still used a fixed text, for test databases that were deleted at the end of each run.

### Documentation corrections after the review (2026-12-14)
The owner's review accepted Phase 7 subject to two corrections: the 999,999 limit in `docs/DATABASE.md`, and the rule for backdated movements. Only `docs/DATABASE.md`, `docs/PLAN.md`, `docs/TESTING.md` and `README.md` changed. No code, test, schema or behavior changed, so the gates were not run again (as the owner decided): the fingerprint of all code files is still `faa64a203916b6ca…`, the one of the final gate runs, and the SQL in Sections 6 and 7 of `docs/DATABASE.md`, which suite A compares with `database/*.sql`, is byte for byte the same.

### Not tested in Phase 7
- **The real installation.** All pages were tested in test mode on freshly installed test databases.
- **Other browsers, screen readers and keyboard-only use:** as in Phases 3–6 (Chrome only; checked automatically).
- **Real paper.** The PDFs' page counts were read and the layout measured at A4 width with margins; the PDFs were not looked at page by page (no PDF viewer in the test environment).

---

## Phase 6: pricing and profit calculations (2026-12-13)

**Environment:**
- Same PC, versions and safety rules as Phase 5: MariaDB 10.11.16 on 127.0.0.1 (started by me for the tests), PHP 8.5.12, Google Chrome 158 (headless), a temporary XAMPP Apache on 127.0.0.1:8099 in test mode. The owner's Apache (port 80) was not running and was not used.
- `setup.bat` was **not** run; there is no `app/config.php`; the real `rencille` database was not created; no other database, account or privilege was changed (every gate compares the whole server before and after).
- Phase 6 was built in `C:\xampp\htdocs\rencille` **after** the approved Phase 5 corrections had been installed there and the Phase 2–5 gates had passed on the installed project (next section).
- **No database change** in Phase 6 (no migration; `database/*.sql` and `docs/DATABASE.md` unchanged). The Phase 2 tables `inventory_items` and `price_history` are used as they are.

**How to run:** with MariaDB running, from Git Bash: `bash tests/run-phase6.sh`. Exit status 0 means the gate passed. Output goes to `tests/results/runs/<run>/`: `L.out`, `H.out`, `Y.out` and `screenshots/`. `PHASE6_SUITES="L"` (or `H`, `Y`) runs one suite as a development run (exit 2, "DEV RUN", never a gate result).

### Final gate run: PASS (`tests/results/phase6-gate.out`, run `20261213-131801-a95de8`)

This is the second passing gate run. The first (`20261213-125503-ebfb64`, `tests/results/phase6-gate-attempt1.out`) passed too, but its page times showed the dashboard as the slowest page (493 ms; 500–516 ms in other runs), which led to one more speed fix ("Found and fixed", point 4). Every gate was therefore run again on the final code.

| Suite | What | Result |
|---|---|---|
| L | The classes directly, on a fresh test database, as the daily account (`root` only where a check needs it): checklist E1–E6, the totals at the largest amounts, the history only added to, stale forms, archived and missing items, invalid input, the database's own checks, "one gatekeeper for prices" (a scan of all 100 PHP files), 2,000 random amounts against MariaDB's `DECIMAL`, the Price History filters and pages, two saves at the same moment in separate processes, the Phase 4 rules with real price changes | **142 / 142** |
| H | Every new page through the temporary web server, like a browser **with JavaScript off**: login and CSRF, checklist E through the pages, Preview, refusals (422 with a message at each field, stale form, archived item), bad addresses and parameters, the Price History page with every filter and its print header, escaping, page times with 10,008 items and 100,046 price rows (also each dashboard query: at most 100 ms), no PHP errors | **107 / 107** |
| Y | Every new or changed page in headless Chrome at 360, 768, 1280 and 1920 px, dark and light, with the Phase 3 K checks (no sideways scroll, no browser errors, contrast WCAG AA, labels and names, one `h1`); the "Before and after" figures while typing; the form with the system's scripts blocked; Print and the print layout (A4); the longest names and notes; at 360 px no table that needs to scroll inside its card (Price History, the item page's tab, the dashboard) | **112 / 112**, 76 screenshots |
| Gate | Resources left after cleanup: 0. Other databases (2), accounts (7) and privilege tables unchanged; the guarded database absent before and after; `app/config.php` absent before and after; `storage/sessions` and the app log untouched | **PASS** |

### Checklist E (PLAN.md Section 13): where each item is tested

| ID | Test | Where | Result |
|---|---|---|---|
| E1 | Capital 1,200, retail 1,800 | L4 | Profit per unit ₱600.00, the same from `Money` and from the database; with 5 on hand ₱3,000.00 |
| E2 | Retail below capital | L7, H9, Y4 | Saved, with the warning before saving (live and with Preview) and in the message after saving; profit −₱50.00 in red on the form, the item page, the item list and the price history; retail equal to capital: ₱0.00, no warning; both prices 0 allowed |
| E3 | Three items with known qty/prices | L1, H2, Y8 | `ReportService::valuation()`, the dashboard cards and the item list footer all give capital ₱13,900.45, retail value ₱15,301.98, potential profit ₱1,401.53, the hand totals (the archived item left out). Filtered to Computer parts: −₱606.12 in red. A potential loss over all stock: the dashboard card red with an explanation. Also exact at the largest amounts (L2: −₱9,999,989,999,980,000.02, beyond what floating point can hold) |
| E4 | Change retail price | L5, H5, Y3 | Retail 1,800 → 1,900: the item has the new price, one history row with old → new, source `manual`, note, user and time; the plan's workflow (capital ₱1,231.25, retail ₱1,800 → ₱1,900) gives profit ₱668.75. In the browser the item page opens at its Price history tab with the new row first |
| E5 | Save price form with no change | L6, H6 | Refused: "Nothing changed: the new prices are the same as the current ones. …", also when the same amounts are typed differently (`1,200.00`, `₱1,900`); nothing written |
| E6 | Peso display of 1234567.5 and −50 | L3 | ₱1,234,567.50 and −₱50.00 (minus sign U+2212); plus reading of typed amounts (`1,50` refused as a misplaced comma, `-5` refused, `1e3` refused) |

**Also tested:**
- **The history is only added to** (L8): after more changes every earlier row is byte for byte the same. **One gatekeeper** (L13): `UPDATE … capital_price/retail_price` and `INSERT INTO price_history` appear only in `PriceService` (and in the Phase 2 rights self-test, which rolls back); no code changes or deletes history rows; Edit Item never touches prices, also when price fields are added to its form (L17).
- **Stale forms** (L9, H8, L16): a form opened before another change is refused and shown again with the current prices; nothing is overwritten. Two saves of the same item forced to overlap in separate processes (3 runs): the first saved, the second refused, exactly one new row. Delete vs Change price in both orders and Archive vs Change price: one wins, the other is refused with its message, never a price row without its item.
- **Rounding** (L14): `Money::subtract` and `Money::times` equal MariaDB's `DECIMAL` results on 2,000 random amounts; 40 random items: the database totals equal a centavo-by-centavo sum in PHP.
- The database still refuses impossible price rows without the service (L12, the Phase 2 checks).
- Every new page needs a login (H1); Change price refuses a POST without the right CSRF token (H13: 403, nothing written); bad ids and parameters give 404 or the page, never an error (H4, H11); notes with HTML are shown as text (H11).
- **Without JavaScript** (H, Y5): the form works and Preview gives the server's before-and-after figures, the same as the live ones (Y2). **Printing (D10)** (H11, H12, Y7): business name, filters in words, print date, rows and page; menus, filters and buttons not printed, every column printed.
- **Inactive items** (the Phase 7 actions on the item page) are exempt from WCAG contrast and reported separately: lowest 2.69:1, as in Phases 3–5.
- **Screenshots:** all 76 are in `tests/results/runs/20261213-131801-a95de8/screenshots/`; a selection of 29 is in `docs/screenshots/phase6/`. File names are `<page>-<width>-<theme>.png`. Pages: Change price (as opened, with a loss, the server's Preview without scripts, the longest name), the item page's Price history tab (also with a loss and the longest note), Price History (all rows, filtered, one item, the longest note, and the printout `price-history-print-0794.png` at A4 width), the dashboard (also with a potential loss), the item list footer with a negative potential profit.

### Page times (H14, PLAN.md Section 3: under 1 second)

With 10,008 items and 100,046 price rows (added in 3.0 s), through the temporary web server, median of 3 (final gate run `20261213-131801-a95de8`):

| Page | Time |
|---|---|
| Price History: first page / page 4,002 (the last) / 100 per page, page 500 | 108 / 201 / 147 ms |
| Price History: search `perf item 77` / a category / a subcategory with source / a date range / source with a From date / one item | 186 / 136 / 239 / 116 / 257 / 85 ms |
| Item page with its Price history tab / Change price | 85 / 13 ms |
| Dashboard / item list / item list sorted by profit, 100 per page | 41 / 77 / 84 ms |

The slowest page is Price History with a source and a From date (257 ms). The dashboard took 493–516 ms before its recent price changes query was rewritten (point 4 below); each of its queries now takes at most 15 ms (H14 records them, as the daily account, with MariaDB's query profiling).

### Found and fixed during Phase 6

**In the application:**
1. **Price History too slow with a source filter and a date range** (run `20261213-124039-dc96a5`, H14: 1,317 ms). MariaDB used the date index and then read most of the 100,000 rows to find the source. With a source filter and no item, the query now tells MariaDB not to use the date index (`IGNORE INDEX (ix_prices_time)` in `PriceService::history()`): 253–291 ms in the later runs. No index was added (no database change).
2. **Change price failed (HTTP 500) for an item with an enormous stock total** (run `20261213-124746-0e24e1`, Y9: the page with 999,999 units at ₱9,999,999,999.99 was the error page). `Money::isNegative()` reads amounts up to 13 integer digits (unit prices); the stock total had 16. The view now reads the sign from the text. H3 now checks that page (−₱9,999,989,999,980,000.02 in red).
3. **Layout faults seen in the screenshots** (run `20261213-124855-e5f384`; its automatic checks had all passed): at 360 px the Price History table pushed its Profit column into a sideways scroll inside its card; on paper the title was printed twice (screen title and print header) and "unchanged" broke into two lines. Fixed in `app.css` (the item column gives way on phones; "unchanged" does not wrap; the screen title is not printed when the page has a print header). Y now checks all three (run `20261213-125346-a8fbb7`).
4. **The dashboard took 493–516 ms** with 100,000 price rows, the slowest page (first gate run `20261213-125503-ebfb64`). A record of each dashboard query (run `20261213-131621-8e031c`) showed the recent price changes query at 413 ms: written in Phase 3 as a plain join, MariaDB read the items first and sorted the whole price history to find the newest 5 rows. `DashboardService` now takes the newest 5 price rows first and then their items: 1 ms, the dashboard 41–44 ms (run `20261213-131723-7f5ef5`). H14 now checks that every dashboard query takes at most 100 ms with this data and that the newest 5 rows are still listed with their items. The recent **stock movements** query has the same form; Phase 4 measured the dashboard at 439 ms with 100,000 movements. It is not changed here (stock movements are Phase 7) and is noted in PLAN.md for Phase 7.

**In the new tests** (corrected before the gate; none was an application bug): numeric array keys that PHP turns into integers; a check that missed the Phase 2 rights self-test's rolled-back writes; a test query that made MariaDB compute a `DOUBLE` (now `CAST(? AS UNSIGNED)`); expected counts and profits that were wrong in the test (L, runs `20261213-123628-5651b5`, `20261213-123726-975ca5`); the dashboard loss scenario and row counts in H (runs `20261213-124039-dc96a5`, `20261213-124205-d25988`); in Y a helper that sent `820` instead of `820.00`, a same-address navigation that waits for a page load that never comes, and a way of switching scripts off that also stopped the test's own page checks (runs `20261213-124437-e06cdd` to `20261213-124602-ad4737`). In run `20261213-125043-9bfe0b` two new Y checks failed: the print check also counted notes that are not printed (corrected), and at 360 px the table with ten-billion amounts scrolls inside its card (see Notes).

`tests/results/phase6-found-during-development.out` lists these runs; each run folder keeps its full outputs.

### Regression: the Phase 5, 4, 3 and 2 gates
Run on the final Phase 6 code, one after another (never at the same time), after the final Phase 6 gate. **No test of an earlier phase was changed:** they pass unchanged (the item page's Change price button, the sidebar's Price History entry and the dashboard's price card changed, but no earlier test checks them; one Phase 4 browser check has "(Phase 6)" in its title only, about the phone-models note of the item form, and was left as it is).
- **Phase 5 gate:** **PASS** (`tests/results/phase5-regression-after-phase6.out`, run `20261213-131904-e2cb00`): P 160, Q 194, X 224 (192 screenshots).
- **Phase 4 gate:** **PASS** (`tests/results/phase4-regression-after-phase6.out`, run `20261213-132052-166790`): I 197, V 139, B 191 (144 screenshots).
- **Phase 3 gate:** **PASS** (`tests/results/phase3-regression-after-phase6.out`, run `20261213-132205-532c82`): U 97, W 160, K 84 (76 screenshots).
- **Phase 2 gate:** **PASS** (`tests/results/gate-phase2-regression-after-phase6.out`, run `20261213-132302-a461ff`): R 158, A 171, B 115, C 113, D 38 (33 of 33 mutations caught), E 28.

The same four gates had passed before the dashboard fix too (`tests/results/*-after-phase6-attempt1.out`: runs `20261213-125635-fc6335`, `20261213-125823-c7800b`, `20261213-125934-beaa3b`, `20261213-130031-1f5c35`, same counts).

### Notes
- **The largest amounts on a phone:** with ₱9,999,999,999.99 prices (the most a price can be), the Price History table at 360 px is wider than the screen (419 px in a 326 px card), so its box scrolls sideways (Bootstrap's `.table-responsive`); the page itself does not scroll and every column stays reachable. At 1280 px it fits. With ordinary amounts it fits at 360 px (Y6).
- **Totals have one source:** the dashboard cards and the item list footer both come from `ReportService::valuation()`, so they cannot disagree.
- **Test password:** made at random by each suite and kept in its memory only (`test_password()` in `tests/lib.php`), since the repository cleanup of Phase 10. The runs recorded here still used a fixed text, for test databases that were deleted at the end of each run.

### Not tested in Phase 6
- **The real installation.** All pages were tested in test mode on freshly installed test databases.
- **Stock In's average cost** (source `stock_in`): it is written by Phase 7. The Price History page already shows and filters such rows (a row was added by the test directly in L15).
- **Other browsers, screen readers and keyboard-only use:** as in Phases 3–5 (Chrome only; checked automatically).
- **Real paper.** The print layout was checked in Chrome's print emulation at A4 width (Y7), not printed.

---

## Installation of the approved Phase 5 corrections (2026-12-13)

The owner approved Phase 5 after the correction round and authorized installing the corrections in `C:\xampp\htdocs\rencille`.
- **Installed:** the 14 changed files and 304 new files listed in the correction report, copied from the approved package `RENCILLE_PHASE5_CORRECTIONS_REVIEW.zip` (SHA-256 `a119d40a140f4d91d6935e89dda4271ac8df828055711fa44e7521b669b23611`, kept unchanged as the reference). Unrelated files were left as they were; the replaced files were kept in a backup outside the project.
- **Not changed:** the database, schema, accounts and privileges; `app/config.php` (still absent).
- **Verified:** every installed file has the SHA-256 of the same file in the approved package.
- **Gates on the installed project**, one after another:

| Gate | Result | Output |
|---|---|---|
| Phase 5 | **PASS**: P 160, Q 194, X 224 | `tests/results/phase5-gate-installed-corrections.out`, run `20261213-091303-e454b6` |
| Phase 4 | **PASS**: I 197, V 139, B 191 | `tests/results/phase4-regression-installed-corrections.out`, run `20261213-091437-e9250e` |
| Phase 3 | **PASS**: U 97, W 160, K 84 | `tests/results/phase3-regression-installed-corrections.out`, run `20261213-091538-661707` |
| Phase 2 | **PASS**: R 158, A 171, B 115, C 113, D 38 (33 of 33 mutations caught), E 28 | `tests/results/gate-phase2-regression-installed-corrections.out`, run `20261213-091628-07be22` |

Every gate: 0 resources left, the other databases, accounts and privilege tables unchanged, `app/config.php` absent, the app log and sessions untouched.

---

## Phase 5 corrections: independent audit findings F-01 to F-05 (2026-12-13)

The owner approved Phase 5 with conditions and authorized a limited correction round for F-01 to F-05 only. The full record (problem, change, tests and evidence for each finding) is `docs/PHASE5_CORRECTIONS.md`; the as-built notes are in PLAN.md, Phase 5, "Phase 5 corrections".

**Environment:**
- Same PC, versions and safety rules as Phase 5 (MariaDB 10.11.16 on 127.0.0.1, PHP 8.5.12, headless Chrome 158, temporary XAMPP Apache on 127.0.0.1:8099 in test mode).
- `setup.bat` was **not** run; there is no `app/config.php`; the real `rencille` database was not created; no other database or account was changed (every gate compares the whole server before and after).
- **The corrections were made and tested in a separate review copy** of the Phase 5 package, not in `C:\xampp\htdocs\rencille` (the owner's instruction: do not overwrite the installed project). The test web server serves `/rencille` from the copy being tested (see "Test frame" below).

### Regression tests added (one or more for every finding)

| Finding | Tests | What they check |
|---|---|---|
| F-02 (security) | P19 (16 checks), Q17 (8 checks) | `Web::safeReturn` refuses `%2e%2e`, `%2E%2E`, `.%2e`, `%2e.`, `%2f%2f…`, `%5c%5c…`, double-escaped `%252e%252e`, and `..` / `.` directly before `?` or `#`; it keeps the system's own addresses, also with escaped search texts (`?q=iphone%2011`, `?q=50%25%20off`) and a `#compat` fragment. Through the pages: the Remove form of `link.php` with 6 bad return addresses goes back to the part; the dark/light switch with an escaped `..` goes to the dashboard and keeps an item-list address with an escaped search |
| F-01 | P20 (15 checks), Q17 (2 checks) | Edit Item (LCD / Display → Battery, same main category) and Link of the same part, forced to overlap with a lock held by `root` until both saves are waiting: 3 runs with the edit started first, 3 with the link first; both must end "saved" or with a message, never a database error, and here both are saved. An edit to RAM and a link at the same moment: exactly one is saved, never a RAM item with a link. A lock wait timeout (1205) during Edit Item gives "Another change was being saved at the same moment … try again" with the part unchanged. Through the pages with two logged-in devices (`curl_multi`): never the "Something went wrong" page; both saved |
| F-03 | P21 (2 checks), Q17 (2 checks) | Model `A1` with 4,100 "A10 decoy part" parts (they pass the LIKE pre-filter but are not whole-word mentions) plus 2 real mentions, the first and the last by name: both are suggested, none of the decoys; with 62 real mentions the list still stops at 50. The model page with 4,102 candidates still opens in under 1 second |
| F-04 | X8 (77 checks, 76 screenshots) | Worst-case data at the maximum lengths, without spaces: a 60-character brand, a 100-character model name with two 125-character other names, a 150-character part name, an 80-character model number and a 255-character note. 13 views (model page, brand's models, item panel, item suggestions, the Add / Edit note / Remove / Register pages, model edit and delete, brand delete, search list at 360/768/1280 px, live search at 360/768 px) in dark and light: no sideways scroll, no browser errors, contrast AA, labels and names, one `h1`; and the full 100-character model name is shown wrapped inside a 360 px screen |
| F-05 | (documentation) | PLAN.md, Phase 5 "As built", and the Q16 table of this file now say 100 for the Search by Phone Model page and 30 for the model search on the item page and the results while typing; checked against `compatibility/index.php` (100) and `PICK_LIMIT` (30) |

### Before and after the corrections

The same new tests were run against the **uncorrected** Phase 5 code (a second copy: the original files plus only the new test files):

| Suite | Uncorrected code | Corrected code (final gate) | What failed before |
|---|---|---|---|
| P | 139 passed, **21 failed** (run `20261213-083859-eb6d18`) | **160 / 160** | 12 F-02 addresses accepted; F-01: in all 3 edit-first runs the edit ended with `DATABASE ERROR 1213` (deadlock) while the link was saved, and the timeout case with `DATABASE ERROR 1205`; F-03: only "A1 back glass" suggested, "Zebra case for A1" missed (also with 62 mentions only 1 found) |
| Q | 182 passed, **12 failed** (run `20261213-083731-4874cc`) | **194 / 194** | F-02: 6 addresses and the theme switch redirected to `/rencille/%2e%2e/phpmyadmin/` and similar; F-01: Edit Item answered HTTP 500 (the error page) while Link saved, and the deadlock was written to the PHP error log (2 more checks); F-03: the real mentions were not listed |
| X | 167 passed, **57 failed** (run `20261213-083750-381e18`) | **224 / 224** | 56 of 76 worst-case views scrolled sideways (up to 2,595 px wide at 768 px; page title, breadcrumb, brand chips, card titles, the model card's button, the models table); the 100-character name did not fit at 360 px |

The tests that the old code passes too (P20's link-first runs and the RAM case, the kept addresses, the F-03 page time, 20 worst-case views) show that the tests do not simply fail on any code.

### Final gate run: PASS (`tests/results/phase5-corrections-gate.out`, run `20261213-084226-6966a9`)

| Suite | Result |
|---|---|
| P (P1–P18 as before, P19–P21 new) | **160 / 160** |
| Q (Q1–Q16 as before, Q17 new, Q18 = the former Q17) | **194 / 194** |
| X (X1–X7 as before, X8 new) | **224 / 224**, 192 screenshots |
| Gate | Resources left after cleanup: 0. Other databases (2), accounts (7) and privilege tables unchanged; the guarded database absent before and after; `app/config.php` absent before and after; `storage/sessions` and the app log untouched. **PASS** |

Page times (Q16, same data as Phase 5: 2,008 models, 40,504 links, 5,007 items): all pages 24–130 ms; the slowest is the model page with 520 parts (130 ms). Q17: the model page with 4,102 suggestion candidates, 101 ms.

**Screenshots:** all 192 are in `tests/results/runs/20261213-084226-6966a9/screenshots/` (the 116 of Phase 5 plus 76 `long-*` views of X8). `docs/screenshots/phase5-corrections/` has 8 before/after pairs of X8 views: `<page>-<width>-<theme>-before.png` from run `20261213-083750-381e18` on the uncorrected code, `…-after.png` from the final gate run.

### Regression: the Phase 4, 3 and 2 gates

Run on the corrected code, one after another (never at the same time), after the Phase 5 gate:
- **Phase 4 gate:** **PASS** (`tests/results/phase4-regression-after-phase5-corrections.out`, run `20261213-084401-070328`): I 197, V 139, B 191 (144 screenshots), the same counts as after Phase 5. Its tests are unchanged.
- **Phase 3 gate:** **PASS** (`tests/results/phase3-regression-after-phase5-corrections.out`, run `20261213-084504-811874`): U 97, W 160, K 84 (76 screenshots). Its tests are unchanged (only the shared test frame, see below); U9 still checks the earlier safe-return rules against the corrected `safeReturn`.
- **Phase 2 gate:** **PASS** (`tests/results/gate-phase2-regression-after-phase5-corrections.out`, run `20261213-084553-1b9cfe`): R 158, A 171, B 115, C 113, D 38 (33 of 33 mutations caught), E 28. Its test files are unchanged except the test frame of `tests/http-test.sh` (suite E).

### Re-run of the independent audit's suites
The audit's four suites (AW, AC, AP, AB) were run again, unchanged, on a fresh copy of the corrected code (audit run `20261213-085944-cf2175`): 314 passed, 7 failed (the audit: 254 / 67). AW-S13 (F-02), AW-F85 (F-03) and all 76 worst-case views (F-04) now pass. The 7 remaining failures are checks built on the old behaviour: AC-C01-1/2/3, AW-C01w and AC-C05 can no longer force their overlap because the corrected Edit Item waits before it takes the part (both saves end correctly), AB-chips expects one chip to stick out (none does), and AP-92 checks the page against the old documented 30. Details, and the one slower page (model page with 3,000 parts: 471 ms, was 382 ms, because it now checks every candidate), in `docs/PHASE5_CORRECTIONS.md`, section 6.

### Test frame
`tests/phase3-web.sh` (the temporary web server of the Phase 3, 4 and 5 page and browser suites) and `tests/http-test.sh` (Phase 2 suite E) started XAMPP's Apache with its own `htdocs` folder, so they always tested `C:\xampp\htdocs\rencille`. They now also map `/rencille` to the project folder the script belongs to (an Apache `Alias` with the same options as XAMPP's `htdocs`). For the installed project this is the same folder; for the review copy it makes the gates test the copy instead of the installed project. No test checks or limits were changed.

### Found and fixed during the correction work
- **F-04, one more place** (run `20261213-083447-becfb5`, X: 4 failures): the "All <brand> models" button on the model's page still widened the page at 360 and 768 px with the 60-character brand. The audit's list of selectors did not name it. Added `.model-card .btn` to the CSS block; run `20261213-083600-0c1a33`: X 224 / 224.
- **Test data clash** (run `20261213-083311-e4315e`, P: 2 failures): P20's parts were first named "F01 part A1", which genuinely mentions model `A1` of P21, so P21 found 3 mentions instead of 2. P20's parts were renamed; not an application fault. Run `20261213-083339-6ab627`: P 160 / 160.
- Development runs of single suites (exit 2, "DEV RUN") are listed in `tests/results/phase5-corrections-found-during-development.out`.

### Not changed
- No database change (no migration; `database/*.sql` and `docs/DATABASE.md` unchanged); no data changed; no account or privilege changed.
- No other finding of the audit (F-06 to F-12, informational) was addressed: outside the authorized scope.
- No new feature; Phase 6 was not started.

---

## Phase 5: cellphone compatibility management (2026-12-11)

**Environment:**
- Same PC and versions as Phase 4: MariaDB 10.11.16, PHP 8.5.12, Google Chrome 158.0.8127.108 (headless). I started MariaDB on 127.0.0.1 for the tests.
- Pages were tested through a **temporary** XAMPP Apache on 127.0.0.1:8099 in test mode.
- As instructed:
  - `setup.bat` was **not** run;
  - `app/config.php` does not exist;
  - the real `rencille` database was not created;
  - no other database or account was changed (every gate compares the whole server before and after).
- The owner's Apache (port 80) was not running. I did not start it; the tests never use it.
- No database change in Phase 5 (no migration; `docs/DATABASE.md` unchanged). The tables `phone_brands`, `phone_models` and `item_compatibility` from Phase 2 are used as they are.

**How to run:** with MariaDB running, from Git Bash: `bash tests/run-phase5.sh`. Exit status 0 means the gate passed. Output goes to `tests/results/runs/<run>/`: `P.out`, `Q.out`, `X.out` and `screenshots/`.

### Final gate run: PASS (`tests/results/phase5-gate.out`, run `20261211-155408-109d93`)

| Suite | What | Result |
|---|---|---|
| P | The classes directly, on a fresh test database, as the daily account (`root` only where a check needs it): starting data, name cleaning and other names, whole-word mentions, brands, models, links (several models at once, notes, duplicates, invalid requests), "not registered" suggestions, search, adding a model from the part, deleting, the Phase 4 protections with real links, two changes at the same moment, and at the end the exact list of links in the database | **127 / 127** |
| Q | Every new page through the temporary web server, like a browser **with JavaScript off** (cookies, forms, redirects): login and CSRF on every new page and form, every form with and without errors, checklist D through the pages, archived parts, escaping, the JSON endpoint, bad parameters, page times with about 2,000 models and 40,000 links, no PHP errors | **182 / 182** |
| X | Every new page in headless Chrome at 360, 768, 1280 and 1920 px, dark and light, with the Phase 3 K checks (no sideways scroll, no browser errors, contrast WCAG AA, labels and names, one `h1`); plus the pages used like a person **with JavaScript on**: results while typing, ticking models across searches, New brand…, Register, Edit note, Remove, deleting a model | **147 / 147**, 116 screenshots |
| Gate | Resources left after cleanup: 0. Other databases (2), accounts (7) and privilege tables unchanged; the guarded database absent before and after. `app/config.php` absent before and after; `storage/sessions` and the app log untouched | **PASS** |

### Checklist D (PLAN.md Section 13): where each item is tested

In the test titles, "D1" to "D9" are these checklist rows; "decision D8" and "decision D9" are the approved decisions of PLAN.md Section 0 (other names; starting data).

| ID | Test | Where | Result |
|---|---|---|---|
| D1 | Add brand, model, duplicate model in the same brand | P3, P4, Q4, Q5, X2 | Added (names stored cleaned). `APPLE` and ` apple ` refused: "A brand named "Apple" already exists."; "iPhone 11" again in Apple, also with extra spaces, refused: "Apple already has a model named "iPhone 11"."; the same model name in another brand allowed. Also refused: empty names, 61-character brand, 101-character model, other names over 255 characters, control characters, a brand or model that does not exist, a rename or move onto an existing name |
| D2 | Link LCD to iPhone 11 and iPhone 11 Pro | P5, Q6, X3 | Both linked in one save and listed on the item with brand and note. In the browser: typing `11` lists both without reloading, ticked models stay chosen while searching again (`sm-a12` adds Galaxy A12), "Do not link" removes one, Link saves both |
| D3 | Link the same pair again | P6, P17, Q7, X3 | Refused: "Apple iPhone 11 is already registered as compatible with this part. Nothing was linked." A save with one new and two linked models links nothing and names both. The database refuses the pair too (primary key, 1062). Two saves of the same pair at the same moment: one link, the other "already registered". In the browser, linked models are shown "Already linked" and cannot be ticked |
| D4 | Link two parts to iPhone 11; open the model page | P8, Q11, X5 | Both parts listed under "Registered compatible parts" with subcategory, stock and retail price; the model counts 2 parts |
| D5 | Edit the link note; remove the link | P9, Q10, X6 | Note changed, cleared (stored as no note), too long refused; removed after its confirmation page; the part and the model are kept; removing again refused |
| D6 | Try to link a RAM item (specifications category) | P10, Q6, Q8 | Refused through every way in (Link, Add model and link it, Register, Edit note): "Only cellphone parts can be linked to phone models. …"; no brand, model or link left behind. The RAM item's page has no panel. Archived parts: links shown, not changeable ("Restore it first"); after Restore they can be linked again (P10, Q13) |
| D7 | "iPhone 12 Battery" not linked; open model iPhone 12 | P11, Q11, X5 | Only under "Mentioned but not registered", not under the registered parts; also `IPHONE12 Pro` and a model number `iPhone 12 / A2403`; not `iPhone 1 frame`, archived parts or specification items. Viewing, searching and suggesting linked nothing. Register opens a confirmation page; only after confirming is it linked, and it moves to the registered list |
| D8 | Delete a model with links / a brand with models | P14, P17, Q12, X7 | The confirmation page lists every linked part; after confirming, its links and then the model are deleted and the parts kept. A delete whose list of parts is out of date (a link added meanwhile) is refused and the page shown again. A brand with models: refused, its models listed. The database refuses both too (foreign keys, 1451). A link save and a model delete at the same moment: exactly one wins, and a link is never left without its model |
| D9 | Search by other name `SM-A125F` | P12, Q11, X5 | Finds Samsung Galaxy A12 (any capitals; `A125` too) and opens its page with its parts. Several words must each match brand, name or other names; `11` finds iPhone 11, iPhone 11 Pro and Redmi Note 11 with the exact name first; `%`, `_` and SQL-like text are plain text |

**Also tested:**
- Decision D9 (starting data): a new installation has 0 brands, 0 models and 0 links, and the pages say so (P1, Q2, X1). Decision D8: other names are split at `,`, `;` and line breaks; empty and repeated entries and the model's own name are dropped (P2).
- **Never assumed** (owner requirement 10): at the end of P, the links in the database are exactly the three the test made on purpose (P18). Viewing a model page with suggestions, searching, and opening a Register page linked nothing (P11, Q11, X5); every link needs the owner's POST with the CSRF token.
- Every new page needs a login (Q1: 15 addresses, and 5 POSTs with a valid form token but no login); the JSON endpoint answers 401. Every new form refuses a POST without the right CSRF token (Q3: 5 forms × missing and wrong token; all 10 refusals logged).
- Escaping: brand, model, other names, part name and note with HTML in them are shown as text on 12 pages and in the JSON (`<` written as `\u003C`) (Q14).
- Bad parameters: arrays instead of text, invalid UTF-8, a NUL byte, 300- and 500-character searches, unknown ids and actions: an answer or a 404, never a PHP error (Q15). An outside return address is ignored.
- "Model not in the list?" adds a model, and if needed a new brand, and links it in one save; an existing brand or model is refused with a pointer to the right place; a refused save leaves nothing behind (P13, Q9, X4).
- The Phase 4 protections with real links: the cellphone category's detail type cannot change while its items have links; a linked part cannot be moved into a specifications subcategory, also when the form's check is skipped (the save itself checks inside its transaction) (P15). Deleting a part removes its links, the models stay (P16).
- **Inactive items** (the "Phase N" entries) are exempt from WCAG contrast and reported separately: lowest 2.69:1, as in Phases 3 and 4.
- **Screenshots:** all 116 are in `tests/results/runs/20261211-155408-109d93/screenshots/`; a selection of 28 is in `docs/screenshots/phase5/`. File names are `<page>-<width>-<theme>.png`. Pages: Brands & Models (empty, with models), the brand and model forms (also with errors), the item page's panel (empty, picking models while typing, with links), the Add compatible models page with an error, Search by Phone Model (empty, typing, results, a model's page, with "Mentioned but not registered"), the Register, Edit note and Remove confirmations, deleting a model, a brand that cannot be deleted, the dashboard.

### Page times (Q16, PLAN.md Section 3: under 1 second)

With 2,008 phone models (50 generated brands × 40 models, plus the test's own), 40,494 links and 5,007 items (added in 2.3 s), through the temporary web server, median of 3 (run `20261211-155408-109d93`):

| Page | Time |
|---|---|
| Search by Phone Model: empty; `perfmodel` (2,000 matches, 100 shown); other name `CODE17`; a brand with 40 models | 37, 73, 26, 24 ms |
| Model page with 510 registered parts / a model that about 125 part names mention (the "not registered" list full: 50 shown) | 137 / 135 ms |
| Brands & Models: all brands / a brand with 40 models | 38 / 23 ms |
| Delete confirmation of the model with 510 parts | 23 ms |
| Item page of a part linked to 9 models (its suggestions check all 2,008 models) / with a model search | 61 / 62 ms |
| Add compatible models page with a search | 45 ms |
| JSON for the picker (at most 30 models): `perfmodel 1` / `code` for a part (its linked models marked) | 19 / 40 ms |
| Dashboard / item list (Phase 3 and 4 pages, with this data) | 21 / 29 ms |

The slowest page is a model's page with 510 parts (137 ms), well under the 1-second limit.

### Regression: the Phase 4, 3 and 2 gates
All three were run after the Phase 5 code was complete; the code has not changed since (afterwards only test titles in the Phase 5 test files and the documents changed).
- **Phase 4 gate:** **PASS** (`tests/results/phase4-regression-after-phase5.out`, run `20261211-153911-9cc96d`): I 197, V 139, B 191 (144 screenshots). One change to its tests: V's check of the cellphone part's page expected the inactive "Phase 5" panel; it now expects the working model search (`id="model-find"`).
- **Phase 3 gate:** **PASS** (`tests/results/phase3-regression-after-phase5.out`, run `20261211-154016-517734`): U 97, W 160, K 84 (76 screenshots). Its tests are unchanged.
- **Phase 2 gate:** **PASS** (`tests/results/gate-phase2-regression-after-phase5.out`, run `20261211-154108-7f71f9`): R 158, A 171, B 115, C 113, D 38 (33 of 33 mutations caught), E 28. Its test files are unchanged.

### Found and fixed during Phase 5

**In the application:**
1. **Deleting a model was always refused** (found by suite Q in run `20261211-153256-1728ed`: 7 failures). `compatibility/model-delete.php` checked the list of shown parts (`seen`) with one regular expression containing `{0,9999}`; PCRE refused to compile it ("regular expression is too large"), so every delete was treated as "the parts changed" and a PHP warning was written to the log. The list is now split at the commas and each id checked on its own (at most 500,000 characters). Run `20261211-153331-0fcb4b` shows the same 7 failures: my first correction had **not** been saved (the editor refused it because I had not opened the file first) and I ran the suite before noticing. After the correction was really in place, run `20261211-153355-da7610`: Q 182/182.
2. **Layout faults seen in the screenshots** (run `20261211-153542-b2568c`; its automatic checks had all passed):
   - on phones an empty bordered box showed under the model search (the results area held only white space, so the CSS `:empty` rule did not apply; the border is now drawn only when the area has content);
   - the search field's placeholder was cut off at 360 px; it is now "e.g. 11 or SM-A125F";
   - in the live list on Search by Phone Model, the brand and the model name could wrap onto separate lines; they now stay together.

   Run `20261211-153656-e95dc4` shows the pages after these corrections.

**In the new tests** (corrected before the final run; none was an application bug):
- P2 (run `20261211-152902-f79e36`): the check expected `a.*` not to be found in `a.b`. By design, punctuation separates words, so `a.*` is the word `a` and is correctly found. The check now tests the rule itself: regular-expression characters are only separators (`.*`, `(` and `\` alone match nothing; `A (1) B` is found in `Cover A(1)/B case`).
- P4: the "other names over 255 characters" data was shortened by the removal of repeated entries, so it did not test the limit; it now uses 40 different codes. P14 expected "Apple still has 3" models where the test had made 2. P18 checked "at least" the expected links; it now checks the exact list.
- After the first passing gate run (`20261211-153810-b5264c`), I corrected only test titles, then ran the gate again (`20261211-155408-109d93` is the final run):
  - Q16's title said 20,000 links where the data has about 40,000, so its check now requires at least 40,000;
  - titles that meant the decisions D8 and D9 now say "decision D8/D9", so they are not confused with checklist rows D8 and D9;
  - one P12 title showed `$limit` literally.

`tests/results/phase5-found-during-development.out` summarises these runs; each run folder keeps its full outputs.

### Notes
- **Confirmation pages instead of modals** for Register, Edit note, Remove, Delete brand and Delete model: see PLAN.md, Phase 5 "As built". They work without JavaScript.
- **Suggestions are a whole-word text match**, not knowledge of which parts fit. A part named with an abbreviation the owner did not enter as an other name (for example `IP11 LCD` without `IP11` on the model) is not suggested. A model's page also suggests parts for longer names that contain it ("iPhone 11 Pro LCD" on the iPhone 11 page). This is why suggestions are only listed and never linked.
- **The item page's suggestions** read every phone model not yet linked to the part and check it in PHP (2,008 models: 61 ms, see Q16). With far more models this grows in proportion; it can be limited the same way as the model page's suggestions if needed.
- **Test password:** made at random by each suite and kept in its memory only (`test_password()` in `tests/lib.php`), since the repository cleanup of Phase 10. The runs recorded here still used a fixed text, for test databases that were deleted at the end of each run.

### Not tested in Phase 5
- **The real installation.** All pages were tested in test mode on freshly installed test databases.
- **Other browsers.** Only Chrome.
- **Two people at once.** There is one administrator. Two saves at the same moment were tested with two processes (P17: the same pair linked twice; a link and a model delete).
- **Screen readers and keyboard-only use.** Checked automatically only (labels, names, one `h1`, contrast), as in Phases 3 and 4.

---

## Phase 4: inventory and category management (2026-12-11)

**Environment:**
- Same PC and versions as Phase 3: MariaDB 10.11.16 and PHP 8.5.12. I started MariaDB on 127.0.0.1 for the tests.
- Pages were tested through a **temporary** XAMPP Apache on 127.0.0.1:8099 in test mode, and in Google Chrome 158 (headless).
- As instructed:
  - `setup.bat` was **not** run;
  - `app/config.php` does not exist;
  - the real `rencille` database was not created;
  - no other database or account was changed (every gate compares the whole server before and after).
- **The owner's Apache (port 80) was not running** during the Phase 4 tests. It was running before this work was interrupted (see "Interruption" below) and had stopped when I resumed. I did not stop it, and I did not start it again. The tests never use it.

**How to run:** with MariaDB running, from Git Bash: `bash tests/run-phase4.sh`. Exit status 0 means the gate passed. Output goes to `tests/results/runs/<run>/`: `I.out`, `V.out`, `B.out` and `screenshots/`.

### Final gate run: PASS (`tests/results/phase4-gate.out`, run `20261211-144622-2da0ae`)

| Suite | What | Result |
|---|---|---|
| I | The classes directly, on a fresh test database, as the daily account (`root` only where a check needs it): peso parsing and arithmetic, field rules, identity and name keys, saving, editing, archiving, restoring and deleting items, item codes and the code registry, duplicates and similar items, two saves at the same moment, categories, inactive categories, the phone-link rules, the item list (search, filters, sorting, pages, totals) | **197 / 197** |
| V | Every new page through the temporary web server, like a browser (cookies, forms, redirects): login and CSRF on every new page, the forms with errors and without, duplicates and similar items through the forms, escaping, item page, list, edit, archive, restore, delete, categories, the JSON endpoint, page times with 10,000 items and 100,000 movements, no PHP errors | **139 / 139** |
| B | Every new page in headless Chrome at 360, 768, 1280 and 1920 px, dark and light, with the Phase 3 K checks (no sideways scroll, no browser errors, contrast WCAG AA, labels and names, one `h1`); plus the forms used like a person (below) | **191 / 191**, 144 screenshots |
| Gate | Resources left after cleanup: 0. Other databases (2), accounts (7) and privilege tables unchanged; the guarded database absent before and after. `app/config.php` absent before and after; `storage/sessions` and the app log untouched | **PASS** |

### Checklists B and C (PLAN.md Section 13): where each item is tested

| ID | Test | Where | Result |
|---|---|---|---|
| B1 | Add an item with all fields, opening quantity 3 | I6, V4, B W4 | Saved with code `PC-00001`, quantity 3; one opening movement (+3, 0 → 3, at capital price, today, by the owner); one initial price row. In the browser: Save item opens the new item's page with "Item PC-00001 … was added with an opening stock of 4 pc." |
| B2 | Opening quantity 0 | I6, V4 | Saved; no movement; initial price row |
| B3 | A code already in use, in other capitals | I7, V5 | Refused with the name of the item using it; a save that skips the check is refused by the database |
| B3a | Exact duplicate (other capitals, extra spaces, blank lines in the specifications; also archived) | I8, V5, B W8 | Refused with the existing item named; for an archived match, Restore is offered; a save that skips the check is refused by the identity key |
| B3b | Same name, different brand, model number, subcategory or specifications | I9, V5 | Not a duplicate; listed as similar; saved only with the tick "This is a different item" |
| B3c | `iPhone11 LCD`, `Iphone 11 LDC`, same brand + model number | I10, V5, V10, B W8 | Listed as similar (live while typing, and on save); not saved without the tick; `Iphone 11 LDC` in another subcategory and `iPhone 12 LCD Pro` are not similar |
| B3d | Two saves of the same item at the same moment | I11 | Two processes started at the same instant (`tests/phase4-race.php`): one saved, the other refused as an exact duplicate; one item, one movement, one code used. Two different items saved at once get different automatic codes |
| B3e | Re-using a deleted item's code (`CP-00007`, `cp-00007`, ` CP-00007 `) | I12, V5 | Refused every time, naming the item that first used it; also refused by the database |
| B3f | Automatic codes after a typed `CCTV-00003` | I13 | `CCTV-00002`, then `CCTV-00004`, `CCTV-00005` |
| B3g | Changing an item's code | I14, I17, V7, B W9 | The edit form shows the code as read-only text, not as a field; a code, price or quantity sent anyway is ignored (V7); direct SQL is refused by the trigger, also a change of capitals only |
| B3h, B3j | Changing the code registry directly | I15 | Daily account: INSERT, UPDATE, DELETE, TRUNCATE, DROP TABLE, DROP TRIGGER and removing `fk_items_code` all denied. Even `root`: DELETE and UPDATE refused by the triggers, TRUNCATE refused (foreign key) |
| B3i | A save that fails does not use up its code | I16 | The refused save's typed code was not reserved; the next save can use it |
| B4 | Missing name/subcategory; negative or text prices; quantity −1 | I4, V3, B W8 | An error under each field (422), nothing saved; also: arrays instead of text, a subcategory that does not exist, specifications on a cellphone part, bad code formats (`CP 0003`, full-width digits, `AB_1`, 21 characters…) |
| B5 | `1,500.50`, `1500`, `1,50` | I1, V3, B W3 | 1500.50, 1500.00, refused ("misplaced comma"); the live profit agrees with the server |
| B6 | Edit details | I17, V7, B W9 | Saved; code, quantity and prices unchanged; no stock or price history written; an archived item cannot be edited |
| B7 | Archive with quantity > 0 / 0; restore | I18, V8, B W10 | Refused (also by the database) / archived and hidden from the list / back in the list |
| B8 | Delete with only opening stock / with other history | I19, V8, B W10 | Deleted with its opening movement and initial price, code still reserved / refused, archive offered (also for an item with a price change) |
| C1 | New main category with code and detail type | I5, V9 | Offered in Add Item once it has a subcategory; same name or code refused |
| C2 | Subcategory: new / same name in the same category / in another | I5, V9, B W11 | Added / refused / allowed |
| C3 | Delete a used / unused subcategory | I20, V9 | Refused, "Move all items" offered (all or nothing; refused when items would become duplicates or lose their specifications) / deleted |
| C4 | New item in the new category | I5 | Code with the new prefix: `TL-00001`, `TL-00002` |

**Also tested:** every new page needs a login (V1; the JSON endpoint answers 401) and refuses a POST without the right CSRF token (V2: 7 forms, each without a token and with a wrong one; all 14 refusals logged). A12 escaping: names with `<script>` and `<b>` are shown as text in the list, item page, forms and the live similar list (V6, B W6 and W8); the JSON endpoint escapes `<`, `>` and `&`; quotes and `%`/`_` in searches are plain text (I23, V6). Inactive categories and subcategories (I21). Phone-model links block a detail-type change or a move that would hide them (I22, with links added directly in the database, since the link pages arrive in Phase 5).

### B: the forms in the browser
- **Add Item while typing:**
  - choosing a main category leaves only its subcategories and shows its next code (`Automatic: PC-00001`);
  - switching category clears a subcategory of another category;
  - specification categories show Specifications and Compatibility notes; cellphone parts show the Phase 5 note instead, with a warning if specifications were already typed;
  - live profit: `1,500.00` and `1,800.50` give ₱300.50; `PHP 1,000` and `₱1,250.5` give ₱250.50; `1,50`, `12.345`, `-5` and `abc` give no figure; retail below capital gives −₱500.00 in red with a warning;
  - a typed code is shown in capitals.
- **Saving from the browser** (B1, opening stock 4), **the similar-items warning** appearing while typing at every width and theme, **the server's duplicate refusal**, **the edit form** (no code, price or quantity fields), **archive, restore and delete** by pressing their buttons, **the history tabs**, **the list filter** (the category narrows the subcategory list), **adding a subcategory**.
- **Pages:** item list (empty, with items, filtered, nothing found, low stock), Add Item (empty, negative profit, similar items, errors, duplicate), item page (specifications, cellphone part, negative profit, archived), edit, archive and delete confirmations (allowed and blocked), not found, categories, category and subcategory forms, move-and-delete, dashboard with items.
- **Inactive items** (the "Phase N" entries) are exempt from WCAG contrast and reported separately: lowest 2.69:1, as in Phase 3.
- **Screenshots:** all 144 are in `tests/results/runs/20261211-144622-2da0ae/screenshots/`; a selection of 28 is in `docs/screenshots/phase4/`. File names are `<page>-<width>-<theme>.png`.

### Page times (V11, PLAN.md Section 3: under 1 second)

With 10,006 items, 100,004 stock movements and 10,006 price rows (added in 3.4 s), through the temporary web server, median of 3:

| Page | Time |
|---|---|
| Item list (default; by profit; search `perf item 77`; `ddr4` + low stock + 100 per page; all items by last change, page 200) | 76, 58, 63, 67, 62 ms |
| Item page / edit form / add form | 73 / 11 / 12 ms |
| Categories | 33 ms |
| Live similar-items check (JSON) | 23 ms |
| Archive / delete confirmation | 10 / 10 ms |
| Dashboard (Phase 3 page, now with 10,000 items) | 439 ms |

The dashboard is the slowest page and still under the 1-second limit. Its totals add up all 100,000 movements; that is the place to optimise if the data grows far beyond this.

### Regression: the Phase 3 and Phase 2 gates
- **Phase 3 gate:** **PASS** after all changes (`tests/results/phase3-regression-after-phase4.out`, run `20261211-144532-7476ab`): U 97, W 160, K 84 (76 screenshots). Two changes to its tests:
  - U1 now expects the real minus sign in `−₱20.00` (Phase 4 shows negative amounts with U+2212);
  - U5 has 2 new checks for the login-lock fix below (95 → 97).
- **Phase 2 gate:** **PASS** after all changes (`tests/results/gate-phase2-regression-after-phase4.out`, run `20261211-144753-b644e3`): R 158, A 171, B 115, C 113, D 38 (33 of 33 mutations caught), E 28. Its test files are unchanged. While it ran I only edited documents and copied screenshots; no code changed.

### Found and fixed during Phase 4

**In the application:**
1. **Login lock (Phase 3 code).** The Phase 3 gate, run again after the Phase 4 changes, failed once in W A5: the 5th wrong password got 401 instead of 429 (run `20261211-144139-2f85cb`). The cause:
   - the test's administrator was created and the first wrong login made within the same second;
   - `attempted_at` and `password_changed_at` have whole seconds only;
   - only failures with `attempted_at > password_changed_at` counted, so that failure was not counted.

   In real use, a wrong login in the same second as setup, a password change or a reset did not count towards the lock. Fixed in `UserService`: setup, change and reset store the highest `login_attempts.id` in the settings row `login_failures_after_id`, and only failures with a higher id count. The time condition stays as a second check (now `>=`). No schema change; 5 failures and 15 minutes are unchanged. U5 has 2 new checks with everything in one second: 5 failures after a reset lock; 3 before and 3 after do not.
2. **Contrast below WCAG AA.** Bootstrap's grey and red outline buttons (Cancel, Archive, Delete, Clear, Back to the item) were 3.94–4.32:1 on the RENCILLE backgrounds in both themes, and the "In stock" badge was 4.37:1 in light mode. They now have theme colours (`app.css`).
3. **The item list scrolled sideways at 360 px.** The hidden "Actions" header text is positioned absolutely, so it escaped the table's scroll box and widened the page, and the table was wider than a phone. Fixed:
   - `.table-responsive` is positioned, so that text stays inside the box;
   - below 576 px the retail price moves under the item name;
   - the view/edit icons show from 768 px (the name already links to the item page).
4. **Smaller layout faults seen in the screenshots:**
   - "Sort by" was cut off on phones;
   - the model-number field sat lower than Brand and Unit at 1280 px;
   - the Main category name was cut off;
   - "(optional)" looked different on the text areas;
   - the duplicate message wrapped away from its icon;
   - the two history tabs did not fit on one line at 360 px.
5. **Tabs in multi-line fields** (specifications pasted from a spreadsheet) were refused as control characters. They now become spaces (I2).

Runs `20261211-141458-4c76bf` and `20261211-142102-22b947` show the failures from points 2 to 4 and the test errors below; `tests/results/phase4-found-during-development.out` summarises them.

**In the new tests** (corrected before the final run; none was an application bug):
- I23: no test item had more than 5 units, so "in stock" was empty; the cable item now has 20.
- V: three expectations used wrong names (`Iphone 11 LDC (Incell)`, the RAM's original name, and the delete link).
- V6: the editor turned the escaped `<script>` I was looking for into `<script>`, so the check contradicted itself. The needle is now built from parts.
- B: a query used `item_codes.item_code`; the column is `code`.
- B: the similar-items screenshot typed a name 3 characters away from the existing one; the rule allows 2, so the app correctly showed no warning. A new check at every width caught this; the name now differs by 1.
- `assets/js/item-form.js`: my own script for writing `\u` escapes wrote them doubled (`\\u00a0`), which would have broken the money parsing. I found it before any test ran and corrected it; B W3 now checks the parsing in Chrome.

### Interruption of the work session (2026-12-11, 11:33 to 14:04)
- The previous work session ended unexpectedly while my MariaDB process was running. The process ended without a clean shutdown; the last log entry before restart is its start at 11:33:17.
- At 14:04:04 I started MariaDB again. Aria recovery and InnoDB crash recovery completed with no errors.
- I then checked: the other databases (`phpmyadmin`, `test`) and all 7 accounts were as before; no test resources were left; the first gate runs after it compared the whole server before and after.
- The owner's Apache (two `httpd.exe` processes) was no longer running when I resumed. I did not stop it and have not started it.

### Notes
- **Item images** are not part of the approved plan (`docs/PLAN.md`, `docs/DATABASE.md`), so none were built. A proposal for separate approval is in PLAN.md, Phase 4 "As built".
- **Confirmation pages instead of modals** for archive and delete: see PLAN.md, Phase 4 "As built".
- **Test passwords:** made at random by each suite and kept in its memory only (`test_password()` in `tests/lib.php`), since the repository cleanup of Phase 10. The runs recorded here still used a fixed text, for test databases that were deleted at the end of each run. The Phase 3 runs' `U.out` and `W.out` show temporary passwords made for test databases that were deleted too.

### Not tested in Phase 4
- **The real installation.** All pages were tested in test mode on freshly installed test databases.
- **Other browsers.** Only Chrome.
- **Two people editing the same item at once.** There is one administrator. If the same item is edited in two browser tabs, the later save wins. The identity key still prevents duplicates.
- **Phone-model links through the pages.** The link pages arrive in Phase 5. The rules that protect links were tested with links added directly in the database (I22).
- **Screen readers and keyboard-only use.** Checked automatically only, as in Phase 3.

---

## Phase 3: authentication and dashboard (2026-12-11)

**Environment:**
- Same PC: MariaDB 10.11.16 and PHP 8.5.12. I started MariaDB on 127.0.0.1 for the tests and shut it down cleanly afterwards.
- Pages were tested through a **temporary** XAMPP Apache on 127.0.0.1:8099.
- Browser: Google Chrome 158.0.8127.108 (headless).
- The owner's Apache (port 80, started from the XAMPP Control Panel) was running the whole time and was not touched.
- As instructed:
  - `setup.bat` was **not** run;
  - `app/config.php` does not exist;
  - the real `rencille` database was not created;
  - no other database or account was changed (the gate compares the whole server before and after).

**How to run:** with MariaDB running, from Git Bash: `bash tests/run-phase3.sh`. Exit status 0 means the gate passed. Output goes to `tests/results/runs/<run>/`: `U.out`, `W.out`, `K.out` and `screenshots/`.

**Test mode for web pages** (`tests/phase3-web.sh`):
- The temporary Apache gives each request the test database name (`SetEnvIf`). Only a request carrying the header `X-Rencille-Normal-Mode: 1` runs in normal mode, which is how the "not set up yet" page is tested.
- Sessions and the app's PHP error log go into a temporary folder registered to the test run, never into `storage/`. `app/Core/Web.php` refuses test mode without such a folder.
- The Phase 2 safety rules apply unchanged: each run uses its own registry; cleanup removes only what the run provably created; the whole server is compared before and after.

### Final gate run: PASS (`tests/results/phase3-gate.out`, run `20261211-104339-e5f9e8`)

| Suite | What | Result |
|---|---|---|
| U | Classes directly, on a fresh test database, as the daily account: peso formatting, field validation, first-run setup and the one-administrator rule, password check and rehash, throttling (with backdated attempts), password change and reset, settings, dashboard figures against hand-computed totals, CSRF check, safe return addresses | **95 / 95** |
| W | Every page through the temporary web server, like a browser (cookies, forms, redirects): checklist A1–A13, security headers, cookie flags, settings, account, theme, private files | **160 / 160** |
| K | Every page in headless Chrome at 360, 768, 1280 and 1920 px, dark and light: no sideways scroll, no console, script or CSP errors, text contrast WCAG AA, labels and names, one `h1`; plus the menu on phones and tablets | **84 / 84**, 76 screenshots |
| Gate | Resources left after cleanup: 0. Other databases (2), accounts (7) and privilege tables unchanged; the guarded database absent before and after. `app/config.php` absent before and after; `storage/sessions` and `storage/logs` untouched; no test Apache left running | **PASS** |

### Checklist A (PLAN.md Section 13): where each item is tested

| ID | Test | Where | Result |
|---|---|---|---|
| A1 | First run opens setup; create the administrator | W A1 (also in the browser, K2) | Errors per field (422); valid details create the administrator, log in with a **new** session ID and open the dashboard; only a bcrypt hash is stored |
| A2 | setup.php again; a second user through SQL | W A2, U3 | 403 "Already set up", also for a submitted form; the database refuses a second row (duplicate `singleton`) |
| A3 | Login with the right details | W A3 | New session ID; goes to the page that was asked for; last login recorded; a login form without the CSRF token is refused |
| A4 | Wrong password; unknown username | W A4, U4 | Both 401 "Wrong username or password."; the two pages are byte-identical apart from the typed username; an unknown username takes as long as a wrong password (a full bcrypt check) |
| A5 | 5 wrong attempts | W A5, U5 | 5th: 429 "Too many failed login attempts. Try again in 15 minutes."; the **right** password is refused too, also from a new session. U5 checks the time limits with backdated attempts (window, lock end, success resets, reset lifts the lock) |
| A6 | Logout, then Back / open a page | W A6 | Logout is POST-only with the token (a link does nothing); the old session cookie no longer works and its file is deleted |
| A7 | Every page while logged out | W A7 | Every page redirects to the login page with an empty, uncacheable body; POSTs to settings, password and account change nothing |
| A8 | Idle past the limit | W A8, W3 | 29 minutes: still logged in; 31 minutes: logged out with the reason. After changing the limit to 10 minutes, 11 idle minutes log out (the test edits the last-activity time in the test server's session file) |
| A9 | POST without or with a wrong CSRF token | W A9 | 403 "This form has expired … Nothing was changed." for: no token, empty, wrong, a list, another session's token, a foreign `Origin`, `Origin: null`, `Sec-Fetch-Site: cross-site` and `same-site`; also for logout and the theme switch |
| A10 | Change password: wrong current / too short / mismatch / same / ok | W A10 | Each refused with its message, nothing changed; then success: this login continues with a new session ID, the other open login ends, the old password stops working |
| A11 | Private files | W A11 | 403 for `app/` (config, classes, views), `storage/` (backups, sessions, logs, test credentials), `database/`, `tools/`, `tests/`, `docs/`, `README.md`; an unknown page is 404 |
| A12 | `<script>` in names; `' OR 1=1 --` | W A1, W3, W A4 | A full name and a business name containing `<script>alert(1)</script>` are shown as text; `' OR 1=1 --` at login is refused like any wrong login. (Item search arrives in Phase 8.) |
| A13 | reset-password.bat | W A13 | Anything but YES, or no answer: "Cancelled. Nothing was changed." The `.bat` with YES prints a temporary password; open logins end; the old password stops working and the lock is lifted; the temporary password logs in, and every page then sends to "Choose a new password" until one is chosen |

**More checks in W:**
- Every page sends:
  - CSP (`'self'` only);
  - `X-Frame-Options: DENY`, `nosniff`, `Referrer-Policy: same-origin`;
  - `Cross-Origin-Opener-Policy: same-origin` and `Cache-Control: no-store`;
  - no `X-Powered-By`.
- The pages contain no inline scripts, inline styles or event attributes.
- The session cookie is `HttpOnly`, `SameSite=Strict`, limited to `/rencille/`, and ends when the browser closes. A session ID chosen by someone else is not accepted.
- Static files are served with their types, `nosniff` and `X-Frame-Options`.
- Without `app/config.php`, every page shows "Not set up yet" (503) with the setup steps, sets no cookie and writes no session file.
- Settings:
  - every tab opens;
  - out-of-range values are refused with the typed value kept and marked;
  - valid values are saved;
  - an unknown section saves nothing.
- Account: the current password is required.
- Theme:
  - the switch is saved on the account and in a one-year `HttpOnly` cookie, so the login page matches;
  - an unknown theme means dark;
  - return addresses outside `/rencille/` are refused.
- No PHP warning appeared in any page. The test server's PHP error log holds only the refused CSRF posts, exactly as many as the test made.

### K: interface (checklist K)

- **What was checked:** for every page, width (360/768/1280/1920) and theme (dark/light):
  - no sideways page scroll;
  - no console errors, script errors, failed file loads or Content-Security-Policy violations;
  - text contrast at least 4.5:1, or 3:1 for large text. It is computed from the colours on screen, including semi-transparent colours and the worst stop of gradients, after CSS transitions have finished;
  - every form field has a label, every button and link has a name, one `h1`, `lang="en"`.
- **Pages:**
  - first-run setup;
  - dashboard, empty and with sample stock;
  - menu opened on phone and tablet;
  - Settings (business, security), My account, Change password;
  - a form with errors;
  - login, and login with an error;
  - "not set up yet".
- **Flows in the browser:** setup was completed by filling in the form and pressing the button; logout used the user menu.
- **Inactive items:** the "Phase N" entries in the sidebar and the disabled quick actions are exempt from WCAG contrast. They are reported separately: lowest 2.69:1.
- **Screenshots:**
  - all 76 are in `tests/results/runs/20261211-104339-e5f9e8/screenshots/`;
  - a selection of 22 is in `docs/screenshots/phase3/`.

  File names are `<page>-<width>-<theme>.png`.

### Phase 2 regression

After the Phase 3 gate, the approved Phase 2 gate was run again, unchanged except for one check: **PASS** (`tests/results/gate-phase2-regression-after-phase3.out`, run `20261211-104438-2dc8a2`). R 158, A 171, B 115, C 113, D 38 (33 of 33 mutations caught), E 28. All other databases and accounts were unchanged; the guarded database was absent before and after; 0 resources were left.

The one changed check is in E2 (`tests/http-test.sh`). It used to expect 403 for `/rencille/` itself, because there was no `index.php` yet. Since Phase 3, `/rencille/` opens `index.php`, which answers 503 "not set up yet" in that normal-mode test. E2 now checks for that, and checks that there is no folder listing on `/assets/`, a folder without `index.php`. That makes E 28 checks instead of 27.

While this gate ran, I edited only documents (`README.md`, `docs/PLAN.md`, and a note in `docs/DATABASE.md` outside the SQL block that A3b compares). No code changed during the run.

### Found and fixed during Phase 3

**In the application:**
1. **The "not set up yet" page created an empty session file** in `storage/sessions` on every visit to an uninstalled system, because the session started before the configuration was read. `Web::start()` now reads the configuration first. W1 checks: no cookie and no file.
2. **The dashboard tables were cramped on phones.** Item names wrapped over 4–5 lines, and the movements table needed sideways scrolling inside its card. Now:
   - the item code sits above the name;
   - the date sits with the movement;
   - "After" is hidden on phones;
   - old prices show as "was …";
   - the two lists sit side by side only from 1400 px.
3. **Settings tabs on phones:** the current tab, for example Password, could be scrolled out of view. `app.js` now scrolls it into view (K6 checks).
4. **The business name from Settings was not shown anywhere.** It now appears under the Dashboard title, escaped (A12 checks).

**In the new tests** (corrected before the final run; none was an application bug):
- PHP turned numeric array keys such as `'12345678'` into integers in two U2 tables, so they now use pairs.
- One U5 expectation was wrong: failures 20 and 11 minutes ago are only 9 minutes apart, so the lock was correct. The case now spans 17 minutes.
- The temporary Apache inherited `RENCILLE_DB_NAME` from the shell. PHP's `getenv()` falls back to the process environment, so the "normal mode" requests were still in test mode. Apache is now started without it.
- The first contrast run measured two colours in the middle of a 0.15 s CSS colour fade, right after the theme switch. The browser test now reloads the page after switching and waits until no transition is running.
- The menu test clicked the sidebar's own close button, which has the same `data-bs-target`, so the menu never opened. It now clicks the menu button and asserts that the menu and backdrop are shown.

### Notes
- **curl warning:** XAMPP's `php.ini` enables the curl extension, which Apache cannot load on this PC. XAMPP's own Apache log already had this startup warning 10 times before Phase 3. This system does not use curl. The web test ignores that one startup line and fails on any other PHP message in the test Apache's log.
- **Refused CSRF posts are logged** as `RENCILLE: refused a POST without a valid CSRF token: <address>` in the app's error log, so an expired form or an attack attempt can be found later.
- **Third-party files:** Bootstrap 5.3.9 and Bootstrap Icons 1.13.2, both MIT licence; their `LICENSE` files are included.
  - Taken from the npm registry tarballs. Each tarball's SHA-512 matched the registry's published integrity value:
    - Bootstrap: `sha512-20cU0rcfw8WdxtVbmfU+xT2EjvVTw9Ror/h1Qvd7DXCujRg8OO9mdBCsmTHdJFf3BuadmBNJtgIuUXsBqSkk/w==`
    - Icons: `sha512-fAU1Ly3dH7hwRg+CB8EZ0Vl0fF80zgXHeUVJyfUOKzoURr+TbwISbCW5tKUoQLERaWYG2emTCybcPbD96hdD1A==`
  - The minified files still name source maps that are not included. Browsers ask for them only when developer tools are open.
  - SHA-256 of the files as stored:
    ```
    9caac977a0af0c2229abd397eee3345899c4020da2a1a0b711c1cc543fe3719d  assets/vendor/bootstrap-5.3.9/css/bootstrap.min.css
    4ad2ad30a7df1fa0a615c4cfeb1aeffbe92019a8dff0262c99464acbd56dca5c  assets/vendor/bootstrap-5.3.9/js/bootstrap.bundle.min.js
    bc0cd18d94c028f1c0b62ec9fdaddcb9921c1e07c29cf52dc7df8cca9daf2488  assets/vendor/bootstrap-5.3.9/LICENSE
    79c99c1a1e0e937f808a58165728b7ed00800f02ef5efcfcd10dfe71464e675d  assets/vendor/bootstrap-icons-1.13.2/bootstrap-icons.min.css
    2b7689746f87e0beeae25338bc021dd2515c2f6f003f3d3d064d878d380b2150  assets/vendor/bootstrap-icons-1.13.2/fonts/bootstrap-icons.woff2
    24929e8a44da027588f833d4e82240ee734bd65bf962b08b0545af58a9ce80fa  assets/vendor/bootstrap-icons-1.13.2/fonts/bootstrap-icons.woff
    0fb3e11bd57e896c5a512afd64864d28a37de45d19835016c87ca1ad19ead969  assets/vendor/bootstrap-icons-1.13.2/LICENSE
    ```

### Not tested in Phase 3
- **The real installation.** `setup.bat` was not run against the real database, as instructed. All pages were tested in test mode on freshly installed test databases. Normal mode was tested only in its "not set up yet" state.
- **Other browsers.** Only Chrome was tested. Edge uses the same engine but was not run; Firefox was not tested.
- **HTTPS.** XAMPP serves `http://localhost`. The `Secure` cookie flag, which is set only over HTTPS, was not exercised.
- **Real waiting.** The 15-minute lock and the 30-minute idle logout were tested with backdated times (database rows, session file), not by waiting.
- **Screen readers and keyboard-only use.** Labels and accessible names were checked automatically. There was no manual screen-reader or keyboard walk-through; a skip link is present.

---

## Phase 2: database and configuration (2026-12-10/11, corrected after the owner's six reviews)

**Environment:** XAMPP on the development PC, MariaDB 10.11.16, PHP 8.5.12. Tested on MariaDB 10.11.16 **only**; MySQL 8 is **not verified** (docs/DATABASE.md Section 10). During the fifth review's final runs the owner's own XAMPP MySQL and Apache were running; the tests used that server and did not stop or reconfigure it. For the sixth review, MariaDB was not running, because the PC had restarted at 07:08. I started XAMPP's MariaDB, bound to 127.0.0.1, for the tests, and shut it down cleanly afterwards with `mysqladmin shutdown`. The owner started Apache from the XAMPP Control Panel at 09:29; the tests did not touch it.

**How to run:** with MariaDB running, from Git Bash: `bash tests/run-phase2.sh`. Exit status 0 = gate passed. Output: `tests/results/runs/<run>/`, containing the registry, the server snapshot and one file per suite. `bash tests/gate-selftest.sh` checks the gate's own pass/fail decisions.

### Safety rules of the tests

1. **A test deletes only what its own run created.**
   - Every run has a registry: `tests/results/runs/<run>/registry.json`, named by `RENCILLE_TEST_REGISTRY`.
   - Before any database, account, credential file, web probe file or temporary folder is created, its name is **claimed** in that registry (`tests/lib.php`, `TestRun`). When the run then creates it, it writes a **creation record** with the resource's identity (see "Ownership" below).
   - Cleanup (`tests/cleanup.php`) removes registered resources only, and only those whose identity matches a creation record. A name that merely looks like a test name (`rencille_test…`) is never deleted.
   - Only test-shaped names can be registered at all. Any other database name, `rencille`, `root`, `app/config.php` or the project folder are refused outright.
   - **Files and folders are checked by full path, not by name** (owner's third review):
     - a credential file `rencille_test*.php` only directly inside `<project>/storage/test-db/`;
     - the web probe `zz-http-probe.html` only directly inside `<project>/`;
     - a test folder only directly inside the system temp folder, named `rencille-test-*`.

     `<project>` is this project, or a project copy that is itself a test folder registered by the same run; suites A and D work inside such copies.
   - **Path forms that could reach somewhere else are refused:** relative paths, network (UNC) paths, `.`/`..` or empty segments, segment names ending in a dot or space (Windows ignores those), and `:` (NTFS streams).
   - **Links and junctions are resolved:** the parent folder is resolved with `realpath` and must really be the approved folder, and an existing file or folder must resolve to itself. A folder whose `storage/test-db` is a junction to somewhere else, or a "test folder" that is really a junction, is refused.
   - **Every entry is checked before anything is removed.** One bad entry in a registry, for example a hand-edited one, makes cleanup stop with an error having removed nothing.
   - **Folder deletion never leaves the folder:** a link or junction inside a test folder is removed as an entry, and its target is kept.
   - **Being listed in `registry.json` is not deletion authority** (owner's fourth and fifth reviews). Two independent checks run before anything is removed, for every entry; one failure stops the whole operation and nothing is removed:
     1. **Integrity (signatures).** Each run has its own random 256-bit key in `registry.key`, a separate file next to `registry.json`. The registry's header, every claim (type, name, claim time), every creation record (type, name, identity, time written) and the closing record each carry an HMAC-SHA256 signature made with that key and the run's id. These are all refused:
        - a claim or creation record added, changed or duplicated by hand;
        - a claim or creation record copied from another run;
        - a creation record for a name the run never claimed;
        - a swapped or missing key file;
        - a changed run id;
        - a hand-made closing record;
        - a registry in the old format 2, which has no creation records.
     2. **Ownership, proven by identity, never by a time** (owner's fifth review). When the run creates a resource, it writes a creation record with the resource's identity at that moment:
        - a file or folder: its NTFS file ID, which is the volume's serial number plus the 64-bit file ID. The file ID includes a counter that changes whenever NTFS reuses the file record;
        - a database: the NTFS file ID of its folder in MariaDB's data directory;
        - an account: a SHA-256 hash of its authentication plugin and password hash. The run's accounts always get a random password;
        - a role (sixth review): a SHA-256 hash of its marker, a privilege on a non-existent database whose name contains 32 random hex digits. Each role the run creates gets its own marker right after `CREATE ROLE`; a role must carry exactly one marker.

        Cleanup removes a resource only if its identity **now** equals one the run recorded. A resource that existed before, or that replaced the run's own one, has a different identity, whatever its times say. Times decide nothing, because:
        - the creation times available have 1-second steps, so "created in the claim's second" cannot tell a resource made just before the claim from one made just after it;
        - any write changes a file's modification time;
        - Windows "file-name tunneling" gives a file re-created within 15 seconds of a deletion the deleted file's creation time.

        **Only the code that created a resource writes its creation record**, and it creates exclusively: a file opened in `x` mode, `mkdir`, plain `CREATE DATABASE`, plain `CREATE USER` and plain `CREATE ROLE`. Each fails if the name exists, and then nothing is created or recorded (a name collision). The installer is a separate program, so its resources are recorded only if all three hold:
        - the resource was **absent** right before the installer ran;
        - it **exists** right after;
        - the installer's own output reports creating it (`Created database 'rencille_test'.`). The installer creates with plain `CREATE` statements and exclusive file creation.

        A resource that already exists before the installer runs must already be proven to be the run's own; otherwise the installer is not run at all.

        **When an identity cannot be read reliably, nothing is removed, and nothing is created where it could not be proven later.** That covers:
        - a drive that Windows (`System.IO.DriveInfo`) does not report as a local NTFS drive: FAT32, exFAT, ReFS, network, removable;
        - another volume mounted inside the path;
        - a link or junction;
        - a file for which the operating system reports no file ID;
        - a database server on another computer, whose data directory cannot be checked from here;
        - an account without a password;
        - a role without exactly one marker.
   - **A finished run is sealed.** The gate signs a closing record at the end. Its registry then claims and records nothing more; its cleanup still works.
   - **Limits, stated honestly:**
     - Someone who deliberately reads a run's `registry.key` could sign a creation record carrying the identity of a resource that run did not create.
     - Someone with MariaDB's `root`, or with a test credential file, could re-create a dropped test account with the same password hash, which gives it the same identity.

       These are the same limit as MariaDB's `root` being able to drop a trigger. The checks stop hand edits, copied registries, tooling bugs, stale registries and every timing coincidence, not a deliberate attacker on the same PC account.
     - The identity is read right after the creation, and checked again right before each removal. Something that swaps the resource in within those milliseconds is not caught.
     - An NTFS file ID can repeat only after its file record has been reused 65,536 times.
2. **Name collisions stop everything.**
   - A claim is refused when something with that name already exists and was not registered by the current run.
   - Claims are all-or-nothing: nothing is registered and nothing is deleted.
   - A name that something else takes after the claim, before the run creates it, is a collision too. The run's exclusive creation fails, so nothing is created or recorded, and the run's cleanup refuses to remove the other resource.
   - The gate claims every fixed test name in a **preflight** before any suite runs. A collision ends the gate with exit 1 before any test starts. The run's registry stays empty.
3. **Cleanup is idempotent, and leftovers fail the gate.**
   - Running cleanup again removes nothing more and still exits 0.
   - `tests/cleanup.php --check` exits 1 while anything the run created still exists, and that fails the gate.
   - An interrupted run can be cleaned later with its own registry and the `cleanup.php` of the project that made it: `php tests/cleanup.php --registry=tests/results/runs/<run>/registry.json`. Its key file (`registry.key`) must still be next to it. This was used for real on 2026-12-11: gate run `20261210-233030-787a05` was cut off when a session ended, during suite R. Its registry removed exactly its 10 leftovers (1 database, 4 accounts, 3 files, 2 folders), and the server then matched that run's own snapshot from before it started.
4. **Nothing else on the server may change.** `tests/server-guard.php` takes a snapshot before the suites and compares it after the final cleanup. The snapshot covers:
   - every database except the server's own (`information_schema`, `performance_schema`, `sys`, `mysql`): structure, every row, triggers, routines and events;
   - every account (CREATE USER including the password hash, and GRANTS);
   - the privilege tables `mysql.db`, `tables_priv`, `columns_priv`, `procs_priv`, `proxies_priv` and `roles_mapping`.
5. **One database is guarded by name** (`unrelated_guard_fixture`, a neutral name no project uses; another one with `RENCILLE_GUARD_DB`):
   - if it exists before the run, it must be unchanged afterwards;
   - if it does not exist before the run (as now), it must still not exist afterwards.

   The tests never create it. The gate's self-tests use a stand-in database for the "present" cases.

### Final gate run

Run `20261211-093237-b00a9d` (2026-12-11, 09:32:35 to 09:45:26), exit code **0**. Summary: `tests/results/gate-round6.out`; one file per suite in `tests/results/runs/20261211-093237-b00a9d/`. This round's first run, `20261211-091520-4dfaff`, failed because of a leaked test account (`gate-round6-attempt1.out`; see "Found and fixed", item 5).

Earlier final runs are kept for reference:
- the fifth review's, `20261211-035859-219628` (`gate-round5.out`), with that round's earlier attempts (item 4): `20261211-031530-9d5973` failed (`gate-round5-attempt1.out`), `20261211-032904-b58f26` passed with the first version of the time-rule mutations (`gate-round5-attempt2.out`), and `20261211-035308-c5fd0a` was interrupted and then recovered through its registry (`gate-round5-attempt3-interrupted.out`);
- the fourth review's, `20261211-021932-cb9d6b` (`gate-final.out`).

Results:

| Suite | What it covers | Result |
|---|---|---|
| R — test-safety rules (`tests/registry-test.php`) | **Decoys** that the old pattern cleanup would have deleted: a database with data, 4 accounts (one on host `%`), 3 credential/probe files and a folder. An independent inner run must leave them all untouched through: cleanup of an empty run; refused collisions (database, account only, file only, `%` account, folder, probe file, all-or-nothing, full preflight); a real install and exact cleanup of its own 4 resources; idempotent repeats; the leftover check; low-level guards (`remove_tree`, `release`, non-test names); the web test refusing an existing probe file. **Paths (R8–R8d):** files with allowed names planted outside the approved folders, in wrong project folders and in wrong places inside a registered copy; traversal and other path spellings; junctions (a copy whose `storage/test-db` is a junction, a test-named folder that is a junction, deleting a folder that contains a junction). All 28 are refused by claim, by `release()` and by `cleanup.php` reading a tampered registry, every planted file stays unchanged, and the approved places still work. Symbolic links: skipped (not creatable on this PC). **Registry trust (R9, 34 checks):** pre-existing resources with valid test names next to a legitimate inner run, and a run whose claimed folder name someone else took. 19 forged or altered registries are refused by the signature check, among them hand-made, copied and altered creation records and the old format 2. A creation record for a name the run never claimed is refused, and 7 correctly signed cases without a matching creation record are refused by the ownership check. Each time both `cleanup.php` and `TestRun::cleanup()` refuse the whole operation, with the legitimate and the pre-existing resources untouched. Interrupted-run recovery removes exactly the run's own 5 resources, and a second run removes nothing. The closed registry stays valid. **Identity, never time (R10, 35 checks):** legitimate resources created in their claim's own second are removed (R10a). Same-second pre-existing resources (R10b) and pre-existing files written to after the claim, moved over the run's file or re-created with a tunneled creation time (R10c) are refused. A name taken after the claim is a collision (R10d). Identities that cannot be read reliably make cleanup refuse (R10e). Details under "Found and fixed", item 4. **Roles (R10f, 9 checks):** a role is proven by its random marker, never by its name; a role without its marker, a same-named replacement and a name taken after the claim are refused; the tests' root connection cannot create an account through a GRANT. Details under item 5 | **158 / 158** |
| A — installer (`tests/install-test.php`) | Server version rule; refusal before writing; fresh install; second install changes nothing; files equal the approved SQL and allowlist; connection settings; isolation from other databases; fail-closed allowlist; trigger repair; refusals; upgrade path; `setup.bat` normal mode; MariaDB unreachable; real installation untouched. **Roles (A6b–A6d, 38 checks):** pre-existing roles with extra rights, default roles included, are detected, removed from both accounts and proven gone in each account's own session; the daily account cannot leave its table allowlist and the maintenance account cannot leave its own database; with the removal switched off the verification fails; `PUBLIC` grants and a role named like an account are refused with nothing changed. Details under item 5 | **171 / 171** |
| B — approved database cases (`tests/db-cases.php`) | The 99 approved cases plus state and rights checks, on a database installed by the real installer | **115 / 115** |
| C — restore prototype (`tests/restore-proto.php`) | The 5 approved restore scenarios, with the full rights check after every restore | **113 / 113** |
| D — mutations (`tests/mutations.php`) | 5 control pipelines pass, including suite R inside a project copy. 33 deliberate breaks of the real code are each caught: 13 in the installer and database classes (5 of them new in the sixth review: roles not removed, default roles kept, roles and the accounts' own sessions not verified, `PUBLIC` grants accepted), 3 in the restore prototype, and 17 in the test-safety code. The test-safety breaks include the old name-only path rule, a missing junction check, unchecked signatures on claims and on creation records, no ownership check, the round-4 time rule and the older creation-time rule put back, non-exclusive creation, a lax installer check, any drive trusted, a password-less account counted as identified, a role identified by its name, and `CREATE ROLE IF NOT EXISTS` | **38 / 38** (33 of 33 caught) |
| E — web server (`tests/http-test.sh`) | Temporary Apache on 127.0.0.1:8099 with its own logs: control file served, no listings, private folders, documents and hidden files refused | **27 / 27** |
| Gate checks | Nothing created by the run remains; the guarded database absent before and after; every other database (phpmyadmin, test), every account (7) and the privilege tables unchanged; `app/config.php` (absent) and the app error log unchanged | **all hold** |

XAMPP's Apache logs are compared only when no Apache was running before the run. During the final runs of the fifth and sixth reviews the owner's Apache was running and may legitimately write to them; the test Apache always logs to a temporary folder.

### Gate self-test (`tests/gate-selftest.sh`): 19 / 19, exit 0 (output: `tests/results/selftest-round6.out`)

Run on 2026-12-11 from 09:45:50 to 10:00:05, alone, after the final gate run. One file per case is in `tests/results/selftests/20261211-094551-13164/`. Its complete real gate run is `20261211-094718-b033ab` (PASS, the same counts as the final gate run: R 158, A 171, B 115, C 113, D 38 with 33 of 33 mutations caught, E 27). The self-test records everything it creates in its own registry. Its cleanup removed exactly those 7 resources (2 databases, 2 accounts, 1 file, 2 folders), with nothing remaining. The indented `FAIL` lines inside that gate run's suite D are the failing checks each deliberately broken copy produced, which is how a mutation counts as caught.

Earlier self-test outputs are kept for reference: the fifth review's, `tests/results/selftest-round5.out` (folder `selftests/20261211-040832-24214/`, its gate run `20261211-040910-39bbee`), and the fourth review's, `tests/results/selftest-final.out`.

**Stubbed project copy**, with a stand-in guard database:
- the default guard, absent on this server → PASS, "absent before and after";
- stand-in absent and still absent → PASS;
- stand-in created during the run → FAIL;
- stand-in present and unchanged → PASS;
- stand-in modified → FAIL;
- stand-in dropped → FAIL;
- an unrelated database changed → FAIL;
- a suite fails → FAIL;
- a registered resource left by a (simulated) broken cleanup → FAIL, and that run's own registry then removes it.

**Real gate:**
- an existing `rencille_test` database (with data), an existing account `rencille_test_mut_maint@localhost`, or an existing `storage/test-db/rencille_test.php` → each refused at preflight, exit 1, no suite run, the colliding item untouched;
- a **complete real gate run** with non-colliding decoys present (database `rencille_test_keep` with data, accounts `rencille_test_keep_app@localhost` and `rencille_test@%`, a credential-shaped file, a temp folder) → **PASS**, with the decoys byte-for-byte untouched.

### Design-test gate (`docs/design-tests/run-db-tests.sh`)

- **The design suites refuse instead of dropping.** `ddl-check.php`, `restore-proto.php` and `mutations.php` no longer drop their databases, accounts or working folder at start. If any of their names already exists, they stop with exit 3 (NAME COLLISION) and delete nothing. They remove only what they created themselves.
- **The guard by name works the same as in the Phase 2 gate.**
- **Real run:** PASS (115 + 113 checks, 6 of 6 mutations caught; the guarded database absent before and after).
- **`gate-negative.sh`: 18 / 18.**
  - Exit 1 if any suite fails, if the guarded database is created, modified or dropped, or if a leftover database or account remains.
  - Exit 0 for the controls, including "absent stays absent" and "stand-in present and unchanged".
  - The real suites with a pre-existing database (with data), account or `mut/` folder → exit 3, nothing deleted.

### Found and fixed in Phase 2

1. **The pattern-based cleanup** (owner's review). `tests/cleanup.php` deleted every `rencille_test*` database, account and credential file. It now removes only what the current run registered, as described under Safety rules above. The same unsafe pattern was found and fixed in:
   - `tests/http-test.sh`, which always deleted `zz-http-probe.html`;
   - the temp-folder removal;
   - `docs/design-tests/ddl-check.php` and `restore-proto.php`, which started with `DROP DATABASE/USER IF EXISTS`;
   - `docs/design-tests/mutations.php`, which emptied a `mut/` folder;
   - `docs/design-tests/gate-negative.sh`, which dropped its stand-ins by name.
2. **File paths were checked by name only** (owner's third review).
   - **The problem:**
     - a registry entry naming `rencille_test*.php` or `zz-http-probe.html` anywhere on the disk would have been accepted, and cleanup could have deleted it;
     - test folders were checked by a text prefix, so `<temp>/rencille-test-x/../elsewhere` passed;
     - folder deletion could follow junctions.
   - **The fix** (`tests/lib.php`): full-path rules, refusal of traversal and other path spellings, `realpath` resolution of links and junctions, every registry entry checked before anything is removed, and deletion that never leaves the folder (see Safety rules).
   - **The proof:**
     - suite R, sections R8–R8d: 28 refused cases, each with its refusal reason shown — 11 wrong places, 10 traversal or other path spellings, 5 folder cases, 2 junction cases. Plus the approved places still work, and every planted file is unchanged;
     - suite D: two new mutations — the old name-only rule, and no link/junction resolution — must each be caught by suite R, and the control "suite R passes unmodified" must pass.
   - **Bugs the new tests found in their own first versions:**
     - **The junction check was wrong**, and the mutation suite caught it. It compared the resolved parent folder with the resolved *expected* folder. When `storage/test-db` is itself the junction, both resolve through the same junction, so the check would have passed. It now compares with the resolved *project root* plus `/storage/test-db`. The junction test case had also been refused for the wrong reason (its copy folder was not an approved root in that test's registry), which hid the bug. It now runs with the copy as an approved root. With the check removed, suite R now fails, and the broken code really does delete a planted file through the junction.
     - **The case "the project folder itself" depended on where the suite ran.** Inside a project copy, that folder IS a legitimate test folder. It was replaced by two cases that mean the same in every environment, and an unexpected outcome is now reported as a FAIL instead of crashing.
     - **The self-test's manual-recovery step used the wrong project's cleanup.** It cleaned a stubbed copy's run registry with the original project's `cleanup.php`, which now rightly refuses files inside the copy. It uses the copy's own `cleanup.php`. Rule: an interrupted run is cleaned with the `cleanup.php` of the project that made the run.
3. **A registry entry was deletion authority by itself** (owner's fourth review).
   - **The problem:** `cleanup()`/`release()` trusted whatever `registry.json` listed. A hand-added, valid-looking entry for an existing `rencille_test…` database, account, file or folder would have been deleted.
   - **The fix** (`tests/lib.php`, `TestRun`): signatures plus ownership evidence plus the closing seal, all checked for every entry before anything is removed (see Safety rules).
   - **The proof:** suite R section R9, using pre-existing resources with *valid* test names (a database with data, an account, a credential file, a folder) next to a legitimate inner run's own 5 resources:
     - 13 forged or altered registries are refused. That includes one where the forged entry has a back-dated claim time, which would pass the ownership check, so only the signature stops it.
     - 4 correctly signed entries for the pre-existing resources, and a folder created after a run was closed, are refused by the ownership check.
     - Every case contains the legitimate entries and a forged one. `cleanup.php` and `TestRun::cleanup()` both refuse the entire operation, and both the legitimate and the pre-existing resources stay untouched.
     - Recovery of the interrupted inner run with its own registry then removes exactly its own 5 resources.
     - Suite D has two new mutations — signatures not checked, ownership not checked — each of which must be caught.
   - **Found while doing this: Windows file-name tunneling.** At first the ownership check used only a file's creation time. When a run re-created a file within 15 s of an earlier deletion, Windows gave the new file the old file's creation time, and the check refused that run's own files. It happened for real with the interrupted run above: three decoy files read 23:30:07 against a claim at 23:30:30. The refusal was safe (nothing was removed), but wrong. Files then counted with their creation or last-write time, whichever was later. That rule was itself replaced in the fifth review (item 4).
4. **Ownership was decided by times** (owner's fifth review).
   - **The problem:** the round-4 ownership check compared timestamps with the claim time.
     - Claim times have microseconds, but the creation times it read have whole seconds. `created < floor(claimed)` therefore accepted a resource made earlier in the claim's own second, before the claim.
     - For files it used the later of the creation and last-write times. A pre-existing file written to after the claim therefore passed as the run's.
   - **The fix** (`tests/lib.php`, `TestRun`): creation records holding each resource's identity, written only by the code that created it, and cleanup requiring the identity now to equal a recorded one. Times are no longer part of the decision anywhere (see Safety rules). Everything the tests create now goes through these recording functions:
     - suites R and A, including `setup.bat` and the installer, whose runs are observed;
     - suite D's project copies;
     - suite E's probe file and temporary folder, through `tests/test-run.php create-file`, `create-dir` and `release`;
     - the gate's installs, through `tests/test-run.php install`;
     - the gate self-test.
   - **Windows tunneling protection is kept, without any time:**
     - a file the run deletes and re-creates at once gets a new file ID, and the run records it, so it stays the run's;
     - a file someone else re-creates at once has a file ID the run never recorded, so it is refused, although tunneling gives it the run's file's creation time.
   - **The proof:** suite R section R10 (new), and section R9 redone with creation records:
     - **R10a, legitimate resources created immediately after a claim:** a database, account, file and folder made in the same second as their claim (shown with millisecond times), the real installer's 4 resources and a tunneled file. The run's cleanup removes all 9.
     - **R10b, same-second pre-existing resources:** someone else's database, account, file and folder, made in the same second as the claim and just before it. Each is refused with "no record of creating it", and a resource of the run's own in the same registry stays untouched too.
     - **R10c, pre-existing files modified after the claim:**
       - a file created before the claim, then written to and touched after it (creation < claim second < last write): refused;
       - the run's own file replaced by a pre-existing file moved over it, then written to: refused, "is not the file this run created";
       - the run's own file deleted and re-created at once by someone else, carrying the run's file's creation time through tunneling: refused.
     - **R10d:**
       - a name someone else takes after the claim, in the same second: the run's own creation is refused as a collision, nothing is recorded, and cleanup refuses;
       - the installer is not run on a database the run cannot prove it created;
       - a program that reports creating a database that already existed is not believed;
       - a database that appears while a program runs, without being reported, is not recorded.
     - **R10e:**
       - drives reported as FAT32, exFAT, ReFS or network: cleanup refused, and nothing is created there;
       - an account whose password was removed: cleanup refused;
       - an account a program leaves without a password: not recorded.
     - **Suite D, 11 new mutations, each caught by suite R:**
       - creation-record signatures not checked;
       - the round-4 time rule, and the older creation-time rule, put back as fallbacks. Each uses the old whole-second time evidence for all four kinds of resource: the database folder's creation time, the account's `password_last_changed`, the folder's creation time, and the file's creation time (or, for the round-4 rule, the later of its creation and last-write times);
       - non-exclusive creation of files, folders, databases (`IF NOT EXISTS`) and accounts (`IF NOT EXISTS`);
       - the installer check accepting resources that existed before the installer ran, or recording what the installer did not report;
       - any drive trusted;
       - an account without a password counted as identified.

       "Ownership not checked at all" now switches off the ownership function itself. A first draft of it for this round switched off only the first check, and the new second check right before each removal hid that draft.
   - **Found by the first gate run of this round** (run `20261211-031530-9d5973`, exit 1, summary `tests/results/gate-round5-attempt1.out`), both fixed:
     - **Suite E changed the temp folder of every program it started.** `tests/http-test.sh` kept its folder in a shell variable named `TMP`. In Git Bash that is the exported Windows temp variable, so the PHP commands it started saw a different temp folder. The registry then refused the gate's own temporary folders as "not a test folder", so suite E stopped before it created its probe file or started Apache. The refusal was safe; the folder it had made was removed by the gate's final cleanup. The variable is now `TDIR`.
     - **A mutated copy left two test accounts behind.** In suite D, the mutation "the installer check accepts resources that existed before the program ran" ran the real installer inside a copy of suite R (section R10d). The installer made the accounts `rencille_test_t923192_app@localhost` and `…_maint@localhost`. They were recorded only in the registry of R10d's sub-run, and R10e deletes that registry along with its folder. The gate caught them ("account … appeared", plus their grants) and failed. Every resource R10 creates is now also recorded in the gate's registry; R10d's installer call was the one place without it. A scratch run of that one mutation, done the way suite D does it, then left nothing behind. The two accounts had no registry left that could prove them, so they were removed by hand with `DROP USER`, by their exact names. The evidence was the run's own server snapshot from before it started (they did not exist), their creation time (03:22:52, during suite D) and the run's random name tag. The server then matched that snapshot exactly.
   - **Found while checking which tests catch the old rules:**
     - **The problem:** suite D reports only the first failing checks of each mutation. A separate run of the two time-rule mutations, done the same way as suite D, listed every failing check. It showed that the first version of both mutations put back the old rule only for files and folders: it read `filectime()` of the resource's name, which means nothing for a database or an account. Their same-second cases in R10b were therefore never tried against the old rule.
     - **The fix:** both mutations now use the old evidence for all four kinds of resource (see above).
     - **The result:**
       - with the old creation-time rule, suite R fails 19 checks;
       - with the round-4 rule, suite R fails 20 checks;
       - in both cases, all four same-second cases of R10b fail (database, account, file, folder);
       - with the round-4 rule, R10c's "pre-existing file modified after the claim" fails as well. The creation-time rule already refused that file, because it was created before the claim.

       A run with the first version passed and is kept: gate run `20261211-032904-b58f26` (`tests/results/gate-round5-attempt2.out`) and its self-test (`tests/results/selftest-round5-attempt2.out`). The final runs below use the corrected mutations.
   - **An interrupted run, recovered through its registry.** The first gate run with the corrected mutations, `20261211-035308-c5fd0a`, was stopped from outside during suite D, when my working session ended. It had passed R, A, B and C, and suite D had caught 9 mutations. Its partial summary is kept as `tests/results/gate-round5-attempt3-interrupted.out`.
     - It left 11 resources from the mutated suite R that was running: the decoy database, 4 decoy accounts, 3 files, the mutation copy's folder and 2 temporary folders.
     - All 11 had creation records in that run's own registry. The inner run's registry held nothing.
     - `php tests/cleanup.php --registry=tests/results/runs/20261211-035308-c5fd0a/registry.json` removed exactly those 11, and nothing remained.
     - The server compare with that run's own snapshot then reported every other database, every account and the privilege tables unchanged. Nothing was removed by hand.
5. **Roles could give the two database accounts extra rights** (owner's sixth review).
   - **The problem:** the installer revoked the accounts' direct rights and granted exactly the designed ones. Its verification read their direct table, database and global grants. But a MariaDB account can also get rights through a **role** granted to it, and its **default role** is switched on automatically at every login. Neither was inspected or removed. A role given to `rencille_app` or `rencille_maint` before setup, for example by another tool on the same XAMPP, would have added its rights to theirs without the verification seeing it. Rights granted to `PUBLIC` reach every account in the same unseen way.
   - **What MariaDB 10.11.16 really does.** I checked this on this server before writing the fix, using test roles recorded in a registry:
     - `REVOKE ALL PRIVILEGES, GRANT OPTION` ends an account's role memberships, including those held `WITH ADMIN OPTION`, but **keeps its default role**. If the role is granted again later, it is switched on at the account's next login without anyone running `SET ROLE`;
     - an account still logs in normally with a default role it no longer holds; no role is active then;
     - the account's own view of `information_schema.USER_PRIVILEGES` and `SCHEMA_PRIVILEGES` does not show its roles' rights. A role nested in another role can be used only through its parent.
   - **The fix** (`app/Core/AppRights.php`, `app/Core/Installer.php`; `docs/DATABASE.md` Section 8, steps 5 and 8):
     - **Removal.** Before anything connects as the two accounts, the installer ends every role membership (`REVOKE <role> FROM <account>`) and clears the default role (`SET DEFAULT ROLE NONE FOR <account>`), and prints each one it removed. The roles themselves and their other members are not changed. Of the two options in the review, removal was chosen over refusal: the two accounts belong to RENCILLE and must hold no role at all, and removing a role from them changes nothing outside them.
     - **Refusals**, changing nothing:
       - a role with the same name as one of the accounts;
       - any right granted to `PUBLIC`.

       Both are server-wide settings, which RENCILLE never changes by itself; the message says what to remove.
     - **Verification** of both accounts:
       - role memberships and default roles, read as root;
       - in a fresh session of the account itself: no active role (`CURRENT_ROLE()`), no role it could switch on (`information_schema.APPLICABLE_ROLES`), and only the expected databases visible (`SHOW DATABASES`);
       - nothing granted to `PUBLIC`.

       Any finding ends setup with `PROBLEMS FOUND` (exit 2).
   - **The proof, suite A section A6b (32 checks).** Roles with rights beyond the design are set up for both accounts before the installer runs:
     - `role_a`, the daily account's default role: INSERT/UPDATE/DELETE on `item_codes`, CREATE/DROP/ALTER on the whole database, and SELECT on another database, `rencille_test_rx`;
     - `role_b`, also held by the daily account: global SHOW DATABASES, and INSERT/DELETE on `schema_migrations`;
     - `role_m`, the maintenance account's default role, held `WITH ADMIN OPTION`: global SHOW DATABASES, plus the nested `role_n` with SELECT/INSERT/UPDATE/DELETE/DROP on `rencille_test_rx`;
     - another account, `rencille_test_member`, which has `role_a` as its default role.

     The checks then show:
     - **the set-up really works:** each account logs in with its role active, reads the other database and could switch on its other role;
     - **detection:** the new verification finds every membership and default role, both as root and in the accounts' own sessions;
     - **handling:** the installer removes them all, names each one, and ends `READY`. The roles themselves and the other member are unchanged.
     - **The daily account cannot leave its table allowlist.** In a new login no role is active and none can be switched on; `SET ROLE` for either role is refused (error 1959). These are denied:
       - reading `rencille_test_rx`;
       - writing `item_codes`;
       - deleting from `schema_migrations`;
       - creating a table;
       - reading the `mysql` database.

       Its own `SHOW GRANTS` is exactly the 13 allowlist tables. It sees only `information_schema`, its own database and XAMPP's server-wide `test`.
     - **The maintenance account cannot leave its own database.** No role is active and none can be switched on; `SET ROLE` for `role_m` and for the nested `role_n` is refused. These are denied:
       - reading `rencille_test_rx`;
       - dropping a table there;
       - `CREATE DATABASE`;
       - reading the `mysql` database.

       Its own `SHOW GRANTS` is exactly its 10 rights on its own database.
     - **A second run** finds nothing to remove and changes nothing.
     - **Negative case:** the role removal is switched off. The check confirms that `REVOKE ALL` alone ended the memberships but kept both default roles. The verification then fails (exit 2) and names both default roles. The normal installer then clears them.
   - **The proof, suite A sections A6c and A6d (6 checks):**
     - this server grants nothing to `PUBLIC`, read with the installer's own query;
     - a server that does is **simulated**, because a real `GRANT … TO PUBLIC` would change every account on this server. It is refused (exit 1) with the grant named, and nothing is changed;
     - a real role named `rencille_test_app`, the test database's daily account name, is refused (exit 1) with nothing changed. After the role is removed, the installer passes.
   - **The proof, suite D:** 5 new mutations, each caught by suite A:
     - role removal skipped;
     - memberships ended but default roles kept;
     - the verification ignoring roles;
     - the verification skipping the accounts' own sessions;
     - `PUBLIC` grants accepted.
   - **Test safety for roles** (`tests/lib.php`). Roles are a fifth kind of registered resource. A role has no password and no file, so each role a run creates gets a **marker**: a privilege on a non-existent database whose name contains 32 random hex digits. The creation record holds a hash of that marker. Cleanup removes a role only if it carries exactly one marker and that marker's hash equals the record.
     - **Suite R, section R10f (9 checks):**
       - a created role carries its marker, and the registry holds only the marker's hash;
       - the run's own role with its marker removed: refused;
       - the run's role replaced by someone else's role of the same name: refused, "not the role this run created";
       - an existing role: cannot be claimed;
       - a role name taken right after the claim: the run's `CREATE ROLE` is refused, nothing is recorded, and cleanup refuses the other role;
       - the tests' root connection has `NO_AUTO_CREATE_USER`, and R10f leaves no role or account with its names behind (added after the first gate run, see below).
     - **Suite D:** 2 new mutations, each caught by suite R: a role identified by its name only, and `CREATE ROLE IF NOT EXISTS`.
   - **Found while exploring: a bug and a manual removal.** My first version of the role identity check read MariaDB's "is a role" flag with `JSON_VALUE`. That returns `1`, not `true`, so the check took none of the exploration's roles for roles.
     - That run's cleanup refused all-or-nothing, as designed. Its 5 recorded resources were then released through that scratch run's own registry.
     - One role, `rencille_test_probe_r1`, had been created, but recording it failed because of the same bug. No creation record could prove it, so I removed it by hand with `DROP ROLE`, by its exact name.
     - The evidence that it was the run's own:
       - it was absent from that run's own server snapshot, taken before the run started;
       - its name was claimed in that run's signed registry;
       - it carried a `rencille_test_mark_…` marker;
       - its only membership row was MariaDB's automatic admin row for `root@localhost`.
     - The server compare with that snapshot then reported everything unchanged.
     - Two fixes followed. The check now uses `JSON_EXTRACT`. If recording fails, `createRole()` now removes the role it has just created, but only when the role carries exactly its own marker.
   - **Found by the first gate run of this round: a leaked test account, removed by hand.** Run `20261211-091520-4dfaff` ended with exit 1 (summary `tests/results/gate-round6-attempt1.out`). Every suite had passed, and suite D had caught 33 of 33 mutations. But the gate's server comparison found a new account, `rencille_test_ro076b94@%`, plus its row in `mysql.db`.
     - **The cause.** Suite D runs suite R inside a project copy with the mutation "a role is identified by its name". In R10f, that broken cleanup removed the run's role, where the real code refuses. The test then put the role's marker back with `GRANT … TO <role name>`. By then the role no longer existed. XAMPP's SQL mode lacks `NO_AUTO_CREATE_USER`, so MariaDB did not refuse the GRANT: it **created an account** with that name, on host `%`, with no password. Nothing had recorded it, so no cleanup could prove it or remove it.
     - **The removal.** I removed it by hand with `DROP USER 'rencille_test_ro076b94'@'%'`, by its exact name, after confirming that no test process was running. The evidence that the run made it:
       - it was absent from the gate's own snapshot, taken before the run started;
       - it was created at 09:27:02, during suite D;
       - its name follows R10f's pattern, with a random tag;
       - its only right was on a database named `rencille_test_mark_<32 random hex digits>`, a marker name only the tests generate, for a database that does not exist;
       - it had no password.

       The server comparison with that snapshot then reported everything unchanged.
     - **The fix** (`tests/lib.php`, `tests/registry-test.php`):
       - the tests' root connection (`root_pdo()`) now adds `NO_AUTO_CREATE_USER`. A GRANT to a name that does not exist then fails (error 1133) and creates nothing. This was checked first on a scratch run, with the name claimed in its registry;
       - R10f grants the marker back only if the role still exists;
       - two new checks in R10f: the root connection has that mode, and R10f leaves no role or account with its names behind.
     - **The installer is not affected.** It grants only to the two accounts it has just created or checked in the same run, and its connection settings are unchanged.
6. **The guard depended on one database being there** (owner's review). Both gates dumped it unconditionally and would fail once it was deleted. Now present means unchanged and absent means still absent. The Phase 2 gate also gained the whole-server snapshot, because the earlier gate protected that one database only.
7. **A weak test found by the mutation suite.** "One statement per call" is checked through `exec()`, the path where the setting matters.
8. **A test-ordering bug.** The trigger-list comparison now sorts both sides the same way.
9. **Fingerprint method change.** Hashing a captured dump drops its final newline, so identical content gave a different value from the earlier direct pipe. This no longer matters: the guard now compares states taken with one method within one run.

### Found during Phase 2 — needs the owner's decision

- **XAMPP's server-wide "any user" grants** give every account rights on the `test` and `test_%` databases. The installer warns; `README.md` shows the optional fix. Nothing was changed.
- **Two database accounts on this server belong to neither RENCILLE nor XAMPP.** Their database no longer exists. They are unrelated to RENCILLE and were not touched. Removing them is the owner's decision.

### Not tested in Phase 2

- A MariaDB root password: XAMPP's root has none here, so the prompt path was not exercised.
- Refusal of other devices by `Require local`; to be checked from a phone on the shop PC in Phase 10.
- MySQL 8: not verified, by design.
- A real grant to `PUBLIC`: it would change every account on this server, including ones unrelated to RENCILLE, so the installer's refusal was tested with a simulated grant list (suite A, A6c). The query the installer uses was run for real and returns nothing here.
- `PROXY` grants: not inspected by the installer and not tested. They only take effect for accounts that log in through an authentication plugin that supports proxying; RENCILLE's accounts use plain passwords. The only proxy grant on this server is MariaDB's default one for `root@localhost`.
- Non-NTFS and removable drives, network drives and a database server on another computer: none exists here. The refusals were tested by giving the drive check simulated answers inside suite R (FAT32, exFAT, ReFS, network). The server-location check (`@@hostname` against this PC's name) was not exercised with a remote server.
- Symbolic links: Windows on this PC does not allow creating them without a special privilege, so no symlink can occur here and the symlink case in suite R reports "skip". Junctions, which any user can create, are tested; the same `realpath` checks cover symlinks on a PC that allows them.
