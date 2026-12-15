-- RENCILLE IMS — schema (version 0004: 0001 + migrations/0002_item_images.sql + migrations/0003_expenses.sql
--                        + migrations/0004_staff_accounts.sql)

SET NAMES utf8mb4;
SET time_zone = '+08:00';

CREATE TABLE schema_migrations (
  version     VARCHAR(20) NOT NULL,
  applied_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
  id                  INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  singleton           TINYINT UNSIGNED NULL DEFAULT 1,
  role                ENUM('admin','staff') NOT NULL DEFAULT 'admin',
  is_active           TINYINT(1)       NOT NULL DEFAULT 1,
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
  CONSTRAINT ck_users_full_name CHECK (CHAR_LENGTH(TRIM(full_name)) > 0),
  CONSTRAINT ck_users_role         CHECK ((role = 'admin' AND singleton = 1) OR (role = 'staff' AND singleton IS NULL)),
  CONSTRAINT ck_users_active       CHECK (is_active IN (0, 1)),
  CONSTRAINT ck_users_admin_active CHECK (role = 'staff' OR is_active = 1)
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
  image_url           VARCHAR(1000) NULL,
  image_file          VARCHAR(40)   CHARACTER SET ascii COLLATE ascii_bin NULL,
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
  CONSTRAINT ck_items_archived_empty CHECK (is_archived = 0 OR quantity = 0),
  -- Update 0002 (item images): at most one image per item, an address must be http(s), a file name is one this system made.
  CONSTRAINT ck_items_image_one  CHECK (image_url IS NULL OR image_file IS NULL),
  CONSTRAINT ck_items_image_url  CHECK (image_url IS NULL OR image_url REGEXP '^https?://'),
  CONSTRAINT ck_items_image_file CHECK (image_file IS NULL OR CAST(image_file AS BINARY) REGEXP '^[0-9a-f]{32}[.](jpg|png|webp)$')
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

-- Update 0003 (business expenses and cash outflow), docs/DATABASE.md Section 13. The starting categories are in seed.sql.
CREATE TABLE expense_categories (
  id         INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  name       VARCHAR(60)       NOT NULL,
  kind       ENUM('operating','withdrawal') NOT NULL,
  sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  is_active  TINYINT(1)        NOT NULL DEFAULT 1,
  created_at DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_expense_categories_name (name),
  CONSTRAINT ck_expense_categories_name   CHECK (CHAR_LENGTH(TRIM(name)) > 0),
  CONSTRAINT ck_expense_categories_active CHECK (is_active IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE expenses (
  id             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  title          VARCHAR(150)  NOT NULL,
  category_id    INT UNSIGNED  NOT NULL,
  amount         DECIMAL(12,2) NOT NULL,
  expense_date   DATE          NOT NULL,
  payment_method ENUM('cash','gcash','bank_transfer','other') NOT NULL,
  remarks        TEXT          NULL,
  receipt_file   VARCHAR(40)   CHARACTER SET ascii COLLATE ascii_bin NULL,
  form_token     CHAR(32)      CHARACTER SET ascii COLLATE ascii_bin NULL,
  is_void        TINYINT(1)    NOT NULL DEFAULT 0,
  void_reason    VARCHAR(255)  NULL,
  voided_at      DATETIME      NULL,
  voided_by      INT UNSIGNED  NULL,
  user_id        INT UNSIGNED  NOT NULL,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_expenses_token (form_token),
  KEY ix_expenses_date (expense_date),
  KEY ix_expenses_category_date (category_id, expense_date),
  KEY ix_expenses_user (user_id),
  KEY ix_expenses_voided_by (voided_by),
  CONSTRAINT fk_expenses_category FOREIGN KEY (category_id)
    REFERENCES expense_categories (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_expenses_user FOREIGN KEY (user_id)
    REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_expenses_voided_by FOREIGN KEY (voided_by)
    REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT ck_expenses_title   CHECK (CHAR_LENGTH(TRIM(title)) > 0),
  CONSTRAINT ck_expenses_amount  CHECK (amount > 0),
  CONSTRAINT ck_expenses_date    CHECK (expense_date >= '2000-01-01'),
  CONSTRAINT ck_expenses_receipt CHECK (receipt_file IS NULL OR CAST(receipt_file AS BINARY) REGEXP '^[0-9a-f]{32}[.](jpg|png|webp)$'),
  CONSTRAINT ck_expenses_void    CHECK (is_void IN (0, 1)),
  CONSTRAINT ck_expenses_voided  CHECK (
       (is_void = 0 AND void_reason IS NULL AND voided_at IS NULL AND voided_by IS NULL)
    OR (is_void = 1 AND CHAR_LENGTH(TRIM(void_reason)) > 0 AND voided_at IS NOT NULL AND voided_by IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE expense_history (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  expense_id  INT UNSIGNED    NOT NULL,
  change_type ENUM('created','edited','voided') NOT NULL,
  details     TEXT            NULL,
  user_id     INT UNSIGNED    NOT NULL,
  changed_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_expense_history_expense (expense_id, id),
  KEY ix_expense_history_user (user_id),
  CONSTRAINT fk_expense_history_expense FOREIGN KEY (expense_id)
    REFERENCES expenses (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_expense_history_user FOREIGN KEY (user_id)
    REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- update 0004: staff accounts (docs/DATABASE.md Section 14)
CREATE TABLE user_permissions (
  user_id    INT UNSIGNED NOT NULL,
  permission VARCHAR(40)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  granted_by INT UNSIGNED NOT NULL,
  granted_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, permission),
  KEY ix_user_permissions_granted_by (granted_by),
  CONSTRAINT fk_user_permissions_user FOREIGN KEY (user_id)
    REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_user_permissions_granted_by FOREIGN KEY (granted_by)
    REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT ck_user_permissions_name CHECK (CAST(permission AS BINARY) REGEXP '^[a-z_]+[.][a-z_]+$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_activity (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED    NOT NULL,
  actor_id   INT UNSIGNED    NULL,
  action     ENUM('login','created','details','permissions','password_reset','password_changed','activated','deactivated','denied') NOT NULL,
  details    TEXT            NULL,
  ip_address VARCHAR(45)     NULL,
  created_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_user_activity_user (user_id, id),
  KEY ix_user_activity_actor (actor_id),
  CONSTRAINT fk_user_activity_user FOREIGN KEY (user_id)
    REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_user_activity_actor FOREIGN KEY (actor_id)
    REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT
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

INSERT INTO schema_migrations (version) VALUES ('0001'), ('0002'), ('0003'), ('0004');
