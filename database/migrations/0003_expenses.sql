-- RENCILLE IMS — update 0003: business expenses and cash outflow (docs/DATABASE.md Section 13).
--
-- Adds three new tables. No existing table, row, stock movement, price or costing record changes:
--   expense_categories  the expense categories; kind 'operating' (business operating expense) or 'withdrawal'
--                       (owner's personal withdrawal, never counted as an operating expense). Ten default categories.
--   expenses            every amount taken out of the business: title, category, amount, date, payment method,
--                       remarks, optional receipt picture (storage/receipts). Never deleted: a wrong record is voided,
--                       with the reason, who and when, and stays visible.
--   expense_history     what happened to each expense: recorded, edited (what changed) and voided.
-- Expenses are separate from inventory: they do not change stock, capital prices, average costs or parts profit.
--
-- Applied by tools\setup.bat (after a backup, when the database holds items) and when a backup of an older version is
-- restored. The three DROP TABLE IF EXISTS lines matter only in that second case: a backup made before this update has no
-- expenses, so after it is loaded the expense tables are made new and empty, as they were at that time (the safety
-- backup made before every restore keeps the expenses of the moment before). On a database being updated these
-- tables do not exist yet, so the lines do nothing there.
-- database/schema.sql builds the same three tables (same text), and database/seed.sql adds the same ten categories.

DROP TABLE IF EXISTS expense_history;
DROP TABLE IF EXISTS expenses;
DROP TABLE IF EXISTS expense_categories;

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

INSERT INTO expense_categories (id, name, kind, sort_order) VALUES
  (1, 'Rent', 'operating', 1),
  (2, 'Electricity', 'operating', 2),
  (3, 'Internet / WiFi', 'operating', 3),
  (4, 'Water', 'operating', 4),
  (5, 'Salaries / Wages', 'operating', 5),
  (6, 'Transportation', 'operating', 6),
  (7, 'Office Supplies', 'operating', 7),
  (8, 'Maintenance / Repairs', 'operating', 8),
  (9, 'Other Business Expenses', 'operating', 9),
  (10, 'Owner''s Personal Withdrawal', 'withdrawal', 10);

INSERT INTO schema_migrations (version) VALUES ('0003');
