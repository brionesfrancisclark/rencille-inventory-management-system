<?php
// Proves the test suites catch real faults: copies them into mut/, breaks the design on purpose in one
// way at a time, runs the broken copy, and expects it to FAIL. A mutation that still passes = a test gap.
declare(strict_types=1);
$src = __DIR__; $mut = __DIR__ . '/mut';
$php = PHP_BINARY;
$mutations = [
    'restore does not merge codes back' => ['restore-proto.php', [
        'function merge_codes(PDO $maint, array $codes, ?callable $hook = null): void {' => 'function merge_codes(PDO $maint, array $codes, ?callable $hook = null): void { return;',
        'function verify(PDO $maint, array $codesBefore): void {' => 'function verify(PDO $maint, array $codesBefore): void { return;']],
    'restore does not re-create the triggers' => ['restore-proto.php', [
        'function create_triggers(PDO $maint): void {' => 'function create_triggers(PDO $maint): void { return;',
        'function verify(PDO $maint, array $codesBefore): void {' => 'function verify(PDO $maint, array $codesBefore): void { return;']],
    'app account also given database-wide rights' => ['restore-proto.php', [
        'grant_app_rights($root, DB, APP);' => 'grant_app_rights($root, DB, APP); $root->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON " . DB . ".* TO \'" . APP . "\'@\'localhost\'");']],
    'restore loses the app rights on one table (stock_movements)' => ['restore-proto.php', [
        'load($maint, $stmts, $hook);                                   // 4. tables + data' =>
        'load($maint, $stmts, $hook); global $root; try { $root->exec("REVOKE ALL PRIVILEGES ON " . DB . ".stock_movements FROM \'" . APP . "\'@\'localhost\'"); } catch (PDOException $e) {}']],
    'allowlist forgets a table the app needs (phone_brands)' => ['ddl-check.php', [], ['app-rights.php' => [
        "    'phone_brands'       => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],\n" => '']]],
    'allowlist makes item_codes writable' => ['ddl-check.php', [], ['app-rights.php' => [
        "    'item_codes'         => ['SELECT']," => "    'item_codes'         => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],"]]],
];
$caught = 0;
// The working folder must be new: never empty or delete a folder this script did not create.
if (file_exists($mut)) { echo "NAME COLLISION: $mut already exists and was not created by this run. Nothing was deleted.\n"; exit(3); }
mkdir($mut);
$ownFiles = ['schema-draft.sql', 'seed-draft.sql', 'constraint-cases.txt', 'app-rights.php', 'ddl-check.php', 'restore-proto.php'];
foreach ($mutations as $name => $def) {
    [$script, $edits] = $def; $otherEdits = $def[2] ?? [];
    foreach (['schema-draft.sql', 'seed-draft.sql', 'constraint-cases.txt', 'app-rights.php', 'ddl-check.php', 'restore-proto.php'] as $f) copy("$src/$f", "$mut/$f");
    foreach ([$script => $edits] + $otherEdits as $file => $map) {
        $code = file_get_contents("$mut/$file");
        foreach ($map as $from => $to) {
            if (substr_count($code, $from) !== 1) { echo "!! mutation '$name' could not be applied to $file\n"; exit(1); }
            $code = str_replace($from, $to, $code);
        }
        file_put_contents("$mut/$file", $code);
    }
    exec(escapeshellarg($php) . ' ' . escapeshellarg("$mut/$script") . ' 2>&1', $out, $rc);
    $fails = array_values(array_filter($out, fn($l) => preg_match('/^\s*(FAIL|NOT REFUSED|UNEXPECTED|WRONG)/', $l)));
    $summary = implode(' ', preg_grep('/^PASSED/', $out));
    if ($rc === 3) { echo "INVALID  $name: the copy stopped on a name collision (nothing deleted); not counted as caught\n"; }
    $ok = $rc !== 0 && $rc !== 3 && $fails !== [];
    $caught += $ok ? 1 : 0;
    echo ($ok ? 'CAUGHT  ' : 'MISSED  ') . "$name  [$summary]\n";
    foreach (array_slice($fails, 0, 3) as $l) echo '          ' . trim(mb_strimwidth($l, 0, 150, '...')) . "\n";
    $out = [];
}
foreach ($ownFiles as $f) @unlink("$mut/$f");   // only the files this script copied in
rmdir($mut);
echo "mutations caught: $caught of " . count($mutations) . "\n";
exit($caught === count($mutations) ? 0 : 1);
