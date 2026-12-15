-- RENCILLE IMS — update 0004: staff accounts and permissions (docs/DATABASE.md Section 14).
--
-- The existing administrator account stays exactly as it is (same id, username, full name, password and theme): it becomes
-- the account with role 'admin'. Staff accounts can now be added next to it. No inventory, stock, price, costing or
-- expense record changes.
--
-- users             two new columns:
--                     role       'admin' (the one administrator) or 'staff';
--                     is_active  1, or 0 for a staff account the administrator switched off (it cannot log in).
--                   singleton keeps allowing only ONE administrator: it is 1 for the administrator and empty (NULL) for
--                   every staff account; the unique key still refuses a second 1. New checks keep role and singleton in
--                   step and keep the administrator always active. The existing row gets role 'admin' (the default).
-- user_permissions  what each staff account may do: one row per permission given (e.g. 'stock_out.perform'). A staff
--                   account without rows may do nothing. The administrator needs no rows: it may always do everything.
-- user_activity     account events: logins, accounts created or changed, permissions changed, passwords changed or reset,
--                   accounts switched off or on, and pages refused for lack of a permission.
--
-- Applied by tools\setup.bat (after a backup, when the database holds items) and when a backup of an older version is
-- restored. The two DROP TABLE IF EXISTS lines matter only in that second case: a backup made before this update has no
-- staff accounts, so after it is loaded the two tables are made new and empty, as they were at that time (the safety
-- backup made before every restore keeps the accounts of the moment before). On a database being updated these tables do
-- not exist yet, so the lines do nothing there.
-- database/schema.sql builds the same tables: the two columns follow singleton and the three new checks follow
-- ck_users_full_name, in this order, so both give the same CREATE TABLE.

DROP TABLE IF EXISTS user_activity;
DROP TABLE IF EXISTS user_permissions;

ALTER TABLE users
  MODIFY COLUMN singleton TINYINT UNSIGNED NULL DEFAULT 1,
  ADD COLUMN role      ENUM('admin','staff') NOT NULL DEFAULT 'admin' AFTER singleton,
  ADD COLUMN is_active TINYINT(1)            NOT NULL DEFAULT 1 AFTER role,
  ADD CONSTRAINT ck_users_role         CHECK ((role = 'admin' AND singleton = 1) OR (role = 'staff' AND singleton IS NULL)),
  ADD CONSTRAINT ck_users_active       CHECK (is_active IN (0, 1)),
  ADD CONSTRAINT ck_users_admin_active CHECK (role = 'staff' OR is_active = 1);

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

INSERT INTO schema_migrations (version) VALUES ('0004');
