# RENCILLE IMS — Phase 5 correction report (findings F-01 to F-05)

**Date:** 2026-12-13
**Scope:** the limited correction round the owner authorized after approving Phase 5 with conditions. It covers findings F-01 to F-05 of the independent Phase 5 audit (`RENCILLE_PHASE5_INDEPENDENT_AUDIT.zip`) and nothing else.
**Status:** done, tested and **approved on 2026-12-13**.

---

## 1. Summary

| Finding | Severity | What was wrong | Status | Regression tests | Before → after |
|---|---|---|---|---|---|
| **F-02** (fixed first) | Low, security | Return addresses with percent-escapes (`/rencille/%2e%2e/phpmyadmin/`) were accepted, and browsers resolve them outside `/rencille/` | **Fixed** | P19, Q17 | 12 + 7 checks fail → pass |
| F-01 | Low | Edit Item (subcategory change within the same main category) and Link of the same part at the same moment could deadlock; the edit then showed "Something went wrong" | **Fixed** | P20, Q17 | 7 + 4 checks fail → pass |
| F-03 | Low | "Mentioned but not registered" checked only the first 2,000 pre-filter candidates, so a real mention could be left out | **Fixed** | P21, Q17 | 2 + 1 checks fail → pass |
| F-04 | Low | Names typed without spaces at full length made 10 compatibility pages wider than the screen | **Fixed** | X8 | 57 checks fail → pass |
| F-05 | Info | PLAN.md and TESTING.md said the Search by Phone Model page shows 30 models; it shows 100 | **Fixed** (documents) | — (documentation) | — |

All four gates pass on the corrected code (section 6). Every gate compares the whole database server before and after, and none found a change.

**Where the corrected code is.** The owner's instruction was not to overwrite the installed project. So the corrections were made in a **separate review copy**, extracted from the Phase 5 package (`RENCILLE_PHASE5_REVIEW.zip`; that ZIP was not modified). This package contains that review copy.

The following were left as they were:
- `C:\xampp\htdocs\rencille`: not changed. It is still the Phase 5 version, file for file.
- The database server: no database, account or privilege was changed.
- The real installation: `setup.bat` was not run, there is no `app/config.php`, and the real `rencille` database does not exist.

To put the corrections into the installed project after approval, copy the files listed in section 3 over the installed ones. No database step is needed.

---

## 2. Findings and corrections

### F-02 — return address accepted percent-encoded `..` (security, Low) — fixed first

**Problem.** `Web::safeReturn()` accepts a form's `return` address only if it is a path inside this system. It refused literal `..` steps, `//`, backslashes and control characters, but it did not consider percent-escapes. Browsers read `%2e` as `.` when resolving an address, so after a save, `return=/rencille/%2e%2e/phpmyadmin/` sent the browser to `/phpmyadmin/` on the same computer.

While correcting this, three more forms were found that the old check also accepted:
- a `..` or `.` step directly before `?` or `#` (`/rencille/..?x`, `/rencille/..#top`);
- escaped slashes and backslashes (`%2f`, `%5c`);
- double escapes (`%252e`).

The audit's assessment of the impact still applies: the redirect stays on the same host and performs no action by itself.

**Correction** (`app/Core/Web.php`, `safeReturn()`):
- A return address is now refused if its **path part** (everything before `?` or `#`) contains any `%`. The system never builds addresses with escapes in the path.
- A `.` or `..` step directly before `?` or `#` is refused too.
- The query part keeps its escapes. The system's own return addresses, which carry search texts such as `?q=iphone%2011`, work as before.
- A refused address is replaced by the page's normal default, as before.

**Tests:**
- **P19** checks 16 addresses directly against `safeReturn()`:
  - 12 must be refused: `%2e%2e`, `%2E%2E`, `.%2e`, `%2e.`, `%2e%2e` at the end, `%2f%2f…`, `%5c%5c…`, `%252e%252e`, `..?x=1`, `..#top`, `.?x`, `items/..?x`;
  - 4 must be kept, including `?q=iphone%2011&brand=2`, `?q=50%25%20off` and `#compat`.
- **Q17** checks the same through the pages:
  - the Remove form of `link.php` with 6 bad return addresses must go back to the part's page;
  - an own address with an escaped search must be kept;
  - the dark/light switch (`theme.php`) with an escaped `..` must go to the dashboard, while an item-list address with an escaped search is kept.

**Before / after:** on the old code all 12 refused cases fail in P19, and Q17 is redirected to `/rencille/%2e%2e/phpmyadmin/` and similar (7 failures). On the corrected code all pass.

### F-01 — Edit Item and Link of the same part at the same moment (Low)

**Problem.** The two saves took the same row locks in opposite order:
- **Link** locks the part's subcategory and main category (shared), then the part.
- **Edit Item**, when the subcategory changes, locked the part, then the new subcategory and its main category.

When the old and new subcategory belong to the same main category (for example Cellphone › LCD / Display → Cellphone › Battery), each save waited for the other. MariaDB then cancelled one with error 1213 (deadlock). `ItemService::update()` did not handle that error, so the user saw the "Something went wrong" page. No data was damaged: the database undid the cancelled save completely. A code comment also described the lock order wrongly.

**Correction** (`app/Services/ItemService.php`, `update()`):
1. **One lock order.** When the subcategory changes, the edit now locks the new subcategory and its main category first and the item second. This is the order link changes (`CompatibilityService::lockPart`) and `CategoryService::moveItems` already use, so these saves now queue behind each other instead of deadlocking.
2. **A move in between.** If another save moved the item between the first read and the lock, the edit is refused with "Another change was being saved at the same moment, so nothing was saved. Please try again." The checks would otherwise be based on an outdated subcategory.
3. **Errors 1205 / 1213.** A lock wait timeout (1205) or deadlock (1213) is now turned into the same message after the rollback, as `CompatibilityService` already did. The user sees the Edit Item form again with this message, not the error page, and nothing is saved.
4. **Comment.** The inaccurate comment was corrected ("Link changes lock the part before they add a link").

The other `ItemService` writes were checked and need no change:
- `create()` locks the subcategory before the new item exists, so no link can exist yet.
- `archive()`, `restore()` and `delete()` lock only the item.

**Tests.** The race cases use a second process (`tests/phase5-race.php`, new action `move`) and hold a lock with the test database's `root` connection. This makes the saves overlap in a chosen order every time, rather than by luck.
- **P20**, 15 checks:
  - 3 runs in the order that deadlocked (the edit waits at the new subcategory while the link starts);
  - 3 runs with the part itself held;
  - in every run both saves must end "saved" or with a message, never a database error, and here both are saved: the part is in Battery and linked;
  - an edit to RAM and a link at the same moment: exactly one is saved, never a RAM item with a link;
  - a 1-second lock wait timeout during Edit Item gives the message, and the part is unchanged;
  - at the end, no link exists on a specifications item.
- **Q17**: the same deadlock order through the pages, with two logged-in devices sending Edit Item and Link at once (`curl_multi`). The result must never be the error page, and both changes are saved.

**Before / after.** On the old code:
- in P20, all 3 deadlock-order runs end with `DATABASE ERROR 1213` for the edit while the link is saved, and the timeout case ends with `DATABASE ERROR 1205`;
- in Q17, Edit Item answers HTTP 500 and the deadlock is written to the PHP error log.

On the corrected code all pass. The runs with the part held and the RAM case pass on the old code too: they are the orders that never deadlocked, and they show that the new tests do not fail on any code.

### F-03 — "Mentioned but not registered" could miss real mentions (Low)

**Problem.** A model page's suggestions come from two steps:
1. An SQL `LIKE` pre-filter returned at most 2,000 candidate parts, sorted by name.
2. PHP then kept only whole-word mentions, at most 50.

When more than 2,000 parts merely contained the model's text inside other words ("A1" inside "A10 …"), a real mention that sorted after them was never checked. The page gave no sign of this.

**Correction** (`app/Services/CompatibilityService.php`, `unregisteredForModel()`):
- All candidates are now checked. They are read 2,000 at a time (new constant `SUGGEST_BATCH`), in the same name order; each batch continues after the last part of the previous one (by name, then id).
- Reading stops when 50 real mentions are found or no candidates are left.
- The page and its limit of 50 are unchanged.

**Tests:**
- **P21**: model `A1` with 4,100 parts named "A10 decoy part …" (they pass the pre-filter but are not mentions), plus 2 real mentions, the first and the last by name.
  - Both real mentions must be suggested and none of the decoys.
  - With 62 real mentions the list must still stop at 50.
- **Q17**: the same on the model's page. The page must still open in under 1 second: 101 ms in the final gate run.

**Before / after:** on the old code only "A1 back glass" is found; "Zebra case for A1", which sorts after the 4,100 decoys, is missing. On the corrected code both are found.

### F-04 — long names without spaces widened pages (Low)

**Problem.** Text without spaces at the maximum lengths the forms accept (brand 60 characters, model 100, part name 150, notes and other names 255) was not wrapped in several places, so the page scrolled sideways. Names with spaces were never affected.

**Correction** (`assets/css/app.css`, one block at the end; `app/Views/compatibility/brands.php`):

| Element | Change |
|---|---|
| Page title, breadcrumb, card titles, form labels, notes, brand chips, the brand's models table | May now wrap anywhere |
| The page header column and brand chips | No longer grow wider than the screen |
| The button "All <brand> models" on a model's page | May now wrap. The audit did not list this element; the new test found it |
| The models table in `brands.php` | New class `models-table`, so the rule applies only there |

Normal names look exactly as before. This was confirmed by the unchanged checks and screenshots of X1–X7.

**Tests: X8**, 77 checks and 76 screenshots.
- Worst-case data: a 60-character brand; a 100-character model with two 125-character other names; a 150-character part name; an 80-character model number; a 255-character note. None of them contain spaces.
- 13 views in dark and light:
  - at 360, 768 and 1280 px: the model page, brand's models, item panel, item suggestions, the Add / Edit note / Remove / Register pages, model edit and delete, brand delete, and the search list;
  - at 360 and 768 px: the live search.
- Each view is checked for: no sideways scroll, no browser errors, AA contrast, labels and names, one `h1`.
- One more check: the full 100-character model name is shown, wrapped, inside a 360 px screen.

**Before / after:**
- On the old code, 56 of the 76 views scroll sideways (up to 2,595 px wide on a 768 px screen), and the 100-character name does not fit: 57 failures.
- On the corrected code all pass. Before/after pairs are in `docs/screenshots/phase5-corrections/`.

### F-05 — documentation of the search limits (Informational)

**Problem.** PLAN.md (Phase 5, "As built") and the Q16 table of TESTING.md said the Search by Phone Model page shows at most 30 models. The page actually shows at most 100, with "Only the first 100 are shown — type more of the name." The limit of 30, with "More models match", belongs to the model search on the item page (also on `link.php?item=…`) and to the results that appear while typing.

**Correction.** Both documents now state both limits correctly. The wording was checked against the code:
- `compatibility/index.php` passes 100 to `searchModels`;
- `items/view.php`, `compatibility/link.php` and `compatibility/api-models.php` use `CompatibilityService::PICK_LIMIT` (30).

The code was not changed.

---

## 3. Files changed

Compared with the approved Phase 5 package by the SHA-256 of every file outside `tests/results`. `PACKAGE_MANIFEST.txt` lists the hashes, and `PHASE5_CORRECTIONS.diff` at the top of the review package shows every text change as a unified diff.

**Application (to install after approval):**

| File | Finding | Change |
|---|---|---|
| `app/Core/Web.php` | F-02 | `safeReturn()`: no percent-escape in the path part; no `.`/`..` step before `?`/`#` |
| `app/Services/ItemService.php` | F-01 | `update()`: lock order, check for a move in between, 1205/1213 as a message, comment corrected |
| `app/Services/CompatibilityService.php` | F-03 | `unregisteredForModel()`: every candidate checked, in batches; constant `SUGGEST_BATCH` |
| `assets/css/app.css` | F-04 | one block of wrapping rules at the end |
| `app/Views/compatibility/brands.php` | F-04 | class `models-table` on the brand's models table |

**Tests:**

| File | Change |
|---|---|
| `tests/phase5-unit.php` | P19–P21 added |
| `tests/phase5-race.php` | new action `move` and an optional lock wait time; errors are reported as `{"pdo": code}` |
| `tests/phase5-web.php` | Q17 added; the former Q17 is now Q18 |
| `tests/phase5-browser.php` | X8 added |
| `tests/run-phase5.sh` | one comment line |
| `tests/phase3-web.sh`, `tests/http-test.sh` | test frame (section 5) |

**Documents:**

| File | Change |
|---|---|
| `docs/PLAN.md` | Phase 5 "As built": search limits, lock order, suggestions; new block "Phase 5 corrections" |
| `docs/TESTING.md` | new section "Phase 5 corrections"; Q16 table corrected |
| `docs/PHASE5_CORRECTIONS.md` | this report (new) |
| `docs/screenshots/phase5-corrections/` | before/after screenshots (new) |

**Test results:** new summaries `tests/results/phase5-corrections-gate.out`, `phase4-regression-after-phase5-corrections.out`, `phase3-regression-after-phase5-corrections.out`, `gate-phase2-regression-after-phase5-corrections.out`, `phase5-corrections-before-fix.out` and `phase5-corrections-found-during-development.out`, and their run folders.

**Not changed:**
- the database schema (`database/*.sql`, `docs/DATABASE.md`), the data, the accounts and the privileges;
- `setup.bat`, `README.md`;
- every page except `brands.php`'s one class;
- every Phase 2, 3 and 4 test, apart from the shared test frame (section 5).

---

## 4. Found during the correction work

1. **F-04 had one more place than the audit listed.** In run `20261213-083447-becfb5`, X8 failed 4 views: the "All <brand> models" button on a model's page, at 360 and 768 px. It was added to the CSS block. The next run, `20261213-083600-0c1a33`, passed 224 / 224.
2. **Test data clash, not an application fault.** In run `20261213-083311-e4315e`, P20's parts were first named "F01 part A1". That name really mentions P21's model `A1`, so P21 saw 3 mentions instead of 2. P20's parts were renamed; the next run passed 160 / 160.
3. **First run of the new tests on the old code** (run `20261213-083714-f4035a`). P21 stopped with "Undefined constant SUGGEST_BATCH", because that first version of the test read the new constant. The test was changed to need nothing new and run again (`20261213-083859-eb6d18`). The corrected code passed it again in run `20261213-083916-86de01`.

`tests/results/phase5-corrections-found-during-development.out` and `phase5-corrections-before-fix.out` list these runs with their failed checks. Each run folder keeps its full output.

---

## 5. Test frame

`tests/phase3-web.sh` starts the temporary web server used by the page and browser suites of Phases 3, 4 and 5. `tests/http-test.sh` does the same for Phase 2 suite E. Both used to start XAMPP's Apache with its own `htdocs` folder, so they always tested `C:\xampp\htdocs\rencille`, whichever copy they belonged to.

They now map `/rencille` to the project folder the script belongs to, using an Apache `Alias` with the same options as XAMPP's `htdocs`:
- For the installed project this is the same folder, so nothing changes there.
- For a review copy, the gates test the copy and not the installed project.

This is what made it possible to test the corrections without touching the installed project. No test check, limit or expected value was changed.

---

## 6. Test gates (all run on the corrected code, one after another, never at the same time)

| Gate | Run | Result |
|---|---|---|
| **Phase 5** (`tests/results/phase5-corrections-gate.out`) | `20261213-084226-6966a9` | **PASS**: P 160 / 160, Q 194 / 194, X 224 / 224, 192 screenshots |
| **Phase 4** (`phase4-regression-after-phase5-corrections.out`) | `20261213-084401-070328` | **PASS**: I 197 / 197, V 139 / 139, B 191 / 191, 144 screenshots |
| **Phase 3** (`phase3-regression-after-phase5-corrections.out`) | `20261213-084504-811874` | **PASS**: U 97 / 97, W 160 / 160, K 84 / 84, 76 screenshots |
| **Phase 2** (`gate-phase2-regression-after-phase5-corrections.out`) | `20261213-084553-1b9cfe` | **PASS**: R 158, A 171, B 115, C 113, D 38 (33 of 33 mutations caught), E 28 |

Every gate ends by comparing the server with its snapshot from the start, and all found it unchanged:
- 0 test resources left;
- the other 2 databases, 7 accounts and the privilege tables unchanged;
- the guarded database absent before and after;
- `app/config.php` absent;
- the application log and `storage/sessions` untouched.

**Security protections and database rules (owner requirement 10).** The gates above contain, unchanged, every earlier protection test:
- login on every page and endpoint;
- CSRF tokens on every form, with the refusals logged;
- output escaping;
- session and cookie rules, and login throttling;
- the daily database account's limited privileges;
- the database's own constraints: foreign keys, unique keys and checks;
- the Phase 2 mutation tests, which must catch all 33 mutations;
- the Phase 4 and 5 consistency rules: links only on cellphone parts, no link on a deleted model, the stale-form checks.

All pass.

### Re-run of the independent audit's own suites (extra evidence)

The four suites of the independent audit (AW pages, AC concurrency, AP performance, AB worst-case browser views) were run again, **unchanged**, on a fresh copy of the corrected code. They used the same safety frame as the gates: 0 resources were left, and the server, the guarded database, `app/config.php`, the log and the sessions were all unchanged.

**Results:** 314 passed and 7 failed (audit run `20261213-085944-cf2175`). In the original audit it was 254 passed and 67 failed.

| Suite | Original audit (old code) | Re-run (corrected code) |
|---|---|---|
| AW | 149 passed, 3 failed | 151 passed, 1 failed |
| AC | 8 passed, 3 failed | 7 passed, 4 failed |
| AP | 22 passed, 1 failed | 22 passed, 1 failed |
| AB | 75 passed, 60 failed | 134 passed, 1 failed |

**Now passing:**
- **AW-S13** (F-02): the `%2e%2e` return address is now refused.
- **AW-F85** (F-03): "Zebra case for A1" is now suggested.
- **All 76 worst-case views of AB** (F-04), and the 4 realistic live-search views. Before, 56 and 4 of them failed.

**The 7 remaining failures.** Each was examined. All 7 are checks whose setup or expected value describes the uncorrected behaviour. In each case the observed result is the corrected, intended behaviour:

| Check | Why it fails | What was observed |
|---|---|---|
| **AC-C01-1, -2, -3** and **AW-C01w** (F-01) | To force the overlap, these checks hold the new subcategory and require **two** saves waiting at once: "the move holds the part, waits for Battery; the link … waits for the part". After the correction the edit waits at the subcategory **before** it takes the part, so the link no longer waits: it finishes. The checks report "overlap not reached" | Both saves are saved, with no error (AW-C01w: Edit Item HTTP 303, Link HTTP 303). The part is in Battery and linked |
| **AC-C05** | Same reason ("overlap not reached") | The intended result: the link is saved, and the edit to RAM is refused with "This part is linked to 1 phone model(s), which specification categories do not keep. Remove the links first." Never a RAM item with a link (AC-D01: 0 orphans, 0 links on specification items) |
| **AB-chips** | Expects exactly one brand chip, the unbroken worst-case brand, to stick out of a 360 px screen | No chip sticks out any more. That is the purpose of F-04 |
| **AP-92** | Checks the page against the **old** documented value (30) | The page shows 100, as AP-91 confirms. The documents now say 100 (F-05); the code was not changed |

The forced overlaps of the project's own tests show the two saves really meeting under the new lock order:
- **P20, "part held":** both saves waiting at the same moment, both saved.
- **P20, "edit held at the new subcategory":** the audit's own setup, where the link is allowed to finish first.

**Earlier deadlock record.** `AC-C01-info` still prints MariaDB's "latest detected deadlock". That record is dated 2026-12-13 08:39:07. It comes from the run of the new tests against the uncorrected code (`20261213-083859-eb6d18`), not from this re-run, which started at 08:59:44.

**Performance (AP, 10,000 models, 20,000 items, 102,999 links):**
- Every page stays under 1 second.
- The slowest page is the model page with 3,000 registered parts: 471 ms, against 382 ms in the audit. Its page is about 11 KB larger, because it now finds suggestions that the 2,000-candidate cap used to hide. This is the expected cost of F-03.
- The other 15 page times are within 31 ms of the audit's, some faster and some slower.

The re-run's outputs are in `audit-recheck/` of the review package. Its screenshots are not included, to keep the package size down.

**Page times** (Q16; 2,008 models, 40,504 links, 5,007 items): every page 24–130 ms, against a limit of 1 second. Q17's model page with 4,102 suggestion candidates took 101 ms.

---

## 7. Not done, on purpose

- **No other finding was addressed.** F-06 to F-12 are informational and outside the authorized scope.
- **No new feature, no refactoring, no database change.**
- **The installed project was not changed.** It will be updated only if the owner approves this package.
- **`setup.bat` was not run, and `app/config.php` was not created.**
- **Phase 6 was not started.**
