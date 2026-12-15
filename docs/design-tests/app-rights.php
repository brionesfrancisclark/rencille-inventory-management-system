<?php
// Planned rights logic for tools/install-db.php (DATABASE.md Section 8), shared by both test suites
// so the tests exercise exactly what the installer will do.
declare(strict_types=1);

/**
 * Fail-closed allowlist: rencille_app gets rights ONLY on the tables listed here, table by table.
 * A table that is not listed (for example one added by a future migration that forgot this list)
 * gets no rights at all, so the app fails loudly instead of having more access than intended.
 */
const APP_TABLE_RIGHTS = [
    'users'              => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
    'login_attempts'     => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
    'system_settings'    => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
    'categories'         => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
    'subcategories'      => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
    'inventory_items'    => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
    'phone_brands'       => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
    'phone_models'       => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
    'item_compatibility' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
    'stock_movements'    => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
    'price_history'      => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
    'expense_categories' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],   // update 0003: business expenses
    'expenses'           => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
    'expense_history'    => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
    'user_permissions'   => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],   // update 0004: staff accounts
    'user_activity'      => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
    'item_codes'         => ['SELECT'],   // registry: written only by trg_items_reserve_code (DEFINER rencille_maint)
    'schema_migrations'  => ['SELECT'],   // written only by the installer / upgrades (rencille_maint)
];
const READ_ONLY_TABLES = ['item_codes', 'schema_migrations'];
const DENIED = [1142, 1143, 1044, 1227];   // "command denied" / "access denied" error numbers

/** Revokes everything, then grants exactly the allowlist. Run as root. */
function grant_app_rights(PDO $root, string $db, string $appUser): void {
    $root->exec("REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$appUser'@'localhost'");
    foreach (APP_TABLE_RIGHTS as $table => $rights) {
        $root->exec('GRANT ' . implode(', ', $rights) . " ON `$db`.`$table` TO '$appUser'@'localhost'");
    }
}

/** Tables that exist but are not on the allowlist (the installer reports these). */
function tables_without_app_rights(PDO $root, string $db): array {
    $tables = $root->query("SELECT table_name FROM information_schema.tables WHERE table_schema = '$db' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_diff($tables, array_keys(APP_TABLE_RIGHTS)));
}

/** The app account's actual grants as [table => sorted rights], plus any database-wide rights. */
function actual_app_grants(PDO $root, string $db, string $appUser): array {
    $grantee = "'$appUser'@'localhost'";
    $rows = $root->query("SELECT table_name, privilege_type FROM information_schema.table_privileges
                          WHERE grantee = " . $root->quote($grantee) . " AND table_schema = '$db'")->fetchAll(PDO::FETCH_NUM);
    $byTable = [];
    foreach ($rows as [$t, $p]) $byTable[$t][] = $p;
    foreach ($byTable as &$p) sort($p);
    ksort($byTable);
    $dbWide = (int) $root->query("SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee = " . $root->quote($grantee))->fetchColumn();
    $global = $root->query("SELECT GROUP_CONCAT(privilege_type) FROM information_schema.user_privileges WHERE grantee = " . $root->quote($grantee))->fetchColumn();
    return ['tables' => $byTable, 'database_wide' => $dbWide, 'global' => (string) $global];
}

/** What the allowlist should produce, in the same shape as actual_app_grants()['tables']. */
function expected_app_grants(): array {
    $e = APP_TABLE_RIGHTS;
    foreach ($e as &$p) sort($p);
    ksort($e);
    return $e;
}

/**
 * Exercises rencille_app's real rights. Data operations run inside ONE transaction that is rolled back,
 * so nothing is left behind (not even the code the trigger reserves for the test item). Structure
 * changes, which would commit implicitly, run after the rollback and must all be denied.
 * $schemaTables must come from the real schema (not from the allowlist), so a table the allowlist
 * forgot is still checked. Returns [label => [bool ok, string detail]].
 */
function app_rights_check(PDO $app, array $schemaTables): array {
    $res = [];
    $outcome = function (string $sql, array $params = []) use ($app): array {
        try { $st = $app->prepare($sql); $st->execute($params); return ['ok', ''];
        } catch (PDOException $e) { return [in_array($e->errorInfo[1], DENIED, true) ? 'denied' : 'rule', $e->errorInfo[1] . ' ' . $e->errorInfo[2]]; }
    };

    // 1. SELECT on all 13 tables
    $bad = [];
    foreach ($schemaTables as $t) { [$o, $d] = $outcome("SELECT COUNT(*) FROM `$t`"); if ($o !== 'ok') $bad[] = "$t: $d"; }
    $res['SELECT works on all ' . count($schemaTables) . ' tables'] = [$bad === [], implode('; ', $bad)];

    // 2. INSERT / UPDATE / DELETE on the 11 writable tables, with test records, rolled back
    $app->beginTransaction();
    $ops = []; $notes = [];
    $run = function (string $table, string $op, string $sql, array $p = [], array $acceptRule = []) use ($outcome, &$ops, &$notes) {
        [$o, $d] = $outcome($sql, $p);
        $code = (int) $d;
        if ($o === 'rule' && in_array($code, $acceptRule, true)) { $notes[] = "$table $op: permitted, stopped by a data rule ($code)"; $o = 'ok'; }
        $ops[] = [$table, $op, $o, $d];
    };
    $uid = $app->query('SELECT id FROM users LIMIT 1')->fetchColumn();
    if ($uid === false) {
        $run('users', 'INSERT', "INSERT INTO users (username, full_name, password_hash) VALUES ('zz_rights', 'ZZ Rights Test', 'x')");
        $uid = (int) $app->lastInsertId();
    } else {   // only one admin may exist: INSERT permission shows as the one-admin rule (1062), not "denied"
        $run('users', 'INSERT', "INSERT INTO users (username, full_name, password_hash) VALUES ('zz_rights', 'ZZ Rights Test', 'x')", [], [1062]);
        $uid = (int) $uid;
    }
    $run('users', 'UPDATE', 'UPDATE users SET last_login_at = NOW() WHERE id = ?', [$uid]);
    $run('login_attempts', 'INSERT', "INSERT INTO login_attempts (username, ip_address, succeeded) VALUES ('zz_rights', '127.0.0.1', 0)");
    $la = (int) $app->lastInsertId();
    $run('login_attempts', 'UPDATE', 'UPDATE login_attempts SET succeeded = 1 WHERE id = ?', [$la]);
    $run('system_settings', 'INSERT', "INSERT INTO system_settings (setting_key, setting_value) VALUES ('zz_rights_test', 'a')");
    $run('system_settings', 'UPDATE', "UPDATE system_settings SET setting_value = 'b' WHERE setting_key = 'zz_rights_test'");
    $run('categories', 'INSERT', "INSERT INTO categories (name, code, detail_type) VALUES ('ZZ Rights Test', 'ZZRT', 'phone_compatibility')");
    $cat = (int) $app->lastInsertId();
    $run('categories', 'UPDATE', "UPDATE categories SET description = 'x' WHERE id = ?", [$cat]);
    $run('subcategories', 'INSERT', "INSERT INTO subcategories (category_id, name) VALUES (?, 'ZZ Rights Sub')", [$cat]);
    $sub = (int) $app->lastInsertId();
    $run('subcategories', 'UPDATE', "UPDATE subcategories SET sort_order = 9 WHERE id = ?", [$sub]);
    $run('inventory_items', 'INSERT', "INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, capital_price, retail_price)
                                       VALUES ('ZZRT-00001', 'ZZ Rights Item', 'zzrightsitem', ?, ?, 1, 2)", [hash('sha256', 'zz-rights'), $sub]);
    $item = (int) $app->lastInsertId();
    $run('inventory_items', 'UPDATE', "UPDATE inventory_items SET description = 'x' WHERE id = ?", [$item]);
    $run('phone_brands', 'INSERT', "INSERT INTO phone_brands (name) VALUES ('ZZ Rights Brand')");
    $brand = (int) $app->lastInsertId();
    $run('phone_brands', 'UPDATE', "UPDATE phone_brands SET name = 'ZZ Rights Brand 2' WHERE id = ?", [$brand]);
    $run('phone_models', 'INSERT', "INSERT INTO phone_models (brand_id, name) VALUES (?, 'ZZ Model')", [$brand]);
    $model = (int) $app->lastInsertId();
    $run('phone_models', 'UPDATE', "UPDATE phone_models SET other_names = 'ZZ1' WHERE id = ?", [$model]);
    $run('item_compatibility', 'INSERT', 'INSERT INTO item_compatibility (item_id, phone_model_id) VALUES (?, ?)', [$item, $model]);
    $run('item_compatibility', 'UPDATE', "UPDATE item_compatibility SET notes = 'x' WHERE item_id = ? AND phone_model_id = ?", [$item, $model]);
    $run('stock_movements', 'INSERT', "INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, movement_date, user_id)
                                       VALUES (?, 'opening', 'initial_stock', 1, 0, 1, 1, CURDATE(), ?)", [$item, $uid]);
    $mv = (int) $app->lastInsertId();
    $run('stock_movements', 'UPDATE', "UPDATE stock_movements SET notes = 'x' WHERE id = ?", [$mv]);
    $run('price_history', 'INSERT', "INSERT INTO price_history (item_id, new_capital_price, new_retail_price, source, user_id) VALUES (?, 1, 2, 'initial', ?)", [$item, $uid]);
    $ph = (int) $app->lastInsertId();
    $run('price_history', 'UPDATE', "UPDATE price_history SET notes = 'x' WHERE id = ?", [$ph]);
    // deletes, children first
    $run('price_history', 'DELETE', 'DELETE FROM price_history WHERE id = ?', [$ph]);
    $run('stock_movements', 'DELETE', 'DELETE FROM stock_movements WHERE id = ?', [$mv]);
    $run('item_compatibility', 'DELETE', 'DELETE FROM item_compatibility WHERE item_id = ? AND phone_model_id = ?', [$item, $model]);
    $run('phone_models', 'DELETE', 'DELETE FROM phone_models WHERE id = ?', [$model]);
    $run('phone_brands', 'DELETE', 'DELETE FROM phone_brands WHERE id = ?', [$brand]);
    $run('inventory_items', 'DELETE', 'DELETE FROM inventory_items WHERE id = ?', [$item]);
    $run('subcategories', 'DELETE', 'DELETE FROM subcategories WHERE id = ?', [$sub]);
    $run('categories', 'DELETE', 'DELETE FROM categories WHERE id = ?', [$cat]);
    $run('system_settings', 'DELETE', "DELETE FROM system_settings WHERE setting_key = 'zz_rights_test'");
    $run('login_attempts', 'DELETE', 'DELETE FROM login_attempts WHERE id = ?', [$la]);
    // the real admin row has history, so its DELETE is permitted but stopped by a foreign key (1451)
    $run('users', 'DELETE', 'DELETE FROM users WHERE id = ?', [$uid], [1451]);

    // 3. writes to the two read-only tables must be denied
    $deniedOps = [];
    foreach ([
        ['item_codes', 'INSERT', "INSERT INTO item_codes (code, first_item_name) VALUES ('ZZ-99999', 'x')"],
        ['item_codes', 'UPDATE', "UPDATE item_codes SET first_item_name = 'x'"],
        ['item_codes', 'DELETE', 'DELETE FROM item_codes'],
        ['schema_migrations', 'INSERT', "INSERT INTO schema_migrations (version) VALUES ('9999')"],
        ['schema_migrations', 'UPDATE', "UPDATE schema_migrations SET applied_at = NOW()"],
        ['schema_migrations', 'DELETE', 'DELETE FROM schema_migrations'],
    ] as [$t, $op, $sql]) { [$o, $d] = $outcome($sql); $deniedOps[] = [$t, $op, $o, $d]; }
    $app->rollBack();

    $writable = array_diff($schemaTables, READ_ONLY_TABLES);
    $badW = array_filter($ops, fn($x) => $x[2] !== 'ok');
    $covered = [];
    foreach ($ops as [$t, $op]) $covered["$t $op"] = true;
    $missing = [];
    foreach ($writable as $t) foreach (['INSERT', 'UPDATE', 'DELETE'] as $op) if (!isset($covered["$t $op"])) $missing[] = "$t $op";
    $res['INSERT, UPDATE and DELETE work on the ' . count($writable) . ' writable tables (' . count($ops) . ' operations, rolled back)'] =
        [$badW === [] && $missing === [], implode('; ', array_map(fn($x) => "{$x[0]} {$x[1]}: {$x[3]}", $badW)) . ($missing ? ' missing: ' . implode(', ', $missing) : '') . ($notes ? ' [' . implode('; ', $notes) . ']' : '')];
    $badD = array_filter($deniedOps, fn($x) => $x[2] !== 'denied');
    $res['INSERT, UPDATE and DELETE denied on item_codes and schema_migrations (6 operations)'] = [$badD === [], implode('; ', array_map(fn($x) => "{$x[0]} {$x[1]}: {$x[2]} {$x[3]}", $badD))];

    // 4. structure and trigger changes must all be denied (run after the rollback: DDL would commit)
    $ddl = [];
    foreach ($schemaTables as $t) {
        $ddl[] = "ALTER TABLE `$t` COMMENT = 'zz'";
        $ddl[] = "TRUNCATE TABLE `$t`";
        $ddl[] = "DROP TABLE `$t`";
    }
    foreach (['trg_items_reserve_code', 'trg_items_code_fixed', 'trg_item_codes_no_update', 'trg_item_codes_no_delete'] as $trg) $ddl[] = "DROP TRIGGER `$trg`";
    $ddl[] = 'CREATE TRIGGER zz_trg BEFORE INSERT ON login_attempts FOR EACH ROW SET NEW.username = NEW.username';
    $ddl[] = 'CREATE TABLE zz_new (id INT)';
    $ddl[] = 'CREATE INDEX ix_zz ON inventory_items (unit)';
    $ddl[] = 'RENAME TABLE item_codes TO zz_codes';
    $ddl[] = 'CREATE VIEW zz_view AS SELECT 1';
    $ddl[] = 'ALTER TABLE inventory_items DROP FOREIGN KEY fk_items_code';
    $badS = [];
    foreach ($ddl as $sql) { [$o, $d] = $outcome($sql); if ($o !== 'denied') $badS[] = "$sql -> $o $d"; }
    $res['structure and trigger changes denied (' . count($ddl) . ' statements)'] = [$badS === [], implode('; ', $badS)];
    return $res;
}
