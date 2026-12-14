<?php
declare(strict_types=1);

/*
 * Proves a test run changes nothing outside its own registered resources. Read-only.
 *
 *   php tests/server-guard.php snapshot <file>         save the state of the whole server: every database except
 *                                                      the server's own (information_schema, performance_schema,
 *                                                      sys, mysql) and every account with its rights
 *   php tests/server-guard.php compare <file>          exit 0 if the server is exactly as in <file>, else 1 (says what)
 *   php tests/server-guard.php db-state <db>           prints "absent" or "present <sha256>" for one database
 *   php tests/server-guard.php compare-db <db> <state> exit 0 if <db> is still in <state>, else 1:
 *                                                      present -> must be unchanged; absent -> must still be absent
 *
 * The 'mysql' system database is represented by what matters in it: every account (CREATE USER incl.
 * password hash, and GRANTS) and the full privilege tables (db, tables_priv, columns_priv, procs_priv,
 * proxies_priv, roles_mapping) - so server-wide grants such as XAMPP's "any user" rows are covered too.
 */

require __DIR__ . '/lib.php';

const SYSTEM_SCHEMAS = ['information_schema', 'performance_schema', 'sys', 'mysql'];
const PRIVILEGE_TABLES = ['db', 'tables_priv', 'columns_priv', 'procs_priv', 'proxies_priv', 'roles_mapping'];

/** Order-independent hash of a result set. */
function rows_hash(PDO $root, string $sql): string
{
    $rows = array_map(static fn(array $r): string => hash('sha256', (string) json_encode($r)), $root->query($sql)->fetchAll(PDO::FETCH_NUM));
    sort($rows);
    return count($rows) . ':' . hash('sha256', implode(',', $rows));
}

/** Fingerprint of one database (structure, every row, triggers, routines, events), or null if absent. */
function db_hash(PDO $root, string $db): ?string
{
    if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $db)) {
        throw new InvalidArgumentException("bad database name '$db'");
    }
    $st = $root->prepare('SELECT default_character_set_name, default_collation_name FROM information_schema.schemata WHERE schema_name = ?');
    $st->execute([$db]);
    $schema = $st->fetch(PDO::FETCH_NUM);
    if ($schema === false) {
        return null;
    }
    $parts = ['schema' => $schema];
    $st = $root->prepare('SELECT table_name, table_type FROM information_schema.tables WHERE table_schema = ? ORDER BY BINARY table_name');
    $st->execute([$db]);
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$t, $type]) {
        $parts["create:$t"] = $root->query("SHOW CREATE TABLE `$db`.`$t`")->fetch(PDO::FETCH_NUM)[1];
        if ($type === 'BASE TABLE') {
            $parts["rows:$t"] = rows_hash($root, "SELECT * FROM `$db`.`$t`");
        }
    }
    foreach ([
        'triggers' => 'SELECT trigger_name, event_manipulation, action_timing, action_statement, definer FROM information_schema.triggers WHERE trigger_schema = ?',
        'routines' => 'SELECT routine_name, routine_type, routine_definition, definer FROM information_schema.routines WHERE routine_schema = ?',
        'events'   => 'SELECT event_name, event_definition, definer, status FROM information_schema.events WHERE event_schema = ?',
    ] as $k => $sql) {
        $st = $root->prepare($sql);
        $st->execute([$db]);
        $r = array_map(static fn(array $x): string => (string) json_encode($x), $st->fetchAll(PDO::FETCH_NUM));
        sort($r);
        $parts[$k] = $r;
    }
    return hash('sha256', (string) json_encode($parts));
}

function server_state(PDO $root): array
{
    $state = ['databases' => [], 'accounts' => [], 'privilege_tables' => []];
    foreach ($root->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN) as $db) {
        if (!in_array(strtolower($db), SYSTEM_SCHEMAS, true)) {
            $state['databases'][$db] = db_hash($root, $db);
        }
    }
    foreach ($root->query('SELECT User, Host FROM mysql.user')->fetchAll(PDO::FETCH_NUM) as [$u, $h]) {
        $acc = $root->quote($u) . '@' . $root->quote($h);
        $parts = [];
        foreach (["SHOW CREATE USER $acc", "SHOW GRANTS FOR $acc"] as $sql) {
            try {
                $parts[] = $root->query($sql)->fetchAll(PDO::FETCH_COLUMN);
            } catch (PDOException $e) {
                $parts[] = 'error ' . ($e->errorInfo[1] ?? '?');
            }
        }
        $state['accounts']["$u@$h"] = hash('sha256', (string) json_encode($parts));
    }
    foreach (PRIVILEGE_TABLES as $t) {
        $state['privilege_tables'][$t] = rows_hash($root, "SELECT * FROM mysql.`$t`");
    }
    ksort($state['databases']);
    ksort($state['accounts']);
    return $state;
}

function describe_diff(array $before, array $now): array
{
    $out = [];
    foreach (['databases' => 'database', 'accounts' => 'account', 'privilege_tables' => 'privilege table mysql.'] as $k => $label) {
        foreach (array_unique(array_merge(array_keys($before[$k]), array_keys($now[$k]))) as $name) {
            $a = $before[$k][$name] ?? '(absent)';
            $b = $now[$k][$name] ?? '(absent)';
            if ($a !== $b) {
                $out[] = $label . ($k === 'privilege_tables' ? '' : ' ') . $name . ': '
                    . (!array_key_exists($name, $before[$k]) ? 'appeared' : (!array_key_exists($name, $now[$k]) ? 'disappeared' : 'changed'));
            }
        }
    }
    return $out;
}

$cmd = $argv[1] ?? '';
try {
    $root = root_pdo();
    switch ($cmd) {
        case 'snapshot':
            $state = server_state($root);
            file_put_contents($argv[2] ?? throw new InvalidArgumentException('usage: snapshot <file>'), json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            echo 'server snapshot: ' . count($state['databases']) . ' database(s) [' . implode(', ', array_keys($state['databases'])) . '], '
                . count($state['accounts']) . " account(s), privilege tables\n";
            exit(0);
        case 'compare':
            $before = json_decode((string) file_get_contents($argv[2] ?? throw new InvalidArgumentException('usage: compare <file>')), true);
            $diff = describe_diff($before, server_state($root));
            if ($diff === []) {
                echo 'every other database (' . count($before['databases']) . '), every account (' . count($before['accounts']) . ") and the privilege tables: unchanged\n";
                exit(0);
            }
            echo "!!! the server changed outside this run's own resources:\n";
            foreach ($diff as $d) {
                echo "    - $d\n";
            }
            exit(1);
        case 'db-state':
            $h = db_hash($root, $argv[2] ?? throw new InvalidArgumentException('usage: db-state <db>'));
            echo $h === null ? "absent\n" : "present $h\n";
            exit(0);
        case 'compare-db':
            $db = $argv[2] ?? throw new InvalidArgumentException('usage: compare-db <db> <state>');
            $was = trim($argv[3] ?? throw new InvalidArgumentException('usage: compare-db <db> <state>'));
            $h = db_hash($root, $db);
            $now = $h === null ? 'absent' : "present $h";
            if (!preg_match('/^(absent|present [0-9a-f]{64})$/', $was)) {
                echo "!!! $db: no valid 'before' state ('$was')\n";
                exit(1);
            }
            if ($was === $now) {
                echo $now === 'absent' ? "$db: absent before and after the run (not created)\n" : "$db: present and unchanged\n";
                exit(0);
            }
            echo match (true) {
                $was === 'absent' => "!!! $db: did not exist before the run, but exists now\n",
                $now === 'absent' => "!!! $db: existed before the run, but is gone now\n",
                default => "!!! $db: changed during the run\n",
            };
            exit(1);
        default:
            fwrite(STDERR, "usage: php tests/server-guard.php snapshot|compare|db-state|compare-db ...\n");
            exit(1);
    }
} catch (Throwable $e) {
    echo 'ERROR: ', $e->getMessage(), "\n";
    exit(1);
}
