# RENCILLE All-in-One Inventory Management System — Plan

**Business:** RENCILLE COMPUTER AND CELLPHONE REPAIR
**Developer:** Prince Jade Mondreal
**Status:** Phase 1 **approved on 2026-12-10** (D1–D4 and D6–D10 as recommended; D5 changed by the owner, see below). `docs/DATABASE.md` revision 4 **approved on 2026-12-10**. Phase 2 implemented on 2026-12-10, corrected after six reviews and **approved on 2026-12-11**. Phase 3 (authentication and dashboard) implemented on 2026-12-11 and **approved on 2026-12-11**. Phase 4 (inventory and category management) implemented on 2026-12-11 and **approved on 2026-12-11**. Phase 5 (cellphone compatibility management) implemented on 2026-12-11, approved with conditions after an independent audit, corrected (F-01 to F-05, `docs/PHASE5_CORRECTIONS.md`) and **approved on 2026-12-13**; the corrections were installed in this folder on 2026-12-13 and the Phase 2–5 gates passed on the installed project (`docs/TESTING.md`). Phase 6 (pricing and profit calculations) implemented on 2026-12-13 and **approved on 2026-12-13**, with its added Subcategory filter in Price History. Phase 7 (stock management and history) implemented on 2026-12-13 to 2026-12-14 and, after two documentation corrections, **approved on 2026-12-14**, with its added Subcategory filter in Movement History. Phase 8 (search and inventory reports) implemented on 2026-12-14 and **approved on 2026-12-14** with all its additions. Phase 9 (backup and restore) implemented on 2026-12-14 and **approved on 2026-12-14**. **Phase 10 (final testing, security review, deployment package) done on 2026-12-14; waiting for the owner's review** (test record: `docs/TESTING.md`; screenshots: `docs/screenshots/phase10/`). Not installed on the shop PC and not deployed anywhere.
- Revision 2: permanent item-code reservation.
- Revision 3: table-level rights so the app account can't write the code registry; in-depth restore testing; compatibility stated as tested on MariaDB 10.11.16 only.
- Revision 4: the app's full rights tested after every restore; the installer's fail-closed allowlist tested with a deliberately unlisted table; accurate checksum wording.
**Rule:** every phase follows this document. If the design changes, this file is updated first.

---

## 0. Approved decisions

All ten were approved on 2026-12-10. D5 was changed from the original recommendation; the approved rule is the one below the table. Nothing outside the agreed scope is built unless it is approved here.

| # | Topic | Approved decision | Rejected alternative |
|---|---|---|---|
| D1 | **Category levels** | Two levels: **main category** (Cellphone Parts, Computer Parts, CCTV, Piso WiFi) → **subcategory** (LCD, Battery, RAM…). Each main category has a **detail type**: *phone compatibility* or *specifications*, which decides which fields its items show. The owner can add both main categories and subcategories. | One flat list of categories (simpler, but reports can't group "all CCTV items"). |
| D2 | **Capital price when new stock is bought at a different cost** | Stock In records the cost of that batch. The item's capital price becomes the **weighted average** of the old stock and the new batch, and the change is written to price history automatically. | Use the **latest** purchase cost as the capital price. (Simpler, but overstates or understates the value of stock bought earlier at another price.) |
| D3 | **Realized (actual) profit** | When stock goes out as **Sold** or **Used in repair**, the form asks the actual price charged for the part (pre-filled with the retail price). A "Recorded parts profit" report adds these up for a date range. It is clearly labelled: **parts only — repair labor is not included.** | Show estimated profit only, and no realized figure. |
| D4 | **Deleting items** | "Delete" is allowed only for an item with no stock history except its opening stock (an item added by mistake). Every other item is **archived**: hidden from lists, history kept, can be restored. Archiving requires the quantity to be 0. | Allow deleting any item (this would destroy movement and price history, which the requirements say must stay complete). |
| D5 | **Duplicate items** (changed by the owner) | Item codes are globally unique. Names are **not** unique. An exact duplicate is refused; a similar item only triggers a warning. Details below. | Unique names (original recommendation, rejected: different products can share a name). |
| D6 | **Forgot password** | No email (the system is offline). A command on the shop PC, `tools/reset-password.bat`, sets a temporary password. Only someone at the PC itself can use it. | A printed one-time recovery code, entered on a "Forgot password" page (more convenient; a little more to build). |
| D7 | **Where the system can be opened** | **This computer only** (Apache refuses other devices for this app). | Also from phones/laptops on the shop Wi-Fi (handy, but anyone on the Wi-Fi can reach the login page). |
| D8 | **Phone model extra field** | Each phone model has an optional **"Other names / model codes"** field (e.g. Samsung Galaxy A12 → `SM-A125F, A125`), so searching by the code on the phone's back finds the model. | Model name only. |
| D9 | **Starting data** | Pre-fill the 4 main categories and the subcategories listed in the requirements. Phone brands and models start **empty**: the owner adds them (inline, from the item form). No compatibility is ever pre-filled. | Also pre-fill common brand names (Apple, Samsung, Oppo, Vivo, Xiaomi, Realme, Infinix, Tecno, Huawei) — brand names only, never models or compatibility. |
| D10 | **Report output** | Each report has a print-ready layout ("Print / Save as PDF" through the browser). | Also a CSV download for Excel (about half a day more). |

**D5 — approved duplicate rules**

1. **Item code: globally unique and permanently reserved.** Auto-made per main category (`CP-00012`), or typed by the owner (capitals A–Z, digits and hyphens; typed letters are turned into capitals). Compared without regard to case. Every code, generated or typed, is recorded in a permanent registry (`item_codes`) when its item is created. Deleting the item never releases the code, and a code can never be changed after creation (it stays the same if the item moves to another category). **The database enforces this with triggers and constraints, not just PHP**: see `docs/DATABASE.md` Section 5.3.
2. **Names may repeat.** Two items can share a name when they differ in **subcategory** (and therefore main category), **brand**, **model/part number** or **specifications**.
3. **Exact duplicate = refused.** An item is an exact duplicate when its subcategory, name, brand, model/part number and specifications are all the same as an existing item's (ignoring capital letters, extra spaces and blank lines). The database holds an **identity key** (a SHA-256 fingerprint of those five values, unique), so a duplicate is refused even if two saves happen at the same moment. Archived items count too: the message offers to restore the archived item instead.
4. **Similar item = warning.** Before saving, the form lists existing items that look alike, and the owner must tick "This is a different item" to save. "Similar" means any of:
   - same name ignoring spaces, punctuation and capitals (`iPhone11 LCD` ≈ `iphone 11 lcd`), in any category;
   - same brand and same model/part number (when a model number is filled in);
   - a name within 2 typing differences of another item's name in the same subcategory (`Iphone 11 LDC` ≈ `iPhone 11 LCD`).

   The warning also appears live while typing the name (the browser asks the server), but the server check on save is the one that counts.

---

## 1. System overview

A single-user web application that runs on the shop computer under XAMPP and is opened in the browser at `http://localhost/rencille`. It keeps one catalogue of everything the shop stocks — cellphone replacement parts, computer hardware, CCTV equipment and Piso WiFi components — with:

- the **capital price** (what one unit cost) and **retail price** (what one unit sells for), and the **estimated profit** per unit and for all stock on hand;
- the **quantity on hand**, changed only through Stock In, Stock Out and Stock Adjustment, each one recorded in a permanent **movement history**;
- a permanent **price history** of every capital and retail price change;
- for cellphone parts, a **compatibility list** of the phone models the owner has confirmed the part fits; for other items, **specifications** and **compatibility notes**;
- search, filters, low-stock alerts, printable reports, and backup/restore.

There is exactly one user, the administrator (the owner). There is no registration and no staff accounts.

**Environment on this PC** (checked 2026-12-10): XAMPP at `C:\xampp` with PHP 8.5 and MariaDB 10.11. XAMPP defaults the app works around:

- `php.ini` time zone is Europe/Berlin → the app forces **Asia/Manila** in PHP and on every database connection.
- MariaDB is not in strict SQL mode → the app turns **strict mode** on for its own connection, so bad values are refused instead of silently changed.
- MariaDB `root` has no password → the app uses **its own database accounts**, limited to the `rencille` database:
  - `rencille_app`, used by every page: rights granted table by table, read/write rows but **read-only on the item-code registry** (`item_codes`) and `schema_migrations`, and no structure changes;
  - `rencille_maint`, used only by the installer, upgrades and restore: may also change the table structure, and owns (is DEFINER of) the item-code triggers.
  - Neither account may get rights any other way: the installer removes any role or default role from them, refuses a server that grants rights to `PUBLIC`, and verifies each account in its own session (`docs/DATABASE.md` Section 8).
- **Database server:** tested on **MariaDB 10.11.16** (this PC's XAMPP) only. MySQL 8 is **unverified**, and the installer refuses untested servers (`docs/DATABASE.md` Section 10).
- PHP shows errors in the browser → the app hides them and writes them to `storage/logs/`.
- PHP sessions share `C:\xampp\tmp` → the app keeps its sessions in `storage/sessions/`.

---

## 2. Functional requirements

| ID | Requirement |
|---|---|
| FR-01 | The system has exactly one administrator account, created on first run through a setup page that closes itself afterwards. |
| FR-02 | The admin logs in with username and password, and can log out and change the password. |
| FR-03 | Every page except login and first-run setup requires a logged-in session. |
| FR-04 | The admin can add, view, edit, archive, restore and (when allowed by D4) delete inventory items. |
| FR-05 | Each item stores: item code, name, main category/subcategory, brand, model/part number, unit, capital price, retail price, quantity, low-stock level, description, specifications, compatibility notes. |
| FR-06 | The system refuses duplicate item codes and exact duplicate items, and warns about similar items before saving (D5). |
| FR-07 | The admin can add, rename, deactivate and delete (when unused) main categories and subcategories. |
| FR-08 | The admin can manage phone brands and phone models. |
| FR-09 | The admin can link a cellphone part to any number of phone models, and see all parts linked to a phone model. Duplicate links are refused. Links can be edited (note) and removed. |
| FR-10 | Compatibility exists only where the admin registered it; the system never creates links by itself. |
| FR-11 | The system shows per-unit estimated profit and totals: inventory capital, estimated retail value, estimated potential profit, in Philippine pesos. |
| FR-12 | Stock In increases quantity and records the batch cost; Stock Out decreases it with a reason; Stock Adjustment sets the counted quantity with a reason. |
| FR-13 | Quantity can never go below zero. |
| FR-14 | Every stock change is recorded with before/after quantities, date, reason, and reference; records are never edited or deleted. |
| FR-15 | Every price change is recorded with old and new prices, source and date. |
| FR-16 | The admin can search by item code, name, brand, model number, specifications, notes, and by phone brand/model; filter by category, subcategory and stock status; and sort the results. |
| FR-17 | The system flags low-stock and out-of-stock items on the dashboard, in the sidebar and on an Alerts page. |
| FR-18 | The system produces printable reports (see Module 14). |
| FR-19 | The admin can create, download, list and delete backups, and restore from a backup. |
| FR-20 | The admin can edit system settings (business details, default low-stock level, idle logout time, backup reminder). |
| FR-21 | The admin can switch between dark and light mode; the choice is remembered. |

## 3. Non-functional requirements

| Area | Requirement |
|---|---|
| Usability | Plain English labels, one main task per page, clear success and error messages, confirmation before destructive actions. Usable by a non-technical owner after a short walkthrough. |
| Performance | Every page loads in under 1 second with 10,000 items and 100,000 movement records on the shop PC. |
| Reliability | Every stock and price change runs in a database transaction: all of it saves or none of it does. Database constraints back up every important rule. |
| Data integrity | Money is stored as `DECIMAL`, never floating point. Quantities are whole numbers ≥ 0. History tables are append-only. |
| Security | Hashed passwords, prepared statements, CSRF tokens, escaped output, session protection, login throttling, security headers, private folders blocked (Section 4.3). |
| Offline | Works with no internet: Bootstrap, icons and fonts are stored in the project; no CDN. |
| Portability | Runs on a Windows PC with XAMPP: PHP 8+ and **MariaDB 10.11** (the tested version; MySQL 8 and other MariaDB versions are unverified, and the installer refuses them). Moving to another PC = copy folder + run setup + restore a backup. |
| Responsive | Usable from 360 px (phone) to desktop widths. Wide tables scroll sideways. |
| Accessibility | Text contrast meets WCAG AA in both themes; every form field has a label; keyboard usable. |
| Maintainability | No framework, no Composer: plain PHP organised into pages + services. Database changes ship as numbered migration files. |
| Browsers | Current Google Chrome and Microsoft Edge. |

---

## 4. System architecture

### 4.1 Layers

```
Browser (shop PC)
   │  open a page / submit a form
   ▼
Page file, e.g. items/edit.php             ← short page script ("controller")
   1. app/bootstrap.php: config, Asia/Manila time, session, security headers, login check
   2. POST: check CSRF token → validate input → call a service → redirect with a message (PRG)
   3. GET:  ask services for data → render HTML inside the shared layout
   │
   ▼
Services (app/Services)                    ← all business rules and SQL live here
   │  PDO prepared statements, transactions
   ▼
MariaDB 10.11 (InnoDB, utf8mb4) — tested version; MySQL 8 unverified
```

- **One gatekeeper for stock.** Only `InventoryService` changes `inventory_items.quantity`. Each change: start transaction → lock the item row (`SELECT … FOR UPDATE`) → check the rule (enough stock, quantity not negative) → write a `stock_movements` row → update the item → commit.
- **One gatekeeper for prices.** Only `PriceService` changes capital and retail prices, and it always writes a `price_history` row in the same transaction.
- **History is never edited.** Movement and price records are only ever inserted. A mistake is corrected with a new adjustment or price change, which itself is recorded.
- **Double-submit protection.** Each stock form carries a one-time token; a second submit of the same form (double click, browser refresh) is ignored.
- **Stale-form protection.** The Adjust Stock form remembers the quantity it showed; if stock changed since the form opened, the save is refused and the new quantity is shown.
- **JavaScript is a convenience only**: live profit preview, phone-model picker, field toggles by category type, confirmation dialogs, theme toggle. The server recalculates and re-validates everything.

### 4.2 Request flow

```
GET /rencille/items/edit.php?id=12
  bootstrap → Auth::requireLogin() → ItemService::find(12) → render form (with CSRF token)

POST /rencille/items/edit.php
  bootstrap → Auth::requireLogin() → Csrf::verify() → Validator → ItemService::update()
     ok    → Flash "Item saved." → redirect to items/view.php?id=12
     error → re-render form with messages under each field (HTTP 422)
```

### 4.3 Security design

- **Single admin, enforced by the database:** `users` has a `singleton` column that must be 1 and is unique, so a second row is impossible. `setup.php` works only while `users` is empty, then returns "already set up".
- **Passwords:** `password_hash()` (bcrypt, PHP default), at least 8 characters, `password_needs_rehash()` on login.
- **Login throttling:** 5 failed attempts within 15 minutes → login blocked for 15 minutes. Messages never reveal whether the username or the password was wrong.
- **Sessions:** strict mode, ID renewed at login and password change, cookies `HttpOnly` + `SameSite=Strict` (+ `Secure` when served over HTTPS), idle logout (default 30 minutes, set in Settings), logout destroys the session. A session also remembers a fingerprint of the password hash at login, so a password change or reset ends every other open login at its next click.
- **Login throttling details (as built):** counted per computer address with the database's clock; attempts while locked are neither checked nor recorded; failures before the last successful login or before the last password change/reset do not count (so `reset-password.bat` also lifts a lock).
- **CSRF:** every POST form has a token tied to the session; all changes use POST only. Checked centrally for every POST before any page code runs (`Web::start()`), including login and logout; a request the browser marks as cross-site (`Sec-Fetch-Site`) or from another `Origin` is refused even with a token.
- **SQL:** PDO with real prepared statements (`ATTR_EMULATE_PREPARES = false`), `ERRMODE_EXCEPTION`, strict SQL mode.
- **Output:** every value printed into HTML goes through `e()` (`htmlspecialchars`).
- **Input validation:** server-side for every field (type, length, range, allowed values); HTML5 attributes only as a convenience.
- **Headers:** Content-Security-Policy (`self` only, no inline scripts or styles), `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin`, `Cross-Origin-Opener-Policy: same-origin`, `Cache-Control: no-store` on pages; `X-Powered-By` removed.
- **Private folders:** `.htaccess` blocks `app/`, `database/`, `docs/`, `storage/`, `tools/` from the browser; directory listing off.
- **Access (D7):** the app's `.htaccess` allows this computer only (`Require local`).
- **Errors:** logged to `storage/logs/php-errors.log`, never shown on screen.

---

## 5. Database schema

The exact, reviewed definitions (CREATE TABLE statements, constraints, migration plan) are in `docs/DATABASE.md`; this section is the overview.

Database `rencille`, InnoDB, `utf8mb4` / `utf8mb4_unicode_ci` (case-insensitive comparisons, so "iphone 11 lcd" and "iPhone 11 LCD" compare as equal). IDs are `INT UNSIGNED AUTO_INCREMENT` unless stated. Money is `DECIMAL(12,2)`. Times are `DATETIME` in Asia/Manila. `database/schema.sql` will hold the exact definitions.

### 5.1 Tables

**users** — the one administrator

| Column | Type | Notes |
|---|---|---|
| id | INT UNSIGNED | PK |
| singleton | TINYINT UNSIGNED NOT NULL DEFAULT 1 | UNIQUE, `CHECK (singleton = 1)` → at most one row |
| username | VARCHAR(50) NOT NULL | UNIQUE |
| full_name | VARCHAR(100) NOT NULL | shown in the top bar |
| password_hash | VARCHAR(255) NOT NULL | |
| theme | ENUM('dark','light') NOT NULL DEFAULT 'dark' | |
| password_changed_at | DATETIME NOT NULL | sessions older than this are ended |
| last_login_at | DATETIME NULL | |
| created_at, updated_at | DATETIME NOT NULL | |

**login_attempts** — for throttling

| Column | Type | Notes |
|---|---|---|
| id | BIGINT UNSIGNED | PK |
| username | VARCHAR(50) NOT NULL | as typed |
| ip_address | VARCHAR(45) NOT NULL | |
| succeeded | TINYINT(1) NOT NULL | |
| attempted_at | DATETIME NOT NULL | INDEX (ip_address, attempted_at) |

**categories** — main categories

| Column | Type | Notes |
|---|---|---|
| id | INT UNSIGNED | PK |
| name | VARCHAR(80) NOT NULL | UNIQUE |
| code | VARCHAR(6) NOT NULL | UNIQUE, letters only, item-code prefix (CP, PC, CCTV, PW) |
| detail_type | ENUM('phone_compatibility','specifications') NOT NULL | decides item form fields (D1) |
| next_item_no | INT UNSIGNED NOT NULL DEFAULT 1 | counter for auto item codes; never goes back; skips codes already reserved (D5) |
| description | VARCHAR(255) NULL | |
| sort_order | SMALLINT UNSIGNED NOT NULL DEFAULT 0 | |
| is_active | TINYINT(1) NOT NULL DEFAULT 1 | inactive = hidden from new-item form |
| created_at, updated_at | DATETIME NOT NULL | |

**subcategories**

| Column | Type | Notes |
|---|---|---|
| id | INT UNSIGNED | PK |
| category_id | INT UNSIGNED NOT NULL | FK → categories.id, ON DELETE RESTRICT |
| name | VARCHAR(80) NOT NULL | UNIQUE (category_id, name) |
| sort_order | SMALLINT UNSIGNED NOT NULL DEFAULT 0 | |
| is_active | TINYINT(1) NOT NULL DEFAULT 1 | |
| created_at, updated_at | DATETIME NOT NULL | |

**item_codes** — permanent registry of every item code ever used (D5)

| Column | Type | Notes |
|---|---|---|
| code | VARCHAR(20) NOT NULL | PK; capitals A–Z, digits, hyphen only (CHECK) |
| first_item_name | VARCHAR(150) NOT NULL | name of the item the code was first used for |
| reserved_at | DATETIME NOT NULL | |

Rows are added only by a database trigger when an item is inserted, and triggers refuse every UPDATE and DELETE on this table. Codes of deleted items stay here as *retired*.

**inventory_items**

| Column | Type | Notes |
|---|---|---|
| id | INT UNSIGNED | PK |
| item_code | VARCHAR(20) NOT NULL | UNIQUE; FK → item_codes.code; cannot be changed after creation (trigger). Auto `CP-00001` per category code, or typed |
| name | VARCHAR(150) NOT NULL | not unique (D5); spaces trimmed/collapsed before saving |
| name_key | VARCHAR(150) NOT NULL | name in lower case, letters and digits only; finds similar names (D5) |
| identity_hash | CHAR(64) NOT NULL | UNIQUE. SHA-256 of subcategory + name + brand + model number + specifications, normalised (D5) |
| subcategory_id | INT UNSIGNED NOT NULL | FK → subcategories.id, RESTRICT. Main category comes through it |
| brand | VARCHAR(80) NULL | maker of the part/product (e.g. Kingston, Hikvision) |
| model_number | VARCHAR(80) NULL | part or product model number |
| unit | VARCHAR(20) NOT NULL DEFAULT 'pc' | pc, set, meter, box… |
| capital_price | DECIMAL(12,2) NOT NULL | `CHECK (capital_price >= 0)` |
| retail_price | DECIMAL(12,2) NOT NULL | `CHECK (retail_price >= 0)` |
| quantity | INT UNSIGNED NOT NULL DEFAULT 0 | `CHECK (quantity >= 0)`; changed only by InventoryService |
| low_stock_level | INT UNSIGNED NULL | NULL = use the default from settings; 0 = alert only when out of stock |
| description | TEXT NULL | |
| specifications | TEXT NULL | used by "specifications" categories |
| compatibility_notes | TEXT NULL | free text, e.g. "Fits ATX cases; needs 8-pin CPU power" |
| is_archived | TINYINT(1) NOT NULL DEFAULT 0 | `CHECK (is_archived = 0 OR quantity = 0)` (D4) |
| archived_at | DATETIME NULL | |
| created_at, updated_at | DATETIME NOT NULL | |

Indexes: `subcategory_id`, `(is_archived, name)`, `(is_archived, quantity)`, `name_key`, `(brand, model_number)`, `model_number`.

**phone_brands**

| Column | Type | Notes |
|---|---|---|
| id | INT UNSIGNED | PK |
| name | VARCHAR(60) NOT NULL | UNIQUE |
| created_at, updated_at | DATETIME NOT NULL | |

**phone_models**

| Column | Type | Notes |
|---|---|---|
| id | INT UNSIGNED | PK |
| brand_id | INT UNSIGNED NOT NULL | FK → phone_brands.id, RESTRICT |
| name | VARCHAR(100) NOT NULL | UNIQUE (brand_id, name), e.g. "iPhone 11" |
| other_names | VARCHAR(255) NULL | D8: model codes / other names, searchable |
| created_at, updated_at | DATETIME NOT NULL | |

**item_compatibility** — many-to-many between parts and phone models

| Column | Type | Notes |
|---|---|---|
| item_id | INT UNSIGNED NOT NULL | FK → inventory_items.id, ON DELETE CASCADE |
| phone_model_id | INT UNSIGNED NOT NULL | FK → phone_models.id, RESTRICT |
| notes | VARCHAR(255) NULL | e.g. "needs frame transfer" |
| created_at | DATETIME NOT NULL | |

PK `(item_id, phone_model_id)` → a duplicate link is impossible. INDEX `phone_model_id` for "parts for this model". The service also refuses links for items whose main category is not *phone compatibility*.

**stock_movements** — append-only ledger

| Column | Type | Notes |
|---|---|---|
| id | BIGINT UNSIGNED | PK |
| item_id | INT UNSIGNED NOT NULL | FK → inventory_items.id, RESTRICT |
| movement_type | ENUM('opening','stock_in','stock_out','adjustment') NOT NULL | |
| reason | VARCHAR(30) NOT NULL | from a fixed list per type (below) |
| quantity_change | INT NOT NULL | signed; `CHECK (quantity_change <> 0)` |
| quantity_before | INT UNSIGNED NOT NULL | |
| quantity_after | INT UNSIGNED NOT NULL | `CHECK (quantity_after = quantity_before + quantity_change)` |
| unit_cost | DECIMAL(12,2) NOT NULL | stock in: cost of this batch; others: capital price at that moment |
| unit_price | DECIMAL(12,2) NULL | actual price charged (D3), only for *sold* / *used in repair* |
| reference | VARCHAR(100) NULL | supplier, receipt no., job order no. |
| notes | VARCHAR(255) NULL | |
| movement_date | DATE NOT NULL | the business date (today by default; can be an earlier day, never a future one) |
| form_token | CHAR(32) NULL | UNIQUE; the stock form's one-time token, so a double submit can never save twice |
| user_id | INT UNSIGNED NOT NULL | FK → users.id |
| created_at | DATETIME NOT NULL | when it was recorded |

Direction rule as a CHECK: `opening` and `stock_in` must be positive, `stock_out` must be negative, `adjustment` either way.
Reasons: opening → `initial_stock`; stock_in → `purchase`, `customer_return`, `other`; stock_out → `sold`, `used_in_repair`, `defective`, `returned_to_supplier`, `lost`, `other`; adjustment → `physical_count`, `correction`, `damaged`, `other` (notes required for `other` and every adjustment).
Indexes: `(item_id, id)`, `(movement_date)`, `(movement_type, movement_date)`.

**price_history** — append-only

| Column | Type | Notes |
|---|---|---|
| id | BIGINT UNSIGNED | PK |
| item_id | INT UNSIGNED NOT NULL | FK → inventory_items.id, ON DELETE CASCADE |
| old_capital_price | DECIMAL(12,2) NULL | NULL on the first row |
| new_capital_price | DECIMAL(12,2) NOT NULL | |
| old_retail_price | DECIMAL(12,2) NULL | |
| new_retail_price | DECIMAL(12,2) NOT NULL | |
| source | ENUM('initial','manual','stock_in') NOT NULL | stock_in = weighted average (D2) |
| stock_movement_id | BIGINT UNSIGNED NULL | FK → stock_movements.id, for source = stock_in |
| notes | VARCHAR(255) NULL | |
| user_id | INT UNSIGNED NOT NULL | FK → users.id |
| changed_at | DATETIME NOT NULL | INDEX (item_id, changed_at), INDEX (changed_at) |

CHECK: an `initial` row has no old prices; any other row has old prices and changes at least one of them. The service writes exactly one `initial` row, when the item is created.

**system_settings** — key/value

| Column | Type | Notes |
|---|---|---|
| setting_key | VARCHAR(50) | PK |
| setting_value | VARCHAR(255) NOT NULL | |
| updated_at | DATETIME NOT NULL | |

Keys: `business_name`, `business_address`, `business_contact`, `low_stock_default` (5), `session_idle_minutes` (30), `backup_reminder_days` (7), `last_backup_at`. The service accepts only known keys and validates each value.

**schema_migrations** — `version` VARCHAR(20) PK, `applied_at` DATETIME. Records which database updates are applied.

Additional tables beyond the requested list: `subcategories` (D1), `item_codes` (permanent code reservation, D5), `login_attempts` (throttling), `schema_migrations` (safe upgrades). 13 tables in total.

**Triggers** (all protect item codes): `trg_items_reserve_code` (reserves the code when an item is inserted; refuses a code used before), `trg_items_code_fixed` (an item's code cannot change), `trg_item_codes_no_update` and `trg_item_codes_no_delete` (registry rows are permanent).

### 5.2 How the database enforces the important rules

| Requirement | Enforced by |
|---|---|
| No duplicate items (D5) | UNIQUE `item_code`; UNIQUE `identity_hash` refuses exact duplicates; similar items are warned about by `ItemService` using `name_key`, brand + model number and name distance |
| Item codes never reused (D5) | `item_codes` registry (PK) filled by trigger on item insert; triggers block changing an item's code and any UPDATE/DELETE of the registry; FK item → registry; format CHECKs (capitals only); the daily DB account has read-only rights on `item_codes` (cannot insert, change or delete registry rows) and no rights to drop triggers or tables; the triggers run with the rights of their DEFINER `rencille_maint`; restore merges the registry back |
| No negative stock | `quantity INT UNSIGNED` + CHECK; ledger `quantity_after` UNSIGNED; service checks before writing, with the row locked |
| Complete movement history | Every quantity change goes through `InventoryService` in one transaction with its ledger row; `quantity_after = quantity_before + quantity_change` CHECK; items with movements cannot be deleted (RESTRICT) |
| Accurate price history | Every price change goes through `PriceService` in one transaction with its history row |
| Many models per part, many parts per model | `item_compatibility` join table |
| No duplicate compatibility | Composite PK `(item_id, phone_model_id)` |
| Dynamic categories | `categories` / `subcategories` tables managed in the app |
| One admin | `users.singleton` UNIQUE + CHECK |

### 5.3 Entity Relationship Diagram

```mermaid
erDiagram
    categories      ||--o{ subcategories       : "has"
    subcategories   ||--o{ inventory_items     : "classifies"
    item_codes      ||--o| inventory_items     : "reserved for (kept after delete)"
    inventory_items ||--o{ item_compatibility  : "fits"
    phone_models    ||--o{ item_compatibility  : "is fitted by"
    phone_brands    ||--o{ phone_models        : "makes"
    inventory_items ||--o{ stock_movements     : "moves"
    inventory_items ||--o{ price_history       : "priced"
    stock_movements |o--o{ price_history       : "caused (weighted average)"
    users           ||--o{ stock_movements     : "recorded"
    users           ||--o{ price_history       : "recorded"

    categories {
        int id PK
        varchar name UK
        varchar code UK
        enum detail_type
    }
    subcategories {
        int id PK
        int category_id FK
        varchar name
    }
    item_codes {
        varchar code PK
        varchar first_item_name
        datetime reserved_at
    }
    inventory_items {
        int id PK
        varchar item_code UK,FK
        varchar name
        char identity_hash UK
        int subcategory_id FK
        decimal capital_price
        decimal retail_price
        int quantity
        int low_stock_level
        bool is_archived
    }
    phone_brands {
        int id PK
        varchar name UK
    }
    phone_models {
        int id PK
        int brand_id FK
        varchar name
        varchar other_names
    }
    item_compatibility {
        int item_id PK, FK
        int phone_model_id PK, FK
        varchar notes
    }
    stock_movements {
        bigint id PK
        int item_id FK
        enum movement_type
        varchar reason
        int quantity_change
        int quantity_before
        int quantity_after
        decimal unit_cost
        decimal unit_price
        date movement_date
    }
    price_history {
        bigint id PK
        int item_id FK
        decimal old_capital_price
        decimal new_capital_price
        decimal old_retail_price
        decimal new_retail_price
        enum source
    }
    users {
        int id PK
        varchar username UK
    }
```

(`system_settings`, `login_attempts` and `schema_migrations` stand alone.)

Plain-text summary:

```
categories      1 ──< subcategories      a main category has many subcategories
subcategories   1 ──< inventory_items    a subcategory has many items
item_codes      1 ──o inventory_items    each code belongs to at most one item, ever; stays after the item is deleted
inventory_items 1 ──< item_compatibility >── 1 phone_models   many-to-many
phone_brands    1 ──< phone_models
inventory_items 1 ──< stock_movements    full stock history
inventory_items 1 ──< price_history      full price history
stock_movements 1 ──< price_history      a stock-in that changed the average cost
users           1 ──< stock_movements, price_history   who recorded it
```

---

## 6. Price and profit logic

| Figure | Formula | Where shown |
|---|---|---|
| Capital price | Purchase cost per unit (weighted average, D2) | item form, lists |
| Retail price | Selling price per unit | item form, lists |
| **Estimated profit per unit** | retail − capital | item form (live), lists, item page |
| **Total inventory capital** | Σ (capital × quantity) | dashboard, valuation report |
| **Estimated retail value** | Σ (retail × quantity) | dashboard, valuation report |
| **Estimated potential profit** | Σ ((retail − capital) × quantity) | dashboard, valuation report |
| Weighted average on Stock In (D2) | (qty_before × capital + qty_in × batch_cost) ÷ (qty_before + qty_in), rounded to the centavo; if qty_before = 0 → batch_cost. Calculated in the order movements are **saved**, not by movement date (`docs/DATABASE.md` Section 4, "Backdated movements") | Stock In; written to price_history |
| **Recorded parts profit** (D3) | Σ ((unit_price − unit_cost) × units) over stock-outs with reason *sold* or *used in repair* in a date range | Reports, dashboard (this month) |

Rules:

- Totals include every item with stock on hand (archived items always have 0, D4).
- **Estimated** figures describe stock still on the shelf — money that *could* be made if everything sells at retail price. **Recorded parts profit** describes parts that actually left the shop, using the price really charged. The two are always on separate cards with different labels and an info note; neither is called "net profit" (rent, labor and other expenses are not recorded).
- A retail price below the capital price is allowed (clearance) but shows a warning, and the negative profit is shown in red.
- Money is handled as exact decimals: SQL `DECIMAL` sums; PHP works in whole centavos (integers), never floats.
- Display: `₱1,234.56`; negative `−₱50.00`. Input accepts `1500`, `1,500`, `1500.5`, `1,500.50`; refuses misplaced commas such as `1,50` (so it can never be read as ₱150).

---

## 7. Compatibility design

- Phone brands and models are entered by the owner (D9). Adding a model: pick brand, type name, optional other names/codes.
- On the page of a cellphone part, a **Compatible phone models** panel: search a model (type "11" → iPhone 11, iPhone 11 Pro…), add with optional note, remove, edit note. A model that does not exist yet can be added right there (brand + name).
- **Search by phone model** page: choose brand → model → see every part registered for it, with subcategory, stock, retail price and status.
- **Never assumed:** links exist only when the owner adds them. The model search page shows a second, separate list, "Items whose name mentions this model but are **not registered** as compatible", each with a "Register" button — it helps the owner but changes nothing by itself.
- Removing a phone model that still has links asks for confirmation and lists the parts first; deleting a brand requires it to have no models.
- Items in *specifications* categories (computer, CCTV, Piso WiFi) have no model links; they use the **Specifications** and **Compatibility notes** text fields, which are searchable.

---

## 8. Module breakdown

Each module lists purpose · functions · inputs · outputs · database · connections.

**M1. Administrator login and security**
- Purpose: let only the owner in.
- Functions: first-run setup (create the one admin), login, logout, change password, login throttling, idle logout, CLI password reset (D6).
- Inputs: username, full name, password (+ confirm); current password for changes.
- Outputs: session; messages "Wrong username or password", "Too many attempts, try again in N minutes".
- Database: `users`, `login_attempts`.
- Connections: every other module checks the session through `Auth`; the user id is stamped on movements and price history.

**M2. Dashboard**
- Purpose: one screen showing the state of the shop.
- Functions: cards — active items, total units, total inventory capital, estimated retail value, estimated potential profit, recorded parts profit this month (D3), low-stock count, out-of-stock count; lists — low/out-of-stock items (top 10), last 10 stock movements, last 5 price changes; backup reminder; quick actions (Add item, Stock in, Stock out, Search by phone model).
- Inputs: none.
- Outputs: the dashboard page.
- Database: read-only aggregates over `inventory_items`, `stock_movements`, `price_history`, `system_settings`.
- Connections: uses Report, Alert and Price calculations; links into each module.

**M3. Inventory management**
- Purpose: the catalogue of items.
- Functions: list (paged, 25/50/100), add, view, edit details, archive, restore, delete (D4). The add form includes opening quantity and prices. Add and edit refuse exact duplicates and warn about similar items (D5). The item code is chosen once at creation and shown read-only afterwards; a retired code is refused with the name of the item that first used it.
- Inputs: item code (optional), name, subcategory, brand, model number, unit, capital price, retail price, opening quantity, low-stock level, description, specifications, compatibility notes.
- Outputs: item list; item page with details, profit, stock status, compatibility panel, last movements, price history.
- Database: `inventory_items` (+ `item_codes`, filled by the database itself); on create also `stock_movements` (opening) and `price_history` (initial) in one transaction.
- Connections: Category (classification), Compatibility, Price, Stock, Search, Reports, Alerts. **Editing an item never changes quantity or prices** — those have their own forms so every change is recorded.

**M4. Category management**
- Purpose: organise items; let the owner add categories.
- Functions: add/rename/reorder/deactivate main categories (with code and detail type) and subcategories; delete only when unused; move items to another subcategory before deleting.
- Inputs: name, code, detail type, description, sort order.
- Outputs: category tree with item counts and stock value.
- Database: `categories`, `subcategories`.
- Connections: item form (choices and which fields show), search filters, report grouping, item-code prefix. A main category's detail type cannot change while it has items linked to phone models.

**M5. Cellphone compatibility management**
- Purpose: record which phone models each part fits (Section 7).
- Functions: brands CRUD, models CRUD, link/unlink part ↔ model, edit link note, search parts by model.
- Inputs: brand name; model name + other names; item + model + note.
- Outputs: compatibility panel on item pages; model page listing its parts; "not registered" suggestions.
- Database: `phone_brands`, `phone_models`, `item_compatibility`.
- Connections: Inventory (cellphone parts only), Search, Reports (R7).

**M6. Computer hardware specifications**
- Purpose: record specs and compatibility notes for computer, CCTV and Piso WiFi items.
- Functions: multi-line Specifications and Compatibility notes fields on the item form (shown for *specifications* categories), shown formatted on the item page; included in search.
- Inputs: free text (up to 5,000 characters each), e.g. "DDR4 3200MHz, 8GB, CL16 / Desktop DIMM".
- Outputs: specs on item page and search results.
- Database: `inventory_items.specifications`, `inventory_items.compatibility_notes`.
- Connections: Inventory, Search.

**M7. Capital and retail price management**
- Purpose: change prices safely with a record.
- Functions: "Change price" form on the item page (both prices, reason note), shows old → new and new profit before saving.
- Inputs: new capital price, new retail price, note.
- Outputs: updated prices; price history row.
- Database: `inventory_items` (prices), `price_history`.
- Connections: Stock In (weighted average, D2), Profit Calculator, Price History, Reports.

**M8. Automatic profit calculator**
- Purpose: show profit without manual math.
- Functions: per-unit profit (live in forms), per-item stock profit, totals (Section 6), recorded parts profit.
- Inputs: prices and quantities from the database; live form values for previews.
- Outputs: figures on forms, lists, dashboard and reports in ₱.
- Database: none of its own (calculations in SQL/`Money` helper).
- Connections: Dashboard, Inventory, Reports.

**M9. Stock In and Stock Out**
- Purpose: record goods arriving and leaving.
- Functions: Stock In (item, quantity, batch cost per unit pre-filled with current capital, reason, supplier/reference, date, notes); Stock Out (item, quantity ≤ on hand, reason, actual price charged for sold/used in repair, reference such as job order no., date, notes).
- Inputs: as listed.
- Outputs: new quantity, movement record, success message; Stock In may update capital price (D2).
- Database: `stock_movements`, `inventory_items.quantity`, `price_history` (when the average cost changes).
- Connections: Inventory, Price, Movement History, Alerts, Reports.

**M10. Stock adjustment**
- Purpose: correct the system to the real count.
- Functions: enter the counted quantity; the system computes the difference and records it; refuses if stock changed since the form was opened; refuses "no change".
- Inputs: item, counted quantity, reason, notes (required).
- Outputs: adjusted quantity, adjustment record.
- Database: `stock_movements`, `inventory_items.quantity`.
- Connections: Movement History, Alerts, Reports.

**M11. Inventory movement history**
- Purpose: see every stock change ever made.
- Functions: list with filters (date range, item, category, type, reason), running before → after per row, item-specific history on each item page; print.
- Outputs: table: date, item, type, reason, change (+/−), before, after, unit cost, price charged, reference, notes.
- Database: reads `stock_movements` (+ items, categories).
- Connections: Inventory, Reports (R4).

**M12. Price history**
- Purpose: see every price change.
- Functions: list with filters (date range, item, category, source); per-item history on the item page.
- Outputs: table: date, item, old → new capital, old → new retail, profit before → after, source, note.
- Database: reads `price_history`.
- Connections: Price management, Stock In, Reports (R5).

**M13. Smart search and filtering**
- Purpose: find any item fast.
- Functions: one search box in the top bar and on the item list. Matches item code, name, brand, model number, description, specifications, compatibility notes, **and registered phone models** (brand, model name, other names). Several words narrow the result ("samsung a12 lcd" must match all words somewhere). Filters: main category, subcategory, stock status (in stock / low / out), archived; sort by name, code, quantity, capital, retail, profit, last updated. Results say *why* they matched ("Compatible with Samsung Galaxy A12 — registered").
- Inputs: search text, filter choices (kept in the URL, so a search can be bookmarked or refreshed).
- Outputs: paged results with stock and prices.
- Database: `inventory_items`, `item_compatibility`, `phone_models`, `phone_brands`. `LIKE` matching on indexed columns — fast enough for this shop's size and, unlike full-text search, finds short tokens like "A12" or "11".
- Connections: Inventory, Compatibility.

**M14. Inventory reports** (each printable, with business name, filters and print date in the header; D10)
- R1 Inventory valuation — per main category and subcategory: items, units, total capital, retail value, potential profit; grand totals.
- R2 Stock status — full list with quantity and status; filter by category.
- R3 Low-stock & out-of-stock (reorder list) — with suggested reorder field left blank for writing.
- R4 Stock movements — date range, type, reason, category; totals in/out.
- R5 Price changes — date range.
- R6 Recorded parts profit (D3) — date range: units, sales value, cost, profit by category and item; labelled "parts only, excludes labor and expenses".
- R7 Compatibility — per brand/model, the registered parts; plus cellphone parts with no model registered yet.
- Database: read-only queries via `ReportService`.

**M15. Low-stock and out-of-stock alerts**
- Purpose: warn before stock runs out.
- Functions: status per item: *out of stock* (quantity 0), *low* (0 < quantity ≤ level), *in stock*. Level = the item's own level, else the default from settings. Badges in lists, count badge in the sidebar, dashboard cards, Alerts page with "Stock in" button per row. Archived items are ignored.
- Database: computed from `inventory_items` + `system_settings` (no stored status, so it can never be out of date).
- Connections: Dashboard, Inventory, Search filter, R3.

**M16. Database backup and restore**
- Purpose: protect the data against PC failure and mistakes.
- Functions: create backup (one `.sql` file in `storage/backups/`, named `rencille-backup-YYYYMMDD-HHMMSS.sql`, with a header line identifying the system and database version); download; list; delete; restore from a listed backup or an uploaded file; backup reminder on the dashboard after N days; `tools/backup.bat` for a backup without logging in.
- Item codes stay reserved through backup and restore: backups include the whole `item_codes` registry; the restore (run under the `rencille_maint` account) re-creates the code triggers from the system's own `schema.sql`, adds back every currently reserved code the backup didn't have (as retired), and verifies the triggers before finishing (`docs/DATABASE.md` Sections 5.3 and 8).
- Restore safeguards:
  - only files with the Rencille header **and** a matching SHA-256 checksum on their last line are accepted. A file that was cut short, damaged, or changed without recomputing the checksum is refused before anything is touched. The checksum detects accidental damage; it is **not** a digital signature and does not prove who made the file (anyone can recompute it), so the safeguards below do not rely on it;
  - files from a newer system version are refused;
  - the owner must type `RESTORE`;
  - a safety backup is made first;
  - only `DROP TABLE`/`CREATE TABLE`/`INSERT`/`SET` statements for the system's own tables are executed, **one statement per call**. A `CREATE DATABASE`, `USE` or trigger line is refused, so a restore can never touch another database or the code triggers;
  - if anything fails, the safety backup is put back automatically;
  - afterwards the owner is logged out and logs in again.

  The whole procedure was prototyped and tested before Phase 2 (`docs/DATABASE.md` Section 11.2), including the app account's full rights after every restore.
- **What the owner is told** (restore page and user guide, plain words): *"Only restore backups that you made yourself with this system and kept in a safe place. The system checks that a backup file is complete and undamaged, but it cannot tell who made the file. Do not restore backup files you received from someone else."*
- Implementation: written in PHP with PDO (no `exec()` of command-line tools), so it works the same on any XAMPP PC.
- Database: all tables; `system_settings.last_backup_at`.
- Connections: Settings (reminder days), Dashboard (reminder).

**M17. System settings**
- Purpose: adjust the system without editing files.
- Functions: business name/address/contact (on report headers), default low-stock level, idle logout minutes (5–240), backup reminder days; account section: change full name, username, password.
- Database: `system_settings`, `users`.
- Connections: Reports, Alerts, Auth, Backup.

**M18. Dark mode and light mode**
- Purpose: comfortable viewing day and night.
- Functions: toggle in the top bar; saved on the admin account and in a cookie (so the login page matches); Bootstrap 5.3 `data-bs-theme`; printouts always light.
- Database: `users.theme`.
- Connections: layout (all pages).

---

## 9. Folder and file structure

```
C:\xampp\htdocs\rencille\
├── .htaccess                    deny private folders, Require local (D7), no listing, headers
├── index.php                    dashboard
├── login.php  logout.php  setup.php  theme.php (POST: switch theme)
├── items\        index.php (list+search)  create.php  view.php  edit.php
│                 price.php (change price)  archive.php  restore.php  delete.php
│                 api-similar.php (JSON: similar items for the D5 warning)
├── categories\   index.php  category-edit.php  subcategory-edit.php  delete.php
├── compatibility\ index.php (search by phone model)  brands.php  models.php  model-edit.php
│                 link.php (POST add/edit/remove link)  api-models.php (JSON for the picker)
├── stock\        in.php  out.php  adjust.php  movements.php
├── prices\       history.php
├── alerts\       index.php
├── reports\      index.php  valuation.php  stock-status.php  reorder.php  movements.php
│                 prices.php  parts-profit.php  compatibility.php
├── backup\       index.php  create.php  download.php  restore.php  delete.php
├── settings\     index.php  account.php  password.php
├── app\
│   ├── bootstrap.php            config, timezone, session, headers, autoload, DB, helpers
│   ├── config.example.php       committed template;  config.php (real, git-ignored)
│   ├── Core\   Database.php  Auth.php  Session.php  Csrf.php  OnceToken.php  Flash.php
│   │           Validator.php  Money.php  View.php  Paginator.php  helpers.php (e())
│   │           Web.php (headers, session start, CSRF check of every POST, redirects, error pages)
│   │           NotInstalled.php ("not set up yet" page instead of an error)
│   │           Config.php (config + test-database mode)  Installer.php (logic of install-db)
│   │           AppRights.php (the fail-closed allowlist + rights check)  SqlScript.php (DELIMITER-aware splitter)
│   ├── Services\ CategoryService  ItemService  CompatibilityService  InventoryService
│   │             PriceService  SearchService  AlertService  ReportService
│   │             BackupService  SettingsService  UserService  DashboardService (dashboard figures)
│   └── Views\  layout.php  partials\ (sidebar, topbar, flash, pagination, item-status-badge…)
├── assets\
│   ├── vendor\ bootstrap-5.3.9\ (css+js bundle)  bootstrap-icons-1.13.2\ (css+fonts)   (stored locally, with their licences)
│   ├── css\    app.css (Rencille black/purple theme, print styles)
│   ├── js\     app.js (confirm dialogs, spinners, theme, number inputs)  item-form.js
│   │           stock-forms.js  compatibility.js
│   └── img\    logo.svg  favicon.svg
├── database\   schema.sql (full current design)  seed.sql (categories, settings)
│               migrations\ 0001_initial.sql …
├── storage\    backups\  logs\  sessions\  test-db\ (test accounts' passwords)   (all blocked from the browser, git-ignored)
├── tools\      install-db.php  setup.bat  backup.bat  backup.php
│               reset-password.bat  reset-password.php
├── tests\      automated tests per phase (run-phase2.sh …), blocked from the browser; never part of the app
├── .gitignore  keeps config.php, storage data and test files out of version control
└── docs\       PLAN.md (this file)  DATABASE.md  design-tests\  TESTING.md  INSTALLATION.md  USER-GUIDE.md
```

---

## 10. User interface and navigation

**Branding:** "RENCILLE" logo text with a chip/circuit icon; deep black (`#0d0b12`) surfaces with purple accents (`#7c3aed` primary, lighter `#a78bfa` for dark-mode text/links). Light mode: white/very light grey surfaces, same purple accents, dark text. Font: system font stack (no download needed). Icons: Bootstrap Icons. Few animations — only button spinners and the sidebar collapse.

**Layout:** fixed left sidebar (collapses to a menu button below 992 px) + top bar (global search, theme toggle, admin menu) + content area with page title, breadcrumb and the primary action button on the right.

**Sidebar:**

```
RENCILLE  Inventory
──────────────────────
◼ Dashboard
INVENTORY
  ◼ All Items
  ◼ Add Item
  ◼ Categories
PHONE COMPATIBILITY
  ◼ Search by Phone Model
  ◼ Brands & Models
STOCK
  ◼ Stock In
  ◼ Stock Out
  ◼ Adjust Stock
  ◼ Movement History
  ◼ Alerts            (3)   ← count badge
PRICES
  ◼ Price History
REPORTS
  ◼ Reports
SYSTEM
  ◼ Backup & Restore
  ◼ Settings
```

**Pages:**

| Page | Layout |
|---|---|
| Login | Centered card: logo, username, password, "Log in". Theme follows the cookie. |
| Setup (first run) | Same card style: full name, username, password, confirm. |
| Dashboard | Row of 4 money cards (capital, retail value, potential profit, recorded parts profit this month — different colour, info icon) · row of 4 count cards (items, units, low, out) · two columns: low/out list and recent movements · recent price changes · backup reminder banner when due. |
| All Items | Filter bar (search, category, subcategory, status, archived, sort) · table: code, name, category › subcategory, qty + status badge, capital, retail, profit/unit, actions (view, stock in/out, edit) · pagination · totals of the filtered list in the footer. |
| Add / Edit Item | Two-column form: *Basic* (code, name, category → subcategory, brand, model no., unit), *Prices & stock* (capital, retail, live profit, opening quantity — add only, low-stock level), *Details* (description; specifications + compatibility notes for specification categories). After saving a cellphone part, the page offers "Add compatible models". |
| Item page | Header (name, code, status badge, actions: Stock in, Stock out, Adjust, Change price, Edit, Archive) · info cards (qty, capital, retail, profit/unit, stock value) · Compatible models panel **or** Specifications panel · tabs: Movements, Price history. |
| Categories | Accordion of main categories (code, detail type, item count) with their subcategories; add/edit buttons; delete only when unused. |
| Search by Phone Model | Brand select → model type-ahead → table of registered parts (stock, price) → separate "mentioned but not registered" list. |
| Brands & Models | Left: brands list with add; right: models of the selected brand (name, other names, number of linked parts). |
| Stock In / Out / Adjust | Item picker (type-ahead showing code, name, qty) · current quantity shown · fields per module · preview line ("Stock will be 12 → 17", "New capital ₱850.00 → ₱862.50") · confirm button. |
| Movement History / Price History | Filter bar + table + print button. |
| Alerts | Two tabs: Out of stock, Low stock; each row with "Stock in" button. |
| Reports | Cards linking to R1–R7; each report: filters on top, print button, print layout with business header. |
| Backup & Restore | "Create backup now" button, last backup date, list of backups (date, size, download, restore, delete), upload-and-restore section with warnings and the RESTORE confirmation. The warning includes the "only restore your own backups" text from Module 16: the file check catches damage, not who made the file. |
| Settings | Tabs: Business, Inventory defaults, Security (idle minutes), Backup reminder, Account (name, username, password). |

Feedback: green success / red error toasts with close button; errors shown under each field; confirmation modal before archive, delete, unlink, stock out, adjust and restore; empty-state messages with the next step ("No items yet — Add your first item").

---

## 11. System workflows

**First run**
1. Owner opens `http://localhost/rencille` → no admin yet → setup page.
2. Enters name, username, password → admin created → logged in → dashboard.
3. Setup page is closed from then on.

**Add a cellphone part (e.g. iPhone 11 LCD)**
1. Add Item → category *Cellphone Parts* → subcategory *LCD / Display*.
2. Name "iPhone 11 LCD (Incell)", capital ₱1,200, retail ₱1,800 → live profit ₱600; opening qty 3.
3. Save → duplicate check (exact = refused; similar = warning, tick to continue) → item + opening movement (+3) + initial price row, in one transaction.
4. Item page → Compatible models → type "iPhone 11" → not found → "Add model": brand Apple, name iPhone 11 → link created.

**Stock In** — pick item → qty 5, batch cost ₱1,250 → preview "3 → 8; capital ₱1,200.00 → ₱1,231.25" → confirm → movement (+5) + price history (stock_in) + new quantity.

**Stock Out** — pick item → qty 1, reason *Used in repair*, price charged ₱1,800, reference "JO-0045" → check 1 ≤ 8 → movement (−1) → 7 left; if 7 ≤ low-stock level → alert appears.

**Adjust** — physical count finds 6 → enter 6, reason *physical count*, note → movement (−1), quantity 6.

**Change price** — item page → Change price → retail ₱1,900 → preview profit ₱668.75 → save → price history (manual).

**Find a part for a customer's phone** — Search by Phone Model → Apple → iPhone 11 → registered parts with stock and price; or type "iphone 11 lcd" in the top search.

**Backup** — Backup & Restore → Create → file saved and download offered; copy it to a flash drive / cloud.

**Restore** — choose backup → read warning → type RESTORE → safety backup → restore → logged out → log in.

---

## 12. Development roadmap

### Time assessment

| Phase | Work | Estimate |
|---|---|---|
| 1 | Planning (this document) | done after approval |
| 2 | Database + configuration | 1 day |
| 3 | Authentication, layout, theme, settings, dashboard shell | 1.5 days |
| 4 | Categories + inventory (incl. price fields, opening stock) | 2 days |
| 5 | Compatibility | 1 day |
| 6 | Price changes, history, profit totals | 1 day |
| 7 | Stock in/out/adjust, movement history, alerts | 1.5 days |
| 8 | Search + reports | 1.5 days |
| 9 | Backup + restore | 1 day |
| 10 | Testing, security review, deployment, user guide | 1.5 days |
| | **Total** | **≈ 12 working days** |

**Assessment:** the full agreed scope fits the **2-week** target (10–12 working days), provided each phase is reviewed and approved within about a day. **One week is not realistic** without cutting testing, which I do not recommend for a system that holds the shop's stock and money figures. No feature has been removed. If the deadline must be shorter, these are the candidates — **none is applied without your approval**:

1. Reports R5 and R7 become filters on existing pages (Price History, Search by Phone Model) instead of separate printable reports (saves ~½ day).
2. Brand/model management only from the item page, without the separate Brands & Models page (saves ~½ day).
3. Backup without the web restore page; restore through `tools/restore.bat` only (saves ~½ day).

### Phases

**Phase 2 — Database design and configuration**
- Tasks: `schema.sql` with all tables, constraints, indexes and the item-code triggers; `seed.sql` (categories, subcategories, settings); migration 0001; `install-db.php` (creates DB, the `rencille_app` and `rencille_maint` accounts with random passwords, `config.php`, applies migrations, verifies tables and triggers); `setup.bat`; `Database.php` (PDO, strict mode, +08:00); `bootstrap.php` skeleton; `.htaccess` files; README.
- Files: `database/*`, `tools/install-db.php`, `tools/setup.bat`, `app/bootstrap.php`, `app/config.example.php`, `app/Core/Database.php`, `.htaccess`, `storage/*/.htaccess`.
- Expected: running `setup.bat` produces a working `rencille` database with seed data.
- Dependencies: Phase 1 approval.
- Testing: install on an empty server; re-run is safe (no duplicates); each constraint rejects bad rows (negative qty, duplicate code / identity key / compatibility link, second admin, wrong movement direction or reason, before+change≠after, missing price charged on sold/used in repair, archived item with stock); the three design-test suites in `docs/design-tests/` re-run against the real `install-db.php` (its allowlist, a deliberately unlisted table getting no rights, the full rights check of `rencille_app`, and the mutation check).
- Done when: all constraint tests pass and the schema matches this plan.

**Phase 3 — Authentication and dashboard**
- Tasks: setup, login, logout, throttling, sessions, CSRF, headers, layout (sidebar, top bar, flash), Bootstrap + icons stored locally, Rencille theme, dark/light toggle, Settings (business, defaults, account, password), dashboard shell with cards (values filled as modules arrive), `reset-password.bat` (D6).
- Files: `setup.php`, `login.php`, `logout.php`, `theme.php`, `index.php`, `settings/*`, `app/Core/{Auth,Session,Csrf,Flash,Validator,View}.php`, `app/Services/{UserService,SettingsService}.php`, `app/Views/*`, `assets/*`, `tools/reset-password.*`.
- DB changes: none (tables from Phase 2).
- Testing: auth test cases (Section 13 A), every page redirects to login when logged out, CSRF rejection, theme persistence, contrast check in both themes, phone width.
- Done when: owner can set up, log in/out, change settings and theme; all A-tests pass.
- **As built (2026-12-11):**
  - Files beyond the list above: `app/Core/Web.php` (shared request handling), `app/Core/NotInstalled.php`, `app/Core/helpers.php`, `app/Core/Money.php` (display only; parsing stays in Phase 4), `app/Services/DashboardService.php` (dashboard figures and the sidebar alert count), `app/Services/AlreadySetUp.php`; tests `tests/phase3-unit.php`, `tests/web-test.php`, `tests/browser-test.php`, `tests/phase3-web.sh`, `tests/run-phase3.sh`.
  - Local libraries: Bootstrap 5.3.9 and Bootstrap Icons 1.13.2 (from the npm registry; checksums verified, see `docs/TESTING.md`).
  - "Must choose a new password" after `reset-password.bat` is the `system_settings` row `password_reset_pending` (`'1'` until the new password is saved). It is a data row, added when first used: no schema change, `seed.sql` unchanged.
  - The dashboard already shows real figures from the Phase 2 tables (empty until items exist): capital, retail value, potential profit, recorded parts profit this month, counts, low/out-of-stock list, recent movements and price changes, and the backup reminder. The business name from Settings is shown under the Dashboard title.
  - Pages of later phases appear in the sidebar and quick actions as inactive entries labelled with their phase.
  - Without `app/config.php` every page shows a "Not set up yet" page (503) with the setup steps, and starts no session.

**Phase 4 — Inventory and category management**
- Tasks: category/subcategory CRUD; item list (basic search/filter/paging), create (with opening stock + initial price via services), view, edit, archive, restore, delete (D4); live profit preview; field toggles by detail type; `Money` parsing/formatting.
- Files: `categories/*`, `items/*` (except price.php), `CategoryService`, `ItemService`, minimal `InventoryService::recordOpening`, minimal `PriceService::recordInitial`, `Money.php`, `item-form.js`.
- Testing: B and C tests; duplicates refused; peso parsing edge cases.
- Done when: owner can build the catalogue; every created item has its opening movement and initial price row.
- **As built (2026-12-11):**
  - Pages: `items/index.php` (list), `create.php`, `view.php`, `edit.php`, `archive.php`, `restore.php`, `delete.php`, `api-similar.php` (the live similar-items check, JSON, login required); `categories/index.php`, `category-edit.php`, `subcategory-edit.php`, `delete.php` (delete, or move all items then delete).
  - Classes beyond the list above: `app/Core/Paginator.php`, `app/Services/Refused.php` (a refusal with the form field it belongs to). Views: `app/Views/items/*`, `app/Views/categories/*`, `app/Views/not-found.php` (404 inside the layout), `app/Views/partials/pagination.php`.
  - Changed approved files: `Database.php` (`duplicateKey()`: which unique key a 1062 error hit), `Money.php` (parsing and exact centavo arithmetic added; negative amounts are now shown with the real minus sign, `−₱50.00`), `Validator.php` (multi-line text, optional text and numbers, amounts, choices, ids, tick boxes), `View.php` (`notFound()`), `helpers.php` (stock status, badges, ids from the request, list links), `layout.php` (optional page scripts), `sidebar.php` (All Items, Add Item and Categories are now active), `topbar.php` (the search box now searches the item list), `dashboard.php` (item names and Add item link to the new pages), `app.css`, `app.js`; and, to fix a Phase 3 fault found by the tests (next point), `UserService.php` and `SettingsService.php`.
  - **Item codes:** a typed code is trimmed and put in capitals, and must match the database's own format (A–Z, digits, hyphen, at most 20). The automatic code is `PREFIX-00001` upwards and skips every code in `item_codes`. A retired code is refused with the name the item had when the code was first used (`item_codes.first_item_name`). The edit form shows the code as read-only text, not as a field.
  - **Duplicates and similar items (D5):** an exact duplicate (same subcategory, name, brand, model number and specifications, ignoring capitals and extra spaces) is refused, also when the existing item is archived (then the message offers Restore). Similar items need the tick "This is a different item": same name ignoring spaces and punctuation in any category; same brand and model number; or a name at most 2 characters different in the same subcategory. On edit, the tick is asked for only when name, brand, model number or subcategory changed.
  - **Opening stock and prices:** saving a new item writes the item, its opening movement (only when the opening quantity is above 0) and its initial price row in one transaction. Edit changes details only; code, quantity and prices are not on the edit form and are ignored if sent.
  - **Detail types:** for cellphone categories, specifications and compatibility notes are refused (not silently dropped); the form hides them and warns if text was already typed. A category's detail type cannot change while its items have phone-model links (M4), nor change to "phone compatibility" while its items have specifications or notes. A category code can change only while the category has no items (the prefix of existing codes never changes).
  - **Categories:** delete only when unused; a used subcategory offers "Move all items" (all or nothing; refused if a move would create an exact duplicate, or move specifications into a cellphone category or phone links out of one). Inactive categories and subcategories are hidden from Add Item, but an item already in one can still be edited.
  - **Archive and delete:** archive only at quantity 0; restore is a button (POST). Delete (D4) only when the item has no movements other than its opening stock and no price changes; its code stays reserved.
  - **Difference from Section 10:** archive and delete ask for confirmation on **their own page** (`items/archive.php?id=…`, `items/delete.php?id=…`) instead of a modal dialog. The page shows the reason when the action is not allowed, works without JavaScript, and the action is still a POST with the CSRF token. This can be changed to a modal if the owner prefers.
  - The item list's footer shows the totals of the filtered list (units, stock value, retail value, potential profit) from the stored prices; Phase 6 adds price changes but these totals are already correct. The list's search is the basic one: item code, name, brand, model number, specifications and compatibility notes, every word (up to 8) must match. The full search of Phase 8 adds the description, phone models and "why it matched".
  - On the item page, Stock in, Stock out, Adjust, Change price and the compatible-models panel are shown inactive, labelled with their phase. The Movements and Price history tabs are plain sections when JavaScript is off.
  - Phones: the item list keeps code, name, quantity and status in two columns below 576 px (the retail price moves under the name); every page was checked at 360, 768, 1280 and 1920 px in both themes.
  - Grey and red outline buttons (Cancel, Archive, Delete, Clear) now have RENCILLE theme colours: Bootstrap's own colours were below WCAG AA contrast on these backgrounds (found by the browser test).
  - **Login lock (Phase 3), corrected:** a failed login made in the same second as setup, a password change or a reset was not counted towards the 5-failure lock, because the times have whole seconds only (found when the Phase 3 gate failed once in A5). Failed logins are now ordered by their number: setup, change and reset store the highest `login_attempts.id` in the data row `login_failures_after_id` (`docs/DATABASE.md` Section 7), and only later failures count. The time condition stays as a second check. No schema change; the lock rules themselves (5 failures, 15 minutes) are unchanged.
  - **Item images are not part of this plan** (no table, folder or form field in Sections 5, 8 and 9, nor in `docs/DATABASE.md`), so none were built. If the owner wants a photo per item, the proposal for separate approval: one optional JPEG/PNG/WebP per item, at most 2 MB, re-encoded by PHP GD (which also strips hidden data), stored as `storage/images/<item id>.<ext>` outside the web folder and shown through a login-protected PHP page; a new column `inventory_items.image_file` (migration 0002); included in backups (Phase 9).
  - Tests: `tests/phase4-unit.php` (I), `tests/phase4-web.php` (V), `tests/phase4-browser.php` (B), `tests/phase4-race.php` (helper for B3d), `tests/run-phase4.sh` (gate). The shared web and browser test code moved unchanged from `web-test.php` and `browser-test.php` into `tests/web-lib.php` and `tests/browser-lib.php`; `browser-lib.php` also has a new `BrowserSession` class (the same page checks as Phase 3 suite K, as methods) used by suite B.

**Phase 5 — Compatibility management**
- Tasks: brands/models CRUD, item compatibility panel, model picker (JSON endpoint), Search by Phone Model page with "not registered" list.
- Files: `compatibility/*`, `CompatibilityService`, `compatibility.js`.
- Testing: D tests (many-to-many, duplicate refused, edit/delete, non-phone items refused, no automatic links).
- Done when: owner can register, edit, remove and search compatibility.
- **Design details (2026-12-11, written before building; Sections 7, 9 and 10 stay valid):**
  - Pages: `compatibility/index.php` (Search by Phone Model; `index.php?model=…` is the model's page), `brands.php` (Brands & Models), `brand-edit.php` and `brand-delete.php` (add, rename, delete a brand), `model-edit.php` (add or edit a model), `model-delete.php` (the confirmation that lists the linked parts), `link.php` (POST: link one or more models, add a new model and link it, edit a note, remove a link; GET: the confirmation pages for Register, Edit note and Remove), `api-models.php` (JSON for the picker, login required). The `models.php` of Section 9 is covered by `brands.php` (the models of the chosen brand) and `model-edit.php`.
  - Names: spaces at both ends removed and runs of spaces made one. Brand at most 60 characters, model name 100, other names 255 in total (separated by commas; empty and repeated entries dropped), note 255 (one line). Duplicates ignore capitals (the database collation): a brand name once; a model name once per brand.
  - Item page panel (cellphone parts only): the linked models (brand, model, other names, note) with Edit note and Remove; a search field (type "11" or "SM-A125F"; without JavaScript it is a normal search, with JavaScript the results appear while typing); tick one or more models, optional note, **Link**; "Model not in the list?" adds a model (existing or new brand, name, other names, note) and links it in one save. Linking several models is all or nothing.
  - **Never assumed:** a link is created only by the owner's own POST (Link, Add model and link it, or Register after its confirmation page). "Mentioned but not registered" = an active item of a phone-compatibility category whose name or model/part number contains the model's name or one of its other names as whole words (capitals ignored; a space in the model name also matches a hyphen or no space, so "iPhone 11" matches "iPhone11"), and that is not linked to that model. It is listed on the model's page (and, the other way round, the item page lists models its name mentions); each entry has a Register button that opens a confirmation page. Nothing is linked by viewing, searching or suggesting.
  - Refusals: a link that already exists ("already registered", also when two saves happen at the same moment: the table's primary key); an item of a specifications category (D1); an archived item (its links are shown but not changed; restore it first); a brand with models; a model name already used in that brand.
  - Deleting a model: the confirmation page lists every linked part (archived ones too); the POST carries the list that was shown, and if the links changed in the meantime the delete is refused and the page shown again. Links are removed first, then the model, in one transaction; the parts are kept.
  - Protection added to Phase 4 code: an item edit that moves a linked part into a specifications category is also checked inside the save transaction (links can now be added at the same moment).
- **As built (2026-12-11):** as designed above, with these details.
  - Files: the pages listed above; `app/Services/CompatibilityService.php`; views `app/Views/compatibility/` (`search.php`, `brands.php`, `brand-form.php`, `brand-delete.php`, `model-form.php`, `model-delete.php`, `link-add.php`, `link-confirm.php`) and `app/Views/partials/compat-picker.php` (the model search, tick list and "Model not in the list?" form, shared by the item page and `link.php?item=…`); `assets/js/compatibility.js`. **No database change:** the Phase 2 tables `phone_brands`, `phone_models` and `item_compatibility` are used as they are (no migration).
  - Changed approved files: `ItemService.php` (the subcategory check inside the edit transaction, next point), `helpers.php` (`search_text()`: a trimmed search word from the request, at most 100 characters), `items/view.php` and `app/Views/items/view.php` (the working panel replaces the inactive one), `sidebar.php` and `dashboard.php` (Search by Phone Model and Brands & Models are now active links), `app/Views/items/form.php` (the hint for cellphone parts now names the panel), `app.css` (a Phase 5 block at the end), and one assertion in `tests/phase4-web.php` that expected the panel to be inactive.
  - **Item edit protection:** when an edit moves a part to another subcategory whose category is not "phone compatibility", the links are counted with `LOCK IN SHARE MODE` inside the same transaction; if any exist the edit is refused with "This part is linked to N phone model(s), which specification categories do not keep. Remove the links first." A link saved at the same moment either waits for the edit or makes the edit see it.
  - **Link saves lock in one order** (the part's subcategory and category, then the part `FOR UPDATE`, then the models), so a link save, an item edit and a model delete at the same moment cannot leave a link on a specifications part or on a deleted model. Since the Phase 5 corrections an item edit that changes the subcategory locks in the same order (the new subcategory and its category, then the item; F-01 below). If MariaDB still reports a deadlock or lock timeout (1213/1205), the save is refused with "Another change was being saved at the same moment, so nothing was saved. Please try again." and nothing is written.
  - Linking: at most 50 models in one save, all or nothing; if any chosen model is already linked, nothing is linked and the message names it; a model deleted while the page was open is reported ("One of the chosen phone models no longer exists. Search again."). The note is optional (one line, at most 255 characters) and is the same for every model ticked in that save; each link's note can be edited later.
  - Search: up to 6 words; every word must appear in the brand, the model name or the other names (capitals ignored); exact model names first, then names that start with the text, then the rest. The model search on the item page (and on `link.php?item=…`) and the results that appear while typing show at most 30 models, with "More models match — type more of the name."; the Search by Phone Model page's own result list (after pressing Search, or without JavaScript) shows at most 100, with "Only the first 100 are shown — type more of the name." (corrected in the Phase 5 corrections, F-05: this line said 30 for both). Without JavaScript the search field is a normal GET search; with JavaScript results appear while typing (250 ms pause, an older answer never replaces a newer one). The search page goes straight to the model's page when exactly one model matches.
  - "Mentioned but not registered": on the model's page at most 50 parts (the database pre-filters with LIKE on every word, then the whole-word check of Section 7 runs in PHP on **every** candidate, read 2,000 at a time in name order until 50 mentions are found or none are left; before the Phase 5 corrections only the first 2,000 candidates were checked, F-03); on the item page at most 20 models. Each opens the Register confirmation page; the suggestion is never a link by itself.
  - **Difference from Section 10:** Register, Edit note, Remove, Delete brand and Delete model ask for confirmation on **their own page** instead of a modal dialog, as Phase 4 did for archive and delete (works without JavaScript; the action is still a POST with the CSRF token).
  - The Brands & Models page shows the brands on the left (models and links counted) and the chosen brand's models on the right; a filter field appears when the brand has more than 8 models.
  - Fault found and fixed during development: `model-delete.php` first checked the list of shown parts with one regular expression that PCRE rejected as too large, so every model delete was refused as "changed" and a PHP warning was written to the log (found by web suite Q). The list is now split and every id checked separately.
  - Tests: `tests/phase5-unit.php` (P), `tests/phase5-web.php` (Q), `tests/phase5-browser.php` (X), `tests/phase5-race.php` (helper for the races in P), `tests/run-phase5.sh` (gate).
- **Phase 5 corrections (2026-12-13):** the owner approved Phase 5 with conditions after an independent audit and authorized a limited correction round for its findings F-01 to F-05 only. No new feature, no database change, no change to the approved design; the full record is `docs/PHASE5_CORRECTIONS.md`.
  - **F-02 (security, Low; fixed first):** `Web::safeReturn` accepted `/rencille/%2e%2e/…`, which browsers resolve as `/rencille/../…` and so outside this system (same computer only), and also `/rencille/..?x` / `/rencille/..#x`. It now refuses any percent-escape in the path part of a return address (before `?` or `#`) and a `.` or `..` step directly before `?` or `#`. Query strings keep their escapes (search texts), so the system's own return addresses work as before.
  - **F-01 (Low):** an Edit Item save that moves a part to another subcategory of the **same** main category, at the same moment as a link save of that part, could deadlock (the edit locked the part, then the category; the link the category, then the part), and the edit then ended on the "Something went wrong" page. `ItemService::update` now locks the new subcategory and its category first and the item second (the order of link changes and of `CategoryService::moveItems`), refuses with "Another change was being saved at the same moment, so nothing was saved. Please try again." if the item was moved by another save in between, and turns MariaDB errors 1205/1213 into that same message. The inaccurate code comment ("Link changes lock the part first") was corrected.
  - **F-03 (Low):** "Mentioned but not registered" checks every pre-filter candidate (point above), so a real mention is no longer left out when more than 2,000 parts merely contain the model's text inside other words (e.g. "A1" in "A10").
  - **F-04 (Low):** names typed without spaces at their full length (brand 60, model 100, part 150 characters, notes and other names 255) made several pages wider than the screen. `app.css` now lets the page title, breadcrumb, card titles, form labels, notes, brand chips, the model card's buttons and the brand's models table (`brands.php`: new class `models-table`) wrap such text; names with spaces look as before.
  - **F-05 (Informational):** the search limits above were described wrongly in this plan and in `docs/TESTING.md`; both now say 100 for the Search by Phone Model page and 30 for the model search on the item page and the results while typing.
  - Test frame: `tests/phase3-web.sh` and `tests/http-test.sh` now serve `/rencille` from the project folder they belong to (an Apache `Alias` with XAMPP's own htdocs options). For the installed project this is the folder XAMPP serves anyway; it lets the gates test a separate copy (here the corrected review copy) without touching `C:\xampp\htdocs\rencille`.
  - Regression tests: P19-P21 (`tests/phase5-unit.php`, with a new `move` action in `tests/phase5-race.php`), Q17 (`tests/phase5-web.php`) and X8 (`tests/phase5-browser.php`). Run against the uncorrected code they fail (P 21, Q 12, X 57 failures); on the corrected code they pass.

**Phase 6 — Pricing and profit calculations**
- Tasks: Change price form, price history page and item tab, valuation totals on dashboard and item list footer.
- Files: `items/price.php`, `prices/history.php`, `PriceService` (full), `ReportService::valuation`.
- Testing: E tests (formulas against hand-computed values, rounding, negative profit, history rows).
- Done when: dashboard totals equal hand calculations on test data.
- **As built (2026-12-13):** as designed above, with these details.
  - **No database change:** the Phase 2 tables `inventory_items` and `price_history` (with its existing checks and indexes) are used as they are; no migration, no new table, column or index, no change to accounts or rights.
  - New files: `items/price.php` with `app/Views/items/price.php` and `assets/js/price-form.js` (Change price, M7); `prices/history.php` with `app/Views/prices/history.php` (Price History, M12); `app/Services/ReportService.php` with `valuation()` only (the reports of M14 follow in Phase 8). `PriceService` is now complete: `change()`, `history()`, `filters()`, `countForItem()`, `itemLabel()`, besides the Phase 4 `recordInitial()`, `changeCount()` and `recentForItem()`.
  - Changed approved files: `DashboardService.php` and `ItemService.php` (their totals now come from `ReportService::valuation()`; the item list footer also gets the potential profit from it; the dashboard's recent price changes query reads the newest 5 rows first, see the faults below), `helpers.php` (`price_pair()`: "old → new" amounts, or "unchanged"), `items/view.php` and `app/Views/items/view.php` (Change price active; the Price history tab), `app/Views/items/index.php` (footer), `app/Views/dashboard.php`, `app/Views/items/form.php` (the hint about prices now links to Change price), `sidebar.php` (Price History active), `app.js` (a link ending in `#pane-prices` opens that tab; Print buttons), `app.css` (a Phase 6 block at the end).
  - **Change price** (item page → Change price; not shown for archived items, whose page refuses with "Restore it first"): both new prices filled in with the current ones, an optional note (one line, at most 255 characters), and a "Before and after" table: capital, retail, profit per unit and the potential profit of the units on hand, old → new. With JavaScript the new figures follow the typing (same reading rules as the server); without it a **Preview** button asks the server for the same table and saves nothing. A retail price below capital is allowed with the warning "Retail price is below capital: this item would be sold at a loss." (before saving, and in the message after saving); the negative profit is red.
  - Saving: in one transaction the item row is locked (`FOR UPDATE`), the prices the form was opened with (hidden fields) are compared with the current ones, the prices are updated and a `manual` history row with old and new prices, note and user is added. Refused without writing anything: no change ("Nothing changed: …", checklist E5); prices changed by someone else after the form was opened (the form is shown again with the new prices, nothing overwritten); an item archived or deleted meanwhile; invalid amounts (422, a message at each field). After saving, the item page opens at its Price history tab with a message "capital ₱a → ₱b, retail …; profit per unit ₱x".
  - **Price History page** (sidebar → Price History; R5 of Section 12): every price row, newest first, 25/50/100 per page; columns date and user, item (code, name, category › subcategory, "Archived"), capital old → new, retail old → new, profit per unit before → after, source and note. Filters: item (code or name), category and subcategory, source (initial price, price change, stock in), date range (an invalid date is ignored and a From after To swapped, each with a notice). The item page's "Full price history of this item" opens the page filtered to that item. The subcategory filter was added to the filters of M12 because the category filter alone is coarse; it uses the same choices as the item list.
  - **Printing (D10):** a Print button (with JavaScript; the browser's own print works without it) and a print layout with the business name, "Price History", the filters in words, the print date and the rows shown; menus, filters and buttons are not printed, every column is (on phones Date, Capital and Source/note are shown as notes under the item instead).
  - Item page: the Price history tab shows its count, the latest 20 rows with profit before → after, and a link to the full history.
  - **Valuation totals (Section 6):** one SQL query in `ReportService::valuation()` (exact `DECIMAL` sums of quantity × price over the active items; archived items have 0 units, D4) gives the dashboard cards and, with the list's filters, the item list footer, so both always agree. A potential profit below zero is red, and the dashboard card explains "Retail value is below capital: the stock on hand would sell at a loss." The dashboard's recent price changes card shows old → new and links to the full history.
  - Speed (Section 3), measured with 10,008 items and about 100,000 price rows (suite H, final gate run `20261213-131801-a95de8`): the Price History page 85–257 ms with any filter or page, the item page 85 ms, Change price 13 ms, the item list 77–84 ms, the dashboard 41 ms.
  - Faults found and fixed during development (by the Phase 6 suites): the Price History page took 1.3 s with a source filter plus a date range (MariaDB chose the date index and then read most rows); it now ignores that index when filtering by source without an item (239–291 ms in the later runs). The Change price page failed (500) for an item whose stock total has more than 13 integer digits (999,999 units at ₱9,999,999,999.99), because `Money::isNegative()` reads unit prices only; the page reads the sign from the text. At 360 px the Price History table hid its last column inside a sideways scroll, and printing showed the title twice and broke "unchanged" in two; all three fixed in `app.css`. The dashboard took 500 ms with 100,000 price rows: its recent price changes query (from Phase 3) joined the items first and sorted the whole price history (413 ms of the 500); it now takes the newest 5 rows first and then their items (1 ms; same rows, same order).
  - **Left for Phase 7:** the dashboard's recent stock movements query has the same form as the old price query. Phase 4 measured the dashboard at 439 ms with 100,000 movements, which may have the same cause. Stock movements are Phase 7's subject, so it is not changed here; it should be measured there with a test at that volume. (Measured and rewritten in Phase 7, see below.)
  - Tests: `tests/phase6-unit.php` (L), `tests/phase6-web.php` (H), `tests/phase6-browser.php` (Y), `tests/phase6-race.php` (helper for the races in L), `tests/run-phase6.sh` (gate).

**Phase 7 — Stock management and history**
- Tasks: Stock In (weighted average, D2), Stock Out (reasons, price charged, D3), Adjust (stale-form check), movement history page and item tab, double-submit tokens, Alerts page + sidebar badge + dashboard lists, recorded parts profit card.
- Files: `stock/*`, `alerts/index.php`, `InventoryService` (full), `AlertService`, `OnceToken.php`, `stock-forms.js`.
- Testing: F and G tests, including two browser tabs stocking out the last unit at the same time (only one succeeds).
- Done when: quantity always equals the sum of its movements for every item (checked by a test query).
- **As built (2026-12-13 to 2026-12-14):** as designed above, with these details.
  - **No database change:** the Phase 2 tables `stock_movements`, `inventory_items` and `price_history`, with their existing checks and indexes, are used as they are; no migration, no new table, column or index, no change to accounts or rights. `docs/DATABASE.md` is unchanged.
  - New files: `stock/in.php`, `stock/out.php`, `stock/adjust.php` (M9, M10), `stock/movements.php` (Movement History, M11), `stock/items.php` (the item search of the three stock pages, as JSON for their script), `alerts/index.php` (M15), `app/Services/AlertService.php`, `app/Core/OnceToken.php`, `app/Core/StockPage.php` (what the three stock pages share), their views in `app/Views/stock/`, `app/Views/alerts/` and `app/Views/partials/stock-item.php`, and `assets/js/stock-forms.js`.
  - Changed approved files: `InventoryService.php` (Stock In, Stock Out, Adjust, history; the Phase 4 methods kept), `PriceService.php` (`weightedAverage()` and `recordStockIn()`), `DashboardService.php` (the recent movements query, see below; the low-stock counts come from `AlertService`), `ItemService.php` and `items/archive.php` (a message no longer says "arrives in Phase 7"), `Validator.php` (`date()`), `items/view.php` and its view (Stock In / Stock Out / Adjust buttons active, the Movements tab shows every kind of movement), `app/Views/items/index.php`, `form.php` and `confirm.php`, `app/Views/dashboard.php` (Stock in / Stock out quick actions, links to Alerts and Movement History), `sidebar.php` (the entries active, the alerts badge) and `app.css` (a Phase 7 block at the end; everything before it is unchanged).
  - **Choosing the item:** each stock page starts with a search for active items by code, name, brand or model number. With JavaScript, matches appear while typing; without it the same search is a normal form. From the item page, the item list's buttons, the dashboard's low-stock list or Alerts the item is already chosen.
  - **Stock In (D2):** quantity, cost per unit of this batch (filled in with the current capital price), reason (purchase, customer return, other), supplier / reference, date, notes. "Before and after" shows the new quantity and the new average capital while typing (without JavaScript: **Preview**). The new capital is `(on hand × capital + received × batch cost) ÷ (on hand + received)`, calculated in whole centavos and rounded half up; with nothing on hand it is the batch cost. The movement keeps the batch cost. A price history row (source `stock_in`, linked to the movement) is written only when the capital price really changes. The retail price never changes; if the new capital is above it, the page warns.
  - **Stock Out (D3):** quantity (at most the stock on hand), reason (no reason is chosen in advance, so it is a decision each time), price charged per unit (only for Sold and Used in repair; filled in with the retail price), reference, date, notes. The price charged and the capital price of that moment are saved with the movement; recorded parts profit = (price charged − capital) × quantity, shown before and after saving and labelled "parts only, repair labor not included". A price below capital is allowed, with a warning. For the other reasons no price is saved, also if one was typed.
  - **Adjust (M10):** the quantity actually counted, a reason (physical count, correction, damaged, other) and notes (always required). The system computes the difference. Refused: no change; the stock changed after the form was opened (the form is shown again with the new stock, the typed count is kept).
  - **Confirmation:** Section 10 asks for a confirmation before a stock-out or an adjustment. It is a **page** ("Review" → "Confirm"), not a pop-up, so it also works without JavaScript (approved by the owner on 2026-12-14); **Change** goes back with everything kept.
  - **Saving:** one transaction in `InventoryService::write()`: the item row is locked (`FOR UPDATE`), the form's one-time token is checked, then archived item, stock on hand and stale form; then the movement row is added and the quantity updated (and, for Stock In, the capital price through `PriceService`). Two tabs stocking out the last unit at the same moment: one is saved, the other is refused.
  - **One-time tokens:** a double click, a refresh or Back and sending again records the movement once and answers "This form had already been sent, so nothing new was saved. It was recorded once, on …". The unique key `uq_movements_token` of the database decides in the last instance.
  - **Limits:** 1 to 999,999 units per movement and at most 999,999 on hand (`ItemService::QTY_MAX`, the limit of the item form since Phase 4; `docs/DATABASE.md` Section 1). The date is from 2000-01-01 up to today, never in the future.
  - **Backdated movements:** a late entry keeps its date for display, filters and the monthly parts profit, but quantities, the weighted average and the cost stored with a stock-out follow the order in which movements are **saved**. Nothing already saved is recalculated. Rule and example: `docs/DATABASE.md` Section 4.
  - **Movement History (M11, sidebar):** every movement, the latest recorded first, 25/50/100 per page: date and who recorded it, item, type and reason, change, before → after, unit cost, price charged, reference and notes. Filters: item (code or name), category, **subcategory**, type, reason, date range (by the day the stock moved). The subcategory filter was added to M11's list as in Price History (approved by the owner on 2026-12-14). A reason that does not belong to the type, an invalid date, or From after To is corrected with a notice. Print button and print layout as in Price History (D10). On narrower screens the last columns are shown as notes under the item.
  - **Item page:** the Movements tab shows the latest 20 movements of every kind, its count, and a link to the full history of that item.
  - **Alerts (M15, sidebar with a count badge):** two tabs, Out of stock and Low stock, 25 per page, each row with a **Stock in** button. Status is computed from the quantity and the level (the item's own level, else the default from Settings), never stored. Archived items are left out. The badge, the tabs and the dashboard cards use the same count (`AlertService`).
  - **One gatekeeper:** only `InventoryService` changes a quantity or adds a movement; only `PriceService` changes a price or adds a price row; Stock In's average goes through `PriceService::recordStockIn()` in the same transaction. A test scans all 117 PHP files of the system for this.
  - **The dashboard's Recent stock movements query** (left open by Phase 6), measured with 10,014 items and 100,050 movements (suite J, J15): with the plan MariaDB chooses on this data the old query takes 0.2 ms, so here it was **not** slow. But the old form (movements joined with items, then sorted) also allows a second plan, reading the items first and sorting all 100,000 movements: 372–459 ms, which would explain Phase 4's 439 ms dashboard and is what happened to the price query in Phase 6. Which plan is used depends on MariaDB's table statistics. The query now takes the newest 10 movements first and then their items: 0.3 ms, and the slow plan is no longer possible. Same rows, same order (S15, J15).
  - **Found while measuring, not changed:** the dashboard's "recorded parts profit this month" (from Phase 3) reads each of the month's sales. With 40,007 sales in one month (far more than a repair shop makes) it takes 135–160 ms, the largest part of the dashboard's 210 ms. An index that covers it would be a database change, which Phase 7 was not authorized to make; the page stays well under the 1 second of Section 3.
  - Speed (Section 3), same data, final gate run `20261214-074935-e91c01`: Movement History 80–309 ms with any filter or page, Alerts 26–45 ms, the stock pages 10–35 ms, saving a stock in 25 ms, the item page 87 ms, the dashboard 210 ms, the item list 85 ms.
  - Faults found and fixed during development: see `docs/TESTING.md` (Phase 7, "Found and fixed").
  - Tests: `tests/phase7-unit.php` (S), `tests/phase7-web.php` (J), `tests/phase7-browser.php` (Z), `tests/phase7-race.php` (helper for the simultaneous saves), `tests/run-phase7.sh` (gate).

**Phase 8 — Search and inventory reports**
- Tasks: full smart search (multi-word, phone models, "why it matched"), all filters and sorts, reports R1–R7 with print layouts.
- Files: `SearchService`, `ReportService`, `reports/*`, top-bar search.
- Testing: H and I tests; report totals cross-checked with the dashboard; print preview in both themes.
- Done when: every report prints correctly and matches database totals.
- **As built (2026-12-14):** as designed above, with these details.
  - **No database change:** no migration, table, column, index, account or right. `docs/DATABASE.md` is unchanged.
  - New files: `reports/` (`index.php` and one page per report R1–R7) with one view each in `app/Views/reports/`, `app/Views/partials/report-head.php` (print header, filters, notices), `app/Core/ReportPage.php` (what the report pages share), `app/Services/SearchService.php` (words and reasons).
  - Changed approved files: `ReportService.php` (the reports; `valuation()` is kept), `ItemService.php` (the list's conditions are now a function the reports share; the search words go through `SearchService`), `InventoryService.php` and `PriceService.php` (only the conditions of `history()` moved, unchanged, into a function the reports share), the item list's view, the sidebar (Reports is active) and `app.css` (one block at the end).
  - **Search (M13):** each word (at most 8) must match the item's code, name, brand, model number, **description** (new), specifications or compatibility notes, or a phone model registered for it (brand, model name, other names). The top bar and the item list use the same search; filters and sorts combine with it.
  - **Why it matched:** under each found item: "Found in name", a quote from the specifications or notes, or "Compatible with Samsung Galaxy A12 — registered" (at most 3 models named, then "and N more"). A part that only mentions a model in its text is never called registered.
  - **Reports R1–R7:** in the sidebar under Reports, one card each. Only active items in R1–R3 and in "parts without a model"; R4–R6 keep the movements and prices of items archived since; R7 shows archived parts marked "Archived", as on the model's page. R1 lists only categories that have items.
  - **Same figures everywhere:** reports use the same conditions as Movement History, Price History, the item list and the alerts, so a report and its page cannot disagree. R1 equals the dashboard; R6 for this month equals the dashboard's parts profit (tested).
  - **Period:** R4–R6 open with this month; both dates empty means all dates. The date is the day the stock moved (R4, R6) or the price changed (R5).
  - **Filters beyond M14:** a subcategory next to each category, and "sold" or "used in repair" in R6. They only narrow a report and are named on the printout.
  - **Limit:** a report lists and prints at most 5,000 rows, with a clear notice; its totals always cover every row.
  - **Printing (D10, I5):** business name, title, filters in words, print date; every column, within A4 margins. **Every printout now uses light colours when dark mode is on**, also those of Movement History and Price History, which were unreadable from dark mode (see `docs/TESTING.md`, Phase 8, "Found and fixed").
  - Speed (Section 3) with 10,000 items, 100,000 movements, 2,000 phone models and 40,000 links, final gate run `20261214-083814-97c3f3`: searches 288–479 ms, reports 54–459 ms, the item list 83 ms, the dashboard 197 ms.
  - Tests: `tests/phase8-unit.php` (M), `tests/phase8-web.php` (N), `tests/phase8-browser.php` (O), `tests/run-phase8.sh` (gate).

**Phase 9 — Backup and restore**
- Tasks: BackupService (PHP dump with header, restore with whitelist, safety backup, automatic rollback), backup pages, reminder, `backup.bat`.
- Files: `backup/*`, `BackupService`, `tools/backup.*`.
- Testing: J tests — backup → change data → restore → data equals the backup exactly (compared table by table); corrupt, foreign and newer-version files refused; failed restore rolls back; plus every restore scenario already run on the prototype (`docs/DATABASE.md` Section 11.2), now against the real `BackupService`.
- Done when: a restore on a second test database reproduces the original exactly.
- **As built (2026-12-14):** as designed in M16 and `docs/DATABASE.md` Section 8, with these details.
  - **No database change:** no migration, table, column, index, account or right.
  - New files: `backup/` (`index.php`, `create.php`, `download.php`, `restore.php`, `delete.php`) and `app/Views/backup/`; `app/Services/BackupService.php` and `RestoreFailed.php`; `app/Core/BackupFile.php` (the file format: write, check, load) and `RestoreLock.php`; `tools/backup.bat` and `backup.php`; three message pages in `app/Views/errors/`.
  - Changed approved files: `Installer.php` (a backup before updating a database that holds items, as Section 8 step 6 planned; until now it refused), `Web.php` (the lock, two error pages), `helpers.php` (two formatting functions), the sidebar, the dashboard reminder and the Settings text (links), `app.css` (one block at the end), `tools/reset-password.php` (refuses while a restore runs).
  - **Stricter check than the prototype:** besides the list of allowed statements, a file of the current version must have exactly this system's tables with exactly their structure, in order, and data lines may hold only plain values (quoted text or NULL). A second statement on a data line is therefore refused before anything is touched, not only when the database stops it half-way.
  - The second line of a backup says when it was made. The confirmation page shows that date and compares the number of items, movements and so on with the current data.
  - **No page works while a restore runs:** every page request holds a lock file; a restore waits up to 15 seconds for the others to finish and then works alone. Other pages show "A backup is being restored".
  - **Crash or power cut half-way:** before the first table is dropped, a small note on the disk (`restore-running.json`) names the safety backup. The next page opened, before any login, finds the note and puts the data back. If that is impossible too, a page names the safety file and every page opened tries again.
  - **After a restore** the administrator's name, user name and password are those of the backup; the owner is logged out and told so.
  - **Uploads** are checked, added to the list under a name of this system, and then use the same confirmation page. The form's limit is PHP's (40 MB here). 10,000 items with 100,000 movements make a file of about 19 MB. A larger file can be copied into `storage\backups`.
  - **History:** the last 20 events are shown. They are kept in a file next to the backups, because a restore replaces the database.
  - Backups are never deleted automatically. The page shows four kinds: backup, safety backup, uploaded file, before an update.
  - Time with 10,000 items and 100,000 movements, final gate run `20261214-094901-a6a243`: a backup through the page takes 1.0 s (a file of 18.6 MB), a restore with its checks and safety backup 6.2 s.
  - Tests: `tests/phase9-unit.php` (F) with `tests/phase9-child.php`, `tests/phase9-web.php` (G), `tests/phase9-browser.php` (T), `tests/run-phase9.sh` (gate).

**Phase 10 — Testing, security review and deployment**
- Tasks: run the full checklist (Section 13) on a fresh install; security review (OWASP checklist: auth, sessions, CSRF, XSS, SQL injection, file access, uploads in restore, headers); browser checks at 4 widths × 2 themes; performance test with 10,000 generated items; `USER-GUIDE.md` in plain language; install on the shop PC; first real backup.
- Done when: the Definition of Done (Section 15) is met.
- **As built (2026-12-14):**
  - **No database change.**
  - New: **Settings → Check data** (`settings/check.php`, `app/Services/DataCheckService.php`), the page Section 14 and `docs/DATABASE.md` Section 5.3 planned. It compares every quantity with its movements, every price with its history and every code with the registry, and checks that the 4 triggers exist and belong to the maintenance account. It only reads. The daily account cannot see triggers, so that one check is a single `SELECT` by the maintenance account.
  - Fixed (all in `docs/TESTING.md`, Phase 10): hidden folders such as `.git` are refused by `.htaccess`; Movement History and Price History read their tables in their own order when a search or category filter is used (up to 12 s before, under 1 s now, same results); keyboard focus is visible on the round buttons; a list sent instead of a word to Settings no longer leaves a PHP warning in the log; Movement History at 1280 px has room for the widest date next to the largest amounts.
  - Documents: `docs/USER-GUIDE.md`, `docs/INSTALLATION.md`; the README is now a short overview that points to them.
  - `tests/make-deployment.php` builds the deployment ZIP from a list of what is allowed. The same sources always give the same ZIP.
  - Tests: `tests/phase10-security.php` (SEC), `tests/phase10-browser.php` (SWEEP), `tests/phase10-deploy.php` (DEP), `tests/run-phase10.sh` (gate).
  - **Repository cleanup (2026-12-14, owner's request):** no fixed passwords in the tests (random ones per suite), a neutral name for the guarded database, no references to an unrelated project. No application file changed (`docs/TESTING.md`, Phase 10, "Repository cleanup before GitHub").
  - **Left to the owner** (point 8 of Section 15 and two checks that need the shop): installing on the shop PC, creating the administrator, the first real backup, and seeing from a phone that other devices are refused. `docs/INSTALLATION.md` lists the steps.

**Testing practice for every phase:** tests run on a separate test database (`rencille_test`), never on the real one; the real database is backed up before any upgrade.

---

## 13. Testing checklist

**A. Login, logout, security**
| ID | Test | Expected |
|---|---|---|
| A1 | First run opens setup; create admin | Admin created, logged in |
| A2 | Open setup.php again / try to insert a 2nd user in SQL | "Already set up" / DB refuses |
| A3 | Login with correct details | Dashboard |
| A4 | Wrong password; unknown username | Same generic error for both |
| A5 | 5 wrong attempts | Locked 15 minutes, even with the right password |
| A6 | Logout, then press Back / open a page URL | Redirect to login |
| A7 | Open every page URL while logged out | Redirect to login (none leak data) |
| A8 | Idle longer than the limit | Logged out on next click |
| A9 | POST without/with wrong CSRF token | Refused, nothing changed |
| A10 | Change password (wrong current / too short / mismatch / ok) | Errors / success; old password stops working |
| A11 | Open /rencille/app/config.php, /storage/backups/, /database/schema.sql | 403 |
| A12 | Item name `<script>alert(1)</script>`; search `' OR 1=1 --` | Shown as text; no injection |
| A13 | reset-password.bat | Temporary password works, must be changed |

**B. Inventory items**
| ID | Test | Expected |
|---|---|---|
| B1 | Add item with all fields, opening qty 3 | Saved; opening movement +3; initial price row |
| B2 | Add item with opening qty 0 | Saved; no movement row |
| B3 | Duplicate code (other case) | Refused with clear message |
| B3a | Exact duplicate: same subcategory, name, brand, model no., specs (other case/extra spaces) — also when the existing one is archived | Refused; for an archived match, "Restore it instead" offered |
| B3b | Same name, different brand / subcategory / specs | Warning listing the similar item; saves after ticking "This is a different item" |
| B3c | `iPhone11 LCD` vs existing `iPhone 11 LCD`; `Iphone 11 LDC`; same brand + model no. | Warning shown (live and on save); not saved without the tick |
| B3d | Two saves of the same exact duplicate at the same moment | One saved, one refused (database identity key) |
| B3e | Delete an item (D4), then add a new item with its code — typed in capitals, in lower case, with a space | Refused every time; message names the item that first used the code |
| B3f | Auto code after the owner typed a higher code by hand (e.g. `CP-00050`) | Counter skips reserved codes; never produces a used code |
| B3g | Edit an item's code (form and direct SQL) | Code field read-only; database refuses the change |
| B3h | Delete / update / truncate `item_codes` rows directly in SQL | Refused by the database |
| B3i | A save that fails for another reason (e.g. exact duplicate) | Its code is **not** used up and can be used by the next save |
| B3j | As the `rencille_app` account: insert/update/delete rows in `item_codes` directly (e.g. reserve a code ahead), drop a code trigger, drop/truncate `item_codes`, remove `fk_items_code` | "command denied" every time; creating an item as `rencille_app` still reserves its code (trigger runs with its DEFINER's rights) |
| B4 | Missing name/subcategory; negative or text prices; qty −1 | Field errors |
| B5 | Price inputs `1,500.50`, `1500`, `1,50` | 1500.50, 1500.00, refused |
| B6 | Edit details | Saved; quantity and prices unchanged |
| B7 | Archive with qty > 0 / with qty 0; restore | Refused / archived, hidden / back in list |
| B8 | Delete item with only opening stock / with other movements | Deleted / refused, archive offered |

**C. Categories**
| ID | Test | Expected |
|---|---|---|
| C1 | Add main category with code and detail type | Appears in item form |
| C2 | Add subcategory; duplicate name in same category; same name in another category | Added / refused / allowed |
| C3 | Delete used subcategory / unused | Refused (move items first) / deleted |
| C4 | New item in the new category | Code uses the new prefix |

**D. Compatibility**
| ID | Test | Expected |
|---|---|---|
| D1 | Add brand, model, duplicate model in same brand | Added / refused |
| D2 | Link LCD to iPhone 11 and iPhone 11 Pro | Both listed on item |
| D3 | Link same pair again | Refused, "already registered" |
| D4 | Link two parts to iPhone 11; open model page | Both parts listed |
| D5 | Edit link note; remove link | Updated / removed, item and model kept |
| D6 | Try to link a RAM item (specifications category) | Refused |
| D7 | Item named "iPhone 12 Battery" not linked; search model iPhone 12 | Appears only under "not registered" |
| D8 | Delete model with links / brand with models | Confirmation listing parts / refused |
| D9 | Search by other name "SM-A125F" | Finds Galaxy A12 and its parts |

**E. Prices and profit**
| ID | Test | Expected |
|---|---|---|
| E1 | Capital 1,200, retail 1,800 | Profit/unit ₱600.00 |
| E2 | Retail below capital | Warning; profit shown red, negative |
| E3 | Three items with known qty/prices | Capital, retail value, potential profit equal hand totals |
| E4 | Change retail price | New price; history row old → new, source manual |
| E5 | Save price form with no change | Refused "nothing changed" |
| E6 | Peso display of 1234567.5 and −50 | ₱1,234,567.50 and −₱50.00 |

**F. Stock**
| ID | Test | Expected |
|---|---|---|
| F1 | Stock In 5 at same cost | qty +5; movement; no price row |
| F2 | Stock In 5 at different cost (3 @1,200 + 5 @1,250) | capital ₱1,231.25; price row source stock_in |
| F3 | Stock Out 2 sold at ₱1,800 | qty −2; unit_price saved |
| F4 | Stock Out more than on hand | Refused, qty unchanged |
| F5 | Stock Out last unit in two tabs at once | One succeeds, one refused; qty 0 |
| F6 | Double-click submit / refresh after save | Recorded once |
| F7 | Adjust to counted 6 from 7, reason given | −1 adjustment |
| F8 | Adjust with no change / without reason / after stock changed in another tab | Refused with message |
| F9 | Future date | Refused |
| F10 | Movement history filters; item tab | Correct rows, before/after consistent |
| F11 | For every item: quantity = Σ quantity_change | True |

**G. Alerts**
| ID | Test | Expected |
|---|---|---|
| G1 | Qty falls to item's low-stock level | Low badge, counted on dashboard and sidebar |
| G2 | Qty 0 | Out of stock |
| G3 | Item level empty → default from settings; change default | Status follows the new default |
| G4 | Level 0 | Only out-of-stock alert |
| G5 | Archived item | Not in alerts |

**H. Search**
| ID | Test | Expected |
|---|---|---|
| H1 | Search by part of name / code / brand / model number / spec text | Found |
| H2 | "samsung a12 lcd" | Only items matching all words |
| H3 | Search "iphone 11" | Linked parts with "registered" reason |
| H4 | Filters (category, subcategory, status, archived) + sorts | Correct and combinable |
| H5 | No results | Friendly empty message |

**I. Reports**
| ID | Test | Expected |
|---|---|---|
| I1 | R1 totals | Equal dashboard totals |
| I2 | R4 for a date range | Only movements in range; in/out totals correct |
| I3 | R6 | Σ (price charged − cost) × units for sold/used in repair only |
| I4 | R7 | Lists models→parts and parts with no models |
| I5 | Print preview of every report, dark mode on | Light print layout with business header |

**J. Backup and restore**
| ID | Test | Expected |
|---|---|---|
| J1 | Create backup | File in storage/backups, download works, last backup date updated |
| J2 | Change data, restore backup | Data identical to backup time (table-by-table compare) |
| J3 | Upload a non-Rencille .sql; a truncated backup; a backup edited without recomputing its checksum; a newer version; files whose checksum **was** recomputed after adding `CREATE DATABASE`, `USE` or `DROP TRIGGER` | Refused before anything is touched, nothing changed (the recomputed-checksum files are stopped by the statement allowlist, not the checksum) |
| J4 | Restore that fails midway: bad row in the data, statement smuggled onto a data line, crash with tables already dropped, crash before triggers re-created, crash during the code merge | Safety backup restored automatically; every table, row and trigger identical to before |
| J5 | Restore without typing RESTORE | Refused |
| J6 | Backup reminder after N days | Banner on dashboard |
| J7 | Make backup → add several items (auto and typed codes) → delete some of them → restore the backup; then restore a newer backup on top; then the oldest again | Every code ever reserved is still reserved (retired ones keep their original name) and refused for new items, in any case; auto numbering skips them; the 4 code triggers exist with DEFINER `rencille_maint` after every restore |
| J8 | After every restore (successful or failed): full rights check of `rencille_app` — SELECT on all 13 tables; INSERT/UPDATE/DELETE with test records on the 11 writable tables (rolled back); writes to `item_codes` and `schema_migrations`; structure and trigger changes | SELECT and the 11 tables' writes work; registry/migration writes and all structure/trigger changes denied; grants exactly equal the allowlist; the check leaves no trace |

**K. Interface**: every page at 360, 768, 1280, 1920 px in light and dark: no sideways page scroll, no console errors, text contrast AA.

---

## 14. Risks and solutions

| Risk | Impact | Solution |
|---|---|---|
| PC failure or deleted data | All records lost | Backups with reminder; owner copies backups off the PC (flash drive / cloud folder); user guide explains it |
| Restore loads the wrong file | Data overwritten | Header check, version check, damage check (checksum), typed confirmation, safety backup, automatic rollback, own-database-only statements |
| A deliberately prepared backup file | Bad data loaded | The checksum does **not** stop this (anyone can recompute it). Protection comes from the statement allowlist, one statement per call, the database's own rules and triggers, the code merge, and rollback; the owner is told to restore only their own backups |
| Wrong stock from double clicks or two tabs | Wrong quantities | One-time form tokens, row locking, stale-form check, DB constraints |
| Owner edits stock directly in phpMyAdmin | History no longer matches | User guide says not to; consistency check (F11) shown in Settings → "Check data" |
| Compatibility entered wrong | Wrong part ordered/used | Only the owner registers links; notes per link; nothing automatic |
| Data entry takes long at the start | Slow adoption | Fast add form, inline model creation, keyboard-friendly forms (CSV import is **not** in scope — could be proposed later) |
| Forgotten password | Locked out | `reset-password.bat` on the shop PC (D6) |
| XAMPP defaults (timezone, non-strict SQL, root without password) | Wrong dates, silent bad data, weak DB access | App forces Asia/Manila, strict mode, own limited DB accounts (daily account cannot change structure) |
| Port 80 used by another program (Skype/IIS) | Apache won't start | Setup notes: change Apache port in XAMPP |
| Shop PC has a different database server (MySQL 8, other MariaDB) | Constraints or triggers might behave differently, silently | Installer refuses servers other than the tested MariaDB 10.11; supporting another one needs the full test suite run there first (separate approval) |
| Tight schedule | Rushed testing | Phase gates; simplification candidates listed (Section 12) for your decision |
| Scope growth (POS, repair job orders, suppliers) | Deadline missed | Not in scope; noted as possible later phases only if you approve |

---

## 15. Definition of Done (project)

The project is done when:

1. All 18 modules work as described in Section 8, with the decisions approved in Section 0.
2. Every test in Section 13 passes on a fresh install, on the test database.
3. For every item, quantity equals the sum of its movements, and the current prices equal the latest price-history row; every item code is in the permanent registry and the 4 code triggers exist.
4. Security review complete: no open findings on authentication, sessions, CSRF, XSS, SQL injection, file access or restore uploads.
5. Every page works offline, at phone and desktop widths, in dark and light mode, with no browser console errors.
6. `setup.bat` installs the system on a clean XAMPP PC; a backup from one PC restores on another.
7. `USER-GUIDE.md` explains daily use (add items, stock in/out, search by phone model, backups) in plain language, including that backups should be copied off the PC and that only the owner's own backups should be restored (the file check finds damage, not who made a file).
8. The system is installed on the shop PC, the admin account is created, and the first real backup exists.
