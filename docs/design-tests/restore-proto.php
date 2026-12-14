<?php
// Prototype of the planned install grants + backup/restore procedure (DATABASE.md Sections 5.3 and 8),
// used only to test the design before Phase 2. Uses its own throwaway database and accounts and
// removes them at the end. Never touches any other database.
declare(strict_types=1);

const DB = 'rencille_rtest';
const APP = 'rencille_rt_app';
const MAINT = 'rencille_rt_maint';
const SCHEMA_VERSION = '0001';
const TABLES = ['schema_migrations', 'users', 'login_attempts', 'system_settings', 'categories', 'subcategories',
    'item_codes', 'inventory_items', 'phone_brands', 'phone_models', 'item_compatibility', 'stock_movements', 'price_history'];
const TRIGGERS = ['trg_items_reserve_code', 'trg_items_code_fixed', 'trg_item_codes_no_update', 'trg_item_codes_no_delete'];
const OPTS = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];

$pass = $fail = 0;
function check(bool $ok, string $what): void {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
}
function split_sql(string $sql): array {
    $out = []; $buf = ''; $delim = ';';
    foreach (preg_split('/\R/', $sql) as $line) {
        if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', $line, $m)) { $delim = $m[1]; continue; }
        if ($buf === '' && preg_match('/^\s*(--.*)?$/', $line)) continue;
        $buf .= $line . "\n";
        if (str_ends_with(rtrim($line), $delim)) { $out[] = substr(rtrim($buf), 0, -strlen($delim)); $buf = ''; }
    }
    return $out;
}
function connect(string $user, string $pw, ?string $db = DB): PDO {
    $opts = OPTS + [(class_exists('Pdo\Mysql') ? Pdo\Mysql::ATTR_MULTI_STATEMENTS : PDO::MYSQL_ATTR_MULTI_STATEMENTS) => false];
    $p = new PDO('mysql:host=127.0.0.1;charset=utf8mb4' . ($db ? ";dbname=$db" : ''), $user, $pw, $opts);
    $p->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY'");
    $p->exec("SET time_zone = '+08:00'");
    return $p;
}

// ---------------------------------------------------------------- install (as install-db.php will)
$root = connect('root', '', null);
$appPw = bin2hex(random_bytes(16)); $maintPw = bin2hex(random_bytes(16));
// Never delete what this script did not create: if its database or accounts already exist, stop (exit 3).
if ((int) $root->query("SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '" . DB . "'")->fetchColumn()
    + (int) $root->query("SELECT COUNT(*) FROM mysql.user WHERE User IN ('" . APP . "', '" . MAINT . "')")->fetchColumn() > 0) {
    echo 'NAME COLLISION: database ' . DB . ' or account ' . APP . ' / ' . MAINT . " already exists and was not created by this run. Nothing was deleted.\n";
    exit(3);
}
$root->exec('CREATE DATABASE ' . DB . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$root->exec("CREATE USER '" . MAINT . "'@'localhost' IDENTIFIED BY '$maintPw'");
$root->exec("CREATE USER '" . APP . "'@'localhost' IDENTIFIED BY '$appPw'");
$root->exec('GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES, TRIGGER ON ' . DB . ".* TO '" . MAINT . "'@'localhost'");
$maint = connect(MAINT, $maintPw);   // schema runs as maint, so the triggers' DEFINER is maint
foreach (['schema-draft.sql', 'seed-draft.sql'] as $f) foreach (split_sql(file_get_contents(__DIR__ . "/$f")) as $s) $maint->exec($s);
// the app account's rights come from the installer's explicit, fail-closed allowlist (shared file)
require __DIR__ . '/app-rights.php';
$allow = array_keys(APP_TABLE_RIGHTS); sort($allow); $known = TABLES; sort($known);
if ($allow !== $known) { echo "allowlist and table list differ\n"; exit(1); }
grant_app_rights($root, DB, APP);
$app = connect(APP, $appPw);

// ---------------------------------------------------------------- app-side helpers (as ItemService will)
$app->exec("INSERT INTO users (username, full_name, password_hash) VALUES ('owner', 'Owner', 'x')");
function sub_of(PDO $app, string $catCode): int {
    return (int) $app->query("SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = '$catCode' ORDER BY s.sort_order LIMIT 1")->fetchColumn();
}
/** Creates an item with a typed code, or the next free auto code when $code is null. Returns the code. */
function create_item(PDO $app, ?string $code, string $name, string $catCode, int $qty = 0): string {
    $app->beginTransaction();
    try {
        if ($code === null) {
            $cat = $app->query("SELECT id, code, next_item_no FROM categories WHERE code = '$catCode' FOR UPDATE")->fetch();
            $n = (int) $cat['next_item_no'];
            $taken = $app->prepare('SELECT 1 FROM item_codes WHERE code = ?');
            do { $code = sprintf('%s-%05d', $cat['code'], $n++); $taken->execute([$code]); } while ($taken->fetchColumn());
            $app->prepare('UPDATE categories SET next_item_no = ? WHERE id = ?')->execute([$n, $cat['id']]);
        }
        $app->prepare('INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, capital_price, retail_price, quantity)
                       VALUES (?, ?, ?, ?, ?, 100, 150, ?)')
            ->execute([strtoupper($code), $name, preg_replace('/[^a-z0-9]/', '', strtolower($name)), hash('sha256', $code . $name), sub_of($app, $catCode), $qty]);
        $id = (int) $app->lastInsertId();
        $app->prepare("INSERT INTO price_history (item_id, new_capital_price, new_retail_price, source, user_id) VALUES (?, 100, 150, 'initial', 1)")->execute([$id]);
        if ($qty > 0) {
            $app->prepare("INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, movement_date, user_id)
                           VALUES (?, 'opening', 'initial_stock', ?, 0, ?, 100, CURDATE(), 1)")->execute([$id, $qty, $qty]);
        }
        $app->commit();
        return strtoupper($code);
    } catch (Throwable $e) { $app->rollBack(); throw $e; }
}
/** D4 delete: only the opening entry may exist; removes it, then the item (price rows and links cascade). */
function delete_item(PDO $app, string $code): void {
    $app->beginTransaction();
    $id = (int) $app->query("SELECT id FROM inventory_items WHERE item_code = '$code'")->fetchColumn();
    $app->exec("DELETE FROM stock_movements WHERE item_id = $id AND movement_type = 'opening'");
    $app->exec("DELETE FROM inventory_items WHERE id = $id");
    $app->commit();
}

// ---------------------------------------------------------------- backup (as BackupService will; runs as the app account)
function backup(PDO $app): string {
    $lines = ['SET FOREIGN_KEY_CHECKS=0;'];
    foreach (array_reverse(TABLES) as $t) $lines[] = "DROP TABLE IF EXISTS `$t`;";
    foreach (TABLES as $t) {
        $create = $app->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
        $lines[] = preg_replace('/\s*\R\s*/', ' ', $create) . ';';
        foreach ($app->query("SELECT * FROM `$t`") as $row) {
            $vals = array_map(fn($v) => $v === null ? 'NULL' : $app->quote((string) $v), array_values($row));
            $lines[] = "INSERT INTO `$t` (`" . implode('`, `', array_keys($row)) . '`) VALUES (' . implode(', ', $vals) . ');';
        }
    }
    $lines[] = 'SET FOREIGN_KEY_CHECKS=1;';
    $body = implode("\n", $lines) . "\n";
    return "-- RENCILLE-IMS-BACKUP v1 schema=" . SCHEMA_VERSION . "\n" . $body . '-- RENCILLE-IMS-BACKUP-END sha256=' . hash('sha256', $body) . "\n";
}

// ---------------------------------------------------------------- restore (as BackupService will)
final class RestoreRefused extends RuntimeException {}
final class RestoreFailed extends RuntimeException {}

/** Checks the whole file before anything is touched. Returns the statements. */
function validate_backup(string $file): array {
    $lines = explode("\n", rtrim($file, "\n"));
    if (count($lines) < 3 || !preg_match('/^-- RENCILLE-IMS-BACKUP v1 schema=(\d{4})$/', $lines[0], $m)) throw new RestoreRefused('not a Rencille backup');
    if ($m[1] > SCHEMA_VERSION) throw new RestoreRefused('backup is from a newer version');
    if (!preg_match('/^-- RENCILLE-IMS-BACKUP-END sha256=([0-9a-f]{64})$/', end($lines), $e)) throw new RestoreRefused('backup is incomplete (no end marker)');
    $stmts = array_slice($lines, 1, -1);
    if (!hash_equals($e[1], hash('sha256', implode("\n", $stmts) . "\n"))) throw new RestoreRefused('backup is damaged or was edited (checksum)');
    $tables = implode('|', TABLES);
    foreach ($stmts as $s) {
        if (!preg_match("/^(SET FOREIGN_KEY_CHECKS=[01];|DROP TABLE IF EXISTS `($tables)`;|CREATE TABLE `($tables)` \\(.*;|INSERT INTO `($tables)` \\(.*\\);)$/", $s)) {
            throw new RestoreRefused('statement not allowed: ' . substr($s, 0, 40));
        }
    }
    return $stmts;
}
function load(PDO $maint, array $stmts, ?callable $hook = null): void {
    try { foreach ($stmts as $i => $s) { if ($hook) $hook('line', $i); $maint->exec(rtrim($s, ';')); } }
    finally { $maint->exec('SET FOREIGN_KEY_CHECKS=1'); }
}
function create_triggers(PDO $maint): void {   // always from the system's own schema, never from the backup
    foreach (TRIGGERS as $t) $maint->exec("DROP TRIGGER IF EXISTS $t");
    foreach (split_sql(file_get_contents(__DIR__ . '/schema-draft.sql')) as $s) if (str_starts_with($s, 'CREATE TRIGGER')) $maint->exec($s);
}
function merge_codes(PDO $maint, array $codes, ?callable $hook = null): void {
    $ins = $maint->prepare('INSERT IGNORE INTO item_codes (code, first_item_name, reserved_at) VALUES (?, ?, ?)');
    foreach ($codes as $i => $c) { if ($hook) $hook('merge', $i); $ins->execute([$c['code'], $c['first_item_name'], $c['reserved_at']]); }
}
function verify(PDO $maint, array $codesBefore): void {
    $trg = $maint->query("SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema = '" . DB . "' AND definer = '" . MAINT . "@localhost'")->fetchAll(PDO::FETCH_COLUMN);
    if (count(array_intersect(TRIGGERS, $trg)) !== 4) throw new RuntimeException('code triggers missing after restore');
    if ($maint->query('SELECT COUNT(*) FROM inventory_items i LEFT JOIN item_codes c ON c.code = i.item_code WHERE c.code IS NULL')->fetchColumn() > 0) throw new RuntimeException('unregistered item code');
    $now = array_flip($maint->query('SELECT code FROM item_codes')->fetchAll(PDO::FETCH_COLUMN));
    foreach ($codesBefore as $c) if (!isset($now[$c['code']])) throw new RuntimeException("code {$c['code']} lost");
}
function restore(PDO $app, PDO $maint, string $file, ?callable $hook = null): void {
    $stmts = validate_backup($file);                                   // 1. refuse bad files untouched
    $codesBefore = $app->query('SELECT * FROM item_codes')->fetchAll(); // 3. current registry
    $safety = validate_backup(backup($app));                           // 2. safety backup
    try {
        load($maint, $stmts, $hook);                                   // 4. tables + data
        if ($hook) $hook('before_triggers', 0);
        create_triggers($maint);                                       // 5. triggers from schema.sql
        merge_codes($maint, $codesBefore, $hook);                      // 6. merge codes back
        verify($maint, $codesBefore);                                  // 7. verify
    } catch (Throwable $e) {
        load($maint, $safety);                                         // 8. put the safety backup back
        create_triggers($maint);
        merge_codes($maint, $codesBefore);
        verify($maint, $codesBefore);
        throw new RestoreFailed('restore failed, safety backup put back: ' . $e->getMessage(), 0, $e);
    }
}

/**
 * Recomputes the end-marker checksum after editing statements. The checksum is not a signature:
 * anyone who edits a backup can recompute it. These tests use that to reach the checks behind it
 * (statement allowlist, database rules, one statement per call).
 */
function rebuild(array $lines): string {
    $body = implode("\n", array_slice($lines, 1, -1)) . "\n";
    return $lines[0] . "\n" . $body . '-- RENCILLE-IMS-BACKUP-END sha256=' . hash('sha256', $body) . "\n";
}

// ---------------------------------------------------------------- checks used by the scenarios
function fingerprint(PDO $maint): string {
    $parts = [];
    foreach (TABLES as $t) $parts[$t] = $maint->query("SELECT * FROM `$t` ORDER BY 1, 2")->fetchAll();
    $parts['triggers'] = $maint->query("SELECT trigger_name, action_statement, definer FROM information_schema.triggers WHERE trigger_schema = '" . DB . "' ORDER BY 1")->fetchAll();
    return hash('sha256', json_encode($parts));
}
$everReserved = [];
function codes(PDO $p): array { return $p->query('SELECT code FROM item_codes ORDER BY code')->fetchAll(PDO::FETCH_COLUMN); }
function items(PDO $p): array { return $p->query('SELECT item_code FROM inventory_items ORDER BY item_code')->fetchAll(PDO::FETCH_COLUMN); }
function triggers_ok(PDO $p): bool {
    $t = $p->query("SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema = '" . DB . "' AND definer = '" . MAINT . "@localhost'")->fetchAll(PDO::FETCH_COLUMN);
    return count(array_intersect(TRIGGERS, $t)) === 4 && count($t) === 4;
}
function no_code_reusable(PDO $app, array $everReserved): bool {
    foreach ($everReserved as $c) {
        foreach ([$c, strtolower($c)] as $try) {
            try { create_item($app, $try, "Reuse attempt $try", 'CP'); return false; }
            catch (PDOException $e) { if ($e->errorInfo[1] !== 1062 && $e->errorInfo[1] !== 4025) return false; }
        }
    }
    return true;
}
/** Full rights check of rencille_app (app-rights.php), and proof that the check itself leaves no trace. */
$rights = function (string $label) use ($app, $maint, $root) {
    $before = fingerprint($maint);
    foreach (app_rights_check($app, TABLES) as $what => [$good, $detail]) check($good, "$label: $what" . ($good ? '' : " -- $detail"));
    check(actual_app_grants($root, DB, APP)['tables'] === expected_app_grants(), "$label: app grants still exactly the allowlist (table rights survived DROP/CREATE)");
    check(fingerprint($maint) === $before, "$label: rights test left no trace (all its data rolled back)");
};
$state = function (string $label) use ($app, $maint, &$everReserved, $rights) {
    check(triggers_ok($maint), "$label: all 4 triggers present, DEFINER " . MAINT);
    check(array_diff($everReserved, codes($maint)) === [], "$label: every code ever reserved is still reserved (" . count($everReserved) . ' codes)');
    check(no_code_reusable($app, $everReserved), "$label: none of them can be used for a new item (also tried in lower case)");
    $rights($label);
};

try {
    echo "== Grants and DEFINER\n";
    $rights('after install');
    check(triggers_ok($maint), 'the 4 triggers exist with DEFINER ' . MAINT);
    $everReserved[] = create_item($app, null, 'iPhone 11 LCD', 'CP', 3);
    check(codes($maint) === ['CP-00001'], 'app account can create an item; the trigger (running as its DEFINER) reserved CP-00001');
    $everReserved[] = create_item($app, null, 'Oppo A5s Battery', 'CP', 2);
    $everReserved[] = create_item($app, 'pw-00100', 'TP-Link Router', 'PW', 1);   // typed in lower case, saved in capitals
    check(items($maint) === ['CP-00001', 'CP-00002', 'PW-00100'], 'typed lower-case code saved as PW-00100');

    echo "== Backups\n";
    $B0 = backup($app);                                  // after 3 items
    foreach (['Samsung A12 LCD', 'Vivo Y12 Battery', 'Realme C11 Flex'] as $n) $everReserved[] = create_item($app, null, $n, 'CP');   // CP-00003..05
    $everReserved[] = create_item($app, null, 'Kingston 8GB DDR4', 'PC', 4);       // PC-00001
    $everReserved[] = create_item($app, 'X-100', 'Hand-coded test item', 'CCTV');   // typed code
    delete_item($app, 'CP-00003'); delete_item($app, 'CP-00005'); delete_item($app, 'X-100');
    $B1 = backup($app);                                  // after the deletes
    $everReserved[] = create_item($app, null, 'Xiaomi Redmi 9 LCD', 'CP');         // CP-00006
    delete_item($app, 'CP-00006');
    echo '  codes reserved now: ' . implode(', ', codes($maint)) . "\n  items now: " . implode(', ', items($maint)) . "\n";

    echo "== Scenario 1: restore B0, taken before 5 of the codes existed (3 of them deleted since)\n";
    restore($app, $maint, $B0);
    check(items($maint) === ['CP-00001', 'CP-00002', 'PW-00100'], 'items are back to the backup: CP-00001, CP-00002, PW-00100');
    check(codes($maint) === ['CP-00001', 'CP-00002', 'CP-00003', 'CP-00004', 'CP-00005', 'CP-00006', 'PC-00001', 'PW-00100', 'X-100'], '6 codes the backup never knew were merged back');
    check($maint->query("SELECT first_item_name FROM item_codes WHERE code = 'CP-00005'")->fetchColumn() === 'Realme C11 Flex', 'merged codes keep their original item name');
    $state('after restore of B0');
    $next = create_item($app, null, 'Huawei Y6 LCD', 'CP'); $everReserved[] = $next;
    check($next === 'CP-00007', "auto code after restore skips every reserved code: got $next (counter in the backup still said 3)");

    echo "== Scenario 2: restore B1 (newer backup) on top\n";
    restore($app, $maint, $B1);
    check(items($maint) === ['CP-00001', 'CP-00002', 'CP-00004', 'PC-00001', 'PW-00100'], 'items as in B1');
    check(in_array('CP-00007', codes($maint), true), 'CP-00007, reserved after B1 was made, stays reserved');
    $state('after restore of B1');

    echo "== Scenario 3: restore B0 again (oldest) - repeated restores never release codes\n";
    restore($app, $maint, $B0);
    $state('after second restore of B0');

    echo "== Scenario 4: failures midway - the database must end exactly as before the restore\n";
    $everReserved[] = create_item($app, null, 'Infinix Hot 10 LCD', 'CP');          // CP-00008, newer than every backup
    $before = fingerprint($maint);
    $cases = [
        'damaged row in the middle of the data (passes the checks, fails in the database)' => [
            (function () use ($B1) {   // a CHECK violation inside inventory_items, with a valid checksum
                $l = explode("\n", rtrim($B1, "\n"));
                foreach ($l as $i => $s) if (str_starts_with($s, 'INSERT INTO `inventory_items`')) { $l[$i] = preg_replace("/'100\\.00'/", "'-5.00'", $s, 1); break; }
                $body = implode("\n", array_slice($l, 1, -1)) . "\n";
                return $l[0] . "\n" . $body . '-- RENCILLE-IMS-BACKUP-END sha256=' . hash('sha256', $body) . "\n";
            })(), null],
        'second statement smuggled into an INSERT line (valid checksum)' => [(function () use ($B1) {
                $l = explode("
", rtrim($B1, "
"));
                foreach ($l as $i => $s) if (str_starts_with($s, 'INSERT INTO `users`')) { $l[$i] = $s . ' DROP TRIGGER IF EXISTS trg_item_codes_no_delete; INSERT INTO `users` (`id`) VALUES (9);'; break; }
                return rebuild($l);
            })(), null],
        'failure after half the statements (tables already dropped)' => [$B1, function ($p, $i) { if ($p === 'line' && $i === 40) throw new RuntimeException('simulated crash at statement 40'); }],
        'failure after the data loaded, before the triggers were re-created' => [$B1, function ($p) { if ($p === 'before_triggers') throw new RuntimeException('simulated crash before triggers'); }],
        'failure while merging codes back (after 3 of them)' => [$B0, function ($p, $i) { if ($p === 'merge' && $i === 3) throw new RuntimeException('simulated crash during merge'); }],
    ];
    foreach ($cases as $name => [$file, $hook]) {
        try { restore($app, $maint, $file, $hook); check(false, "$name: restore should have failed"); }
        catch (RestoreFailed $e) { check(true, "$name: reported as failed, safety backup put back"); }
        check(fingerprint($maint) === $before, "$name: every table, row and trigger identical to before the restore");
        $state("after failed restore ($name)");
    }

    echo "== Scenario 5: bad files are refused before anything is touched\n";
    $trunc = implode("\n", array_slice(explode("\n", $B1), 0, 30)) . "\n";
    $tampered = str_replace('Kingston 8GB DDR4', 'Kingston 16GB DDR4', $B1);
    $newer = preg_replace('/schema=0001/', 'schema=0002', $B1, 1);
    $withTrigger = (function () use ($B1) {
        $l = explode("\n", rtrim($B1, "\n"));
        array_splice($l, 2, 0, ['DROP TRIGGER IF EXISTS `trg_item_codes_no_delete`;']);
        $body = implode("\n", array_slice($l, 1, -1)) . "\n";
        return $l[0] . "\n" . $body . '-- RENCILLE-IMS-BACKUP-END sha256=' . hash('sha256', $body) . "\n";
    })();
    $l = explode("\n", rtrim($B1, "\n")); array_splice($l, 2, 0, ['USE `unrelated_guard_fixture`;']); $withUse = rebuild($l);
    $l = explode("\n", rtrim($B1, "\n")); array_splice($l, 2, 0, ['CREATE DATABASE `evil`;']); $withCreateDb = rebuild($l);
    foreach (['truncated file' => $trunc, 'edited file (checksum)' => $tampered, 'newer version' => $newer,
              'file that drops a trigger (valid checksum)' => $withTrigger, 'file with USE another database' => $withUse,
              'file with CREATE DATABASE (valid checksum)' => $withCreateDb, 'not a backup' => "hello\n"] as $name => $bad) {
        try { restore($app, $maint, $bad); check(false, "$name: should be refused"); }
        catch (RestoreRefused $e) { check(fingerprint($maint) === $before, "$name: refused ({$e->getMessage()}), nothing changed"); }
    }

    echo "== Final state\n";
    $state('end of tests');
    echo '  codes reserved: ' . implode(', ', codes($maint)) . "\n  items: " . implode(', ', items($maint)) . "\n";
} catch (Throwable $e) {
    $fail++; echo 'UNEXPECTED: ' . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
} finally {   // removes only what this run created (it verified above that none of these names existed)
    $app = $maint = null;
    $root->exec('DROP DATABASE IF EXISTS ' . DB);
    foreach ([APP, MAINT] as $u) $root->exec("DROP USER IF EXISTS '$u'@'localhost'");
    echo "PASSED $pass  FAILED $fail\ncleaned up: " . $root->query("SELECT COUNT(*) FROM mysql.user WHERE User IN ('" . APP . "', '" . MAINT . "')")->fetchColumn() . ' of its accounts, '
        . $root->query("SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '" . DB . "'")->fetchColumn() . " of its databases left\n";
}
exit($fail ? 1 : 0);
