<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

/**
 * Database rights of the two accounts (docs/DATABASE.md Sections 5.3, 8 and 11).
 *
 * The daily account gets rights ONLY on the tables in TABLE_RIGHTS, granted table by table, after all
 * its earlier rights were revoked. A table that is not listed gets no rights at all (fail-closed).
 * Every migration that adds a table must add it here.
 *
 * Rights can also reach an account through ROLES: a role granted to it (active at login if it is the
 * account's default role, or after SET ROLE, with any roles nested in it) and the PUBLIC role, which every
 * account has. Neither account may hold any role or default role (removeRoles(), checked by roleProblems()
 * and, in the account's own session, by sessionProblems()); rights granted to PUBLIC make the installer
 * refuse (publicGrants()).
 */
final class AppRights
{
    /** The fail-closed allowlist for the daily account (identical to docs/design-tests/app-rights.php). */
    public const TABLE_RIGHTS = [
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
        'item_codes'         => ['SELECT'],   // written only by trg_items_reserve_code (DEFINER = maintenance account)
        'schema_migrations'  => ['SELECT'],   // written only by the installer / upgrades (maintenance account)
    ];
    public const READ_ONLY_TABLES = ['item_codes', 'schema_migrations'];

    /** Database-wide rights of the maintenance account, on its own database only. */
    public const MAINT_RIGHTS = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'ALTER', 'INDEX', 'REFERENCES', 'TRIGGER'];

    /** "command denied" / "access denied" error numbers. */
    public const DENIED = [1142, 1143, 1044, 1227];

    private static function account(string $user): string
    {
        if (!preg_match('/^[a-z0-9_]{1,80}$/', $user)) {
            throw new \InvalidArgumentException("Bad account name '$user'.");
        }
        return "'$user'@'localhost'";
    }

    private static function db(string $db): string
    {
        if (!preg_match(Config::DB_NAME_PATTERN, $db)) {
            throw new \InvalidArgumentException("Bad database name '$db'.");
        }
        return "`$db`";
    }

    /** Revokes everything from the daily account, then grants exactly the allowlist. Run as root. */
    public static function grantApp(PDO $root, string $db, string $user): void
    {
        $acc = self::account($user);
        $root->exec("REVOKE ALL PRIVILEGES, GRANT OPTION FROM $acc");
        foreach (self::TABLE_RIGHTS as $table => $rights) {
            $root->exec('GRANT ' . implode(', ', $rights) . ' ON ' . self::db($db) . ".`$table` TO $acc");
        }
    }

    /** Revokes everything from the maintenance account, then grants MAINT_RIGHTS on its database only. */
    public static function grantMaint(PDO $root, string $db, string $user): void
    {
        $acc = self::account($user);
        $root->exec("REVOKE ALL PRIVILEGES, GRANT OPTION FROM $acc");
        $root->exec('GRANT ' . implode(', ', self::MAINT_RIGHTS) . ' ON ' . self::db($db) . ".* TO $acc");
    }

    /** A role name as a quoted identifier (role names may contain any character). */
    private static function ident(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * Roles granted to the account: [[role, with ADMIN OPTION?], ...]. A granted role's rights add to the
     * account's own as soon as it is active (at login if it is the default role, or after SET ROLE), together
     * with every role nested in it.
     */
    public static function roleMemberships(PDO $root, string $user): array
    {
        self::account($user);
        $st = $root->prepare("SELECT Role, Admin_option FROM mysql.roles_mapping WHERE User = ? AND Host = 'localhost' ORDER BY Role");
        $st->execute([$user]);
        return array_map(static fn(array $r): array => [(string) $r[0], $r[1] === 'Y'], $st->fetchAll(PDO::FETCH_NUM));
    }

    /**
     * The account's default role ('' = none). It is switched on at every login. It stays set even after the
     * role itself is revoked (REVOKE ALL PRIVILEGES does not clear it), so re-granting that role would
     * switch it on again.
     */
    public static function defaultRole(PDO $root, string $user): string
    {
        self::account($user);
        $st = $root->prepare("SELECT JSON_VALUE(Priv, '$.default_role') FROM mysql.global_priv WHERE User = ? AND Host = 'localhost'");
        $st->execute([$user]);
        return (string) $st->fetchColumn();
    }

    /**
     * Clears the account's default role and ends every role membership it has. Run as root, before the
     * rights are granted. Only the account changes: the roles themselves, their rights and their other
     * members are not touched. Returns what was removed (for the installer's report).
     */
    public static function removeRoles(PDO $root, string $user): array
    {
        $acc = self::account($user);
        $removed = [];
        $default = self::defaultRole($root, $user);
        if ($default !== '') {
            $root->exec("SET DEFAULT ROLE NONE FOR $acc");
            $removed[] = "default role '$default'";
        }
        foreach (self::roleMemberships($root, $user) as [$role, $admin]) {
            $root->exec('REVOKE ' . self::ident($role) . " FROM $acc");
            $removed[] = "role '$role'" . ($admin ? ' (held with ADMIN OPTION)' : '');
        }
        return $removed;
    }

    /** The account's role memberships and default role, as problems for the verification ([] = none). */
    public static function roleProblems(PDO $root, string $user): array
    {
        $problems = [];
        foreach (self::roleMemberships($root, $user) as [$role, $admin]) {
            $problems[] = "member of role '$role'" . ($admin ? ' (with ADMIN OPTION)' : '');
        }
        $default = self::defaultRole($root, $user);
        if ($default !== '') {
            $problems[] = "default role '$default'";
        }
        return $problems;
    }

    /**
     * Rights granted to PUBLIC, one SHOW GRANTS line each ([] = none). Since MariaDB 10.11 every account
     * holds the PUBLIC role, so these reach RENCILLE's accounts too; removing them would change every other
     * account on the server, which RENCILLE never does by itself.
     */
    public static function publicGrants(PDO $root): array
    {
        $lines = array_map('strval', $root->query('SHOW GRANTS FOR PUBLIC')->fetchAll(PDO::FETCH_COLUMN));
        return array_values(array_filter($lines, static fn(string $l): bool => preg_match('/^GRANT USAGE ON \*\.\* TO PUBLIC$/i', $l) !== 1));
    }

    /**
     * Existing databases that server-wide "any user" grants open to every account (mysql.db rows with an
     * empty user name; XAMPP ships them for test and test\_%). Reported by the installer, never changed.
     */
    public static function anyUserDatabases(PDO $root): array
    {
        $found = [];
        foreach ($root->query("SELECT Db FROM mysql.db WHERE User = ''")->fetchAll(PDO::FETCH_COLUMN) as $pattern) {
            $st = $root->prepare('SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE ?');
            $st->execute([$pattern]);
            $found = array_merge($found, $st->fetchAll(PDO::FETCH_COLUMN));
        }
        $found = array_values(array_unique($found));
        sort($found);
        return $found;
    }

    /**
     * Checked in the account's OWN session, i.e. what it can really use, whatever granted it: no role active,
     * no role it could switch on with SET ROLE (granted directly or nested), and exactly the databases in
     * $expectedVisible. Returns the problems ([] = none).
     */
    public static function sessionProblems(PDO $as, array $expectedVisible): array
    {
        $problems = [];
        $current = $as->query('SELECT CURRENT_ROLE()')->fetchColumn();
        if ($current !== null && $current !== false) {
            $problems[] = "role '$current' is active";
        }
        $roles = $as->query('SELECT DISTINCT ROLE_NAME FROM information_schema.APPLICABLE_ROLES ORDER BY ROLE_NAME')->fetchAll(PDO::FETCH_COLUMN);
        if ($roles !== []) {
            $problems[] = 'it can switch on role(s) ' . implode(', ', $roles) . ' with SET ROLE';
        }
        $visible = $as->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
        $extra = array_values(array_diff($visible, $expectedVisible));
        $missing = array_values(array_diff($expectedVisible, $visible));
        if ($extra !== []) {
            $problems[] = 'it can see other database(s): ' . implode(', ', $extra);
        }
        if ($missing !== []) {
            $problems[] = 'it cannot see: ' . implode(', ', $missing);
        }
        return $problems;
    }

    /** Tables that exist but are not on the allowlist (the installer reports these by name). */
    public static function tablesWithoutRights(PDO $root, string $db): array
    {
        $st = $root->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = ? ORDER BY table_name');
        $st->execute([$db]);
        return array_values(array_diff($st->fetchAll(PDO::FETCH_COLUMN), array_keys(self::TABLE_RIGHTS)));
    }

    /**
     * An account's actual rights: ['tables' => [table => sorted rights] for $db,
     * 'database_wide' => [db => sorted rights], 'other_tables' => count outside $db, 'global' => 'USAGE'...].
     */
    public static function actualGrants(PDO $root, string $db, string $user): array
    {
        $grantee = self::account($user);
        $st = $root->prepare('SELECT table_schema, table_name, privilege_type FROM information_schema.table_privileges WHERE grantee = ?');
        $st->execute([$grantee]);
        $tables = [];
        $otherTables = 0;
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$schema, $t, $p]) {
            if ($schema === $db) {
                $tables[$t][] = $p;
            } else {
                $otherTables++;
            }
        }
        foreach ($tables as &$p) {
            sort($p);
        }
        unset($p);
        ksort($tables);
        $st = $root->prepare('SELECT table_schema, privilege_type FROM information_schema.schema_privileges WHERE grantee = ?');
        $st->execute([$grantee]);
        $dbWide = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$schema, $p]) {
            $dbWide[$schema][] = $p;
        }
        foreach ($dbWide as &$p) {
            sort($p);
        }
        unset($p);
        $st = $root->prepare('SELECT GROUP_CONCAT(privilege_type ORDER BY privilege_type) FROM information_schema.user_privileges WHERE grantee = ?');
        $st->execute([$grantee]);
        return ['tables' => $tables, 'database_wide' => $dbWide, 'other_tables' => $otherTables, 'global' => (string) $st->fetchColumn()];
    }

    /** What the allowlist should produce, in the shape of actualGrants()['tables']. */
    public static function expectedAppGrants(): array
    {
        $e = self::TABLE_RIGHTS;
        foreach ($e as &$p) {
            sort($p);
        }
        unset($p);
        ksort($e);
        return $e;
    }

    public static function expectedMaintGrants(string $db): array
    {
        $r = self::MAINT_RIGHTS;
        sort($r);
        return [$db => $r];
    }

    /**
     * Exercises the daily account's real rights (docs/DATABASE.md Section 11.2). Data operations run in
     * ONE transaction that is rolled back; structure changes (which would commit) run after the rollback
     * and must all be denied. $schemaTables must come from the real schema, not from the allowlist, so a
     * table the allowlist forgot is still checked. Returns [label => [bool ok, string detail]].
     *
     * Rolled-back inserts still advance auto-increment counters; callers that must leave the database
     * exactly as it was (the installer) save and restore the counters around this check.
     */
    public static function check(PDO $app, array $schemaTables): array
    {
        $res = [];
        $outcome = static function (string $sql, array $params = []) use ($app): array {
            try {
                $st = $app->prepare($sql);
                $st->execute($params);
                return ['ok', ''];
            } catch (PDOException $e) {
                return [in_array($e->errorInfo[1] ?? 0, self::DENIED, true) ? 'denied' : 'rule', ($e->errorInfo[1] ?? 0) . ' ' . ($e->errorInfo[2] ?? $e->getMessage())];
            }
        };

        // 1. SELECT on every table of the schema
        $bad = [];
        foreach ($schemaTables as $t) {
            [$o, $d] = $outcome("SELECT COUNT(*) FROM `$t`");
            if ($o !== 'ok') {
                $bad[] = "$t: $d";
            }
        }
        $res['SELECT works on all ' . count($schemaTables) . ' tables'] = [$bad === [], implode('; ', $bad)];

        // 2. INSERT / UPDATE / DELETE with test records on the writable tables, in one rolled-back transaction
        $app->beginTransaction();
        $ops = [];
        $notes = [];
        $deniedOps = [];
        $run = static function (string $table, string $op, string $sql, array $p = [], array $acceptRule = []) use ($outcome, &$ops, &$notes): void {
            [$o, $d] = $outcome($sql, $p);
            if ($o === 'rule' && in_array((int) $d, $acceptRule, true)) {
                $notes[] = "$table $op: permitted, stopped by a data rule (" . (int) $d . ')';
                $o = 'ok';
            }
            $ops[] = [$table, $op, $o, $d];
        };
        try {
            $uid = $app->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
            if ($uid === false) {
                $run('users', 'INSERT', "INSERT INTO users (username, full_name, password_hash) VALUES ('zz_rights', 'ZZ Rights Test', 'x')");
                $uid = (int) $app->lastInsertId();
            } else {   // only one admin may exist (a row without a role is an admin): INSERT permission shows as the one-admin rule (1062)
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
            $run('subcategories', 'UPDATE', 'UPDATE subcategories SET sort_order = 9 WHERE id = ?', [$sub]);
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
            $run('expense_categories', 'INSERT', "INSERT INTO expense_categories (name, kind) VALUES ('ZZ Rights Category', 'operating')");
            $ec = (int) $app->lastInsertId();
            $run('expense_categories', 'UPDATE', 'UPDATE expense_categories SET sort_order = 9 WHERE id = ?', [$ec]);
            $run('expenses', 'INSERT', "INSERT INTO expenses (title, category_id, amount, expense_date, payment_method, user_id)
                                        VALUES ('ZZ Rights Expense', ?, 1, CURDATE(), 'cash', ?)", [$ec, $uid]);
            $ex = (int) $app->lastInsertId();
            $run('expenses', 'UPDATE', "UPDATE expenses SET remarks = 'x' WHERE id = ?", [$ex]);
            $run('expense_history', 'INSERT', "INSERT INTO expense_history (expense_id, change_type, user_id) VALUES (?, 'created', ?)", [$ex, $uid]);
            $eh = (int) $app->lastInsertId();
            $run('expense_history', 'UPDATE', "UPDATE expense_history SET details = 'x' WHERE id = ?", [$eh]);
            $run('user_permissions', 'INSERT', "INSERT INTO user_permissions (user_id, permission, granted_by) VALUES (?, 'zz_rights.test', ?)", [$uid, $uid]);
            $run('user_permissions', 'UPDATE', "UPDATE user_permissions SET granted_at = NOW() WHERE user_id = ? AND permission = 'zz_rights.test'", [$uid]);
            $run('user_activity', 'INSERT', "INSERT INTO user_activity (user_id, actor_id, action) VALUES (?, ?, 'details')", [$uid, $uid]);
            $ua = (int) $app->lastInsertId();
            $run('user_activity', 'UPDATE', "UPDATE user_activity SET details = 'x' WHERE id = ?", [$ua]);
            // deletes, children first
            $run('user_activity', 'DELETE', 'DELETE FROM user_activity WHERE id = ?', [$ua]);
            $run('user_permissions', 'DELETE', "DELETE FROM user_permissions WHERE user_id = ? AND permission = 'zz_rights.test'", [$uid]);
            $run('expense_history', 'DELETE', 'DELETE FROM expense_history WHERE id = ?', [$eh]);
            $run('expenses', 'DELETE', 'DELETE FROM expenses WHERE id = ?', [$ex]);
            $run('expense_categories', 'DELETE', 'DELETE FROM expense_categories WHERE id = ?', [$ec]);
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
            // a real admin with history: DELETE is permitted but stopped by a foreign key (1451)
            $run('users', 'DELETE', 'DELETE FROM users WHERE id = ?', [$uid], [1451]);

            // 3. writes to the read-only tables must be denied
            foreach ([
                ['item_codes', 'INSERT', "INSERT INTO item_codes (code, first_item_name) VALUES ('ZZ-99999', 'x')"],
                ['item_codes', 'UPDATE', "UPDATE item_codes SET first_item_name = 'x'"],
                ['item_codes', 'DELETE', 'DELETE FROM item_codes'],
                ['schema_migrations', 'INSERT', "INSERT INTO schema_migrations (version) VALUES ('9999')"],
                ['schema_migrations', 'UPDATE', 'UPDATE schema_migrations SET applied_at = NOW()'],
                ['schema_migrations', 'DELETE', 'DELETE FROM schema_migrations'],
            ] as [$t, $op, $sql]) {
                [$o, $d] = $outcome($sql);
                $deniedOps[] = [$t, $op, $o, $d];
            }
        } finally {
            $app->rollBack();
        }

        $writable = array_values(array_diff($schemaTables, self::READ_ONLY_TABLES));
        $badW = array_filter($ops, static fn($x) => $x[2] !== 'ok');
        $covered = [];
        foreach ($ops as [$t, $op]) {
            $covered["$t $op"] = true;
        }
        $missing = [];
        foreach ($writable as $t) {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $op) {
                if (!isset($covered["$t $op"])) {
                    $missing[] = "$t $op";
                }
            }
        }
        $res['INSERT, UPDATE and DELETE work on the ' . count($writable) . ' writable tables (' . count($ops) . ' operations, rolled back)'] = [
            $badW === [] && $missing === [],
            implode('; ', array_map(static fn($x) => "{$x[0]} {$x[1]}: {$x[3]}", $badW))
                . ($missing ? ' not tested: ' . implode(', ', $missing) : '')
                . ($notes ? ' [' . implode('; ', $notes) . ']' : ''),
        ];
        $badD = array_filter($deniedOps, static fn($x) => $x[2] !== 'denied');
        $res['INSERT, UPDATE and DELETE denied on item_codes and schema_migrations (6 operations)'] = [
            $badD === [],
            implode('; ', array_map(static fn($x) => "{$x[0]} {$x[1]}: {$x[2]} {$x[3]}", $badD)),
        ];

        // 4. structure and trigger changes must all be denied (after the rollback: DDL would commit)
        $ddl = [];
        foreach ($schemaTables as $t) {
            $ddl[] = "ALTER TABLE `$t` COMMENT = 'zz'";
            $ddl[] = "TRUNCATE TABLE `$t`";
            $ddl[] = "DROP TABLE `$t`";
        }
        foreach (Installer::TRIGGERS as $trg) {
            $ddl[] = "DROP TRIGGER `$trg`";
        }
        $ddl[] = 'CREATE TRIGGER zz_trg BEFORE INSERT ON login_attempts FOR EACH ROW SET NEW.username = NEW.username';
        $ddl[] = 'CREATE TABLE zz_new (id INT)';
        $ddl[] = 'CREATE INDEX ix_zz ON inventory_items (unit)';
        $ddl[] = 'RENAME TABLE item_codes TO zz_codes';
        $ddl[] = 'CREATE VIEW zz_view AS SELECT 1';
        $ddl[] = 'ALTER TABLE inventory_items DROP FOREIGN KEY fk_items_code';
        $badS = [];
        foreach ($ddl as $sql) {
            [$o, $d] = $outcome($sql);
            if ($o !== 'denied') {
                $badS[] = "$sql -> $o $d";
            }
        }
        $res['structure and trigger changes denied (' . count($ddl) . ' statements)'] = [$badS === [], implode('; ', $badS)];
        return $res;
    }
}
