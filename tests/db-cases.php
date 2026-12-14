<?php
declare(strict_types=1);

/*
 * Phase 2, suite B: the approved constraint, reservation and permission cases (docs/DATABASE.md
 * Section 11.1, tests/constraint-cases.txt = docs/design-tests/constraint-cases.txt) against a test
 * database installed by the real tools/install-db.php, through the real App\Core\Database connections.
 * Cases marked "@app" run as the installed daily account; the others as root.
 * Needs a freshly installed test database (the runner installs one first).
 */

require __DIR__ . '/lib.php';

use App\Core\AppRights;
use App\Core\Config;
use App\Core\Database;
use App\Core\Installer;

$DB = require_test_mode();
$cfg = Config::get()['db'];
$root = root_pdo($DB);
$app = Database::app();

T::section('B1 the installed database is in the designed state');
T::check((int) $root->query('SELECT COUNT(*) FROM inventory_items')->fetchColumn() === 0 && (int) $root->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0,
    'freshly installed (no users, no items)');
$defs = $root->query("SELECT trigger_name, definer FROM information_schema.triggers WHERE trigger_schema = '$DB' ORDER BY trigger_name")->fetchAll(PDO::FETCH_KEY_PAIR);
ksort($defs);
$want = array_fill_keys(Installer::TRIGGERS, $cfg['maint_user'] . '@localhost');
ksort($want);
T::check($defs === $want, 'the 4 triggers, DEFINER ' . $cfg['maint_user'] . '@localhost', json_encode($defs));
$g = AppRights::actualGrants($root, $DB, $cfg['app_user']);
T::check($g['tables'] === AppRights::expectedAppGrants() && $g['database_wide'] === [] && $g['global'] === 'USAGE', 'daily account rights are exactly the allowlist', json_encode($g));
foreach (['app' => $app, 'root (same session setup)' => $root] as $who => $pdo) {
    $mode = explode(',', (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn());
    T::check(array_diff(explode(',', Database::SQL_MODE), $mode) === [], "$who connection: strict SQL mode");
    T::check($pdo->query('SELECT @@SESSION.time_zone')->fetchColumn() === '+08:00', "$who connection: time zone +08:00");
    // exec() uses the text protocol, where MULTI_STATEMENTS decides; query() with real prepared
    // statements never runs two statements anyway, so it would not prove the setting.
    try {
        $pdo->exec('DO 1; DO 2');
        T::check(false, "$who connection: one statement per call (exec of two statements refused)");
    } catch (PDOException $e) {
        T::check(($e->errorInfo[1] ?? 0) === 1064, "$who connection: one statement per call (exec of two statements refused)", $e->getMessage());
    }
}

T::section('B2 constraint and reservation cases (approved list, unchanged)');
$casesFile = __DIR__ . '/constraint-cases.txt';
$designCopy = APP_ROOT . '/docs/design-tests/constraint-cases.txt';
if (is_file($designCopy)) {
    T::check(file_get_contents($casesFile) === file_get_contents($designCopy), 'tests/constraint-cases.txt is identical to the reviewed docs/design-tests copy');
}
$n = 0;
foreach (file($casesFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    [$kind, $sql, $expect] = array_pad(explode('|', $line, 3), 3, null);
    $pdo = $root;
    $who = '';
    if (str_starts_with($kind, '@app ')) {
        $pdo = $app;
        $kind = substr($kind, 5);
        $who = ' (as app account)';
    }
    $n++;
    try {
        $stmt = $pdo->query($sql);
        $got = str_starts_with($kind, 'CHECK') ? (string) $stmt->fetchColumn() : null;
        if (str_starts_with($kind, 'FAIL')) {
            T::check(false, "NOT REFUSED [$kind]$who");
        } elseif ($got !== null) {
            T::check($got === $expect, "[$kind] = $expect", "got $got");
        } else {
            T::check(true, "[$kind]$who");
        }
    } catch (PDOException $e) {
        if (str_starts_with($kind, 'FAIL')) {
            $msg = $e->getMessage();
            if (preg_match('/CONSTRAINT `(\w+)`/', $msg, $m)) {
                $why = $m[1];
            } elseif (preg_match("/Duplicate entry '([^']*)' for key '(\\w+)'/", $msg, $m)) {
                $why = "duplicate '$m[1]' ($m[2])";
            } elseif (preg_match('/1644 (.*)$/', $msg, $m)) {
                $why = "trigger: $m[1]";
            } elseif (preg_match('/foreign key constraint/i', $msg)) {
                $why = 'foreign key';
            } elseif (preg_match('/out of range/i', $msg)) {
                $why = 'out of range';
            } elseif (preg_match('/(\w+ command denied)/i', $msg, $m)) {
                $why = $m[1];
            } else {
                $why = $msg;
            }
            T::check(true, sprintf('refused %-46s <- %s%s', substr($kind, 5), $why, $who));
        } else {
            T::check(false, "UNEXPECTED ERROR [$kind]$who", $e->getMessage());
        }
    }
}
T::check($n === 99, "all 99 approved cases ran ($n)");

T::section('B3 full rights check of the daily account after all cases (rolled back)');
$tables = $root->query("SELECT table_name FROM information_schema.tables WHERE table_schema = '$DB' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
foreach (AppRights::check($app, $tables) as $label => [$ok, $detail]) {
    T::check($ok, $label, $detail);
}
T::check(AppRights::actualGrants($root, $DB, $cfg['app_user'])['tables'] === AppRights::expectedAppGrants(), 'grants still exactly the allowlist');

T::done();
