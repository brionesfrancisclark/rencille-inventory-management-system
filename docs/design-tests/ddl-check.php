<?php
// Loads schema-draft.sql + seed-draft.sql into a throwaway database and runs constraint-cases.txt.
// First checks the installer's fail-closed allowlist (app-rights.php) with a table deliberately left off it.
// Cases whose kind starts with "@app " run as a temporary account with exactly the planned rencille_app
// rights; at the end the full rights check (app_rights_check) runs. Touches only the throwaway database and account, both removed at the end.
declare(strict_types=1);

$dir  = __DIR__;
$db   = 'rencille_ddlcheck2';
$user = 'rencille_ddlchk_app';
$pass = bin2hex(random_bytes(12));
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
$session = function (PDO $p): void {
    $p->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY'");
    $p->exec("SET time_zone = '+08:00'");
};

/** Splits a SQL file into statements, honouring DELIMITER lines (as phpMyAdmin and the mysql client do). */
function split_sql(string $sql): array {
    $out = []; $buf = ''; $delim = ';';
    foreach (preg_split('/\R/', $sql) as $line) {
        if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', $line, $m)) { $delim = $m[1]; continue; }
        if ($buf === '' && preg_match('/^\s*(--.*)?$/', $line)) continue;
        $buf .= $line . "\n";
        if (str_ends_with(rtrim($line), $delim)) {
            $out[] = substr(rtrim($buf), 0, -strlen($delim));
            $buf = '';
        }
    }
    if (trim($buf) !== '') $out[] = $buf;
    return $out;
}

$root = new PDO('mysql:host=127.0.0.1;charset=utf8mb4', 'root', '', $opts);
$maintUser = 'rencille_ddlchk_maint'; $maintPass = bin2hex(random_bytes(12));
// Never delete what this script did not create: if its database or accounts already exist, stop (exit 3).
$taken = (int) $root->query("SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '$db'")->fetchColumn()
    + (int) $root->query("SELECT COUNT(*) FROM mysql.user WHERE User IN ('$user', '$maintUser')")->fetchColumn();
if ($taken > 0) {
    echo "NAME COLLISION: database $db or account $user / $maintUser already exists and was not created by this run. Nothing was deleted.\n";
    exit(3);
}
$cleanup = static function () use ($root, $db, $user, $maintUser): void {   // removes only what this run created
    $root->exec("DROP DATABASE IF EXISTS `$db`");
    $root->exec("DROP USER IF EXISTS '$user'@'localhost'");
    $root->exec("DROP USER IF EXISTS '$maintUser'@'localhost'");
};
register_shutdown_function($cleanup);   // also after a crash
$root->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
// planned install: maintenance account owns the schema and is the triggers' DEFINER
$root->exec("CREATE USER '$maintUser'@'localhost' IDENTIFIED BY '$maintPass'");
$root->exec("GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES, TRIGGER ON `$db`.* TO '$maintUser'@'localhost'");
$maint = new PDO("mysql:host=127.0.0.1;dbname=$db;charset=utf8mb4", $maintUser, $maintPass, $opts);
$session($maint);
foreach (['schema-draft.sql', 'seed-draft.sql'] as $file) {
    foreach (split_sql(file_get_contents("$dir/$file")) as $stmt) $maint->exec($stmt);
}
$maint = null;
$root->exec("USE `$db`");
$session($root);
$ok = $bad = 0;
$note = function (bool $good, string $what, string $detail = '') use (&$ok, &$bad): void {
    $good ? $ok++ : $bad++;
    echo ($good ? '  ok    ' : '  FAIL  ') . $what . ($good || $detail === '' ? '' : " -- $detail") . "\n";
};

// planned daily account: the installer's explicit, fail-closed allowlist (app-rights.php)
require __DIR__ . '/app-rights.php';
echo "allowlist (fail-closed):\n";
// a table deliberately left off the allowlist, present BEFORE rights are granted
$root->exec("CREATE TABLE `$db`.zz_unlisted_test (id INT PRIMARY KEY, note VARCHAR(20)) ENGINE=InnoDB");
$root->exec("INSERT INTO `$db`.zz_unlisted_test VALUES (1, 'secret')");
$root->exec("CREATE USER '$user'@'localhost' IDENTIFIED BY '$pass'");
grant_app_rights($root, $db, $user);
$app = new PDO("mysql:host=127.0.0.1;dbname=$db;charset=utf8mb4", $user, $pass, $opts);
$session($app);
$g = actual_app_grants($root, $db, $user);
$note($g['tables'] === expected_app_grants(), 'app grants are exactly the allowlist: 11 tables SELECT/INSERT/UPDATE/DELETE, item_codes + schema_migrations SELECT only', json_encode($g['tables']));
$note(!isset($g['tables']['zz_unlisted_test']), 'no grant of any kind on zz_unlisted_test (not on the allowlist)');
$note($g['database_wide'] === 0 && $g['global'] === 'USAGE', 'no database-wide rights and no global rights (USAGE only)', json_encode([$g['database_wide'], $g['global']]));
$note(tables_without_app_rights($root, $db) === ['zz_unlisted_test'], 'installer check reports zz_unlisted_test as a table without app rights', json_encode(tables_without_app_rights($root, $db)));
foreach (['SELECT * FROM zz_unlisted_test', "INSERT INTO zz_unlisted_test VALUES (2, 'x')", "UPDATE zz_unlisted_test SET note = 'x'",
          'DELETE FROM zz_unlisted_test', 'DROP TABLE zz_unlisted_test', 'ALTER TABLE zz_unlisted_test COMMENT = "x"'] as $sql) {
    try { $app->query($sql); $note(false, "app: $sql -> should be denied"); }
    catch (PDOException $e) { $note(in_array($e->errorInfo[1], DENIED, true), "app: $sql -> denied ({$e->errorInfo[1]})", $e->getMessage()); }
}
$visible = $app->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$db' AND table_name = 'zz_unlisted_test'")->fetchColumn();
$note((int) $visible === 0, 'app cannot even see that zz_unlisted_test exists');
$root->exec("DROP TABLE `$db`.zz_unlisted_test");
echo "\n";

$one = fn(string $q) => $root->query($q)->fetchColumn();
printf("loaded: tables=%s checks=%s fks=%s triggers=%s categories=%s subcategories=%s settings=%s migrations=%s brands=%s models=%s codes=%s\n",
    $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$db'"),
    $one("SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema = '$db' AND constraint_type = 'CHECK' AND constraint_name LIKE 'ck\\_%'"),
    $one("SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = '$db'"),
    $one("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = '$db'"),
    $one('SELECT COUNT(*) FROM categories'), $one('SELECT COUNT(*) FROM subcategories'),
    $one('SELECT COUNT(*) FROM system_settings'), $one('SELECT GROUP_CONCAT(version) FROM schema_migrations'),
    $one('SELECT COUNT(*) FROM phone_brands'), $one('SELECT COUNT(*) FROM phone_models'),
    $one('SELECT COUNT(*) FROM item_codes'));

foreach (file("$dir/constraint-cases.txt", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    [$kind, $sql, $expect] = array_pad(explode('|', $line, 3), 3, null);
    $pdo = $root; $who = '';
    if (str_starts_with($kind, '@app ')) { $pdo = $app; $kind = substr($kind, 5); $who = ' (as app account)'; }
    try {
        $stmt = $pdo->query($sql);
        $got = str_starts_with($kind, 'CHECK') ? (string) $stmt->fetchColumn() : null;
        if (str_starts_with($kind, 'FAIL')) { $bad++; echo "NOT REFUSED  [$kind]$who\n"; }
        elseif ($got !== null && $got !== $expect) { $bad++; echo "WRONG [$kind] got $got want $expect\n"; }
        else { $ok++; }
    } catch (PDOException $e) {
        if (str_starts_with($kind, 'FAIL')) {
            $ok++;
            $msg = $e->getMessage();
            if (preg_match("/CONSTRAINT `(\\w+)`/", $msg, $m)) $why = $m[1];
            elseif (preg_match("/Duplicate entry '([^']*)' for key '(\\w+)'/", $msg, $m)) $why = "duplicate '$m[1]' ($m[2])";
            elseif (preg_match('/1644 (.*)$/', $msg, $m)) $why = "trigger: $m[1]";
            elseif (preg_match('/foreign key constraint/i', $msg)) $why = 'foreign key';
            elseif (preg_match('/out of range/i', $msg)) $why = 'out of range';
            elseif (preg_match('/(\w+ command denied)/i', $msg, $m)) $why = $m[1];
            else $why = $msg;
            printf("  refused: %-46s <- %s%s\n", substr($kind, 5), $why, $who);
        } else { $bad++; echo "UNEXPECTED ERROR [$kind]$who: {$e->getMessage()}\n"; }
    }
}
echo "\napp account rights after all cases (data operations rolled back):\n";
foreach (app_rights_check($app, $root->query("SELECT table_name FROM information_schema.tables WHERE table_schema = '$db' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN)) as $label => [$good, $detail]) $note($good, $label, $detail);
$note(actual_app_grants($root, $db, $user)['tables'] === expected_app_grants(), 'grants still exactly the allowlist');
echo "PASSED $ok  FAILED $bad\n";
$app = null;
$cleanup();
echo "dropped $db, $user and $maintUser\n";
exit($bad ? 1 : 0);
