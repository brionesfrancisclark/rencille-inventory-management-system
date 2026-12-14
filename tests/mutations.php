<?php
declare(strict_types=1);

/*
 * Phase 2, suite D: mutation check against the REAL installer and classes (docs/DATABASE.md 11.3).
 * Copies the project to a temporary folder, breaks one thing at a time, runs a test pipeline on the
 * broken copy and requires it to FAIL. Each pipeline is first run on an unbroken copy and must PASS
 * (control), so a failure can only come from the mutation. Uses only rencille_test* databases/accounts.
 */

require __DIR__ . '/lib.php';

$P = APP_ROOT;
$MUTDB = 'rencille_test_mut';
claim_install($MUTDB);   // refused, deleting nothing, if it already exists without being this run's

/**
 * Removes what this test run registered and created (databases, accounts, credential files) so the next
 * pipeline starts clean. Registered folders are kept (the mutation copy itself is one). Nothing that
 * this run did not register is touched.
 */
function reset_test_server(string $copy): void
{
    TestRun::cleanup(root_pdo(), null, ['dir']);
    $left = array_filter(TestRun::remaining(root_pdo()), static fn(string $r): bool => !str_starts_with($r, 'dir '));
    if ($left !== []) {
        throw new RuntimeException('could not remove: ' . implode(', ', $left));
    }
}

/** Runs a pipeline on a project copy. Returns [passed, where it failed, first failing lines]. */
function pipeline(string $copy, string $kind, string $db): array
{
    reset_test_server($copy);
    $env = ['RENCILLE_DB_NAME' => $db];
    $fails = static fn(string $out): string => implode(' | ', array_slice(array_map('trim', preg_grep('/^\s*(FAIL|NOT REFUSED|UNEXPECTED|PROBLEMS|REFUSED|FAILED|  - )/m', explode("\n", $out)) ?: []), 0, 3));
    if ($kind === 'A' || $kind === 'R') {
        $script = $kind === 'A' ? 'install-test.php' : 'registry-test.php';
        [$rc, $out] = run_cmd([PHP_BINARY, "$copy/tests/$script"], ['RENCILLE_DB_NAME' => null]);
        return [$rc === 0, $rc === 0 ? '' : "suite $kind ($script)", $fails($out)];
    }
    [$rc, $out] = run_installer($copy, $db);
    if ($rc !== 0) {
        return [false, "installer (exit $rc)", $fails($out)];
    }
    if ($kind === 'stale') {   // a right left over from earlier must be removed by the next installer run
        $root = root_pdo();
        $root->exec("GRANT INSERT ON `$db`.`item_codes` TO '{$db}_app'@'localhost'");
        [$rc, $out] = run_installer($copy, $db);
        if ($rc !== 0) {
            return [false, "second installer run (exit $rc)", $fails($out)];
        }
        $kind = 'B';
    }
    $script = $kind === 'B' ? 'db-cases.php' : 'restore-proto.php';
    [$rc, $out] = run_cmd([PHP_BINARY, "$copy/tests/$script"], $env);
    return [$rc === 0, $rc === 0 ? '' : "suite $kind ($script)", $fails($out)];
}

$mutations = [
    // [description, pipeline, [file => [from => to]]]
    ['allowlist forgets a table the app needs (phone_brands)', 'B', ['app/Core/AppRights.php' => [
        "        'phone_brands'       => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],\n" => '']]],
    ['allowlist makes item_codes writable', 'B', ['app/Core/AppRights.php' => [
        "        'item_codes'         => ['SELECT'],"
            => "        'item_codes'         => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],"]]],
    ['installer also grants the daily account database-wide rights', 'B', ['app/Core/Installer.php' => [
        "        AppRights::grantApp(\$root, \$db['name'], \$db['app_user']);\n"
            => "        AppRights::grantApp(\$root, \$db['name'], \$db['app_user']); \$root->exec(\"GRANT SELECT, INSERT, UPDATE, DELETE ON `{\$db['name']}`.* TO '{\$db['app_user']}'@'localhost'\");\n"]]],
    ['installer no longer revokes old rights before granting', 'stale', ['app/Core/AppRights.php' => [
        "        \$acc = self::account(\$user);\n        \$root->exec(\"REVOKE ALL PRIVILEGES, GRANT OPTION FROM \$acc\");\n        foreach (self::TABLE_RIGHTS"
            => "        \$acc = self::account(\$user);\n        foreach (self::TABLE_RIGHTS"]]],
    ['the no-delete trigger is removed from the design (schema.sql and the installer list)', 'B', [
        'database/schema.sql' => [
            "CREATE TRIGGER trg_item_codes_no_delete BEFORE DELETE ON item_codes\nFOR EACH ROW\nBEGIN\n  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Reserved item codes are permanent and cannot be deleted.';\nEND\$\$\n" => ''],
        'app/Core/Installer.php' => [
            ", 'trg_item_codes_no_update', 'trg_item_codes_no_delete'];" => ", 'trg_item_codes_no_update'];"]]],
    ['connections without strict SQL mode', 'B', ['app/Core/Database.php' => [
        "public const SQL_MODE = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY';"
            => "public const SQL_MODE = 'NO_ENGINE_SUBSTITUTION';"]]],
    ['connections allow several statements per call', 'B', ['app/Core/Database.php' => [
        "            \$multi => false,\n" => "            \$multi => true,\n"]]],
    ['installer does not put the auto-increment counters back', 'A', ['app/Core/Installer.php' => [
        "            \$this->restoreAutoIncrements(\$root, \$maint, \$name, \$counters);\n" => "\n"]]],
    ['installer does not remove the accounts\' roles and default roles', 'A', ['app/Core/Installer.php' => [
        '        $this->clearRoles($root, $db);   // before any connection as these accounts: no role is active in them' . "\n" => "\n"]]],
    ['installer ends role memberships but keeps the default roles', 'A', ['app/Core/AppRights.php' => [
        "        if (\$default !== '') {\n            \$root->exec(\"SET DEFAULT ROLE NONE FOR \$acc\");"
            => "        if (false) {\n            \$root->exec(\"SET DEFAULT ROLE NONE FOR \$acc\");"]]],
    ['installer verification ignores role memberships and default roles', 'A', ['app/Core/AppRights.php' => [
        "        \$problems = [];\n        foreach (self::roleMemberships(\$root, \$user) as [\$role, \$admin]) {"
            => "        return [];\n        foreach (self::roleMemberships(\$root, \$user) as [\$role, \$admin]) {"]]],
    ['installer verification skips the check in the accounts\' own sessions', 'A', ['app/Core/AppRights.php' => [
        "        \$problems = [];\n        \$current = \$as->query('SELECT CURRENT_ROLE()')"
            => "        return [];\n        \$current = \$as->query('SELECT CURRENT_ROLE()')"]]],
    ['installer accepts a server that grants rights to PUBLIC', 'A', ['app/Core/Installer.php' => [
        '        if ($public !== []) {' => '        if (false) {']]],
    ['test cleanup checks file paths by name only (the old rule)', 'R', ['tests/lib.php' => [
        "                \$key = self::cleanPath(\$key);\n                \$base = basename(\$key);" => "                \$key = norm_path(\$key);\n                \$base = basename(\$key);",
        "                foreach (\$roots !== [] ? \$roots : [self::cleanPath(APP_ROOT)] as \$root) {" => "                return \$key;\n                foreach (\$roots !== [] ? \$roots : [self::cleanPath(APP_ROOT)] as \$root) {"]]],
    ['test cleanup does not resolve junctions and links', 'R', ['tests/lib.php' => [
        "                        self::assertRealLocation(\$key, \$root, \$sub);\n" => "\n"]]],
    ['test registry signatures are not checked', 'R', ['tests/lib.php' => [
        "            if (!hash_equals(self::mac(\$key, ['entry', \$data['run'], \$r['type'], \$r['key'], \$r['claimed']]), \$r['mac'])) {"
            => "            if (false) {"]]],
    ['test cleanup does not check ownership at all', 'R', ['tests/lib.php' => [
        "    private static function ownershipProblem(?PDO \$root, string \$type, string \$key, array \$data): ?string\n    {\n"
            => "    private static function ownershipProblem(?PDO \$root, string \$type, string \$key, array \$data): ?string\n    {\n        return null;\n"]]],
    ['creation-record signatures are not checked', 'R', ['tests/lib.php' => [
        "            if (!hash_equals(self::mac(\$key, ['birth', \$data['run'], \$b['type'], \$b['key'], \$b['evidence'], \$b['at']]), \$b['mac'])) {"
            => "            if (false) {"]]],
    ['ownership falls back to the old time rule: created in or after the claim\'s second counts', 'R', ['tests/lib.php' => [
        "        if (isset(\$known[\$now])) {" => <<<'MUT'
                // MUTATION: an identity match OR the old time evidence (whole seconds) at or after the claim's second
                if (isset($known[$now]) || (static function () use ($root, $type, $key, $data): bool {
                    clearstatcache();
                    $claimed = (int) floor((float) array_values(array_filter($data['resources'], static fn(array $r): bool => $r['type'] === $type && $r['key'] === $key))[0]['claimed']);
                    switch ($type) {
                        case 'database':   // creation time of its folder in the data directory
                            return (int) @filectime(norm_path((string) realpath((string) self::need($root)->query('SELECT @@datadir')->fetchColumn())) . '/' . $key) >= $claimed;
                        case 'account':   // MariaDB's password_last_changed
                            $at = strrpos($key, '@');
                            $st = self::need($root)->prepare("SELECT JSON_VALUE(Priv, '$.password_last_changed') FROM mysql.global_priv WHERE User = ? AND Host = ?");
                            $st->execute([substr($key, 0, $at), substr($key, $at + 1)]);
                            return (int) $st->fetchColumn() >= $claimed;
                        case 'dir':   // creation time
                            return (int) @filectime($key) >= $claimed;
                        default:
                            return (int) @filectime($key)   /* creation time */ >= $claimed;
                    }
                })()) {
            MUT]]],
    ['ownership falls back to the round-4 rule: creation or last write, whichever is later', 'R', ['tests/lib.php' => [
        "        if (isset(\$known[\$now])) {" => <<<'MUT'
                // MUTATION: an identity match OR the old time evidence (whole seconds) at or after the claim's second
                if (isset($known[$now]) || (static function () use ($root, $type, $key, $data): bool {
                    clearstatcache();
                    $claimed = (int) floor((float) array_values(array_filter($data['resources'], static fn(array $r): bool => $r['type'] === $type && $r['key'] === $key))[0]['claimed']);
                    switch ($type) {
                        case 'database':   // creation time of its folder in the data directory
                            return (int) @filectime(norm_path((string) realpath((string) self::need($root)->query('SELECT @@datadir')->fetchColumn())) . '/' . $key) >= $claimed;
                        case 'account':   // MariaDB's password_last_changed
                            $at = strrpos($key, '@');
                            $st = self::need($root)->prepare("SELECT JSON_VALUE(Priv, '$.password_last_changed') FROM mysql.global_priv WHERE User = ? AND Host = ?");
                            $st->execute([substr($key, 0, $at), substr($key, $at + 1)]);
                            return (int) $st->fetchColumn() >= $claimed;
                        case 'dir':   // creation time
                            return (int) @filectime($key) >= $claimed;
                        default:
                            return max((int) @filectime($key), (int) @filemtime($key))   /* creation or last write, whichever is later */ >= $claimed;
                    }
                })()) {
            MUT]]],
    ['creating a file opens an existing file instead of refusing', 'R', ['tests/lib.php' => [
        "        \$fh = @fopen(\$key, 'xb');   // exclusive: fails if anything exists at the path"
            => "        \$fh = @fopen(\$key, 'cb');   // exclusive: fails if anything exists at the path"]]],
    ['creating a folder accepts an existing folder', 'R', ['tests/lib.php' => [
        "        if (!@mkdir(\$key)) {   // fails if anything exists at the path"
            => "        if (!@mkdir(\$key) && !is_dir(\$key)) {   // fails if anything exists at the path"]]],
    ['creating a database accepts an existing one (IF NOT EXISTS)', 'R', ['tests/lib.php' => [
        "\$root->exec(\"CREATE DATABASE `\$key` CHARACTER SET"
            => "\$root->exec(\"CREATE DATABASE IF NOT EXISTS `\$key` CHARACTER SET"]]],
    ['creating an account accepts an existing one (IF NOT EXISTS)', 'R', ['tests/lib.php' => [
        "            \$root->exec('CREATE USER ' . \$root->quote("
            => "            \$root->exec('CREATE USER IF NOT EXISTS ' . \$root->quote("]]],
    ['the installer check accepts resources that existed before the program ran', 'R', ['tests/lib.php' => [
        "            if (self::exists(\$root, \$type, \$key)) {   // there before the program runs: must already be this run's"
            => "            if (false) {"]]],
    ['the installer check records what the program did not report creating', 'R', ['tests/lib.php' => [
        "            if (!\$reported(\$type, \$key, \$result)) {"
            => "            if (false) {"]]],
    ['file identities are trusted on any drive (not only a local NTFS drive)', 'R', ['tests/lib.php' => [
        "        if (\$fs !== 'NTFS' || \$kind !== 'Fixed') {"
            => "        if (false) {"]]],
    ['an account without a password counts as identified', 'R', ['tests/lib.php' => [
        "                if ((string) \$auth === '') {"
            => "                if (false) {"]]],
    ['a role is identified by its name (no marker)', 'R', ['tests/lib.php' => [
        '                if (count($marks) !== 1) {' => '                if (false) {',
        "                return ['role:' . hash('sha256', \$marks[0]), null];" => "                return ['role:' . hash('sha256', \$key), null];",
        "self::recordCreated(\$paths, \$root, 'role', \$key, 'role:' . hash('sha256', \$marker));" => "self::recordCreated(\$paths, \$root, 'role', \$key, 'role:' . hash('sha256', \$key));"]]],
    ['creating a role accepts an existing one (IF NOT EXISTS)', 'R', ['tests/lib.php' => [
        '            $root->exec("CREATE ROLE `$key`");   // fails if it exists' => '            $root->exec("CREATE ROLE IF NOT EXISTS `$key`");   // fails if it exists']]],
    ['restore does not merge codes back', 'C', ['tests/restore-proto.php' => [
        'function merge_codes(PDO $maint, array $codes, ?callable $hook = null): void {' => 'function merge_codes(PDO $maint, array $codes, ?callable $hook = null): void { return;',
        'function verify(PDO $maint, array $codesBefore): void {' => 'function verify(PDO $maint, array $codesBefore): void { return;']]],
    ['restore does not re-create the triggers', 'C', ['tests/restore-proto.php' => [
        'function create_triggers(PDO $maint): void {' => 'function create_triggers(PDO $maint): void { return;',
        'function verify(PDO $maint, array $codesBefore): void {' => 'function verify(PDO $maint, array $codesBefore): void { return;']]],
    ['restore loses the app rights on one table (stock_movements)', 'C', ['tests/restore-proto.php' => [
        'load($maint, $stmts, $hook);                                   // 4. tables + data'
            => 'load($maint, $stmts, $hook); global $root; try { $root->exec("REVOKE ALL PRIVILEGES ON `" . DB . "`.stock_movements FROM \'" . APP . "\'@\'localhost\'"); } catch (PDOException $e) {}']]],
];

$copy = temp_copy_dir('mutation');
$extraDocs = ['docs/DATABASE.md', 'docs/design-tests/app-rights.php', 'docs/design-tests/constraint-cases.txt'];
$fresh = static function () use ($P, $copy, $extraDocs): void {
    copy_project($P, $copy, false);
    foreach ($extraDocs as $f) {   // suite A compares against the approved documents
        @mkdir(dirname("$copy/$f"), 0777, true);
        copy("$P/$f", "$copy/$f");
    }
};

T::section('D1 controls: every pipeline passes on an unbroken copy');
foreach (['B', 'C', 'stale', 'A', 'R'] as $kind) {
    $fresh();
    [$ok, $where, $detail] = pipeline($copy, $kind, $MUTDB);
    T::check($ok, "pipeline $kind passes unmodified", "$where: $detail");
}

T::section('D2 mutations: each break must make its pipeline fail');
$caught = 0;
foreach ($mutations as [$name, $kind, $edits]) {
    $fresh();
    foreach ($edits as $file => $map) {
        $code = (string) file_get_contents("$copy/$file");
        foreach ($map as $from => $to) {
            if (substr_count($code, $from) !== 1) {
                T::check(false, "mutation '$name' could not be applied to $file");
                continue 3;
            }
            $code = str_replace($from, $to, $code);
        }
        file_put_contents("$copy/$file", $code);
    }
    [$ok, $where, $detail] = pipeline($copy, $kind, $MUTDB);
    $caught += $ok ? 0 : 1;
    T::check(!$ok, "CAUGHT by $where: $name" . ($ok ? '' : "\n          " . mb_strimwidth($detail, 0, 220, '...')), 'MISSED: the pipeline still passed');
}
echo "\nmutations caught: $caught of " . count($mutations) . "\n";

reset_test_server($copy);
remove_tree($copy);
T::done();
