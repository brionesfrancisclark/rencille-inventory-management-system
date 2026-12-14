<?php
declare(strict_types=1);

/*
 * Phase 2, suite A: tools/install-db.php and tools/setup.bat (docs/DATABASE.md Sections 8 and 10).
 * Expects no rencille_test* database or account to exist when it starts (the runner cleans first).
 */

require __DIR__ . '/lib.php';

use App\Core\AppRights;
use App\Core\Config;
use App\Core\Database;
use App\Core\Installer;
use App\Core\SqlScript;

$P = APP_ROOT;
$DB = 'rencille_test';
putenv("RENCILLE_DB_NAME=$DB");   // in-process code (Config, Database) uses the test database too
$root = root_pdo();
// Claim every fixed name this suite creates (refused, deleting nothing, if any already exists).
foreach (['rencille_test', 'rencille_test_x', 'rencille_test_y', 'rencille_test_cfg'] as $d) {
    claim_install($d);
}
TestRun::claim($root, array_merge([['database', 'rencille_test_rx'], ['account', 'rencille_test_member@localhost']],
    array_map(static fn(string $r): array => ['role', $r], PLANNED_TEST_ROLES)));
$cred = Config::testCredentialsPath($P, $DB);
$schemaSql = (string) file_get_contents("$P/database/schema.sql");

T::check(!db_exists($root, $DB) && account_hosts($root, "{$DB}_app") === [] && !is_file($cred), 'start: no test database, accounts or credential file');
$realConfigBefore = is_file(Config::configPath($P)) ? hash_file('sha256', Config::configPath($P)) : null;
$realBefore = [db_exists($root, 'rencille'), account_hosts($root, 'rencille_app'), account_hosts($root, 'rencille_maint')];

// -------------------------------------------------------------------------------------------------
T::section('A1 server version rule (only MariaDB 10.11 is accepted)');
foreach (['10.11.16-MariaDB' => true, '10.11.9-MariaDB-log' => true, '5.5.5-10.11.16-MariaDB' => true,
          '10.11.0-MariaDB-1:10.11.0+maria~ubu2204' => true,
          '8.0.36' => false, '8.4.3' => false, '8.0.36-0ubuntu0.22.04.1' => false, '10.6.18-MariaDB' => false,
          '11.4.2-MariaDB' => false, '10.1.48-MariaDB' => false, '10.11.16' => false, '' => false] as $v => $accepted) {
    $problem = Installer::serverProblem($v);
    T::check(($problem === null) === $accepted, ($accepted ? 'accepted: ' : 'refused:  ') . ($v === '' ? '(empty)' : $v), (string) $problem);
}
T::check(str_contains((string) Installer::serverProblem('8.0.36'), 'MySQL, including MySQL 8, is not verified'), 'the refusal says MySQL 8 is not verified (no compatibility claim)');

// -------------------------------------------------------------------------------------------------
T::section('A2 an untested server is refused before anything is written');
foreach (['8.0.36', '10.6.18-MariaDB', '11.4.2-MariaDB'] as $fake) {
    $lines = [];
    $inst = new class($P, static function (string $l) use (&$lines): void { $lines[] = $l; }, static fn(): string => '', $fake) extends Installer {
        public function __construct(string $root, callable $out, callable $ask, private string $fake)
        {
            parent::__construct($root, $out, $ask);
        }

        protected function serverVersion(PDO $root): string
        {
            return $this->fake;
        }
    };
    $rc = $inst->run();
    $text = implode("\n", $lines);
    T::check($rc === 1 && str_contains($text, 'REFUSED') && str_contains($text, 'Nothing was changed'), "server '$fake': refused (exit $rc)", $text);
    T::check(!db_exists($root, $DB) && account_hosts($root, "{$DB}_app") === [] && account_hosts($root, "{$DB}_maint") === [] && !is_file($cred),
        "server '$fake': no database, no accounts, no credential file created");
}

// -------------------------------------------------------------------------------------------------
T::section('A3 fresh installation');
[$rc, $out] = run_installer($P, $DB);
$firstInstallOutput = $out;
T::check($rc === 0 && str_contains($out, "READY: database '$DB' is installed and verified."), "installer exit $rc, READY", $out);
echo preg_replace('/^/m', '        | ', trim($out)) . "\n";
$st = $root->prepare('SELECT default_character_set_name, default_collation_name FROM information_schema.schemata WHERE schema_name = ?');
$st->execute([$DB]);
T::check($st->fetch(PDO::FETCH_NUM) === ['utf8mb4', 'utf8mb4_unicode_ci'], 'database is utf8mb4 / utf8mb4_unicode_ci');
$tables = $root->query("SELECT table_name FROM information_schema.tables WHERE table_schema = '$DB' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
$expectedTables = Installer::SCHEMA_TABLES;
sort($expectedTables);
T::check($tables === $expectedTables, 'exactly the 13 designed tables', implode(',', $tables));
$n = static fn(string $sql): int => (int) $root->query($sql)->fetchColumn();
T::check($n("SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = '$DB' AND constraint_type = 'CHECK' AND constraint_name LIKE 'ck\\_%'") === 36, '36 CHECK constraints');
T::check($n("SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = '$DB'") === 11, '11 foreign keys');
$trg = $root->query("SELECT trigger_name, definer FROM information_schema.triggers WHERE trigger_schema = '$DB' ORDER BY trigger_name")->fetchAll(PDO::FETCH_KEY_PAIR);
ksort($trg);
$wantTrg = array_fill_keys(Installer::TRIGGERS, "{$DB}_maint@localhost");
ksort($wantTrg);
T::check($trg === $wantTrg, "4 triggers, DEFINER {$DB}_maint@localhost", json_encode($trg));
foreach (['categories' => 4, 'subcategories' => 37, 'system_settings' => 7, 'phone_brands' => 0, 'phone_models' => 0,
          'item_compatibility' => 0, 'item_codes' => 0, 'inventory_items' => 0, 'users' => 0, 'stock_movements' => 0, 'price_history' => 0] as $t => $c) {
    T::check($n("SELECT COUNT(*) FROM `$DB`.`$t`") === $c, "$t: $c rows (starting data, D9)");
}
T::check($root->query("SELECT GROUP_CONCAT(version) FROM `$DB`.schema_migrations")->fetchColumn() === '0001', 'version 0001 recorded');
$g = AppRights::actualGrants($root, $DB, "{$DB}_app");
T::check($g['tables'] === AppRights::expectedAppGrants(), 'daily account: rights are exactly the allowlist (11 tables S/I/U/D, item_codes + schema_migrations SELECT)', json_encode($g['tables']));
T::check($g['database_wide'] === [] && $g['other_tables'] === 0 && $g['global'] === 'USAGE', 'daily account: nothing database-wide, nothing elsewhere, no global rights', json_encode($g));
$m = AppRights::actualGrants($root, $DB, "{$DB}_maint");
T::check($m['database_wide'] === AppRights::expectedMaintGrants($DB) && $m['tables'] === [] && $m['other_tables'] === 0 && $m['global'] === 'USAGE',
    'maintenance account: exactly its 10 rights on the test database, nothing else', json_encode($m));
T::check(account_hosts($root, "{$DB}_app") === ['localhost'] && account_hosts($root, "{$DB}_maint") === ['localhost'], "both accounts exist for 'localhost' only");
$c = is_file($cred) ? require $cred : [];
T::check(preg_match('/^[0-9a-f]{32}$/', $c['app_password'] ?? '') === 1 && preg_match('/^[0-9a-f]{32}$/', $c['maint_password'] ?? '') === 1
    && $c['app_password'] !== $c['maint_password'], 'credential file holds two different random 32-character passwords');
T::check((is_file(Config::configPath($P)) ? hash_file('sha256', Config::configPath($P)) : null) === $realConfigBefore, 'test mode did not create or change app/config.php');

T::section('A3b files match the approved design');
T::check($schemaSql === file_get_contents("$P/database/migrations/0001_initial.sql"), 'migrations/0001_initial.sql is identical to schema.sql');
$doc = (string) file_get_contents("$P/docs/DATABASE.md");
$block = static function (string $heading) use ($doc): string {
    $pos = strpos($doc, $heading);
    if ($pos === false || !preg_match('/```sql\n(.*?)\n```/s', $doc, $mm, 0, $pos)) {
        return '(not found)';
    }
    return $mm[1];
};
T::check(rtrim($schemaSql) === $block('## 6. Schema SQL'), 'database/schema.sql is the SQL approved in DATABASE.md Section 6');
T::check(rtrim((string) file_get_contents("$P/database/seed.sql")) === $block('## 7. Starting data'), 'database/seed.sql is the SQL approved in DATABASE.md Section 7');
require "$P/docs/design-tests/app-rights.php";   // defines APP_TABLE_RIGHTS (the reviewed allowlist)
T::check(AppRights::TABLE_RIGHTS === APP_TABLE_RIGHTS, 'App\Core\AppRights::TABLE_RIGHTS is exactly the reviewed allowlist (docs/design-tests/app-rights.php)');
T::check(count(SqlScript::triggers($schemaSql)) === 4 && array_keys(SqlScript::triggers($schemaSql)) === Installer::TRIGGERS, 'schema.sql defines exactly the 4 triggers, in order');

// -------------------------------------------------------------------------------------------------
T::section('A4 a second installation changes nothing');
$before = db_fingerprint($root, $DB);
$credBefore = hash_file('sha256', $cred);
[$rc, $out] = run_installer($P, $DB);
T::check($rc === 0 && str_contains($out, "is up to date (version 0001)") && str_contains($out, 'READY'), "second run: exit $rc, 'up to date', READY", $out);
T::check(!preg_match('/^(Created|Updated|Re-created|Applied)/m', $out), 'second run reports nothing created, updated or re-created');
$after = db_fingerprint($root, $DB);
T::check($after === $before, 'database identical: every table definition (incl. AUTO_INCREMENT), every row, triggers, both accounts (password hash, grants)', fingerprint_diff($before, $after));
T::check(hash_file('sha256', $cred) === $credBefore, 'credential file unchanged');

// -------------------------------------------------------------------------------------------------
T::section('A5 connection settings (app/Core/Database.php)');
Config::reset();
Database::reset();
$app = Database::app();
$maint = Database::maint();
T::check($app->query('SELECT CURRENT_USER()')->fetchColumn() === "{$DB}_app@localhost", 'app() connects as the daily account');
T::check($maint->query('SELECT CURRENT_USER()')->fetchColumn() === "{$DB}_maint@localhost", 'maint() connects as the maintenance account');
$mode = (string) $app->query('SELECT @@SESSION.sql_mode')->fetchColumn();
foreach (explode(',', Database::SQL_MODE) as $flag) {
    T::check(in_array($flag, explode(',', $mode), true), "session sql_mode has $flag");
}
T::check($app->query('SELECT @@SESSION.time_zone')->fetchColumn() === '+08:00' && (int) $app->query('SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), NOW())')->fetchColumn() === 480,
    'session time zone +08:00 (NOW() is 8 hours ahead of UTC)');
T::check(date_default_timezone_get() === 'Asia/Manila', 'PHP time zone Asia/Manila (php.ini says Europe/Berlin)');
T::check($app->query('SELECT @@character_set_connection')->fetchColumn() === 'utf8mb4', 'connection character set utf8mb4');
T::check($app->getAttribute(PDO::ATTR_EMULATE_PREPARES) === false, 'real prepared statements (emulation off)');
foreach (['app' => $app, 'maint' => $maint] as $role => $pdo) {   // exec(): the text protocol, where the setting decides
    try {
        $pdo->exec('DO 1; DO 2');
        T::check(false, "$role: two statements in one exec() are refused (MULTI_STATEMENTS off)");
    } catch (PDOException $e) {
        T::check(($e->errorInfo[1] ?? 0) === 1064, "$role: two statements in one exec() are refused (MULTI_STATEMENTS off)", $e->getMessage());
    }
}
$app->beginTransaction();
try {
    $app->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES (REPEAT('x', 60), 'y')");
    T::check(false, 'strict mode: a too-long value is an error, not silently cut');
} catch (PDOException $e) {
    T::check(($e->errorInfo[1] ?? 0) === 1406, 'strict mode: a too-long value is an error, not silently cut (1406)', $e->getMessage());
} finally {
    $app->rollBack();
}

// -------------------------------------------------------------------------------------------------
T::section('A6 the accounts reach no other database');
// Databases opened to EVERY account by server-wide "any user" grants (XAMPP default: test, test\_%).
// They are not RENCILLE's doing; the installer must report them, and they must be the only extras.
$anyUserPatterns = $root->query("SELECT Db FROM mysql.db WHERE User = ''")->fetchAll(PDO::FETCH_COLUMN);
$serverWide = [];
foreach ($anyUserPatterns as $pattern) {
    $st = $root->prepare('SELECT schema_name FROM information_schema.schemata WHERE schema_name LIKE ?');
    $st->execute([$pattern]);
    $serverWide = array_merge($serverWide, $st->fetchAll(PDO::FETCH_COLUMN));
}
$serverWide = array_values(array_unique($serverWide));
echo '        server-wide "any user" grants on this server: ' . ($anyUserPatterns ? implode(', ', $anyUserPatterns) : 'none')
    . ' (existing databases they open: ' . ($serverWide ? implode(', ', $serverWide) : 'none') . ")\n";
T::check($anyUserPatterns === [] || str_contains($firstInstallOutput, 'WARNING: this database server\'s default settings let EVERY account'),
    'the installer warns about server-wide "any user" grants' . ($anyUserPatterns ? '' : ' (none on this server)'));
foreach (['app' => $app, 'maint' => $maint] as $role => $pdo) {
    $visible = $pdo->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
    sort($visible);
    $expectedVisible = array_merge(['information_schema', $DB], $serverWide);
    sort($expectedVisible);
    T::check($visible === $expectedVisible, "$role: sees only information_schema, $DB" . ($serverWide ? ' and the server-wide ' . implode(', ', $serverWide) : ''), implode(',', $visible));
    T::check(array_intersect($visible, ['unrelated_guard_fixture', 'mysql', 'rencille', 'performance_schema', 'phpmyadmin']) === [], "$role: cannot see unrelated_guard_fixture, rencille, mysql, phpmyadmin or performance_schema");
    foreach (['SHOW TABLES FROM unrelated_guard_fixture', 'SHOW TABLES FROM mysql', 'SELECT COUNT(*) FROM mysql.user', 'CREATE DATABASE rencille_test_zz', "SHOW TABLES FROM `rencille`"] as $sql) {
        try {
            $pdo->query($sql);
            T::check(false, "$role: $sql -> denied");
        } catch (PDOException $e) {
            T::check(in_array($e->errorInfo[1] ?? 0, [1044, 1142, 1049], true), "$role: $sql -> denied (" . ($e->errorInfo[1] ?? '?') . ')', $e->getMessage());
        }
    }
}
foreach (['CREATE TABLE zz_x (id INT)', 'DROP TRIGGER trg_item_codes_no_delete', 'ALTER TABLE item_codes COMMENT = "x"', "INSERT INTO item_codes (code, first_item_name) VALUES ('ZZ-1', 'x')"] as $sql) {
    try {
        $app->exec($sql);
        T::check(false, "app: $sql -> denied");
    } catch (PDOException $e) {
        T::check(in_array($e->errorInfo[1] ?? 0, AppRights::DENIED, true), "app: $sql -> denied (" . ($e->errorInfo[1] ?? '?') . ')', $e->getMessage());
    }
}

// -------------------------------------------------------------------------------------------------
T::section('A6b roles: pre-existing roles with extra rights, default roles included, are removed from both accounts');
// A database outside the accounts' own, and roles that open it and more. All made through this run's
// registry (a role gets an identity marker, see TestRun::createRole), all removed at the end of the section.
$RX = 'rencille_test_rx';
TestRun::createDatabase($root, $RX);
$root->exec("CREATE TABLE `$RX`.secret (id INT PRIMARY KEY, note VARCHAR(20))");
$root->exec("INSERT INTO `$RX`.secret VALUES (1, 'not yours')");
[$rA, $rB, $rM, $rN] = ['rencille_test_role_a', 'rencille_test_role_b', 'rencille_test_role_m', 'rencille_test_role_n'];
foreach ([$rA, $rB, $rM, $rN] as $r) {
    TestRun::createRole($root, $r);
}
$member = 'rencille_test_member';
TestRun::createAccount($root, "$member@localhost");
$appAcc = "'{$DB}_app'@'localhost'";
$maintAcc = "'{$DB}_maint'@'localhost'";
foreach ([
    // role_a (the daily account's DEFAULT role): writes to the read-only code registry, structure rights, another database
    "GRANT INSERT, UPDATE, DELETE ON `$DB`.`item_codes` TO $rA",
    "GRANT CREATE, DROP, ALTER ON `$DB`.* TO $rA",
    "GRANT SELECT ON `$RX`.* TO $rA",
    // role_b (granted to the daily account, not its default: it can be switched on with SET ROLE): a global right, writes to schema_migrations
    "GRANT SHOW DATABASES ON *.* TO $rB",
    "GRANT INSERT, DELETE ON `$DB`.`schema_migrations` TO $rB",
    // role_m (the maintenance account's DEFAULT role, held WITH ADMIN OPTION): a global right, and role_n nested in it
    "GRANT SHOW DATABASES ON *.* TO $rM",
    "GRANT SELECT, INSERT, UPDATE, DELETE, DROP ON `$RX`.* TO $rN",
    "GRANT $rN TO $rM",
    // another account that holds role_a as its default role: the installer must leave it exactly as it is
    "GRANT $rA TO '$member'@'localhost'", "SET DEFAULT ROLE $rA FOR '$member'@'localhost'",
] as $sql) {
    $root->exec($sql);
}
$grantMemberships = static function () use ($root, $rA, $rB, $rM, $appAcc, $maintAcc): void {
    foreach (["GRANT $rA TO $appAcc", "GRANT $rB TO $appAcc", "SET DEFAULT ROLE $rA FOR $appAcc",
              "GRANT $rM TO $maintAcc WITH ADMIN OPTION", "SET DEFAULT ROLE $rM FOR $maintAcc"] as $sql) {
        $root->exec($sql);
    }
};
$grantMemberships();
$login = static function (string $kind) use ($P): PDO {   // a NEW session of the account, as the app would open it
    Config::reset();
    $c = Config::load($P)['db'];
    return Database::open((string) $c['host'], (int) $c['port'], (string) $c[$kind . '_user'], (string) $c[$kind . '_password'], null);
};
$sqlError = static function (PDO $pdo, string $sql): string {   // '' = it worked, else the error number
    try {
        $pdo->query($sql);
        return '';
    } catch (PDOException $e) {
        return (string) ($e->errorInfo[1] ?? '?');
    }
};
$roleState = static function () use ($root, $rA, $rB, $rM, $rN, $member, $DB): array {   // the roles themselves and everyone else's memberships
    $s = [];
    foreach ([$rA, $rB, $rM, $rN] as $r) {
        $s[$r] = $root->query("SHOW GRANTS FOR $r")->fetchAll(PDO::FETCH_COLUMN);
    }
    $s[$member] = $root->query("SHOW GRANTS FOR '$member'@'localhost'")->fetchAll(PDO::FETCH_COLUMN);
    $st = $root->prepare('SELECT Host, User, Role, Admin_option FROM mysql.roles_mapping WHERE User NOT IN (?, ?) ORDER BY User, Role');
    $st->execute(["{$DB}_app", "{$DB}_maint"]);
    $s['other memberships'] = $st->fetchAll(PDO::FETCH_NUM);
    return $s;
};
$a = $login('app');
T::check($a->query('SELECT CURRENT_ROLE()')->fetchColumn() === $rA && $sqlError($a, "SELECT note FROM `$RX`.secret") === '' && $sqlError($a, "SET ROLE $rB") === '',
    'set-up works: the daily account logs in with role_a active, reads another database, and can switch on role_b');
$m = $login('maint');
T::check($m->query('SELECT CURRENT_ROLE()')->fetchColumn() === $rM && $sqlError($m, "SELECT note FROM `$RX`.secret") === ''
    && in_array('mysql', $m->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN), true),
    'set-up works: the maintenance account logs in with role_m active, reads another database through the nested role_n, and sees every database');

// what the installer's verification reads (the same functions), on this state
$serverWide = AppRights::anyUserDatabases($root);
$expectedVisible = array_merge(['information_schema', $DB], $serverWide);
$found = AppRights::roleProblems($root, "{$DB}_app");
T::check($found === ["member of role '$rA'", "member of role '$rB'", "default role '$rA'"], "verification (read as root) finds the daily account's 2 memberships and its default role", json_encode($found));
$found = AppRights::roleProblems($root, "{$DB}_maint");
T::check($found === ["member of role '$rM' (with ADMIN OPTION)", "default role '$rM'"], "verification (read as root) finds the maintenance account's membership (with ADMIN OPTION) and its default role", json_encode($found));
$found = AppRights::sessionProblems($login('app'), $expectedVisible);
T::check(count($found) === 3 && str_contains($found[0], "role '$rA' is active") && str_contains($found[1], "$rA, $rB with SET ROLE") && str_contains($found[2], $RX),
    "verification in the daily account's own session finds: role_a active, role_a and role_b can be switched on, $RX visible", json_encode($found));
$found = AppRights::sessionProblems($login('maint'), $expectedVisible);
T::check(count($found) === 3 && str_contains($found[0], "role '$rM' is active") && str_contains($found[1], "$rM, $rN with SET ROLE") && str_contains($found[2], $RX) && str_contains($found[2], 'mysql'),
    "verification in the maintenance account's own session finds: role_m active, role_m and the nested role_n can be switched on, other databases visible", json_encode($found));

// the installer handles it
$rolesBefore = $roleState();
[$rc, $out] = run_installer($P, $DB);
T::check($rc === 0 && str_contains($out, "Roles: removed from '{$DB}_app': default role '$rA', role '$rA', role '$rB'.")
    && str_contains($out, "Roles: removed from '{$DB}_maint': default role '$rM', role '$rM' (held with ADMIN OPTION).")
    && str_contains($out, 'no roles, no default roles, no rights granted to PUBLIC') && str_contains($out, 'READY'),
    "installer exit $rc: removes both accounts' memberships and default roles, names each, verifies, READY", $out);
T::check(AppRights::roleProblems($root, "{$DB}_app") === [] && AppRights::roleProblems($root, "{$DB}_maint") === [], 'afterwards neither account holds a role or a default role');
T::check($roleState() === $rolesBefore, 'the roles themselves (rights, nesting) and the other account that holds role_a as its default role are unchanged');

// proof: the daily account cannot gain rights outside its table allowlist
$a = $login('app');
T::check($a->query('SELECT CURRENT_ROLE()')->fetchColumn() === null && (int) $a->query('SELECT COUNT(*) FROM information_schema.APPLICABLE_ROLES')->fetchColumn() === 0,
    'daily account, new login: no role active, and no role it could switch on');
foreach ([$rA, $rB] as $r) {
    T::check($sqlError($a, "SET ROLE $r") === '1959', "daily account: SET ROLE $r is refused (1959, not granted)");
}
foreach (["SELECT note FROM `$RX`.secret", "INSERT INTO `$DB`.item_codes (code, first_item_name) VALUES ('ZZ-77777', 'x')", "DELETE FROM `$DB`.schema_migrations",
          "CREATE TABLE `$DB`.zz_role_test (id INT)", 'SHOW TABLES FROM mysql'] as $sql) {
    $e = $sqlError($a, $sql);
    T::check(in_array((int) $e, [...AppRights::DENIED, 1044], true), "daily account: $sql -> denied ($e)");
}
$tableGrants = [];
$otherLines = [];
foreach ($a->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $line) {   // its own complete list of grants
    if (preg_match('/^GRANT USAGE ON \*\.\* TO `' . $DB . '_app`@`localhost`/', $line)) {
        continue;
    }
    if (preg_match('/^GRANT ([A-Z, ]+) ON `' . $DB . '`\.`([a-z_]+)` TO `' . $DB . '_app`@`localhost`$/', $line, $mm)) {
        $rights = explode(', ', $mm[1]);
        sort($rights);
        $tableGrants[$mm[2]] = $rights;
        continue;
    }
    $otherLines[] = $line;
}
ksort($tableGrants);
T::check($tableGrants === AppRights::expectedAppGrants() && $otherLines === [], "daily account's own SHOW GRANTS: exactly the 13 allowlist tables, no role, no default role, nothing else", json_encode($otherLines));
T::check(($found = AppRights::sessionProblems($a, $expectedVisible)) === [], "daily account sees only information_schema and $DB" . ($serverWide ? ' (and the server-wide ' . implode(', ', $serverWide) . ')' : ''), json_encode($found));

// proof: the maintenance account cannot gain rights outside its own database
$m = $login('maint');
T::check($m->query('SELECT CURRENT_ROLE()')->fetchColumn() === null && (int) $m->query('SELECT COUNT(*) FROM information_schema.APPLICABLE_ROLES')->fetchColumn() === 0,
    'maintenance account, new login: no role active, and no role it could switch on');
foreach ([$rM, $rN] as $r) {
    T::check($sqlError($m, "SET ROLE $r") === '1959', "maintenance account: SET ROLE $r is refused (1959, not granted)");
}
foreach (["SELECT note FROM `$RX`.secret", "DROP TABLE `$RX`.secret", 'CREATE DATABASE rencille_test_zz', 'SHOW TABLES FROM mysql'] as $sql) {
    $e = $sqlError($m, $sql);
    T::check(in_array((int) $e, [...AppRights::DENIED, 1044], true), "maintenance account: $sql -> denied ($e)");
}
$dbGrants = [];
$otherLines = [];
foreach ($m->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $line) {
    if (preg_match('/^GRANT USAGE ON \*\.\* TO `' . $DB . '_maint`@`localhost`/', $line)) {
        continue;
    }
    if (preg_match('/^GRANT ([A-Z, ]+) ON `' . $DB . '`\.\* TO `' . $DB . '_maint`@`localhost`$/', $line, $mm)) {
        $dbGrants = explode(', ', $mm[1]);
        sort($dbGrants);
        continue;
    }
    $otherLines[] = $line;
}
T::check([$DB => $dbGrants] === AppRights::expectedMaintGrants($DB) && $otherLines === [], "maintenance account's own SHOW GRANTS: exactly its 10 rights on $DB, no role, no default role, nothing else", json_encode($otherLines));
T::check(($found = AppRights::sessionProblems($m, $expectedVisible)) === [], "maintenance account sees only information_schema and $DB" . ($serverWide ? ' (and the server-wide ' . implode(', ', $serverWide) . ')' : ''), json_encode($found));

$before = db_fingerprint($root, $DB);
[$rc, $out] = run_installer($P, $DB);
T::check($rc === 0 && !str_contains($out, 'Roles:') && db_fingerprint($root, $DB) === $before, "a second run finds no role to remove and changes nothing (exit $rc)", $out);

// negative: with the role removal switched off, the verification must catch what is left
$grantMemberships();
$lines = [];
$noClear = new class($P, static function (string $l) use (&$lines): void { $lines[] = $l; }, static fn(): string => '') extends Installer {
    protected function clearRoles(PDO $root, array $db): void
    {
        // switched off for this test
    }
};
$rc = $noClear->run();
$text = implode("\n", $lines);
T::check(AppRights::roleMemberships($root, "{$DB}_app") === [] && AppRights::defaultRole($root, "{$DB}_app") === $rA && AppRights::defaultRole($root, "{$DB}_maint") === $rM,
    'MariaDB fact: REVOKE ALL PRIVILEGES alone ended the memberships but left both default roles set (a re-granted role would be on again at the next login)');
T::check($rc === 2 && str_contains($text, 'PROBLEMS FOUND') && str_contains($text, "'{$DB}_app': default role '$rA'") && str_contains($text, "'{$DB}_maint': default role '$rM'"),
    "with the role removal switched off, the verification fails (exit $rc) and names both default roles", $text);
[$rc, $out] = run_installer($P, $DB);
T::check($rc === 0 && str_contains($out, "Roles: removed from '{$DB}_app': default role '$rA'.") && str_contains($out, "Roles: removed from '{$DB}_maint': default role '$rM'.") && str_contains($out, 'READY'),
    "the normal installer then clears both default roles: exit $rc, READY", $out);
TestRun::release($root, [['role', $rA], ['role', $rB], ['role', $rM], ['role', $rN], ['account', "$member@localhost"], ['database', $RX]]);   // made above, so ours

// -------------------------------------------------------------------------------------------------
T::section('A6c rights granted to PUBLIC (that is, to every account) make the installer refuse; nothing is changed');
// A real GRANT ... TO PUBLIC would give EVERY account on this server, the owner's included, those rights while
// the test runs. So the grant list the installer reads is simulated here, as A2 simulates the server version.
T::check(AppRights::publicGrants($root) === [], 'this server grants nothing to PUBLIC (SHOW GRANTS FOR PUBLIC, the query the installer runs)');
$before = db_fingerprint($root, $DB);
$lines = [];
$pub = new class($P, static function (string $l) use (&$lines): void { $lines[] = $l; }, static fn(): string => '') extends Installer {
    protected function publicGrants(PDO $root): array
    {
        return ['GRANT SELECT ON `shop`.* TO PUBLIC'];
    }
};
$rc = $pub->run();
$text = implode("\n", $lines);
T::check($rc === 1 && str_contains($text, 'REFUSED') && str_contains($text, 'grants rights to PUBLIC') && str_contains($text, 'GRANT SELECT ON `shop`.* TO PUBLIC') && str_contains($text, 'Nothing was changed'),
    "a server that grants rights to PUBLIC: refused (exit $rc), the grant named", $text);
T::check(db_fingerprint($root, $DB) === $before, 'nothing changed (database, both accounts, their grants)');

// -------------------------------------------------------------------------------------------------
T::section('A6d a role with the same name as one of the accounts is refused; nothing is changed');
TestRun::createRole($root, "{$DB}_app");   // a role rencille_test_app, next to the account rencille_test_app@localhost
$before = db_fingerprint($root, $DB);
[$rc, $out] = run_installer($P, $DB);
T::check($rc === 1 && str_contains($out, "A database role named '{$DB}_app' exists") && str_contains($out, 'Nothing was changed'), "installer exit $rc, names the role", $out);
T::check(db_fingerprint($root, $DB) === $before, 'nothing changed');
TestRun::release($root, [['role', "{$DB}_app"]]);
[$rc, $out] = run_installer($P, $DB);
T::check($rc === 0, "after removing it: exit $rc", $out);

// -------------------------------------------------------------------------------------------------
T::section('A7 fail-closed allowlist: a table that is not on the list gets no rights');
$root->exec("CREATE TABLE `$DB`.zz_unlisted_test (id INT PRIMARY KEY, note VARCHAR(20)) ENGINE=InnoDB");
$root->exec("INSERT INTO `$DB`.zz_unlisted_test VALUES (1, 'secret')");
[$rc, $out] = run_installer($P, $DB);
T::check($rc === 2 && str_contains($out, 'PROBLEMS FOUND') && str_contains($out, 'not on the allowlist: zz_unlisted_test'), "installer exit $rc and names zz_unlisted_test", $out);
$g = AppRights::actualGrants($root, $DB, "{$DB}_app");
T::check(!isset($g['tables']['zz_unlisted_test']) && $g['tables'] === AppRights::expectedAppGrants() && $g['database_wide'] === [], 'no grant of any kind on zz_unlisted_test; the other grants unchanged');
foreach (['SELECT * FROM zz_unlisted_test', "INSERT INTO zz_unlisted_test VALUES (2, 'x')", "UPDATE zz_unlisted_test SET note = 'x'", 'DELETE FROM zz_unlisted_test', 'DROP TABLE zz_unlisted_test'] as $sql) {
    try {
        $app->query($sql);
        T::check(false, "app: $sql -> denied");
    } catch (PDOException $e) {
        T::check(($e->errorInfo[1] ?? 0) === 1142, "app: $sql -> denied (1142)", $e->getMessage());
    }
}
T::check((int) $app->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_name = 'zz_unlisted_test'")->fetchColumn() === 0, 'the app account cannot even see that the table exists');
$root->exec("DROP TABLE `$DB`.zz_unlisted_test");
[$rc, $out] = run_installer($P, $DB);
T::check($rc === 0 && str_contains($out, 'READY'), "after removing it: exit $rc, READY", $out);

// -------------------------------------------------------------------------------------------------
T::section('A8 trigger repair: missing or root-owned triggers are re-created as the maintenance account');
$trgSql = SqlScript::triggers($schemaSql);
$root->exec("USE `$DB`");
$root->exec('DROP TRIGGER trg_item_codes_no_delete');
$root->exec('DROP TRIGGER trg_items_code_fixed');
$root->exec($trgSql['trg_items_code_fixed']);   // as root: DEFINER root@localhost, like a phpMyAdmin import
$defs = $root->query("SELECT trigger_name, definer FROM information_schema.triggers WHERE trigger_schema = '$DB'")->fetchAll(PDO::FETCH_KEY_PAIR);
T::check(!isset($defs['trg_item_codes_no_delete']) && ($defs['trg_items_code_fixed'] ?? '') === 'root@localhost', 'set up: one trigger missing, one owned by root');
[$rc, $out] = run_installer($P, $DB);
T::check($rc === 0 && str_contains($out, 'Re-created trigger(s)') && str_contains($out, 'trg_items_code_fixed') && str_contains($out, 'trg_item_codes_no_delete'), "installer exit $rc, re-created both", $out);
$defs = $root->query("SELECT trigger_name, definer FROM information_schema.triggers WHERE trigger_schema = '$DB' ORDER BY trigger_name")->fetchAll(PDO::FETCH_KEY_PAIR);
ksort($defs);
T::check($defs === $wantTrg, "all 4 triggers back, DEFINER {$DB}_maint@localhost", json_encode($defs));
// the re-created triggers work: reserve a code through an item, delete the item, the code stays reserved
$uid = (function () use ($app): int {
    $app->exec("INSERT INTO users (username, full_name, password_hash) VALUES ('owner', 'Owner', 'x')");
    return (int) $app->lastInsertId();
})();
$sub = (int) $app->query('SELECT id FROM subcategories ORDER BY id LIMIT 1')->fetchColumn();
$app->prepare("INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, capital_price, retail_price) VALUES ('CP-00001', 'Test LCD', 'testlcd', ?, ?, 1, 2)")
    ->execute([hash('sha256', 'a8'), $sub]);
$app->exec("DELETE FROM inventory_items WHERE item_code = 'CP-00001'");
$refused = static function (callable $f): string {
    try {
        $f();
        return 'not refused';
    } catch (PDOException $e) {
        return (string) ($e->errorInfo[1] ?? '?');
    }
};
T::check($refused(fn() => $root->exec("DELETE FROM `$DB`.item_codes WHERE code = 'CP-00001'")) === '1644', 'even root cannot delete the reserved code (trigger, 1644)');
T::check($refused(fn() => $app->prepare("INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, capital_price, retail_price) VALUES ('CP-00001', 'Other', 'other', ?, ?, 1, 2)")
    ->execute([hash('sha256', 'a8b'), $sub])) === '1062', 'the deleted item\'s code cannot be reused (1062)');

// -------------------------------------------------------------------------------------------------
T::section('A9 an unexpected trigger is reported');
$root->exec('CREATE TRIGGER zz_extra BEFORE INSERT ON login_attempts FOR EACH ROW SET NEW.username = NEW.username');
[$rc, $out] = run_installer($P, $DB);
T::check($rc === 2 && str_contains($out, 'unexpected trigger(s): zz_extra'), "installer exit $rc, names zz_extra", $out);
$root->exec('DROP TRIGGER zz_extra');
[$rc, $out] = run_installer($P, $DB);
T::check($rc === 0, "after removing it: exit $rc", $out);

// -------------------------------------------------------------------------------------------------
T::section('A10 a database newer than the system files is refused, unchanged');
$root->exec("INSERT INTO `$DB`.schema_migrations (version) VALUES ('9999')");
$before = db_fingerprint($root, $DB);
[$rc, $out] = run_installer($P, $DB);
T::check($rc === 1 && str_contains($out, 'is at version 9999, newer than these system files'), "installer exit $rc, refused as newer", $out);
T::check(db_fingerprint($root, $DB) === $before, 'nothing changed');
$root->exec("DELETE FROM `$DB`.schema_migrations WHERE version = '9999'");

// -------------------------------------------------------------------------------------------------
T::section('A11 an account with the same name for another host is refused, unchanged');
TestRun::createAccount($root, "{$DB}_app@%");   // created and recorded by this run (random password)
$before = db_fingerprint($root, $DB);
[$rc, $out] = run_installer($P, $DB);
T::check($rc === 1 && str_contains($out, "'{$DB}_app' also exists for host(s) %"), "installer exit $rc, names the '%' account", $out);
T::check(db_fingerprint($root, $DB) === $before, 'nothing changed');
TestRun::release($root, [['account', "{$DB}_app@%"]]);   // registered above, so ours to remove
[$rc, $out] = run_installer($P, $DB);
T::check($rc === 0, "after removing it: exit $rc", $out);

// -------------------------------------------------------------------------------------------------
T::section('A12 unknown or unsuitable existing databases are refused; nothing is created');
TestRun::createDatabase($root, 'rencille_test_x');   // created and recorded by this run
$root->exec('CREATE TABLE rencille_test_x.other_table (id INT PRIMARY KEY)');
[$rc, $out] = run_installer($P, 'rencille_test_x');
T::check($rc === 1 && str_contains($out, 'no record of its version'), "tables without schema_migrations: exit $rc, refused", $out);
T::check($n("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'rencille_test_x'") === 1
    && account_hosts($root, 'rencille_test_x_app') === [] && account_hosts($root, 'rencille_test_x_maint') === []
    && !is_file(Config::testCredentialsPath($P, 'rencille_test_x')), 'still 1 table; no accounts and no credential file created');
TestRun::createDatabase($root, 'rencille_test_y', 'latin1', 'latin1_swedish_ci');
[$rc, $out] = run_installer($P, 'rencille_test_y');
T::check($rc === 1 && str_contains($out, 'character set latin1'), "wrong character set: exit $rc, refused", $out);
T::check($n("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'rencille_test_y'") === 0
    && account_hosts($root, 'rencille_test_y_app') === [] && !is_file(Config::testCredentialsPath($P, 'rencille_test_y')), 'nothing created');
TestRun::release($root, [['database', 'rencille_test_x'], ['database', 'rencille_test_y']]);   // claimed at the start
foreach (['unrelated_guard_fixture', 'rencille', 'rencille_testX', 'rencille_test-1', 'rencille_test_' . str_repeat('a', 13)] as $bad) {
    [$rc, $out] = run_installer($P, $bad);
    T::check($rc !== 0 && str_contains($out, 'RENCILLE_DB_NAME must be'), "RENCILLE_DB_NAME='$bad' is refused", $out);
}

// -------------------------------------------------------------------------------------------------
T::section('A13 upgrade path (a project copy with a test-only migration 0002)');
$copy = temp_copy_dir('upgrade');
copy_project($P, $copy, true);
file_put_contents("$copy/database/migrations/0002_zz_test.sql",
    "-- test-only migration\nINSERT INTO system_settings (setting_key, setting_value) VALUES ('zz_upgrade_test', 'applied');\nINSERT INTO schema_migrations (version) VALUES ('0002');\n");
[$rc, $out] = run_installer($copy, $DB);
$backups = static fn(): array => array_map('basename', glob("$copy/storage/backups/*.sql") ?: []);
T::check($rc === 0 && str_contains($out, 'Applied update 0002.') && str_contains($out, 'READY') && $backups() === [], "without items: exit $rc, update 0002 applied, no backup needed", $out);
T::check($root->query("SELECT GROUP_CONCAT(version ORDER BY version) FROM `$DB`.schema_migrations")->fetchColumn() === '0001,0002'
    && $root->query("SELECT setting_value FROM `$DB`.system_settings WHERE setting_key = 'zz_upgrade_test'")->fetchColumn() === 'applied', 'versions 0001,0002 recorded; the migration ran');
$app->prepare("INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, capital_price, retail_price) VALUES ('CP-00002', 'Upgrade Test', 'upgradetest', ?, ?, 1, 2)")
    ->execute([hash('sha256', 'a13'), $sub]);
file_put_contents("$copy/database/migrations/0003_zz_test.sql", "-- test-only migration\nUPDATE system_settings SET setting_value = 'twice' WHERE setting_key = 'zz_upgrade_test';\nINSERT INTO schema_migrations (version) VALUES ('0003');\n");
rename("$copy/storage/backups", "$copy/storage/backups-away");   // no backup can be made
$before = db_fingerprint($root, $DB);
[$rc, $out] = run_installer($copy, $DB);
T::check($rc === 1 && !str_contains($out, 'Applied update') && db_fingerprint($root, $DB) === $before, "with an item, when no backup can be made: exit $rc, not updated, nothing changed (docs/DATABASE.md Section 8)", $out);
rename("$copy/storage/backups-away", "$copy/storage/backups");
[$rc, $out] = run_installer($copy, $DB);
$made = $backups();
$sql = count($made) === 1 ? (string) file_get_contents("$copy/storage/backups/$made[0]") : '';
T::check($rc === 0 && str_contains($out, 'Backed up the 1 item(s)') && str_contains($out, 'Applied update 0003.') && str_starts_with($made[0] ?? '', 'before-upgrade-')
    && str_starts_with($sql, '-- RENCILLE-IMS-BACKUP v1 schema=0002') && str_contains($sql, "'CP-00002'") && !str_contains($sql, "'twice'"), "with an item: exit $rc, a backup of the data before the update, then update 0003 (Phase 9)", $out);
$app->exec("DELETE FROM inventory_items WHERE item_code = 'CP-00002'");
T::check($root->query("SELECT GROUP_CONCAT(code ORDER BY code) FROM `$DB`.item_codes")->fetchColumn() === 'CP-00001,CP-00002', 'reserved codes survived the upgrades');
[$rc, $out] = run_installer($copy, $DB);
T::check($rc === 0 && str_contains($out, 'up to date (version 0003)'), "run again: exit $rc, up to date", $out);
[$rc, $out] = run_installer($P, $DB);
T::check($rc === 1 && str_contains($out, 'is at version 0002, newer than these system files (version 0001)'), "the older system files refuse the upgraded database (exit $rc)", $out);
remove_tree($copy);

// -------------------------------------------------------------------------------------------------
T::section('A14 normal mode through tools\\setup.bat (a project copy configured for database rencille_test_cfg)');
$copy = temp_copy_dir('setup');
copy_project($P, $copy, false);
$ex = (string) file_get_contents("$copy/app/config.example.php");
$ex = str_replace(["'rencille'", "'rencille_app'", "'rencille_maint'"], ["'rencille_test_cfg'", "'rencille_test_cfg_app'", "'rencille_test_cfg_maint'"], $ex);
file_put_contents("$copy/app/config.example.php", $ex);
$exCfg = require "$copy/app/config.example.php";
T::check($exCfg['db']['name'] === 'rencille_test_cfg' && !is_file("$copy/app/config.php"), 'copy: template points at rencille_test_cfg; no config.php yet');
// what setup.bat creates (database, accounts) is recorded as this run's only if the installer reports creating it
$setup = static fn(): array => observed_install('rencille_test_cfg', $copy,
    static fn(): array => run_cmd(['cmd.exe', '/c', str_replace('/', '\\', "$copy/tools/setup.bat")], ['RENCILLE_NO_PAUSE' => '1', 'RENCILLE_DB_NAME' => null]));
[$rc, $out] = $setup();
T::check($rc === 0 && str_contains($out, "READY: database 'rencille_test_cfg' is installed and verified.") && str_contains($out, 'Setup finished successfully.')
    && str_contains($out, 'Created app/config.php with two new random database passwords.'), "setup.bat exit $rc, created config.php, READY", $out);
$cfgFile = "$copy/app/config.php";
$cfg = is_file($cfgFile) ? require $cfgFile : [];
T::check(preg_match('/^[0-9a-f]{32}$/', $cfg['db']['app_password'] ?? '') === 1 && preg_match('/^[0-9a-f]{32}$/', $cfg['db']['maint_password'] ?? '') === 1
    && $cfg['db']['app_password'] !== $cfg['db']['maint_password'], 'config.php holds two different random 32-character passwords');
T::check(account_hosts($root, 'rencille_test_cfg_app') === ['localhost'] && $n("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'rencille_test_cfg'") === 13,
    'accounts and 13 tables created');
$cfgHash = hash_file('sha256', $cfgFile);
$before = db_fingerprint($root, 'rencille_test_cfg');
[$rc, $out] = $setup();
T::check($rc === 0 && str_contains($out, 'Using the existing app/config.php.') && str_contains($out, 'up to date'), "second setup.bat: exit $rc, uses existing config, up to date", $out);
T::check(hash_file('sha256', $cfgFile) === $cfgHash && db_fingerprint($root, 'rencille_test_cfg') === $before, 'config.php and database unchanged by the second run');

T::section('A15 MariaDB not reachable (config points at a closed port)');
file_put_contents($cfgFile, str_replace("'port'           => 3306", "'port'           => 3399", (string) file_get_contents($cfgFile)));
[$rc, $out] = $setup();
T::check($rc === 1 && str_contains($out, 'Cannot connect to MariaDB at 127.0.0.1:3399. Start MySQL in the XAMPP Control Panel') && str_contains($out, 'Setup did NOT finish.'),
    "setup.bat exit $rc with the 'start MySQL' message", $out);
remove_tree($copy);

T::section('A16 the real installation was not touched');
$realNow = [db_exists($root, 'rencille'), account_hosts($root, 'rencille_app'), account_hosts($root, 'rencille_maint')];
T::check($realNow === $realBefore, "real database and accounts as before the tests (database 'rencille' " . ($realBefore[0] ? 'exists' : 'is not installed on this PC') . ')');
T::check((is_file(Config::configPath($P)) ? hash_file('sha256', Config::configPath($P)) : null) === $realConfigBefore, 'app/config.php unchanged (' . ($realConfigBefore === null ? 'does not exist' : 'exists') . ')');

T::done();
