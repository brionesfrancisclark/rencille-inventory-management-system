<?php
declare(strict_types=1);

/*
 * Phase 9, suite F: backup and restore through BackupService, on freshly installed test databases only. Covers checklist J
 * of docs/PLAN.md Section 13: J1 the file, J2 an identical restore, J3 bad files refused before anything is touched, J4
 * failures and real process kills half-way, J5 the word RESTORE, J7 reserved item codes over several restores, J8 the rights
 * and triggers after every restore; also the lock, a restore on a second database, a backup while the shop is working,
 * time and memory with 10,000 items and 100,000 movements, tools/backup.bat, and a backup of an older version.
 * Needs RENCILLE_DB_NAME=rencille_test (the runner installs it and rencille_test_x first).
 */

require __DIR__ . '/lib.php';

use App\Core\AppRights;
use App\Core\Config;
use App\Core\Database;
use App\Core\Installer;
use App\Core\OnceToken;
use App\Core\RestoreLock;
use App\Core\Validator;
use App\Services\BackupService;
use App\Services\CategoryService;
use App\Services\CompatibilityService;
use App\Services\InventoryService;
use App\Services\ItemService;
use App\Services\Refused;
use App\Services\RestoreFailed;
use App\Services\SettingsService;
use App\Services\UserService;

$DB = require_test_mode();
$DB2 = 'rencille_test_x';
$root = root_pdo();
$app = Database::app();
$dir = temp_copy_dir('backup');
putenv("RENCILLE_TEST_DIR=$dir");
ini_set('error_log', "$dir/php-errors.log");   // the simulated failures are logged there, not in storage/logs
$bdir = BackupService::dir();
$b = new BackupService($app, $bdir);
$items = new ItemService($app);
$inv = new InventoryService($app);
$settings = new SettingsService($app);
$uid = (int) (new UserService($app))->create('Rencille Owner', 'owner', test_password())['id'];
// @. in the SQL stands for the test database
$q = static fn(string $sql, string $db = ''): mixed => $root->query(str_replace('@.', '`' . ($db ?: $DB) . '`.', $sql))->fetchColumn();
$list = static fn(string $sql, string $db = ''): array => $root->query(str_replace('@.', '`' . ($db ?: $DB) . '`.', $sql))->fetchAll(PDO::FETCH_COLUMN);
$sub = static fn(string $cat): int => (int) $q("SELECT s.id FROM @.subcategories s JOIN @.categories c ON c.id = s.category_id WHERE c.code = '$cat' ORDER BY s.sort_order LIMIT 1");
$add = static function (string $cat, string $name, string $cap = '100', int $qty = 0, array $more = []) use ($items, $uid, $sub): string {
    $v = new Validator($more + ['name' => $name, 'subcategory_id' => (string) $sub($cat), 'item_code' => '', 'brand' => '', 'model_number' => '', 'unit' => 'pc',
        'capital_price' => $cap, 'retail_price' => '2500', 'opening_qty' => (string) $qty, 'low_stock_level' => '', 'description' => '', 'specifications' => '', 'compatibility_notes' => '', 'confirm_different' => '1']);
    $d = ItemService::readForm($v, true);
    if ($v->errors() !== []) { throw new RuntimeException("$name: " . json_encode($v->errors())); }
    return $items->create($d, $uid)['item_code'];
};
$idOf = static fn(string $code): int => (int) $q("SELECT id FROM @.inventory_items WHERE item_code = '$code'");
$codes = static fn(string $db = ''): array => $list('SELECT item_code FROM @.inventory_items ORDER BY item_code', $db);
$print = static fn(string $db = ''): array => db_fingerprint($root, $db ?: $DB);
$refused = static function (callable $f): string { try { $f(); return ''; } catch (Refused $e) { return $e->getMessage(); } };
$names = static fn(): array => array_column($b->all(), 'name');
$restore = static function (string $name, ?callable $step = null) use ($b): array { try { return $b->restore($name, 'RESTORE', $step); } finally { RestoreLock::release(); } };

/** A child process of $system (the project or a copy of it); returns [its last JSON line decoded, the whole output]. */
$child = static function (array $args, array $env = [], string $system = APP_ROOT): array {
    [, $out] = run_cmd([PHP_BINARY, "$system/tests/phase9-child.php", ...$args], $env);
    $lines = array_values(array_filter(explode("\n", $out), static fn($l) => str_starts_with($l, '{')));
    return [json_decode(end($lines) ?: 'null', true) ?? [], $out];
};
/** The same in the background; returns once it has printed its first line. */
$start = static function (array $args): array {
    $p = proc_open([PHP_BINARY, __DIR__ . '/phase9-child.php', ...$args], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    return [$p, $pipes[1], (string) fgets($pipes[1])];
};
$stop = static function (array $p): void { exec('taskkill /F /PID ' . (int) proc_get_status($p[0])['pid'] . ' 2>NUL'); fclose($p[1]); proc_close($p[0]); };

$n = 0;
/** Saves $text under a valid backup name; $reseal: with a new, correct checksum, as a careful forger would. */
$file = static function (string $text, bool $reseal = false) use ($bdir, &$n): string {
    if ($reseal) {
        $body = substr($text, 0, (int) strrpos($text, '-- RENCILLE-IMS-BACKUP-END'));
        $text = $body . '-- RENCILLE-IMS-BACKUP-END sha256=' . hash('sha256', $body) . "\n";
    }
    $name = sprintf('rencille-uploaded-20200101-%06d.sql', ++$n);
    file_put_contents("$bdir/$name", $text);
    return $name;
};

$ever = [];   // every item code that was ever reserved
$accounts = static fn(array $p): array => array_filter($p, static fn($k) => str_starts_with((string) $k, 'account:'), ARRAY_FILTER_USE_KEY);
$asInstalled = $accounts($print());
/** J8 and D5 after every restore, good or failed: triggers, exact rights, accounts as installed, no reserved code usable again. */
$state = static function (string $when) use (&$ever, $app, $root, $DB, $print, $accounts, $asInstalled, $list, $items, $bdir): void {
    $bad = [];
    foreach (AppRights::check($app, Installer::SCHEMA_TABLES) as $what => [$ok, $detail]) { $ok || $bad[] = "$what: $detail"; }
    $g = AppRights::actualGrants($root, $DB, "{$DB}_app");
    $g['tables'] === AppRights::expectedAppGrants() && $g['database_wide'] === [] && $g['other_tables'] === 0 && $g['global'] === 'USAGE' || $bad[] = 'grants differ';
    $p = $print();
    $accounts($p) === $asInstalled || $bad[] = 'the accounts changed';
    $tr = array_column($p['triggers'], 4, 0);
    count($tr) === 4 && array_unique(array_values($tr)) === ["{$DB}_maint@localhost"] || $bad[] = 'triggers: ' . json_encode($tr);
    foreach ($ever as $code) {
        $items->codeUse($code) !== null || $bad[] = "the form would accept $code";
        try { $app->prepare("INSERT INTO item_codes (code, first_item_name) VALUES (?, 'x')")->execute([$code]); $bad[] = "$code reserved twice"; } catch (PDOException) { }
    }
    array_diff($ever, $list('SELECT code FROM @.item_codes')) === [] || $bad[] = 'reserved codes lost';
    is_file("$bdir/restore-running.json") && $bad[] = 'the marker file is still there';
    glob("$bdir/*.part") === [] || $bad[] = 'unfinished files are left';
    T::check($bad === [], "$when: 4 triggers owned by the maintenance account, rights and accounts exactly as installed, all " . count($ever) . ' codes stay reserved', implode('; ', $bad));
};

// ----------------------------------------------------------------------------------------------------------- data
foreach ([['CP', 'LCD iPhone 11', '1200', 3], ['CP', 'Battery Samsung A12', '300', 0], ['PC', 'RAM 8GB DDR4', '850.50', 4]] as [$c, $name, $cap, $qty]) {
    $ever[] = $add($c, $name, $cap, $qty);
}
$ever[] = $add('PW', 'Typed code item', '5', 1, ['item_code' => 'SPEAKER-01']);
$cs = new CompatibilityService($app);
$apple = $cs->saveBrand(null, 'Apple');
$ip11 = $cs->saveModel(null, $apple, 'iPhone 11', 'A2221, "eleven"');
$cs->addLinks($idOf('CP-00001'), [$ip11], "Note with 'quotes' and \\ backslash");
$NASTY = "It's \"quoted\"; DROP TABLE users; -- \\ \\' \\0 100% _ ₱ ñ 😀 \t tab\r\nnext line\n/*! x */ `back` \x1A\x00 end";
$root->prepare("UPDATE `$DB`.inventory_items SET description = ?, specifications = '' WHERE item_code = 'PC-00001'")->execute([$NASTY]);
$B0 = $b->create();

T::section('J1 the backup file');
$raw = (string) file_get_contents("$bdir/$B0");
$lines = explode("\n", $raw);
T::check(preg_match('/^rencille-backup-\d{8}-\d{6}\.sql$/', $B0) === 1 && $names() === [$B0], 'one file named rencille-backup-<date>-<time>.sql in the backup folder', json_encode($names()));
T::check($lines[0] === '-- RENCILLE-IMS-BACKUP v1 schema=0001' && preg_match('/^-- Made: \d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $lines[1]) === 1, 'header with the format and data version, then when it was made');
$body = substr($raw, 0, (int) strrpos($raw, '-- RENCILLE-IMS-BACKUP-END'));
T::check(end($lines) === '' && $lines[count($lines) - 2] === '-- RENCILLE-IMS-BACKUP-END sha256=' . hash('sha256', $body), 'the last line is the SHA-256 of everything above it');
T::check(stripos($raw, 'TRIGGER') === false && stripos($raw, 'GRANT') === false && stripos($raw, 'CREATE DATABASE') === false && !str_contains($raw, (string) Config::get()['db']['app_password'])
    && !str_contains($raw, (string) Config::get()['db']['maint_password']), 'no triggers, rights, database names or database passwords in it');
T::check($settings->get('last_backup_at') !== '' && str_contains($raw, "'last_backup_at', '" . $settings->get('last_backup_at') . "'"), 'the last backup date is set, also inside the backup');
$info = $b->inspect($B0);
T::check($info['version'] === '0001' && array_keys($info['rows']) === Installer::SCHEMA_TABLES && $info['rows'] === $b->countsNow(), 'the check counts the rows of all 13 tables', json_encode($info));
T::check($b->history()[0]['event'] === 'made' && $b->history()[0]['file'] === $B0, 'the history says it was made');
$found = array_filter(['../config.php', '..\\x', "../backups/$B0", "$B0/../$B0", 'rencille-backup-1.sql', "$B0\0", "$B0\n", 'history.jsonl', 'restore.lock', [$B0], null, strtoupper($B0)], static fn($x) => $b->find($x) !== null);
T::check($b->find($B0)['size'] === strlen($raw) && $found === [], 'only names of the list are found, never a path', json_encode($found));

T::section('J2 change everything, restore: identical, table by table');
$before = $print();
$app->exec("UPDATE inventory_items SET name = 'changed', retail_price = 1 WHERE item_code = 'SPEAKER-01'");
$inv->stockIn($idOf('CP-00001'), ['quantity' => 9, 'unit_cost' => '1300.00', 'reason' => 'purchase', 'reference' => null, 'movement_date' => date('Y-m-d'), 'notes' => null], OnceToken::create(), $uid);
$items->delete($idOf('CP-00002'));
$cs->removeLink($idOf('CP-00001'), $ip11);
$settings->set('business_name', 'Other name');
(new CategoryService($app))->saveSubcategory(null, (int) $q("SELECT id FROM @.categories WHERE code = 'CP'"), 'New subcategory', 99, true);
$root->exec("UPDATE `$DB`.users SET username = 'someone', password_hash = 'x'");
$changed = $print();
$differ = array_filter(array_keys($before), static fn($k) => $before[$k] !== $changed[$k]);
T::check(count($differ) >= 8, 'first ' . count($differ) . ' parts of the database are made different from the backup', implode(', ', $differ));
$r = $restore($B0);
$diff = fingerprint_diff($before, $print());
T::check($diff === '', 'every table (structure, counters, rows), trigger, account and right is exactly as it was when the backup was made', $diff);
T::check($r['codes'] === 0 && $b->find($r['safety'])['kind'] === 'rencille-safety' && $r['made'] === $info['made'], 'a safety backup of the changed data was made first');
T::check($q("SELECT description FROM @.inventory_items WHERE item_code = 'PC-00001'") === $NASTY && $q("SELECT specifications FROM @.inventory_items WHERE item_code = 'PC-00001'") === '',
    'quotes, backslashes, line breaks, symbols, emoji and control characters come back exactly; empty text stays empty');
$state('after the restore');
$restore($r['safety']);
$diff = fingerprint_diff($changed, $print());
T::check($diff === '', 'restoring the safety backup brings the changed data back exactly, so a restore can be undone', $diff);
$restore($B0);

T::section('J7 item codes stay reserved over restores of an old, a newer and the oldest backup');
$ever[] = $add('CP', 'Deleted later');       // CP-00003
$items->delete($idOf('CP-00003'));
$ever[] = $add('CP', 'LCD Oppo A5s');        // CP-00004
$ever[] = $add('PW', 'Typed later', '5', 0, ['item_code' => 'CABLE-9']);
$B1 = $b->create();
$ever[] = $add('CP', 'Realme C11 flex');     // CP-00005, newer than both
$items->delete($idOf('CP-00005'));
$r = $restore($B0);
T::check($r['codes'] === 4 && $codes() === ['CP-00001', 'CP-00002', 'PC-00001', 'SPEAKER-01'], 'oldest backup: its 4 items are back; 4 newer codes were added to the reserved list', json_encode([$r, $codes()]));
T::check($q("SELECT first_item_name FROM @.item_codes WHERE code = 'CP-00005'") === 'Realme C11 flex', 'a kept code still says which item it belonged to');
$state('after the oldest backup');
$ever[] = $next = $add('CP', 'New after restore');
T::check($next === 'CP-00006', "automatic numbering skips every reserved code: $next (the counter in the backup still said 3)");
foreach (['CP-00005', 'cp-00003', 'Cable-9'] as $typed) {
    $msg = '';
    try { $add('CP', "Reuse $typed", '1', 0, ['item_code' => $typed]); } catch (Throwable $e) { $msg = $e->getMessage(); }
    T::check($msg !== '' && $q("SELECT COUNT(*) FROM @.inventory_items WHERE name LIKE 'Reuse%'") == 0, "typing $typed in the item form is refused", $msg);
}
$restore($B1);
$six = ['CABLE-9', 'CP-00001', 'CP-00002', 'CP-00004', 'PC-00001', 'SPEAKER-01'];
T::check($codes() === $six, 'the newer backup on top: its 6 items');
$state('after the newer backup');
$restore($B0);
$state('after the oldest backup again');
$restore($B1);

T::section('J3 bad files are refused before anything is touched');
$before = $print();
$raw = (string) file_get_contents("$bdir/$B1");
$line = static fn(string $start): string => preg_match('/^' . preg_quote($start, '/') . '.*$/m', $raw, $m) === 1 ? $m[0] : throw new RuntimeException("no line $start");
$ahead = static function (string $start, string $new) use ($raw, $line): string { $l = $line($start); return substr_replace($raw, "$new\n$l", (int) strpos($raw, "\n$l") + 1, strlen($l)); };
$users = $line('INSERT INTO `users`');
$create = $line('CREATE TABLE `users`');
$owner = static fn(string $v): string => str_replace($users, str_replace("'owner'", $v, $users), $raw);
$cases = [
    'an empty file' => [$file(''), 'not a RENCILLE backup'],
    'another program\'s file' => [$file("-- MySQL dump 10.13\nCREATE TABLE x (id int);\n"), 'not a RENCILLE backup'],
    'a photo' => [$file("\xFF\xD8\xFF" . random_bytes(5000)), 'not a RENCILLE backup'],
    'cut short in the middle' => [$file(substr($raw, 0, intdiv(strlen($raw), 2))), 'incomplete'],
    'the last line missing' => [$file($body = substr($raw, 0, (int) strrpos($raw, '-- RENCILLE-IMS-BACKUP-END'))), 'incomplete'],
    'something added after the end' => [$file($raw . "DROP TABLE users;\n"), 'incomplete'],
    'one price edited' => [$file(str_replace("'1200.00'", "'1.00'", $raw)), 'damaged or was changed'],
    'the version edited' => [$file(str_replace('schema=0001', 'schema=0000', $raw)), 'unknown data version'],
    'a newer version' => [$file(str_replace('schema=0001', 'schema=0002', $raw), true), 'newer version of the system'],
    'CREATE DATABASE, checksum computed again' => [$file($ahead('DROP TABLE IF EXISTS `price_history`', 'CREATE DATABASE `evil`;'), true), 'not allowed'],
    'USE another database, checksum again' => [$file($ahead('INSERT INTO `users`', 'USE `mysql`;'), true), 'not allowed'],
    'DROP TRIGGER, checksum again' => [$file($ahead('INSERT INTO `users`', 'DROP TRIGGER IF EXISTS `trg_item_codes_no_delete`;'), true), 'not allowed'],
    'GRANT, checksum again' => [$file($ahead('SET FOREIGN_KEY_CHECKS=1', "GRANT ALL ON *.* TO 'x'@'%';"), true), 'not allowed'],
    'another database\'s table' => [$file($ahead('DROP TABLE IF EXISTS `price_history`', 'DROP TABLE IF EXISTS `mysql`.`user`;'), true), 'not allowed'],
    'a table this system does not have' => [$file($ahead('DROP TABLE IF EXISTS `price_history`', 'DROP TABLE IF EXISTS `other`;'), true), 'not allowed'],
    'a comment that MariaDB would run' => [$file($ahead('INSERT INTO `users`', '/*!50003 DROP TABLE users */;'), true), 'not allowed'],
    'a second statement on a data line' => [$file(str_replace($users, $users . ' DROP TRIGGER trg_item_codes_no_delete;', $raw), true), 'other than plain values'],
    'a query instead of a value' => [$file($owner("(SELECT 'x')"), true), 'other than plain values'],
    'a file read by the server instead of a value' => [$file($owner("LOAD_FILE('c:/x')"), true), 'other than plain values'],
    'a value that ends too early' => [$file($owner("'x' OR '1'"), true), 'other than plain values'],
    'a table built differently' => [$file(str_replace('`username` varchar(50)', '`username` varchar(500)', $raw), true), 'not built like'],
    'a table without one of its checks' => [$file(str_replace(', CONSTRAINT `ck_users_singleton` CHECK (`singleton` = 1)', '', $raw), true), 'not built like'],
    'a table missing' => [$file((string) preg_replace('/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO) `price_history`.*\n/m', '', $raw), true), 'tables are missing'],
    'the same table twice' => [$file($ahead('SET FOREIGN_KEY_CHECKS=1', $create), true), 'not allowed'],
    'no date in line 2' => [$file((string) preg_replace('/^-- Made: .*$/m', '-- Made: yesterday', $raw, 1), true), 'line 2'],
];
$count = count($names());
foreach ($cases as $what => [$name, $want]) {
    $one = $refused(static fn() => $b->inspect($name));
    $two = $refused(static fn() => $restore($name));
    $three = $refused(static fn() => $b->addUpload("$bdir/$name"));
    T::check(str_contains($one, $want) && $one === $two && $two === $three, "$what: refused by the page, the restore and the upload", json_encode([$one, $two, $three], JSON_UNESCAPED_UNICODE));
    unlink("$bdir/$name");
}
T::check($print() === $before && count($names()) === $count - count($cases), 'none of them touched anything, and no safety backup was needed', fingerprint_diff($before, $print()));
$up = $b->addUpload("$bdir/$B0");
T::check($b->find($up)['kind'] === 'rencille-uploaded' && sha1_file("$bdir/$up") === sha1_file("$bdir/$B0"), 'a good file is added to the list unchanged');

T::section('J5 without the word RESTORE nothing happens');
$wrong = [];
foreach (['', 'restore', 'RESTORE ', 'RESTORED', 'yes', '1'] as $w) {
    try { $b->restore($B0, $w); $wrong[] = $w; } catch (Refused $e) { $e->field === 'confirm' || $wrong[] = "$w (field)"; }
}
T::check($wrong === [] && $print() === $before, 'empty, small letters, extra characters, other words: refused, nothing changed', json_encode($wrong));
T::check(str_contains($refused(static fn() => $restore('rencille-backup-20000101-000000.sql')), 'does not exist'), 'a backup that does not exist is refused');

T::section('J4 failures half-way: the safety backup is put back, everything is as before');
$ever[] = $add('CP', 'Infinix Hot 10 LCD');   // newer than every backup
$before = $print();
$crash = static fn(string $event, int $i): callable => static function (string $what, int $k) use ($event, $i): void { if ($what === $event && $k === $i) { throw new RuntimeException("simulated failure at $what $k"); } };
$badRow = $file(str_replace($l = $line('INSERT INTO `inventory_items`'), str_replace("'1200.00'", "'-5.00'", $l), $raw), true);
$orphan = $file(str_replace($l = $line('INSERT INTO `item_compatibility`'), (string) preg_replace("/VALUES \\('(\\d+)', '\\d+'/", "VALUES ('$1', '99999'", $l, 1), $raw), true);
$twice = $file($ahead('SET FOREIGN_KEY_CHECKS=1', $line('INSERT INTO `price_history`')), true);
foreach ([
    'a price that the database refuses' => [$badRow, null, 'error 4025'],
    'the same rows twice' => [$twice, null, 'error 1062'],
    'a row that points to nothing' => [$orphan, null, 'points to a missing row'],
    'a failure right after the first table was dropped' => [$B1, $crash('touched', 0), 'simulated'],
    'a failure with every table dropped' => [$B1, $crash('line', 14), 'simulated'],
    'a failure in the middle of the data' => [$B1, $crash('line', 30), 'simulated'],
    'a failure before the triggers' => [$B1, $crash('loaded', 0), 'simulated'],
    'a failure while keeping item codes' => [$B0, $crash('merge', 2), 'simulated'],
    'a failure at the very end' => [$B0, $crash('verified', 0), 'simulated'],
] as $what => [$name, $step, $want]) {
    $got = null;
    try { $restore($name, $step); } catch (RestoreFailed|Refused $e) { $got = $e; }
    $diff = fingerprint_diff($before, $print());
    T::check($got instanceof RestoreFailed && $got->putBack && str_contains($got->getMessage(), $want) && $diff === '' && $b->history()[0]['event'] === 'failed',
        "$what: reported as failed, the data from before is back exactly", ($got === null ? 'no failure' : get_class($got) . ': ' . $got->getMessage()) . "; $diff");
}
$got = null;
try { $restore($B1, $crash('line', 1)); } catch (RestoreFailed $e) { $got = $e; }
T::check($got?->putBack === true && $print() === $before && !is_file("$bdir/restore-running.json"), 'a failure before the first table was dropped: nothing to put back');
$state('after all these failures');
$before = $print();   // (trying out the rights moved the counters)

T::section('J4 the database connection or the program dies half-way: the next page opened puts the data back');
$got = null;
$kill = static function (string $what, int $k) use ($root, $DB): void {
    foreach ($what === 'line' && $k === 25 ? $root->query("SELECT id FROM information_schema.processlist WHERE user = '{$DB}_maint'")->fetchAll(PDO::FETCH_COLUMN) : [] as $id) { $root->exec('KILL ' . (int) $id); }
};
try { $restore($B1, $kill); } catch (RestoreFailed $e) { $got = $e; }
Database::reset();   // this test goes on; its next restore needs a new connection
T::check($got?->putBack === false && is_file("$bdir/restore-running.json") && $b->history()[0]['event'] === 'broken' && $b->find($got->safety) !== null, 'connection lost: reported as not put back yet, with the name of the safety backup',
    $got === null ? 'no failure' : $got->getMessage() . ' ' . var_export($got->putBack, true));
[$res] = $child(['enter']);   // a new page is a new program with new connections
T::check(($res['entered'] ?? null) === true && fingerprint_diff($before, $print()) === '' && $b->history()[0]['event'] === 'put-back', 'the next page: everything is as before', fingerprint_diff($before, $print()));
foreach ([['line', 14, 'with all tables dropped', $B1], ['line', 32, 'in the middle of the data', $B1], ['loaded', 0, 'before the triggers', $B1], ['merge', 1, 'while keeping item codes', $B0]] as [$event, $i, $what, $name]) {
    [, $out] = $child(['restore', $name, $event, (string) $i]);
    $broken = is_file("$bdir/restore-running.json") && fingerprint_diff($before, $print()) !== '';
    [$res] = $child(['enter']);
    $diff = fingerprint_diff($before, $print());
    T::check(str_contains($out, "killed at $event $i") && $broken && ($res['entered'] ?? null) === true && $diff === '', "process killed by Windows $what: the data was broken; the next page put it back exactly",
        "$out; broken: " . var_export($broken, true) . '; ' . json_encode($res) . "; $diff");
}
$child(['restore', $B1, 'line', '14']);
file_put_contents("$bdir/restore-running.json", '');   // the power cut also damaged the note
[$res] = $child(['enter']);
T::check(($res['entered'] ?? null) === true && fingerprint_diff($before, $print()) === '', 'also when the note about the running restore is unreadable (the newest safety backup is used)', fingerprint_diff($before, $print()));
$state('after all these crashes');

T::section('no page works while a restore runs, and no restore starts while a page works');
$seen = [];
$restore($B1, static function (string $what) use ($child, &$seen): void { if ($what === 'loaded') { $seen = $child(['enter'])[0]; } });
T::check($seen === ['entered' => false], 'another page during a restore is turned away', json_encode($seen));
$before = $print();
$p = $start(['hold']);
$t = microtime(true);
$msg = $refused(static fn() => $restore($B0));
T::check(str_contains($p[2], '"held":true') && str_contains($msg, 'still working') && $print() === $before && microtime(true) - $t > 14, sprintf('a page still working: the restore waits %.0f seconds, then does not start', microtime(true) - $t), $p[2] . $msg);
$stop($p);
T::check(isset($restore($B0)['safety']), 'after that page has ended it works');
$restore($B1);

T::section('tools\\backup.bat: a backup without logging in');
$bat = static fn(array $env = []): array => run_cmd(['cmd.exe', '/c', str_replace('/', '\\', APP_ROOT . '/tools/backup.bat')], $env + ['RENCILLE_NO_PAUSE' => '1']);
$count = count($names());
[$rc, $out] = $bat();
$made = preg_match('/(rencille-backup-\d{8}-\d{6}\.sql)/', $out, $m) === 1 ? $m[1] : '';
T::check($rc === 0 && str_contains($out, 'Backup made:') && count($names()) === $count + 1 && $b->inspect($made)['rows'] === $b->countsNow(), "exit $rc, says where the file is, and the file is complete", $out);
$p = $start(['alone']);
[$rc, $out] = $bat();
T::check($rc === 1 && str_contains($out, 'being restored right now'), "during a restore: exit $rc, not made", $p[2] . $out);
$stop($p);
if (!is_file(APP_ROOT . '/app/config.php')) {
    [$rc, $out] = $bat(['RENCILLE_DB_NAME' => null, 'RENCILLE_TEST_DIR' => null]);
    T::check($rc === 1 && str_contains($out, 'not set up yet'), "before setup: exit $rc, says so", $out);
}

T::section('deleting a backup');
$b->delete($up);
T::check($b->find($up) === null && !is_file("$bdir/$up") && $b->history()[0]['event'] === 'deleted' && str_contains($refused(static fn() => $b->delete($up)), 'does not exist'), 'the file is gone, the history says so, a second time is refused');

T::section("a restore on a second test database reproduces the original exactly");
$dir2 = temp_copy_dir('backup2');
$env2 = ['RENCILLE_DB_NAME' => $DB2, 'RENCILLE_TEST_DIR' => $dir2];
mkdir("$dir2/backups");
$B2 = $b->create();
copy("$bdir/$B2", "$dir2/backups/$B2");
$data = static fn(array $p): array => array_filter($p, static fn($k) => str_starts_with((string) $k, 'create:') || str_starts_with((string) $k, 'rows:'), ARRAY_FILTER_USE_KEY);
$theirs = $accounts($print($DB2));
[$res, $out] = $child(['restore', $B2], $env2);
$diff = fingerprint_diff($data($print()), $data($print($DB2)));
T::check(isset($res['made']) && $diff === '', 'structure, counters and rows of all 13 tables are identical in both databases', "$out; $diff");
T::check($accounts($print($DB2)) === $theirs && array_unique(array_column($print($DB2)['triggers'], 4)) === ["{$DB2}_maint@localhost"], 'the second database keeps its own accounts, passwords and rights; its triggers belong to its own maintenance account');

T::section('10,000 items and 100,000 movements, with the shop working during the backup');
$subs = $list('SELECT id FROM @.subcategories WHERE is_active = 1 ORDER BY id');
$root->exec("USE `$DB`");
$root->exec('CREATE TEMPORARY TABLE perf_subs (n INT PRIMARY KEY, sid INT UNSIGNED NOT NULL)');
foreach ($subs as $k => $sid) { $root->exec('INSERT INTO perf_subs VALUES (' . (int) $k . ', ' . (int) $sid . ')'); }
$ns = count($subs);
$root->exec("INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, capital_price, retail_price, quantity, description)
             SELECT CONCAT('PF-', LPAD(seq, 5, '0')), CONCAT('Perf item ', seq), CONCAT('perfitem', seq), SHA2(CONCAT('perf|', seq), 256),
                    (SELECT sid FROM perf_subs WHERE n = seq % $ns), 100, 150, 10, REPEAT('Good condition, tested. ', 8) FROM seq_1_to_10000");
$root->exec("INSERT INTO price_history (item_id, new_capital_price, new_retail_price, source, user_id) SELECT id, capital_price, retail_price, 'initial', $uid FROM inventory_items WHERE item_code LIKE 'PF-%'");
$root->exec("INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, movement_date, user_id)
             SELECT i.id, IF(s.seq = 1, 'opening', 'stock_in'), IF(s.seq = 1, 'initial_stock', 'purchase'), 1, s.seq - 1, s.seq, 100, CURDATE(), $uid
               FROM inventory_items i JOIN seq_1_to_10 s WHERE i.item_code LIKE 'PF-%' ORDER BY s.seq, i.id");
$was = (int) $q('SELECT COUNT(*) FROM @.stock_movements');
$p = $start(['write', "$dir/stop"]);
[$made, $out] = $child(['create']);
$now = (int) $q('SELECT COUNT(*) FROM @.stock_movements');
touch("$dir/stop");
$wrote = json_decode((string) stream_get_contents($p[1]), true);
fclose($p[1]);
proc_close($p[0]);
T::check(isset($made['name']) && str_contains($p[2], 'started'), "backup of $was movements: {$made['seconds']} s, {$made['mb']} MB of memory, file " . file_size((int) filesize("$bdir/{$made['name']}")), $out);
copy("$bdir/{$made['name']}", "$dir2/backups/{$made['name']}");
[$res, $out] = $child(['restore', $made['name']], $env2);
$in = (int) $q('SELECT COUNT(*) FROM @.stock_movements', $DB2);
printf("timing: backup %.1f s / %d MB, restore %.1f s / %d MB\n", $made['seconds'], $made['mb'], $res['seconds'] ?? 0, $res['mb'] ?? 0);
T::check(isset($res['made']) && $res['seconds'] < 120 && $res['mb'] <= 128 && $made['mb'] <= 64, 'restored on the second database in ' . ($res['seconds'] ?? '?') . ' s with ' . ($res['mb'] ?? '?') . ' MB of memory', $out);
T::check($in >= $was && $now > $in, 'the shop booked ' . ($now - $in) . ' movements after the moment of the backup and before the file was finished; none of them is in it', json_encode([$was, $in, $now, $wrote]));
T::check((int) $q('SELECT COUNT(*) FROM @.inventory_items i WHERE i.quantity <> (SELECT COALESCE(SUM(m.quantity_change), 0) FROM @.stock_movements m WHERE m.item_id = i.id)', $DB2) === 0
    && (int) $q('SELECT COUNT(*) FROM @.inventory_items', $DB2) === 10006, 'the backup is one consistent moment: every one of the 10,006 quantities equals the sum of its movements', json_encode($wrote));

T::section('a backup of an older version is brought up to date (a project copy with a test-only update 0002)');
$copy = temp_copy_dir('version');
copy_project(APP_ROOT, $copy, true);
file_put_contents("$copy/database/migrations/0002_zz_test.sql", "ALTER TABLE phone_brands ADD COLUMN zz_test VARCHAR(10) NOT NULL DEFAULT 'new';\nINSERT INTO schema_migrations (version) VALUES ('0002');\n");
[$rc, $out] = run_installer($copy, $DB2);
$auto = glob("$copy/storage/backups/before-upgrade-*.sql") ?: [];
T::check($rc === 0 && str_contains($out, 'Backed up the 10006 item(s)') && str_contains($out, 'Applied update 0002.') && count($auto) === 1, 'setup makes a backup before it updates a database that holds items', $out);
T::check($q('SELECT MIN(zz_test) FROM @.phone_brands', $DB2) === 'new', 'the update was applied');
[$res, $out] = $child(['restore', $B2], $env2);
T::check(str_contains($res['refused'] ?? '', 'not the same version'), 'the older system files refuse to restore into the updated database', $out);
copy($auto[0] ?? '', "$dir2/backups/" . basename($auto[0] ?? ''));
[$res, $out] = $child(['restore', basename($auto[0] ?? '')], $env2, $copy);
T::check(isset($res['made']) && (int) $q('SELECT COUNT(*) FROM @.inventory_items', $DB2) === 10006, 'the backup that setup made can be restored', $out);
[$res, $out] = $child(['restore', $B2], $env2, $copy);
$x = static fn(): array => [$list('SELECT version FROM @.schema_migrations ORDER BY version', $DB2), $q('SELECT MIN(zz_test) FROM @.phone_brands', $DB2), $codes($DB2)];
T::check(isset($res['made']) && $x() === [['0001', '0002'], 'new', $six], 'a backup from before the update is restored, then the update is applied to it', $out . json_encode($x()));
$before = $print($DB2);
[, $out] = $child(['restore', $B2, 'loaded', '0'], $env2, $copy);
$broken = $print($DB2) !== $before;
[$res, $o2] = $child(['enter'], $env2, $copy);
T::check(str_contains($out, 'killed at loaded') && $broken && ($res['entered'] ?? null) === true && fingerprint_diff($before, $print($DB2)) === '', 'killed before the update was applied: the next page puts everything back', $out . $o2 . fingerprint_diff($before, $print($DB2)));
RestoreLock::release();
$was = $accounts($print());
[, $out] = $child(['restore', $B2, 'loaded', '0']);
[$res, $o2] = $child(['enter'], [], $copy);
T::check(str_contains($out, 'killed at loaded') && ($res['entered'] ?? null) === true && $list('SELECT version FROM @.schema_migrations ORDER BY version') === ['0001', '0002']
    && $q('SELECT MIN(zz_test) FROM @.phone_brands') === 'new' && (int) $q('SELECT COUNT(*) FROM @.inventory_items') === 10006 && $accounts($print()) === $was, 'killed, then the system files were updated: the data is put back and updated as well', $out . $o2);
T::done();
