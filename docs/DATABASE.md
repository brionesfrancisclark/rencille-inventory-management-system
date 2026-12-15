# RENCILLE IMS — Database design

**Status:** revision 4, **approved on 2026-12-10**. The SQL in Sections 6 and 7 became `database/schema.sql` and `database/seed.sql` in Phase 2. No later phase changed the database.
**Based on:** `docs/PLAN.md` with decisions D1–D10 as approved on 2026-12-10, including the changed D5.
**Tested on:** MariaDB 10.11.16 (XAMPP, this PC) **only**. MySQL 8 is **unverified**; see Section 10.
**Test results:** Section 11. In short:
- 115 schema, constraint, allowlist, reservation and rights checks passed.
- A prototype of the planned restore procedure passed 113 checks over 5 scenarios, including 5 kinds of failure midway. The full rights check of the app account ran after install, after every successful restore, after every failed restore and at the end: 10 rounds.
- 6 of 6 deliberate design breaks were caught.
- An unrelated database on the same server was proven unchanged.

**Revision 4 changes** (owner's review of revision 3):
1. **Full app-rights check after every restore**, successful or failed. It runs:
   - `SELECT` on all 13 tables;
   - real `INSERT`, `UPDATE` and `DELETE` with test records on the 11 writable tables (33 operations in one transaction, rolled back, and proven to leave no trace);
   - denial of all writes to `item_codes` and `schema_migrations`;
   - denial of 49 structure and trigger statements.
2. **The tests use the installer's real allowlist.** Both suites share `app-rights.php`, which holds the explicit, fail-closed allowlist and the grant logic `install-db.php` will use. A table deliberately left off the list got no rights of any kind; the app account could not even see it exists.
3. **Accurate checksum wording.** The SHA-256 end marker detects accidental damage and edits made without recomputing it. It is **not** a digital signature and does not prove who made a backup (Section 8, "What the checksum does and does not do").
4. Test gap found and fixed: the rights check now takes its table list from the real schema, not from the allowlist. With the old version, a table the allowlist forgot was not SELECT-tested; the new mutation test shows it is now caught.

**Revision 3 changes** (kept):
- `rencille_app` has table-level rights, read-only on `item_codes` and `schema_migrations`;
- the triggers' DEFINER is `rencille_maint`;
- restore files carry an end marker with a checksum, and the restore runs one statement per call;
- database compatibility is stated precisely.

**Revision 2 changes** (kept): the `item_codes` registry, `fk_items_code`, the item-code format checks, 4 triggers, 2 database accounts, and the restore merging the code registry back.

---

## 1. Summary

| | |
|---|---|
| Database | `rencille`, InnoDB, `utf8mb4` / `utf8mb4_unicode_ci` |
| Tables | 13: `users`, `login_attempts`, `system_settings`, `categories`, `subcategories`, `item_codes`, `inventory_items`, `phone_brands`, `phone_models`, `item_compatibility`, `stock_movements`, `price_history`, `schema_migrations` |
| Foreign keys | 11 |
| CHECK constraints | 36 |
| Triggers | 4, all protecting item codes (Section 5.3) |
| Database accounts | `rencille_app` for daily use: table-level rights, read-only on `item_codes` and `schema_migrations`, no structure changes. `rencille_maint` for restore and upgrades only, and the DEFINER of the triggers (Section 8) |
| Database server | **MariaDB 10.11.16, tested.** MySQL 8: unverified (Section 10) |
| Money | `DECIMAL(12,2)`. The app limits amounts to ₱9,999,999.99 |
| Quantities | `INT UNSIGNED` (0 to 4,294,967,295). The app allows at most 999,999 units per movement and at most 999,999 units on hand per item (`ItemService::QTY_MAX`) |
| Order of movements | Stock movements take effect in the order they are **saved** (`id`), not in `movement_date` order; see Section 4, "Backdated movements" |
| Time | `DATETIME` in Asia/Manila: every app connection runs `SET time_zone = '+08:00'` |
| SQL mode | the app's connection sets `STRICT_ALL_TABLES, NO_ZERO_DATE, NO_ZERO_IN_DATE, ERROR_FOR_DIVISION_BY_ZERO, NO_ENGINE_SUBSTITUTION, ONLY_FULL_GROUP_BY`, so bad values cause an error instead of being silently changed |
| Version | schema version `0001` (recorded inside the database in `schema_migrations`) |

## 2. ERD

```mermaid
erDiagram
    categories      ||--o{ subcategories      : "has"
    subcategories   ||--o{ inventory_items    : "classifies"
    item_codes      ||--o| inventory_items    : "reserved for (kept after delete)"
    inventory_items ||--o{ item_compatibility : "fits"
    phone_models    ||--o{ item_compatibility : "is fitted by"
    phone_brands    ||--o{ phone_models       : "makes"
    inventory_items ||--o{ stock_movements    : "moves"
    inventory_items ||--o{ price_history      : "priced"
    stock_movements |o--o{ price_history      : "caused (stock-in average)"
    users           ||--o{ stock_movements    : "recorded by"
    users           ||--o{ price_history      : "recorded by"

    users {
        int id PK
        tinyint singleton UK "always 1"
        varchar username UK
        varchar full_name
        varchar password_hash
        enum theme
        datetime password_changed_at
        datetime last_login_at
    }
    categories {
        int id PK
        varchar name UK
        varchar code UK
        enum detail_type "phone_compatibility | specifications"
        int next_item_no
        smallint sort_order
        tinyint is_active
    }
    subcategories {
        int id PK
        int category_id FK
        varchar name "UK with category_id"
        smallint sort_order
        tinyint is_active
    }
    item_codes {
        varchar code PK "permanent, A-Z 0-9 -"
        varchar first_item_name
        datetime reserved_at
    }
    inventory_items {
        int id PK
        varchar item_code UK,FK
        varchar name
        varchar name_key
        char identity_hash UK
        int subcategory_id FK
        varchar brand
        varchar model_number
        varchar unit
        decimal capital_price
        decimal retail_price
        int quantity "unsigned"
        int low_stock_level
        text description
        text specifications
        text compatibility_notes
        tinyint is_archived
        datetime archived_at
    }
    phone_brands {
        int id PK
        varchar name UK
    }
    phone_models {
        int id PK
        int brand_id FK
        varchar name "UK with brand_id"
        varchar other_names
    }
    item_compatibility {
        int item_id PK,FK
        int phone_model_id PK,FK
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
        decimal unit_price "sold / used in repair only"
        varchar reference
        varchar notes
        date movement_date
        char form_token UK
        int user_id FK
    }
    price_history {
        bigint id PK
        int item_id FK
        decimal old_capital_price
        decimal new_capital_price
        decimal old_retail_price
        decimal new_retail_price
        enum source "initial | manual | stock_in"
        bigint stock_movement_id FK
        varchar notes
        int user_id FK
    }
```

`system_settings`, `login_attempts` and `schema_migrations` have no relationships.

## 3. Relationships and what happens on delete

| Parent → child | Type | On delete of the parent | Why |
|---|---|---|---|
| categories → subcategories | 1 : many | **Refused** while it has subcategories | A category is removed only when empty (the app offers to move items first) |
| subcategories → inventory_items | 1 : many | **Refused** while it has items | Items are never orphaned |
| item_codes → inventory_items | 1 : 0..1 | A reserved code can **never** be deleted (trigger), even after its item is gone. Deleting the item leaves the code in `item_codes` as *retired* | Codes are permanent (Section 5.3) |
| inventory_items ↔ phone_models (via item_compatibility) | many : many | Item deleted → its links are deleted (cascade). Model deleted → **refused** while linked | Item deletion only happens under D4 (no history). A model with links is removed by the app only after the owner confirms the list of parts, and the links are removed first |
| phone_brands → phone_models | 1 : many | **Refused** while it has models | |
| inventory_items → stock_movements | 1 : many | **Refused** while it has movements | Movement history is never lost. D4: an item whose only movement is its opening stock is deleted by the app in one transaction (opening entry first, then the item) |
| inventory_items → price_history | 1 : many | Cascade | Only reachable under D4, where the item has nothing but its initial price row |
| stock_movements → price_history | 1 : 0..1 | **Refused** | A stock-in that changed the average cost keeps its link |
| users → stock_movements, price_history | 1 : many | **Refused** | The admin account cannot be deleted while history exists |

Updating a primary key is refused everywhere (`ON UPDATE RESTRICT`). The app never changes IDs.

## 4. Business rules: where each one is enforced

**DB** means the database refuses the row even if the app had a bug. **App** means the service layer checks it (with the row locked inside a transaction where it matters).

| Rule | DB | App |
|---|---|---|
| Only one admin | `uq_users_singleton` + `ck_users_singleton` | setup page closes once an admin exists |
| Item code globally unique and **permanently reserved** (D5) | `item_codes` primary key; `trg_items_reserve_code`; `trg_items_code_fixed`; `trg_item_codes_no_update`; `trg_item_codes_no_delete`; `fk_items_code`; `ck_items_code` + `ck_item_codes_format` (capitals A–Z, digits, hyphen only); `uq_items_code` | uppercases what the owner types; auto codes from `categories.next_item_no`, skipping any code already in `item_codes`; clear message naming the item that first used a retired code |
| Exact duplicate refused (D5) | `uq_items_identity` on `identity_hash` | computes the hash (see 5.1); offers "restore" when the match is archived |
| Similar items warned (D5) | `ix_items_name_key`, `ix_items_brand_model` speed up the lookup | warning + "This is a different item" tick (see 5.2) |
| Stock never negative | `quantity INT UNSIGNED`; `quantity_after INT UNSIGNED`; `ck_movements_balance` | checks available stock with `SELECT … FOR UPDATE` before writing |
| Every quantity change has a ledger row | `ck_movements_balance`, `ck_movements_direction`, `ck_movements_nonzero`, `ck_movements_opening_before` | only `InventoryService` updates `quantity`, always in the same transaction as the ledger row |
| Right reason for each movement type | `ck_movements_reason` | form shows only valid reasons |
| Price charged recorded for Sold / Used in repair, and only then (D3) | `ck_movements_price_needed` | pre-filled with the retail price |
| Notes required for adjustments and "other" | `ck_movements_notes_needed` | field error |
| Double submit saves once | `uq_movements_token` | one-time token in every stock form |
| Movement date not in the future | — (CHECK cannot use today's date) | validated |
| Archive only at zero stock (D4) | `ck_items_archived_empty`, `ck_items_archived_at` | button disabled with explanation |
| Delete only items without history (D4) | `fk_movements_item` RESTRICT | allows delete only when the only movement is the opening entry |
| Every price change recorded | `ck_prices_shape` (initial row has no old prices; other rows must change something) | only `PriceService` changes prices, in the same transaction as the history row |
| Stock-in average changes capital only, linked to its movement (D2) | `ck_prices_movement`, `ck_prices_stock_in_capital_only` | weighted average computed with the item row locked, in the order the movements are saved (see "Backdated movements" below) |
| No duplicate compatibility link | PK `(item_id, phone_model_id)` | friendly "already registered" message |
| Compatibility only for phone-compatibility categories (D1) | — (needs a join; CHECK cannot do it) | `CompatibilityService` refuses; also refuses changing a category's detail type while its items have links |
| Prices ≥ 0 | `ck_items_capital`, `ck_items_retail`, `ck_movements_cost`, `ck_movements_price`, `ck_prices_nonnegative` | input parsing (`1,50` refused) |
| No blank names | `ck_*_name` checks | trimmed before saving |

### Backdated movements and the weighted average (clarified 2026-12-14)

`movement_date` is the day the stock really moved. It may be in the past (a late entry), never in the future. It is **information only**: it is shown, used by the date filters, and decides in which month a sale counts for "recorded parts profit this month".

**Quantities and costs follow the order in which movements are saved, not `movement_date`:**
- A Stock In averages its batch cost with the quantity and capital price the item has **at the moment of saving**, whatever its date.
- A Stock Out or adjustment stores the capital price of the moment of saving as its `unit_cost`.
- `quantity_before` and `quantity_after` follow the same order (`id`).
- A late entry never recalculates earlier movements, their costs, recorded profits or price history rows. Its own price history row carries the time of saving (`changed_at`).

Example: 10 units on hand at ₱100.00. A delivery of 10 at ₱120.00 arrives on December 10 but is not entered. On December 12, 8 units are sold and saved. On December 14 the delivery is entered with the date December 10.

| | Saved in this order (what the system does) | If the delivery had been saved first |
|---|---|---|
| Cost stored with the 8 sold | ₱100.00 each | ₱110.00 each |
| Capital price after both | (2 × 100 + 10 × 120) ÷ 12 = **₱116.67** | (10 × 100 + 10 × 120) ÷ 20 = **₱110.00** |
| On hand | 12 | 12 |

The quantity is the same either way; the cost of the sale, its recorded profit and the capital price differ. For costs in date order, save deliveries before the sales that follow them.

## 5. D5 details (approved change)

### 5.1 Exact duplicate: identity key

`identity_hash = SHA-256` of these five values joined with a separator character (U+001F), after normalising each one:

| Part | Normalisation |
|---|---|
| subcategory_id | as a number (so the same name in another subcategory or main category is a different item) |
| name | trim, collapse runs of spaces to one, lower case |
| brand | same as name; empty when not given |
| model_number | same as name; empty when not given |
| specifications | line endings unified, each line trimmed and inner spaces collapsed, blank lines removed, lower case; empty when not given |

Example: `iPhone 11 LCD (Incell)` / brand empty / LCD subcategory and `iphone 11  lcd (incell)` / brand empty / LCD subcategory give the **same** hash, so the second one is refused. The same name with brand `GX`, or in another subcategory, or with different specifications, gives a **different** hash and is allowed after the similar-item warning.

The hash is recomputed by `ItemService` on every create and edit (including a move to another subcategory). Archived items keep their hash, so a new item identical to an archived one is refused and the owner is offered "Restore the archived item".

### 5.2 Similar items: warning

`name_key` = the name in lower case with everything except letters and digits removed (`iPhone 11 LCD (Incell)` → `iphone11lcdincell`). On save (and live while typing), `ItemService::findSimilar()` returns the existing items (active and archived) where any of these is true:

1. same `name_key`, in any category;
2. same brand **and** same model number, when a model number is filled in;
3. `name_key` within 2 edits (Levenshtein distance) of the new one, within the same subcategory.

If the list is not empty, the item is saved only when the owner ticks **"This is a different item"**. The tick is checked by the server, not just the browser. Similar items never block a save once the tick is given. Only an exact duplicate does.

### 5.3 Permanent item-code reservation (revision 2)

**Requirement:** every item code, generated or typed, is reserved forever. Deleting an item never frees its code. Codes are unique regardless of capital letters. The **database** enforces this, not only PHP.

**How it works**

1. **A permanent registry.** The `item_codes` table holds every code ever used: `code` (primary key), `first_item_name` (the name of the item it was first used for) and `reserved_at`. Nothing ever removes a row from it.
2. **Reservation happens inside the database, with the item.** The trigger `trg_items_reserve_code` runs *before* every insert into `inventory_items` and inserts the code into `item_codes`.
   - If the code was ever used before, by a current item or by a deleted one, the registry's primary key refuses the duplicate, and the item insert fails with it.
   - The reservation is part of the same statement. If the item insert fails for any other reason (for example an exact duplicate item), the reservation is rolled back too, so failed saves don't use up codes.
3. **Registry rows cannot change or disappear.**
   - `trg_item_codes_no_delete` refuses every `DELETE` on `item_codes`.
   - `trg_item_codes_no_update` refuses every `UPDATE` on it.
   - `TRUNCATE` is refused because `inventory_items` references the table through a foreign key.
4. **An item's code cannot be changed after creation.** `trg_items_code_fixed` refuses any update that changes `item_code`, so an item can't be "moved onto" a retired code. All other fields stay editable, including moving the item to another subcategory.
5. **Every item's code must be registered.** `fk_items_code` (`inventory_items.item_code` → `item_codes.code`, RESTRICT) guarantees that no item exists with an unregistered code, even if the triggers were missing.
6. **Case-insensitive and look-alike-proof.**
   - Both tables only accept capitals A–Z, digits and hyphens, with a letter or digit first and at most 20 characters (`ck_item_codes_format`, `ck_items_code`, comparing the raw bytes).
   - `cp-00003` is therefore refused at the database, and the app turns typed codes into capitals before saving, so `cp-00003` becomes `CP-00003`, which is refused as already used.
   - Spaces, full-width digits such as `CP-0000３`, and other look-alikes are refused.
   - The column collation is also case-insensitive, as a second layer.
7. **The app's own account can't get around it.** The daily web account `rencille_app` has **table-level** rights. On `item_codes` it has `SELECT` only: it can read the registry, so it can warn about used codes and skip them, but it cannot `INSERT`, `UPDATE` or `DELETE` rows there. It has no structure rights anywhere, so it can't drop the triggers, drop or truncate the registry, or remove the foreign key. Tested: each of these was refused with "command denied".
8. **The trigger writes the registry with its DEFINER's rights.** Triggers run with the privileges of their DEFINER, not of the account that inserted the item. All 4 triggers are created while connected as `rencille_maint`, by both the installer and the restore, so their DEFINER is `rencille_maint@localhost`. That account has `INSERT` on `item_codes` and the `TRIGGER` right, so `trg_items_reserve_code` succeeds when `rencille_app` creates an item, even though `rencille_app` itself cannot write to `item_codes`. Tested: an item created by `rencille_app` reserved its code. `install-db.php` and the restore both check that all 4 triggers exist **with this DEFINER**. If the `rencille_maint` account were ever deleted, the trigger would fail and **no item could be created**. That is a safe failure (codes can't be reused), and running `setup.bat` restores the account.

**What the owner sees**
- Typing a retired code shows: *"Code CP-00003 was already used for 'iPhone 11 LCD (Incell)' (since deleted). Item codes are never reused — please choose another code."*
- Auto codes skip any reserved code. If the owner once typed `CP-00050` by hand, the counter jumps from `CP-00049` to `CP-00051`.
- The item edit page shows the code read-only, with "Item codes are permanent."

**Backup and restore (Phase 9).** These are the only operations that rebuild tables, so they are designed to keep codes reserved:
- Every backup contains the whole `item_codes` table, including retired codes, and the restore loads it before `inventory_items`.
- The restore runs under the maintenance account. After loading the data, it re-creates the 4 triggers from the system's own `schema.sql`, never from the backup file. It then checks that all 4 exist with the right DEFINER, and if anything is wrong the safety backup is put back automatically.
- **Codes are merged, not lost.** Restoring a backup older than some codes would otherwise forget codes reserved after it was made. So before restoring, the app reads the current registry, and afterwards it adds back every code the backup didn't contain, as retired, keeping their original item names and dates. After any restore, every code ever reserved on this database is still reserved. Tested in Section 11.
- Table-level rights survive the restore dropping and re-creating the tables. Tested: after every restore, `rencille_app` still could not write to `item_codes`.

**Limits, stated honestly:**
- No database design can stop its own administrator. Someone logged into phpMyAdmin as MariaDB `root` could drop a trigger on purpose.
- `rencille_maint` can write to `item_codes` directly, because the restore needs that to merge codes back. It is used only by the restore and upgrade code, never by normal pages.

Against everything else — every app request, every app bug, every ordinary row edit, deletes and restores — the rule holds. The page **Settings → Check data** (Phase 10) also confirms that the 4 triggers exist with the right DEFINER and that every item's code is registered.

## 6. Schema SQL (version 0001) — becomes `database/schema.sql`

```sql
-- RENCILLE IMS — schema draft for Phase 2 review (version 0001)

SET NAMES utf8mb4;
SET time_zone = '+08:00';

CREATE TABLE schema_migrations (
  version     VARCHAR(20) NOT NULL,
  applied_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
  id                  INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  singleton           TINYINT UNSIGNED NOT NULL DEFAULT 1,
  username            VARCHAR(50)      NOT NULL,
  full_name           VARCHAR(100)     NOT NULL,
  password_hash       VARCHAR(255)     NOT NULL,
  theme               ENUM('dark','light') NOT NULL DEFAULT 'dark',
  password_changed_at DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at       DATETIME         NULL,
  created_at          DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_singleton (singleton),
  UNIQUE KEY uq_users_username (username),
  CONSTRAINT ck_users_singleton CHECK (singleton = 1),
  CONSTRAINT ck_users_username  CHECK (CHAR_LENGTH(username) >= 3),
  CONSTRAINT ck_users_full_name CHECK (CHAR_LENGTH(TRIM(full_name)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username     VARCHAR(50)     NOT NULL,
  ip_address   VARCHAR(45)     NOT NULL,
  succeeded    TINYINT(1)      NOT NULL,
  attempted_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_login_ip_time (ip_address, attempted_at),
  KEY ix_login_time (attempted_at),
  CONSTRAINT ck_login_succeeded CHECK (succeeded IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE system_settings (
  setting_key   VARCHAR(50)  NOT NULL,
  setting_value VARCHAR(255) NOT NULL,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE categories (
  id           INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  name         VARCHAR(80)       NOT NULL,
  code         VARCHAR(6)        NOT NULL,
  detail_type  ENUM('phone_compatibility','specifications') NOT NULL,
  description  VARCHAR(255)      NULL,
  next_item_no INT UNSIGNED      NOT NULL DEFAULT 1,
  sort_order   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  is_active    TINYINT(1)        NOT NULL DEFAULT 1,
  created_at   DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_categories_name (name),
  UNIQUE KEY uq_categories_code (code),
  CONSTRAINT ck_categories_name   CHECK (CHAR_LENGTH(TRIM(name)) > 0),
  CONSTRAINT ck_categories_code   CHECK (CHAR_LENGTH(code) BETWEEN 2 AND 6),
  CONSTRAINT ck_categories_next   CHECK (next_item_no >= 1),
  CONSTRAINT ck_categories_active CHECK (is_active IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE subcategories (
  id          INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  category_id INT UNSIGNED      NOT NULL,
  name        VARCHAR(80)       NOT NULL,
  sort_order  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  is_active   TINYINT(1)        NOT NULL DEFAULT 1,
  created_at  DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_subcategories_name (category_id, name),
  CONSTRAINT fk_subcategories_category FOREIGN KEY (category_id)
    REFERENCES categories (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT ck_subcategories_name   CHECK (CHAR_LENGTH(TRIM(name)) > 0),
  CONSTRAINT ck_subcategories_active CHECK (is_active IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Permanent registry of every item code ever used. Rows are added only by
-- trg_items_reserve_code and can never be changed or deleted (triggers below).
CREATE TABLE item_codes (
  code            VARCHAR(20)  NOT NULL,
  first_item_name VARCHAR(150) NOT NULL,
  reserved_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (code),
  CONSTRAINT ck_item_codes_format CHECK (CAST(code AS BINARY) REGEXP '^[A-Z0-9][A-Z0-9-]{0,19}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventory_items (
  id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  item_code           VARCHAR(20)   NOT NULL,
  name                VARCHAR(150)  NOT NULL,
  name_key            VARCHAR(150)  NOT NULL,
  identity_hash       CHAR(64)      CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  subcategory_id      INT UNSIGNED  NOT NULL,
  brand               VARCHAR(80)   NULL,
  model_number        VARCHAR(80)   NULL,
  unit                VARCHAR(20)   NOT NULL DEFAULT 'pc',
  capital_price       DECIMAL(12,2) NOT NULL,
  retail_price        DECIMAL(12,2) NOT NULL,
  quantity            INT UNSIGNED  NOT NULL DEFAULT 0,
  low_stock_level     INT UNSIGNED  NULL,
  description         TEXT          NULL,
  specifications      TEXT          NULL,
  compatibility_notes TEXT          NULL,
  is_archived         TINYINT(1)    NOT NULL DEFAULT 0,
  archived_at         DATETIME      NULL,
  created_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_items_code (item_code),
  UNIQUE KEY uq_items_identity (identity_hash),
  KEY ix_items_subcategory (subcategory_id),
  KEY ix_items_archived_name (is_archived, name),
  KEY ix_items_archived_qty (is_archived, quantity),
  KEY ix_items_name_key (name_key),
  KEY ix_items_brand_model (brand, model_number),
  KEY ix_items_model (model_number),
  CONSTRAINT fk_items_subcategory FOREIGN KEY (subcategory_id)
    REFERENCES subcategories (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_items_code FOREIGN KEY (item_code)
    REFERENCES item_codes (code) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT ck_items_code      CHECK (CAST(item_code AS BINARY) REGEXP '^[A-Z0-9][A-Z0-9-]{0,19}$'),
  CONSTRAINT ck_items_name      CHECK (CHAR_LENGTH(TRIM(name)) > 0),
  CONSTRAINT ck_items_name_key  CHECK (CHAR_LENGTH(name_key) > 0),
  CONSTRAINT ck_items_hash      CHECK (CHAR_LENGTH(identity_hash) = 64),
  CONSTRAINT ck_items_unit      CHECK (CHAR_LENGTH(TRIM(unit)) > 0),
  CONSTRAINT ck_items_capital   CHECK (capital_price >= 0),
  CONSTRAINT ck_items_retail    CHECK (retail_price >= 0),
  CONSTRAINT ck_items_archived  CHECK (is_archived IN (0, 1)),
  CONSTRAINT ck_items_archived_at CHECK ((is_archived = 0 AND archived_at IS NULL)
                                      OR (is_archived = 1 AND archived_at IS NOT NULL)),
  CONSTRAINT ck_items_archived_empty CHECK (is_archived = 0 OR quantity = 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE phone_brands (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name       VARCHAR(60)  NOT NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_phone_brands_name (name),
  CONSTRAINT ck_phone_brands_name CHECK (CHAR_LENGTH(TRIM(name)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE phone_models (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  brand_id    INT UNSIGNED NOT NULL,
  name        VARCHAR(100) NOT NULL,
  other_names VARCHAR(255) NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_phone_models_name (brand_id, name),
  KEY ix_phone_models_name (name),
  CONSTRAINT fk_phone_models_brand FOREIGN KEY (brand_id)
    REFERENCES phone_brands (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT ck_phone_models_name CHECK (CHAR_LENGTH(TRIM(name)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE item_compatibility (
  item_id        INT UNSIGNED NOT NULL,
  phone_model_id INT UNSIGNED NOT NULL,
  notes          VARCHAR(255) NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (item_id, phone_model_id),
  KEY ix_compat_model (phone_model_id),
  CONSTRAINT fk_compat_item FOREIGN KEY (item_id)
    REFERENCES inventory_items (id) ON DELETE CASCADE ON UPDATE RESTRICT,
  CONSTRAINT fk_compat_model FOREIGN KEY (phone_model_id)
    REFERENCES phone_models (id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_movements (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_id         INT UNSIGNED    NOT NULL,
  movement_type   ENUM('opening','stock_in','stock_out','adjustment') NOT NULL,
  reason          VARCHAR(30)     NOT NULL,
  quantity_change INT             NOT NULL,
  quantity_before INT UNSIGNED    NOT NULL,
  quantity_after  INT UNSIGNED    NOT NULL,
  unit_cost       DECIMAL(12,2)   NOT NULL,
  unit_price      DECIMAL(12,2)   NULL,
  reference       VARCHAR(100)    NULL,
  notes           VARCHAR(255)    NULL,
  movement_date   DATE            NOT NULL,
  form_token      CHAR(32)        CHARACTER SET ascii COLLATE ascii_bin NULL,
  user_id         INT UNSIGNED    NOT NULL,
  created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_movements_token (form_token),
  KEY ix_movements_item (item_id, id),
  KEY ix_movements_date (movement_date),
  KEY ix_movements_type_date (movement_type, movement_date),
  KEY ix_movements_user (user_id),
  CONSTRAINT fk_movements_item FOREIGN KEY (item_id)
    REFERENCES inventory_items (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_movements_user FOREIGN KEY (user_id)
    REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT ck_movements_nonzero CHECK (quantity_change <> 0),
  CONSTRAINT ck_movements_balance CHECK (CAST(quantity_after AS SIGNED)
                                         = CAST(quantity_before AS SIGNED) + quantity_change),
  CONSTRAINT ck_movements_direction CHECK (
       (movement_type IN ('opening','stock_in') AND quantity_change > 0)
    OR (movement_type = 'stock_out' AND quantity_change < 0)
    OR  movement_type = 'adjustment'),
  CONSTRAINT ck_movements_reason CHECK (
       (movement_type = 'opening'    AND reason = 'initial_stock')
    OR (movement_type = 'stock_in'   AND reason IN ('purchase','customer_return','other'))
    OR (movement_type = 'stock_out'  AND reason IN ('sold','used_in_repair','defective',
                                                    'returned_to_supplier','lost','other'))
    OR (movement_type = 'adjustment' AND reason IN ('physical_count','correction','damaged','other'))),
  CONSTRAINT ck_movements_opening_before CHECK (movement_type <> 'opening' OR quantity_before = 0),
  CONSTRAINT ck_movements_cost  CHECK (unit_cost >= 0),
  CONSTRAINT ck_movements_price CHECK (unit_price IS NULL OR unit_price >= 0),
  CONSTRAINT ck_movements_price_needed CHECK (
       (movement_type = 'stock_out' AND reason IN ('sold','used_in_repair')) = (unit_price IS NOT NULL)),
  CONSTRAINT ck_movements_notes_needed CHECK (
       (movement_type <> 'adjustment' AND reason <> 'other')
    OR (notes IS NOT NULL AND CHAR_LENGTH(TRIM(notes)) > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE price_history (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_id           INT UNSIGNED    NOT NULL,
  old_capital_price DECIMAL(12,2)   NULL,
  new_capital_price DECIMAL(12,2)   NOT NULL,
  old_retail_price  DECIMAL(12,2)   NULL,
  new_retail_price  DECIMAL(12,2)   NOT NULL,
  source            ENUM('initial','manual','stock_in') NOT NULL,
  stock_movement_id BIGINT UNSIGNED NULL,
  notes             VARCHAR(255)    NULL,
  user_id           INT UNSIGNED    NOT NULL,
  changed_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_prices_item_time (item_id, changed_at),
  KEY ix_prices_time (changed_at),
  KEY ix_prices_movement (stock_movement_id),
  KEY ix_prices_user (user_id),
  CONSTRAINT fk_prices_item FOREIGN KEY (item_id)
    REFERENCES inventory_items (id) ON DELETE CASCADE ON UPDATE RESTRICT,
  CONSTRAINT fk_prices_movement FOREIGN KEY (stock_movement_id)
    REFERENCES stock_movements (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_prices_user FOREIGN KEY (user_id)
    REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT ck_prices_nonnegative CHECK (new_capital_price >= 0 AND new_retail_price >= 0
                                          AND (old_capital_price IS NULL OR old_capital_price >= 0)
                                          AND (old_retail_price  IS NULL OR old_retail_price  >= 0)),
  CONSTRAINT ck_prices_shape CHECK (
       (source = 'initial' AND old_capital_price IS NULL AND old_retail_price IS NULL)
    OR (source <> 'initial' AND old_capital_price IS NOT NULL AND old_retail_price IS NOT NULL
        AND (old_capital_price <> new_capital_price OR old_retail_price <> new_retail_price))),
  CONSTRAINT ck_prices_movement CHECK ((source = 'stock_in') = (stock_movement_id IS NOT NULL)),
  CONSTRAINT ck_prices_stock_in_capital_only CHECK (source <> 'stock_in' OR old_retail_price = new_retail_price)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Item-code reservation (permanent, enforced by the database).
-- Restore re-creates these from the system's own schema.sql after loading data, never from a backup file.
DELIMITER $$

CREATE TRIGGER trg_items_reserve_code BEFORE INSERT ON inventory_items
FOR EACH ROW
BEGIN
  -- Fails with a duplicate-key error if the code was EVER used before, even by a deleted item.
  -- If the item insert itself fails afterwards, this reservation is rolled back with it.
  INSERT INTO item_codes (code, first_item_name) VALUES (NEW.item_code, NEW.name);
END$$

CREATE TRIGGER trg_items_code_fixed BEFORE UPDATE ON inventory_items
FOR EACH ROW
BEGIN
  IF CAST(NEW.item_code AS BINARY) <> CAST(OLD.item_code AS BINARY) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Item codes are permanent and cannot be changed.';
  END IF;
END$$

CREATE TRIGGER trg_item_codes_no_update BEFORE UPDATE ON item_codes
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Reserved item codes cannot be changed.';
END$$

CREATE TRIGGER trg_item_codes_no_delete BEFORE DELETE ON item_codes
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Reserved item codes are permanent and cannot be deleted.';
END$$

DELIMITER ;

INSERT INTO schema_migrations (version) VALUES ('0001');
```

## 7. Starting data — becomes `database/seed.sql` (D9)

Four main categories with the subcategories listed in the requirements, and the default settings. **No phone brands, phone models or compatibility records.**

```sql
-- RENCILLE IMS — starting data (D9). No phone brands, models or compatibility.

INSERT INTO categories (id, name, code, detail_type, description, sort_order) VALUES
  (1, 'Cellphone Replacement Parts',    'CP',   'phone_compatibility', 'Replacement parts for cellphones', 1),
  (2, 'Computer Parts and Hardware',    'PC',   'specifications',      'Computer components, peripherals and accessories', 2),
  (3, 'CCTV Equipment and Accessories', 'CCTV', 'specifications',      'CCTV cameras, recorders and accessories', 3),
  (4, 'Piso WiFi Components',           'PW',   'specifications',      'Piso WiFi machines, network and power parts', 4);

INSERT INTO subcategories (category_id, name, sort_order) VALUES
  (1, 'LCD / Display', 1), (1, 'Battery', 2), (1, 'Charging Flex', 3), (1, 'Charging Board', 4),
  (1, 'Camera', 5), (1, 'Speaker', 6), (1, 'Microphone', 7), (1, 'Back Cover', 8),
  (1, 'Power and Volume Flex', 9), (1, 'Other Cellphone Parts', 10),
  (2, 'Processor / CPU', 1), (2, 'Motherboard', 2), (2, 'RAM', 3), (2, 'SSD / HDD', 4),
  (2, 'Graphics Card', 5), (2, 'Power Supply', 6), (2, 'Computer Fans', 7), (2, 'Computer Casing', 8),
  (2, 'Monitors', 9), (2, 'Keyboards and Mouse', 10), (2, 'Other Computer Accessories', 11),
  (3, 'CCTV Cameras', 1), (3, 'DVR / NVR', 2), (3, 'Hard Drives', 3), (3, 'Power Supplies', 4),
  (3, 'Cables', 5), (3, 'Connectors', 6), (3, 'Adapters', 7), (3, 'Other CCTV Accessories', 8),
  (4, 'WiFi Routers', 1), (4, 'Access Points', 2), (4, 'Coin Acceptors', 3), (4, 'WiFi Boards', 4),
  (4, 'Power Adapters', 5), (4, 'LAN Cables', 6), (4, 'Network Switches', 7),
  (4, 'Other Piso WiFi Components', 8);

INSERT INTO system_settings (setting_key, setting_value) VALUES
  ('business_name',        'RENCILLE COMPUTER AND CELLPHONE REPAIR'),
  ('business_address',     ''),
  ('business_contact',     ''),
  ('low_stock_default',    '5'),
  ('session_idle_minutes', '30'),
  ('backup_reminder_days', '7'),
  ('last_backup_at',       '');
```

Auto item codes: `CP-00001` (Cellphone Replacement Parts), `PC-00001` (Computer Parts and Hardware), `CCTV-00001` (CCTV Equipment and Accessories) and `PW-00001` (Piso WiFi Components). New main categories get the code the owner gives them (2–6 capital letters).

One more `system_settings` row is added by the program when first needed, not by `seed.sql` (Phase 3): `password_reset_pending`. `tools/reset-password.bat` sets it to `1`, and choosing a new password sets it back to empty. Until then, every page sends the administrator to the password page. It is a data row like the others, so no schema change was needed. Missing rows are read as their defaults (`SettingsService::DEFAULTS`).

A second such row since Phase 4: `login_failures_after_id`, the highest `login_attempts.id` at the moment the password was last set (setup, change or reset). Only failed logins with a higher id count towards the login lock. `attempted_at` and `password_changed_at` have whole seconds only, so the time alone could not tell whether a failure in the same second came before or after the change. Also a data row: no schema change.

## 8. Migration plan

**Files**

| File | Purpose |
|---|---|
| `database/schema.sql` | Always the **complete current design**, used for fresh installs. It ends by recording its version in `schema_migrations`, so even a database created by importing it in phpMyAdmin knows its version. The triggers use `DELIMITER $$` blocks, which phpMyAdmin, the `mysql` client and `install-db.php` all understand |
| `database/seed.sql` | Starting data. Loaded only on a fresh install |
| `database/migrations/0001_initial.sql` | Identical to schema.sql version 0001 |
| `database/migrations/0002_item_images.sql` | Item pictures (Section 12). Each later change gets its own file, never edited after release, ending with `INSERT INTO schema_migrations (version) VALUES ('NNNN')` |
| `database/migrations/0003_expenses.sql` | Business expenses and cash outflow (Section 13): three new tables and the ten starting expense categories |

**`tools/install-db.php`** (run by `tools/setup.bat`):

1. Connect as MariaDB `root` (XAMPP default: no password; if root has a password, the tool asks for it and does not save it). The host and port come from `app/config.php`, or from `config.example.php` when there is no config yet. If MariaDB is not running, the installer stops with "start MySQL in the XAMPP Control Panel".
2. **Check the server version before writing anything.** Anything other than MariaDB 10.11.x is refused (Section 10), and no file, database or account is created.
3. If `app/config.php` is missing, create it from `config.example.php` with two random 32-character passwords, one for each database account below. An existing `config.php` is never changed.
4. `CREATE DATABASE IF NOT EXISTS rencille CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci`. An existing database with another character set or collation is refused.
5. Create or update two accounts, both limited to `'…'@'localhost'`, with no global rights and no rights on any other database. Each run sets their passwords to the ones in the config, and revokes all their rights before granting exactly these:

   | Account | Rights | Used by |
   |---|---|---|
   | `rencille_maint` | on `rencille.*`: `SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES, TRIGGER` | the installer and upgrades, and the restore (Phase 9). The restore page opens this connection only after the owner has typed RESTORE. DEFINER of the 4 triggers |
   | `rencille_app` | **per table** (granted table by table, nothing database-wide):<br>• `item_codes`, `schema_migrations`: `SELECT` only<br>• the other 14 tables (11, plus the 3 expense tables of update 0003): `SELECT, INSERT, UPDATE, DELETE` | every normal page. No structure rights, no writes to the code registry |

   **Server-wide "any user" grants (found in Phase 2 testing).** XAMPP's MariaDB ships rows in `mysql.db` with an empty user name. These give **every** account full rights on databases named `test` and `test_%`, so the two accounts above also get them. This does not reach RENCILLE's data or any other database. RENCILLE never changes server-wide settings by itself, so the installer **warns** about such grants and the README shows the one-time fix for the owner to decide on. The tests check that these are the only other databases the accounts can see.

   **Roles (owner's sixth review).** A MariaDB account can also get rights through a role: a role granted to the account, and its *default role*, which MariaDB switches on at every login. RENCILLE's accounts use no roles, so on every run, before anything connects as these accounts, the installer:
   - ends every role membership of both accounts (`REVOKE <role> FROM <account>`), including memberships held `WITH ADMIN OPTION`;
   - clears their default role (`SET DEFAULT ROLE NONE FOR <account>`);
   - prints each one it removed. The roles themselves and their other members are not changed.

   Tested fact (MariaDB 10.11.16): `REVOKE ALL PRIVILEGES, GRANT OPTION` already ends role memberships, but it **keeps the default role**. A role granted to the account again later would then be switched on at its next login. That is why the installer clears the default role itself.

   Before changing anything, the installer also **refuses**, changing nothing, in two cases:
   - a role has the same name as one of the accounts, because grants made to that name could reach the role instead of the account;
   - the server grants any right to `PUBLIC`. MariaDB 10.11 supports `GRANT … TO PUBLIC`, which reaches every account. RENCILLE never changes server-wide grants by itself, so the message names the grants for the owner to remove.
6. Connected **as `rencille_maint`** (so the triggers' DEFINER is `rencille_maint`):
   - **Empty database** → run `schema.sql` (tables, triggers, version), then `seed.sql`.
   - **Existing database** → read `schema_migrations` and run each missing migration in number order.
     - Before upgrading a database that has items, the tool first makes a backup (`storage/backups/before-upgrade-*.sql`). If the backup cannot be made, the database is not updated. (Until Phase 9 the installer refused such an update.)
     - It refuses a database whose version is newer than the code.
     - It refuses a database that has tables but no `schema_migrations` record, because its state is unknown.
7. As `root`, (re)apply the rights for `rencille_app` from **one explicit allowlist** (`App\Core\AppRights::TABLE_RIGHTS` in `app/Core/AppRights.php`, the same list prototyped in `docs/design-tests/app-rights.php`):
   - first `REVOKE ALL PRIVILEGES` from the account, so a right removed from the list is really removed;
   - then `GRANT` exactly the listed rights, table by table.

   Fail-closed:
   - a table that exists but is **not** listed gets no rights at all, and the installer reports it by name;
   - a table that is listed but doesn't exist makes the `GRANT` fail and the install stop with an error.

   Every future migration that adds a table must add it to this list. Its tests will fail if it doesn't (tested: mutation "allowlist forgets a table").
8. Verify, then print "ready":
   - the version and the 13 tables;
   - the 4 triggers **with DEFINER `rencille_maint@localhost`**, re-created as `rencille_maint` if they are missing or owned by someone else (e.g. after a phpMyAdmin import as root);
   - the app account's actual grants equal the allowlist exactly, with no database-wide or global rights;
   - the maintenance account's actual grants are exactly its rights on the RENCILLE database, with no table-level or global rights;
   - neither account is a member of any role or has a default role (read as root);
   - in each account's own fresh session: no role is active (`CURRENT_ROLE()` is NULL), no role can be switched on with `SET ROLE` (`information_schema.APPLICABLE_ROLES` is empty), and `SHOW DATABASES` lists only `information_schema` and the RENCILLE database, plus the server-wide `test` databases above while they exist;
   - nothing is granted to `PUBLIC`;
   - the full rights check (as in Section 11) passes.

   The rights check's test rows are always rolled back. Rolled-back inserts still advance InnoDB's auto-increment counters, so the installer reads the counters first and puts them back afterwards. That makes a second run leave the database exactly as it was.

**Exit codes:** 0 = ready; 1 = refused or failed (the message says why); 2 = installed, but verification found a problem, e.g. a table with no app rights (named in the message).

**Restore procedure (Phase 9), as designed and prototyped (Section 11).** Built as described, with a stricter check of the file, a lock and recovery after a crash: `docs/PLAN.md`, Phase 9, "As built".
1. **Check the whole file before touching anything:**
   - the header (`-- RENCILLE-IMS-BACKUP v1 schema=NNNN`) and the version, which must not be newer than the system;
   - the end marker with a SHA-256 checksum of the content, so a file that was cut short, damaged in storage or copying, or edited without recomputing the checksum is refused (see "What the checksum does and does not do" below);
   - every statement must be one of `SET FOREIGN_KEY_CHECKS=0/1`, `` DROP TABLE IF EXISTS `<known table>` ``, `` CREATE TABLE `<known table>` ``, `` INSERT INTO `<known table>` ``. Anything else (`USE`, `CREATE DATABASE`, triggers, other tables) is refused.

   Then require the typed RESTORE confirmation.
2. Read the current `item_codes` (all columns).
3. Make a safety backup (same format, checked the same way).
4. Using `rencille_maint`, with **one statement per call** (PDO `MULTI_STATEMENTS` off): drop the tables, create them from the backup, and load the data (`item_codes` before `inventory_items`).
5. Re-create the 4 triggers from the system's own `schema.sql`.
6. Add back every code from step 2 that the backup didn't contain (`INSERT IGNORE`, keeping the original name and date).
7. Verify:
   - the 4 triggers with the right DEFINER;
   - every item's code registered;
   - every code from step 2 still reserved;
   - the app account's rights.

   For the rights, the app (running as `rencille_app`) reads its own grants with `SHOW GRANTS` and compares them with the allowlist. It then runs the rights check: `SELECT` on every table, plus test writes inside a transaction that is rolled back. Table-level grants are kept by MariaDB when a table is dropped and re-created, and this step proves it after every restore.
8. Any failure in steps 4–7 → load the safety backup the same way, re-create the triggers, merge, verify, and report "restore failed, nothing changed". The safety backup file stays in `storage/backups/`. If even that fails, which was never seen in testing, the page says so and names the safety file. Loading it then needs manual help. A `tools/restore.bat` for this case is **proposed, not part of the approved scope**.

Backups themselves are made with `rencille_app` (read-only is enough). Triggers are not stored in backups.

**What the checksum does and does not do.** The last line of every backup holds a SHA-256 checksum of everything above it.
- **It detects** accidental damage: a file that was cut short (an interrupted copy, a full flash drive), corrupted on disk, or changed by an editor that didn't recompute the checksum.
- **It does not prove who made the backup**, and it does not stop deliberate tampering. It is not a digital signature: anyone who edits a backup can compute a new checksum. The tests do exactly that to get past it.

What protects the database from a deliberately prepared file is everything *behind* the checksum:
- the statement allowlist (only the system's own tables; no `USE`, `CREATE DATABASE` or trigger statements);
- one statement per call;
- every CHECK, foreign key and trigger in the database;
- the code-registry merge;
- the safety backup with automatic rollback.

So the owner should restore only backups they made themselves and kept in a safe place. The restore page and the user guide say this in plain words (`docs/PLAN.md` Module 16).

Real signatures (proving a backup came from this system) would need a secret key stored on the PC. Anyone with access to the PC could read it, so it would add little on a single-PC system. It is not part of the approved scope.

Running it twice changes nothing (it is idempotent). It refuses a database whose version is newer than the code, which happens when old files meet a newer database.

**Test database:** the configuration reads the `RENCILLE_DB_NAME` environment variable when it is set. Automated tests use `rencille_test`, created and dropped by the tests themselves, never the real `rencille` database. Safeguards:
- the value must match `rencille_test` or `rencille_test_<letters/digits>`, so it can never point at `rencille` or any other database;
- a test database gets **its own accounts**, `<name>_app` and `<name>_maint` (e.g. `rencille_test_app`). These are never the real accounts, because the installer revokes an account's rights before granting, and sharing accounts would strip the real installation's rights;
- the test accounts' passwords are kept in `storage/test-db/<name>.php`, created by the installer. The real `app/config.php` is never read for passwords or changed in test mode;
- **the tests delete only what their own run created** (owner's reviews of Phase 2). Before creating anything, a run claims the name in its signed registry (`tests/results/runs/<run>/registry.json`). If the name already exists and the run did not create it, this is a collision: the run stops, registering and deleting nothing. When the run creates the resource, it records the resource's identity: an NTFS file ID, a hash of an account's password hash, or, for a test role, a hash of a random marker that only that role is granted. Cleanup removes a resource only if its identity still matches a record. A name, a listing in the registry or a time is never enough. Details and evidence: `docs/TESTING.md`.

**Backups and versions (Phase 9):** every backup header records the schema version. Restore refuses backups from a newer version. After restoring an older backup, the missing migrations run automatically.

## 9. What Phase 2 will deliver after this is approved

- `database/schema.sql`, `database/seed.sql`, `database/migrations/0001_initial.sql` (the SQL above)
- `tools/install-db.php`, `tools/setup.bat`
- `app/config.example.php`, `app/bootstrap.php` (skeleton), `app/Core/Database.php` (PDO: strict mode, +08:00, utf8mb4, real prepared statements; daily connection as `rencille_app`, maintenance connection only on request)
- `.htaccess` (`Require local` per D7, private folders blocked, no directory listing) and `storage/{backups,logs,sessions}/` with deny rules
- `README.md` (how to install)
- Tests:
  - a fresh install, and a second run that changes nothing;
  - the constraint, allowlist, reservation and rights checks from Section 11.1, re-run against the installed `rencille_test`, with the `@app` cases and the rights check under the real `rencille_app` account and the real `install-db.php` allowlist;
  - both accounts are refused access to every other database, and `rencille_app` is refused DDL and writes to `item_codes`;
  - the mutation check (Section 11.3) against the real installer;
  - the 4 triggers exist after installing, with DEFINER `rencille_maint`;
  - `install-db` refuses an untested database server (Section 10);
  - the browser gets 403 for `app/`, `database/`, `storage/`, `tools/` and `docs/`.

The restore prototype scenarios (Section 11.2) were re-run against the real `BackupService` in Phase 9 (`docs/TESTING.md`, Phase 9, suite F).

Nothing from Phase 3 (login, pages) is part of Phase 2.

## 10. Database compatibility

| Server | Status |
|---|---|
| **MariaDB 10.11.16** (XAMPP on this PC) | **Tested.** Full schema, constraints, triggers, permissions and the restore procedure (Section 11) |
| MySQL 8.x | **Unverified.** Nothing has been run on MySQL 8. It is not claimed to work |
| Other MariaDB versions | **Unverified** |

Why this matters: the design depends on features whose behaviour differs between servers and versions:
- CHECK constraints (ignored entirely before MySQL 8.0.16 and MariaDB 10.2.1);
- `REGEXP` on binary strings (MySQL 8 uses a different regex library);
- trigger DEFINER and privilege rules;
- table-level grants surviving `DROP TABLE`;
- the error codes the app maps to messages.

**Planned safeguard:** `install-db.php` checks the server and **refuses to install on anything other than MariaDB 10.11.x**, with a message saying the server is untested. Supporting MySQL 8 later would mean running the full suite (Section 11) there first and then widening that check. That would be a separate, approved change.

The project brief lists "MySQL 8+ or compatible MariaDB". This plan meets it with MariaDB, the database XAMPP ships.

## 11. Test results (2026-12-10, MariaDB 10.11.16)

**Files in `docs/design-tests/`:**

| File | What it is |
|---|---|
| `run-db-tests.sh` | runs all three suites |
| `app-rights.php` | the installer's allowlist and grant logic, plus the rights check. Shared by both suites |
| `ddl-check.php` + `constraint-cases.txt` | suite 1 |
| `restore-proto.php` | suite 2 |
| `mutations.php` | suite 3 |
| `ddl-check.out`, `restore-proto.out`, `mutations.out` | the full output of each suite |

All suites ran on throwaway databases and throwaway accounts (`rencille_ddlcheck2`, `rencille_rtest`, and accounts named `rencille_ddlchk_*` / `rencille_rt_*`). All of them were removed afterwards: 0 left over, checked at the end. A SHA-1 fingerprint of a full dump of an unrelated database on the same server was taken before and after the run: `bec4990a…7922` both times, so it is **unchanged**.

### 11.1 Suite 1 — schema, constraints, allowlist, reservation, rights: 115 checks, 115 passed

**Fail-closed allowlist (11 checks).** These ran before the rights were granted. A table `zz_unlisted_test`, holding a row, was created on purpose and left **off** the allowlist. Then the same `grant_app_rights()` the installer will use was run. Results:
- `rencille_app`'s actual grants (read from `information_schema`) are **exactly** the allowlist:
  - the 11 tables: `SELECT, INSERT, UPDATE, DELETE`;
  - `item_codes` and `schema_migrations`: `SELECT` only.
- No database-wide rights, and no global rights beyond `USAGE`.
- On `zz_unlisted_test`: **no grant of any kind**.
  - `SELECT`, `INSERT`, `UPDATE`, `DELETE`, `DROP` and `ALTER` were all denied (error 1142).
  - The app account could not even see that the table exists.
  - The installer's check reported it by name as a table without app rights.

**Schema and constraint cases (99 cases).**
- The schema and seed loaded as `rencille_maint`: 13 tables, 36 CHECKs, 11 foreign keys, 4 triggers, 4 categories, 37 subcategories, 7 settings, 0 phone brands and models.
- **68 bad operations, all refused**, each by the intended rule. These include every constraint in Section 4, and these item-code cases:
  - reusing a deleted item's code (in capitals, in lower case, with a trailing space, with a full-width digit);
  - changing an item's code, or moving it onto a retired code;
  - deleting, updating or truncating registry rows.
- **As `rencille_app`**, these were denied: direct `INSERT`, `UPDATE` and `DELETE` on `item_codes` (including reserving a code ahead); writes to `schema_migrations`; `DROP TRIGGER`, `DROP TABLE`, `TRUNCATE` and `ALTER TABLE`; and reusing a code it had just deleted.
- **31 valid operations and result checks (25 operations, 6 checks), all worked**, including:
  - `rencille_app` creating an item, with the trigger reserving its code through the DEFINER's rights;
  - the D4 delete;
  - a failed insert not using up its code.

**Full rights check (5 checks)**, run at the end with the same `app_rights_check()` used after every restore in suite 2.

### 11.2 Suite 2 — restore procedure prototype: 113 checks, 113 passed

A scratch implementation of the procedure in Section 8:
- install with the allowlist;
- backup;
- validate;
- safety backup;
- load;
- triggers;
- merge;
- verify;
- automatic rollback.

Codes tracked as ever reserved during the run: CP-00001…CP-00008, PC-00001, PW-00100 (typed as `pw-00100`) and X-100 (typed), 11 in all.

**Full rights check of `rencille_app` (`app_rights_check()`): 10 rounds.** It ran:
- after install;
- after each of the 3 successful restores;
- after each of the 5 failed restores;
- at the end.

Each round checks:
1. `SELECT` works on **all 13 tables**. The table list comes from the real schema, not from the allowlist.
2. `INSERT`, `UPDATE` and `DELETE` work on **all 11 writable tables**, using test records: a test category, subcategory, item (whose code the trigger reserves), phone brand, model, compatibility link, stock movement, price row, setting and login attempt. That is 33 operations in **one transaction that is rolled back**.

   Two operations are expected to be stopped by a data rule rather than by permissions, and the check accepts that:
   - a second admin is refused by the one-admin rule (1062);
   - the real admin's `DELETE` is refused by its history's foreign key (1451).

   Either answer proves the permission exists, because the database checks permission first.
3. `INSERT`, `UPDATE` and `DELETE` on `item_codes` and `schema_migrations` are **denied** (6 operations).
4. **49 structure and trigger statements are denied**: `ALTER`, `TRUNCATE` and `DROP` on each of the 13 tables; `DROP TRIGGER` on each of the 4 triggers; `CREATE TRIGGER`; `CREATE TABLE`; `CREATE INDEX`; `RENAME TABLE`; `CREATE VIEW`; and dropping `fk_items_code`.
5. The grants are still **exactly** the allowlist, so table rights survived the restore's `DROP TABLE`/`CREATE TABLE`.
6. The rights check itself **left no trace**: the fingerprint of all tables and triggers was identical before and after it.

**After every restore** (successful or failed) and at the end, three more things were checked:
- all 4 triggers present with DEFINER `rencille_maint`;
- every code ever reserved still in the registry;
- **none of them usable for a new item** — each one was actually tried, in capitals and in lower case.

| # | Scenario | Result |
|---|---|---|
| 1 | **Codes reserved after the backup, some of them then deleted, several to merge back.**<br>Backup B0 held 3 items. Afterwards: CP-00003, CP-00004, CP-00005, PC-00001 and the typed code X-100 were created, and CP-00003, CP-00005 and X-100 deleted. Backup B1 was taken. Then CP-00006 was created and deleted. Finally B0 was restored. | Items back to B0's 3. All **6 codes B0 never knew were merged back**, with their original names. Auto numbering after the restore produced **CP-00007**: the counter restored from B0 said 3, but every reserved code was skipped. Full rights check passed |
| 2 | Restore the newer backup B1 on top | Items as in B1. CP-00007, reserved after B1 was made, still reserved. Full rights check passed |
| 3 | Restore the oldest backup B0 a second time | Still nothing released (10 codes). Full rights check passed |
| 4a | **Fails midway:** a row that breaks a constraint, in the middle of the data. The file's checksum was recomputed after the edit, so it got past the checksum | Reported as failed. Safety backup put back. **Every table, row and trigger identical** to before (fingerprint compare). Full rights check passed |
| 4b | **Fails midway:** a second statement (`DROP TRIGGER …`) smuggled onto a data line, checksum recomputed | Not executed (one statement per call). Restore failed and rolled back, identical to before. Full rights check passed |
| 4c | **Fails midway:** crash after 40 statements, with tables already dropped | Rolled back, identical to before. Full rights check passed |
| 4d | **Fails midway:** crash after the data loaded, before the triggers were re-created | Rolled back, identical to before, triggers present. Full rights check passed |
| 4e | **Fails midway:** crash while merging codes back (after 3 of them) | Rolled back, identical to before. Full rights check passed |
| 5 | Bad files: truncated; edited without recomputing the checksum; newer version; not a backup; and, **with the checksum recomputed**, files containing `DROP TRIGGER`, `USE` with another database or `CREATE DATABASE` | All **refused before anything was touched**, with nothing changed. The first group was stopped by the checksum or header checks. The recomputed-checksum files were stopped by the statement allowlist, which shows that protection does not depend on the checksum |

### 11.3 Suite 3 — mutation check: 6 of 6 design breaks caught

`mutations.php` copies the suites, breaks the design one way at a time, and requires the broken copy to **fail**. A break that still passed would be a test gap.

| Deliberate break | Caught by |
|---|---|
| restore does not merge codes back | codes reported lost and reusable (34 failures) |
| restore does not re-create the triggers | triggers missing, codes reusable, item creation broken (5 failures) |
| app account also given database-wide rights | writes to `item_codes` and `schema_migrations` no longer denied, after install and after every restore (10 failures) |
| **restore loses the app's rights on one table** (`stock_movements`) | the post-restore rights check: `SELECT` and writes on `stock_movements` denied, grants no longer equal the allowlist (4 failures) |
| **allowlist forgets a table the app needs** (`phone_brands`) | `SELECT`, `INSERT`, `UPDATE` and `DELETE` on `phone_brands` denied, and the installer check names `phone_brands` as having no rights (3 failures) |
| allowlist makes `item_codes` writable | direct registry writes no longer refused, and the registry ended with codes nobody created through an item (4 failures) |

One gap was found and fixed while building this. The first version of the rights check took its list of tables from the allowlist itself, so the "forgets `phone_brands`" break slipped past the `SELECT` check (it was still caught by the write checks and the installer check). The check now takes its table list from the real schema, and the rerun shows the `SELECT` check catching it too.

**Not tested in this design round:**
- the real `install-db.php` and `BackupService`, which did not exist yet. They were tested when they were built, in Phases 2 and 9 (`docs/TESTING.md`);
- a failure of the rollback itself (see step 8 in Section 8).

## 12. Update 0002: item pictures (2026-12-15)

`database/migrations/0002_item_images.sql`, applied by `tools/setup.bat` (a backup is made first when items exist).
`database/schema.sql` is version 0002: version 0001 plus this change, in the same column and constraint order, so a fresh
install and an updated database have the identical table definition (backups compare it).

| Change to `inventory_items` | Meaning |
|---|---|
| `image_url VARCHAR(1000) NULL` after `compatibility_notes` | the address of a picture on the internet (`http://` or `https://`) |
| `image_file VARCHAR(40) ASCII NULL` after `image_url` | the name of an uploaded picture in `storage/item-images` (32 random hex digits + `.jpg`/`.png`/`.webp`) |
| `ck_items_image_one` | at most one of the two is set |
| `ck_items_image_url` | an address must start with `http://` or `https://` |
| `ck_items_image_file` | a file name must be one the system made (no paths, no other extensions) |

- **Nothing existing changes:** both columns are added empty (`NULL`, meaning "no picture"). No row is rewritten, and no
  other table, trigger, item code, stock movement, price-history or costing record is touched. No other structure changes.
- **Rights:** the app account's table rights (`AppRights::TABLE_RIGHTS`) already cover new columns of `inventory_items`.
- **Backups:** a version-0001 backup is updated to 0002 when it is restored (`BackupService::migrate`). The backup file
  holds the picture columns but not the uploaded files themselves; `docs/INSTALLATION.md` says to copy
  `storage/item-images` when moving to another computer.
- **Uploaded files:** checked by content (JPEG/PNG/WEBP signature, `getimagesize`, `finfo`), size (5 MB) and dimensions
  (6000 px since update 0003, 4000 px before), re-saved through GD when available (which drops anything hidden in the file), stored under a random name in
  `storage/item-images` (never served directly: `Require all denied`), and sent only through `items/image.php`
  (login required) or `catalog/image.php` (active items only, retail page turned on).
- **Retail page:** `catalog/` reads items only through `CatalogService`, whose queries never select `capital_price` and
  whose rows keep only an allowlist of retail fields. Capital prices, profit and stock values cannot reach it.

## 13. Update 0003: business expenses and cash outflow (2026-12-15)

`database/migrations/0003_expenses.sql`, applied by `tools/setup.bat` (a backup is made first when items exist).
`database/schema.sql` is version 0003: version 0002 plus these three tables, with the identical table text, so a fresh install
and an updated database have the same definition (backups compare it). The ten starting categories are added by the
migration and, on a fresh install, by `database/seed.sql`.

| New table | Holds |
|---|---|
| `expense_categories` | `name` (unique, 1–60 characters), `kind` (`operating` = business operating expense, `withdrawal` = owner's personal withdrawal), `sort_order`, `is_active` |
| `expenses` | `title`, `category_id`, `amount` (`DECIMAL(12,2)`, more than 0), `expense_date` (from 2000-01-01), `payment_method` (`cash`, `gcash`, `bank_transfer`, `other`), `remarks`, `receipt_file` (a name the system made, in `storage/receipts`), `form_token` (unique: a form is recorded once), `is_void`, `void_reason`, `voided_at`, `voided_by`, `user_id` |
| `expense_history` | one row per event of an expense: `created`, `edited` (with what changed, in words) or `voided` (with the reason), who and when |

Starting categories: Rent, Electricity, Internet / WiFi, Water, Salaries / Wages, Transportation, Office Supplies,
Maintenance / Repairs, Other Business Expenses (all `operating`) and Owner's Personal Withdrawal (`withdrawal`). The owner can
add, rename, switch off and (while unused) delete categories in Expenses › Expense Categories.

- **Separate from the inventory:** no foreign key, trigger or code path joins expenses to items, stock movements or price
  history. Recording, editing or voiding an expense never changes stock, capital prices, weighted average costs, retail prices
  or the recorded parts profit (R6), and expenses are not sales.
- **Business expenses and withdrawals are kept apart:** the kind belongs to the category and is fixed when the category is
  made (renaming never changes it), so an expense's kind follows its category. Every total in the Expenses pages and in R8 is
  given per kind; "cash outflow" is the two together and is always labelled so. The monthly budget (Settings › Expense
  budget, `expense_monthly_budget`, 0 = none) counts business operating expenses only.
- **Not a cash balance:** the system keeps no cash balance and does not make one up. The pages say that the figures are
  recorded expenses, not the cash on hand; nothing is subtracted from sales or from any cash figure.
- **Never deleted:** an expense cannot be deleted. A wrong one is voided (`is_void = 1`) with the reason, the time and who
  did it (`ck_expenses_voided`: all three are set exactly when it is voided); it stays in the history and is left out of
  every total. A voided expense cannot be edited. Categories with expenses cannot be deleted (`ON DELETE RESTRICT`).
- **Checks in the database as well as in the forms:** amount above 0 (`ck_expenses_amount`), date from 2000
  (`ck_expenses_date`), non-blank title (`ck_expenses_title`), receipt names of the system's own form only
  (`ck_expenses_receipt`). The forms also refuse future dates, more than 2 decimals and amounts above ₱9,999,999,999.99.
- **Rights:** `AppRights::TABLE_RIGHTS` gives `rencille_app` `SELECT, INSERT, UPDATE, DELETE` on the three tables (the
  same list as `docs/design-tests/app-rights.php`), and the rights check tests writes to each. No trigger is added.
- **Receipts:** optional, one per expense; the same checks as item pictures (type by content, 5 MB, 6000 px, GD re-save
  that drops camera data), kept larger (2400 px) so print stays readable, stored under a random name in `storage/receipts`
  (`Require all denied`) and sent only by `expenses/receipt.php` to the logged-in owner. A receipt replaced or removed by an
  edit is deleted (the change history says so); a voided expense keeps its receipt.
- **Backups:** the expense tables are in every backup. The receipt pictures are not (only their file names):
  `docs/INSTALLATION.md` says to copy `storage\receipts` with `storage\item-images` when moving to another computer.
- **Restoring a backup made before this update:** the restore loads the backup's own tables and then applies 0003. The
  migration therefore starts with `DROP TABLE IF EXISTS` for the three expense tables (children first): after such a restore
  they are new and empty, as they were when that backup was made. The safety backup made before every restore keeps the
  expenses of the moment before. On a database being updated the tables do not exist yet, so these lines do nothing.

## 14. Update 0004: staff accounts and permissions (2026-12-15)

`database/migrations/0004_staff_accounts.sql`, applied by `tools/setup.bat` (a backup is made first when items exist).
`database/schema.sql` is version 0004: version 0003 plus these changes, with the identical table text, so a fresh install and
an updated database have the same definition (backups compare it).

| Change | Meaning |
|---|---|
| `users.singleton` becomes `NULL DEFAULT 1` | still unique: the administrator has 1, every staff account `NULL`, so there is never more than one administrator |
| `users.role ENUM('admin','staff') NOT NULL DEFAULT 'admin'` after `singleton` | the existing account becomes the administrator; nothing else about it changes (same username, password and name) |
| `users.is_active TINYINT(1) NOT NULL DEFAULT 1` after `role` | a staff account can be switched off; the administrator never (`ck_users_admin_active`) |
| `ck_users_role` | `role = 'admin'` exactly when `singleton = 1`: no second administrator can be stored, whatever a request sends |
| new table `user_permissions` | one row per permission given to a staff account: `user_id`, `permission` (a code such as `stock_out.perform`, `ck_user_permissions_name`), `granted_by`, `granted_at` |
| new table `user_activity` | what happened to and in each account: `login`, `created`, `details`, `permissions`, `password_reset`, `password_changed`, `activated`, `deactivated`, `denied` (a refused request), with who did it, the details, the IP address and the time |

- **Nothing existing changes:** the existing account keeps its id, username, password hash and name and becomes the
  administrator (`role` defaults to `admin`). No item, stock, price, expense or history row is touched. No staff account and
  no permission is created by the update.
- **The administrator has no permission rows:** the administrator may always do everything (`Auth::can`); permissions
  apply to staff accounts only. A new staff account has no permission at all until the administrator ticks some.
- **The permission list** is in `app/Core/Permissions.php` (45 permissions in 9 groups, each with its name and the text the
  Permissions page shows). Codes that are not in it are never saved and are removed when an account's permissions are saved.
- **Checked on the server, every request:** every page and action calls `Auth::requirePermission`, `Auth::requireAny` or
  `Auth::requireAdmin` before it reads or changes anything; a refused request gets status 403 (the Access denied page, or
  JSON for the item and model lookups), changes nothing and is recorded as `denied` in `user_activity`. Money that a
  permission does not allow (capital, retail prices, profit) is not put into the page or the JSON at all.
- **Always the administrator's alone:** giving or taking away permissions, the administrator account itself, downloading,
  uploading and deleting backups, saving settings, changing categories and changing capital prices.
- **Passwords:** stored only as `password_hash` hashes. A changed or reset password ends every open login of that account
  (the session keeps a fingerprint of the hash). Nobody can see an old password.
- **Login lock:** failed logins are counted per IP address; a later success clears only the failures of the same username,
  so a staff member's own logins never clear failed guesses at another account.
- **Rights:** `AppRights::TABLE_RIGHTS` gives `rencille_app` `SELECT, INSERT, UPDATE, DELETE` on the two new tables (the same
  list as `docs/design-tests/app-rights.php`), and the rights check tests writes to each.
- **Restoring a backup:** a backup made before this update is brought up to 0004 (`DROP TABLE IF EXISTS` for the two new
  tables at the top, as in 0003). When the administrator restores, the accounts and permissions of the backup apply. When a
  staff member with Restore Database restores (only backups made on this computer, never an uploaded file), the accounts,
  passwords, permissions and account activity of the moment before are put back after the restore
  (`BackupService::keepAccounts`), and an account that only the backup has is switched off; if the backup's administrator
  is not the same account as now, the restore fails and the data from before is put back.
