<?php
declare(strict_types=1);

/*
 * Phase 10, suite DEP: the deployment ZIP itself, the way the owner will use it (docs/INSTALLATION.md):
 *
 *   DEP1  what is in the ZIP, and what is not          DEP2  "computer 1": unpacked, pages before setup, its own setup.bat
 *   DEP3  first-time setup, normal mode, a day's work  DEP4  the protection rules in this copy
 *   DEP5  backup in the browser and with backup.bat    DEP6  "computer 2": a second unpacked copy, the backup restored there
 *   DEP7  forgotten password with reset-password.bat   DEP8  a newer version copied over the old one; a lost config.php
 *   DEP9  the real installation was not touched
 *
 * The two copies are ordinary unpacked ZIPs in temporary folders, served by a temporary Apache (127.0.0.1:8099 and :8098) in
 * NORMAL mode. One thing is changed in each: the database NAME in app/config.example.php (rencille_test_cfg and
 * rencille_test_x instead of rencille), so that the real name is never used. RENCILLE_DEPLOY_ZIP = the ZIP to test;
 * without it the suite builds one. Needs RENCILLE_TEST_REGISTRY (tests/run-phase10.sh).
 */

require __DIR__ . '/lib.php';
require __DIR__ . '/web-lib.php';

use App\Core\Config;
use App\Core\Installer;

$P = dirname(__DIR__);
$root = root_pdo();
$real = static fn(): array => [db_exists($root, 'rencille'), account_hosts($root, 'rencille_app'), account_hosts($root, 'rencille_maint'),
    is_file(Config::configPath($P)) ? hash_file('sha256', Config::configPath($P)) : null, scandir("$P/storage/backups"), scandir("$P/storage/sessions")];
$realBefore = $real();
$DBS = [1 => 'rencille_test_cfg', 2 => 'rencille_test_x'];
$PORTS = [1 => 8099, 2 => 8098];
$work = temp_copy_dir('deploy');
ini_set('error_log', "$work/this-test.log");   // this script's own messages never go to the project's log
$text = static fn(Resp $r): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode((string) preg_replace('/<[^>]*>/', ' ', $r->body), ENT_QUOTES)));

// ------------------------------------------------------------------------------------------------------------
T::section('DEP1 what is in the ZIP');
$zip = (string) getenv('RENCILLE_DEPLOY_ZIP');
if ($zip === '') {
    $zip = "$work/deploy.zip";
    [$rc, $o] = run_cmd([PHP_BINARY, "$P/tests/make-deployment.php", $zip]);
    T::check($rc === 0, 'built by tests/make-deployment.php', $o);
}
if (!is_file($zip)) {
    throw new RuntimeException("no ZIP to test: $zip");
}
echo 'ZIP: ' . basename($zip) . ', ' . filesize($zip) . ' bytes, SHA-256 ' . hash_file('sha256', $zip) . "\n";
[$rc, $o] = run_cmd([PHP_BINARY, "$P/tests/make-deployment.php", "$work/again.zip"]);
T::check($rc === 0 && hash_file('sha256', "$work/again.zip") === hash_file('sha256', $zip), 'it was made from exactly these sources: building it again gives the same file, byte for byte', $o);
mkdir("$work/pc1");
mkdir("$work/pc2");
[$rc1, $o1] = run_cmd(['C:/Windows/System32/tar.exe', '-xf', $zip, '-C', "$work/pc1"]);
[$rc2, $o2] = run_cmd(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', "Expand-Archive -LiteralPath '$zip' -DestinationPath '$work/pc2'"]);
$tree = static function (string $dir): array {
    $r = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        $r[str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1))] = hash_file('sha256', $f->getPathname());
    }
    ksort($r, SORT_STRING);
    return $r;
};
$files = $tree("$work/pc1");
T::check($rc1 === 0 && $rc2 === 0 && $files !== [] && $files === $tree("$work/pc2"), 'two different programs unpack it to the same ' . count($files) . ' files', $o1 . $o2);
preg_match_all('/^([0-9a-f]{64})  (\S.*?)\r?$/m', (string) file_get_contents("$work/pc1/PACKAGE_MANIFEST.txt"), $m);
$listed = array_combine($m[2], $m[1]);
ksort($listed, SORT_STRING);
$without = $files;
unset($without['PACKAGE_MANIFEST.txt']);
T::check($listed === $without, 'PACKAGE_MANIFEST.txt lists every file with the right SHA-256');
$wrong = array_filter(array_keys($files), static fn(string $f): bool => preg_match('#(^|/)(tests|screenshots|design-tests|results|\.git)/|config\.php$|\.(log|out|key|json|zip|bak|md)$|/(PLAN|DATABASE|TESTING)#', $f) === 1
    && !in_array($f, ['rencille/docs/INSTALLATION.md', 'rencille/docs/USER-GUIDE.md'], true));
$runtime = array_filter(array_keys($files), static fn(string $f): bool => str_starts_with($f, 'rencille/storage/') && !preg_match('#/(\.htaccess|\.gitkeep)$#', $f));
$private = [];
foreach (array_keys($files) as $f) {
    if (preg_match('#[A-Za-z]:[\\\\/]+Users[\\\\/]|AppData|[\w.]+@(gmail|yahoo|outlook|hotmail)\.#i', (string) file_get_contents("$work/pc1/$f"), $x)) {
        $private[] = "$f: $x[0]";
    }
}
T::check($wrong === [] && $runtime === [] && $private === [], 'no tests, plans, results, logs, backups, sessions, config.php or keys; no personal paths or addresses', json_encode([$wrong, $runtime, $private]));
$ex = require "$work/pc1/rencille/app/config.example.php";
T::check($ex['db']['name'] === 'rencille' && $ex['db']['app_password'] === '' && $ex['db']['maint_password'] === '', 'the configuration template has no password');
/** Points the template of a copy at its test database: the only change, so that the real name is never used. */
$point = static function (int $n) use ($work, $DBS): void {
    $f = "$work/pc$n/rencille/app/config.example.php";
    file_put_contents($f, str_replace(["'rencille'", "'rencille_app'", "'rencille_maint'"], ["'$DBS[$n]'", "'$DBS[$n]_app'", "'$DBS[$n]_maint'"], (string) file_get_contents($f)));
    if (!str_contains((string) file_get_contents($f), "'$DBS[$n]'") || str_contains((string) file_get_contents($f), "'rencille'")) {
        throw new RuntimeException('the copy does not point at the test database; stopping before its setup runs');
    }
};
$point(1);
$point(2);

// ------------------------------------------------------------------------------------------------------------
// The temporary Apache: XAMPP's own configuration, two ports, normal mode.
foreach ($PORTS as $port) {
    if (@fsockopen('127.0.0.1', $port, $e1, $e2, 0.5)) {
        throw new RuntimeException("port $port is in use");
    }
}
mkdir("$work/apache");
$conf = (string) file_get_contents('C:/xampp/apache/conf/httpd.conf');
$conf = (string) preg_replace(['/^Listen 80\s*$/m', '/^ServerName localhost:80\s*$/m', '/^Include conf\/extra\/httpd-ssl\.conf/m', '/^ErrorLog "logs\/error\.log"/m', '/^(\s*)CustomLog "logs\/access\.log" combined/m'],
    ["Listen 127.0.0.1:$PORTS[1]\nListen 127.0.0.1:$PORTS[2]\n", "ServerName localhost:$PORTS[1]\n", '# $0', "ErrorLog \"$work/apache/error.log\"", "\$1CustomLog \"$work/apache/access.log\" combined"], $conf);
$conf .= "\nPidFile \"$work/apache/httpd.pid\"\n";
foreach ($PORTS as $n => $port) {
    $conf .= "<VirtualHost 127.0.0.1:$port>\n  ServerName localhost:$port\n  DocumentRoot \"C:/xampp/htdocs\"\n  Alias /rencille \"$work/pc$n/rencille\"\n  <Directory \"$work/pc$n/rencille\">\n    Options Indexes FollowSymLinks Includes ExecCGI\n    AllowOverride All\n    Require all granted\n  </Directory>\n</VirtualHost>\n";
}
T::check(substr_count($conf, 'Listen 127.0.0.1') === 2 && !preg_match('/^Listen 80\s*$/m', $conf) && str_contains($conf, "$work/apache/error.log"), 'the temporary Apache listens on this computer only');
file_put_contents("$work/apache/httpd.conf", $conf);
$env = array_filter(getenv(), static fn(string $k): bool => !str_starts_with(strtoupper($k), 'RENCILLE_'), ARRAY_FILTER_USE_KEY);
$apache = proc_open(['C:/xampp/apache/bin/httpd.exe', '-f', "$work/apache/httpd.conf"], [['file', 'NUL', 'r'], ['file', "$work/apache/out.txt", 'w'], ['file', "$work/apache/err.txt", 'w']], $pipes, null, $env);
$stop = static function () use (&$apache, $work): void {
    if ($apache !== null) {
        $pid = is_file("$work/apache/httpd.pid") ? trim((string) file_get_contents("$work/apache/httpd.pid")) : (string) (proc_get_status($apache)['pid'] ?? '');
        if (ctype_digit($pid)) {
            run_cmd(['taskkill.exe', '/PID', $pid, '/T', '/F']);   // only the Apache started here
        }
        proc_close($apache);
        $apache = null;
        usleep(500000);
    }
};
register_shutdown_function($stop);
for ($i = 0; $i < 60 && !@fsockopen('127.0.0.1', $PORTS[2], $e1, $e2, 0.5); $i++) {
    usleep(250000);
}
$B = [1 => "http://127.0.0.1:$PORTS[1]/rencille", 2 => "http://127.0.0.1:$PORTS[2]/rencille"];
/** Runs a .bat of a copy like a double-click; $answer is what the owner types. Returns [exit code, what the window shows]. */
$bat = static function (int $n, string $tool, string $answer = '') use ($work, $env): array {
    file_put_contents("$work/typed.txt", "$answer\r\n");
    $p = proc_open(['cmd.exe', '/c', str_replace('/', '\\', "$work/pc$n/rencille/tools/$tool")], [['file', "$work/typed.txt", 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, null, ['RENCILLE_NO_PAUSE' => '1'] + $env);
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($p), str_replace("\r\n", "\n", $out)];
};
$setup = static function (int $n) use ($DBS, $work, $bat): array {
    $f = is_file("$work/pc$n/rencille/app/config.php") ? 'config.php' : 'config.example.php';
    if (!str_contains((string) file_get_contents("$work/pc$n/rencille/app/$f"), "'$DBS[$n]'")) {
        throw new RuntimeException('not the test database; setup.bat was not run');
    }
    return observed_install($DBS[$n], "$work/pc$n/rencille", static fn(): array => $bat($n, 'setup.bat'));
};

T::section('DEP2 computer 1: before and after its own setup.bat');
$c = new Client($B[1]);
$r = $c->get('/index.php');
T::check($r->status === 503 && $r->has('Not set up yet') && $r->has('setup.bat'), 'before setup every page says what to do', "$r->status " . substr($text($r), 0, 300));
[$rc, $o] = $setup(1);
T::check($rc === 0 && str_contains($o, "READY: database '$DBS[1]' is installed and verified.") && str_contains($o, 'Setup finished successfully.'), "setup.bat from the ZIP: exit $rc, READY", $o);
$cfg = require "$work/pc1/rencille/app/config.php";
T::check(preg_match('/^[0-9a-f]{32}$/', $cfg['db']['app_password']) === 1 && $cfg['db']['app_password'] !== $cfg['db']['maint_password'], 'it made config.php with two new random passwords');

// ------------------------------------------------------------------------------------------------------------
T::section('DEP3 computer 1: the first start and a day of work');
$send = static function (string $page, array $changes) use (&$c): Resp {
    $found = array_values(array_filter(post_forms($c->get($page), '/rencille'), static fn(array $f): bool => array_diff_key($changes, $f[1]) === []));
    return isset($found[0]) ? $c->post($found[0][0], $changes + $found[0][1]) : throw new RuntimeException('no form with ' . implode(', ', array_keys($changes)) . " on $page: " . $c->get($page)->status);
};
$confirm = static function (Resp $r) use (&$c): Resp {   // the second page of Stock Out and Adjust
    $f = array_values(array_filter(post_forms($r, '/rencille'), static fn(array $f): bool => isset($f[1]['step'])));
    return isset($f[0]) ? $c->post($f[0][0], $f[0][1]) : $r;
};
$r = $c->get('/index.php');
T::check($r->status === 303 && str_ends_with($r->location(), '/setup.php'), 'the first visit leads to First-time setup');
$r = $send('/setup.php', ['full_name' => 'Shop Owner', 'username' => 'shop', 'password' => test_password('computer 1'), 'password_confirm' => test_password('computer 1')]);
T::check($r->status === 303 && $c->get('/index.php')->has('Shop Owner') && (new Client($B[1]))->get('/setup.php')->status === 403, 'the administrator is created and logged in; First-time setup is closed');
$one = static function (int $n, string $sql) use ($root, $DBS): mixed {
    $root->exec("USE $DBS[$n]");
    return $root->query($sql)->fetchColumn();
};
$sub = (int) $one(1, "SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = 'CP' ORDER BY s.sort_order LIMIT 1");
$r = $send('/items/create.php', ['name' => 'LCD Galaxy A12', 'subcategory_id' => (string) $sub, 'brand' => 'Samsung', 'capital_price' => '1,200', 'retail_price' => '1800', 'opening_qty' => '3', 'low_stock_level' => '2']);
$id = (int) $one(1, 'SELECT MAX(id) FROM inventory_items');
T::check($r->status === 303 && $one(1, 'SELECT item_code FROM inventory_items') === 'CP-00001', 'an item is added and gets the code CP-00001', "$r->status " . substr($text($r), 0, 600));
$s = [$send("/stock/in.php?item=$id", ['quantity' => '5', 'unit_cost' => '1250', 'reference' => 'DR-0001'])->status,
    $confirm($send("/stock/out.php?item=$id", ['quantity' => '7', 'reason' => 'sold', 'unit_price' => '1800']))->status,
    $send("/items/price.php?id=$id", ['retail_price' => '1900'])->status,
    $confirm($send("/stock/adjust.php?item=$id", ['counted' => '2', 'reason' => 'physical_count', 'notes' => 'One more in the drawer']))->status];
$now = [(int) $one(1, 'SELECT quantity FROM inventory_items'), $one(1, 'SELECT capital_price FROM inventory_items'), $one(1, 'SELECT retail_price FROM inventory_items')];
T::check($s === [303, 303, 303, 303] && $now === [2, '1231.25', '1900.00'], '3 + 5 - 7, counted 2; the average cost is 1,231.25 pesos as in the user guide; the new price is saved', json_encode([$s, $now]));
$s = [$send('/compatibility/brand-edit.php', ['name' => 'Samsung'])->status];
$brand = (int) $one(1, 'SELECT id FROM phone_brands');
$s[] = $send("/compatibility/model-edit.php?brand=$brand", ['name' => 'Galaxy A12', 'other_names' => 'SM-A125F'])->status;
$model = (int) $one(1, 'SELECT id FROM phone_models');
$reg = array_values(array_filter(post_forms($c->get("/compatibility/link.php?do=add&item=$id&model=$model"), '/rencille'), static fn(array $f): bool => str_contains($f[0], 'link.php')))[0];
$r = $c->post($reg[0], $reg[1]);
$s[] = $r->status;
T::check($s === [303, 303, 303] && $c->get('/items/index.php?q=a125f')->has('LCD Galaxy A12') && $c->get("/compatibility/index.php?model=$model")->has('CP-00001'), 'brand, model and link; the part is found by the code on the phone', json_encode([$s, $reg[0]]) . substr($text($r), -900));
$r = $send('/settings/index.php?tab=business', ['business_name' => 'RENCILLE COMPUTER AND CELLPHONE REPAIR']);
$bad = [];
foreach (['/index.php', '/alerts/index.php?tab=low', '/categories/index.php', '/stock/movements.php', '/prices/history.php', '/reports/valuation.php', '/reports/stock-status.php', '/reports/reorder.php', '/reports/movements.php', '/reports/prices.php', '/reports/parts-profit.php', '/reports/compatibility.php', '/backup/index.php', '/settings/account.php'] as $p) {
    $x = $c->get($p);
    $x->status === 200 || $bad[] = "$p $x->status";
}
T::check($r->status === 303 && $bad === [] && $c->get('/reports/stock-status.php')->has('LCD Galaxy A12') && $c->get('/alerts/index.php?tab=low')->has('LCD Galaxy A12'), 'every report and list opens; the item is on the low-stock list', implode(', ', $bad));
$r = $c->get('/settings/check.php');
T::check($r->has('Everything matches.') && substr_count($r->body, 'badge-ok') === 4, 'Settings -> Check data: everything matches (normal mode, its own maintenance account)');
$css = $c->get('/assets/css/app.css');
T::check($css->status === 200 && $css->header('x-content-type-options') === 'nosniff' && count(glob("$work/pc1/rencille/storage/sessions/sess_*")) > 0, 'styles are served; sessions are kept in its own storage folder');

// ------------------------------------------------------------------------------------------------------------
T::section('DEP4 computer 1: the protection rules came along');
$bad = [];
foreach (['/app/config.php', '/app/config.example.php', '/database/schema.sql', '/docs/USER-GUIDE.md', '/docs/INSTALLATION.md', '/storage/backups/', '/storage/logs/php-errors.log', '/storage/sessions/', '/tools/setup.bat', '/tools/install-db.php', '/.htaccess', '/.git/config'] as $p) {
    $x = $c->get($p);
    $x->status === 403 || $bad[] = "$p $x->status";
}
$rule = (string) file_get_contents("$work/pc1/rencille/.htaccess");
T::check($bad === [], 'private files: 403 (Access forbidden), as INSTALLATION.md step 4 says', implode(', ', $bad));
T::check(preg_match('/^Require local\s*$/m', $rule) === 1 && !str_contains($rule, 'Require all granted'), 'the rule "this computer only" is in the copy (seeing it refuse needs a second device: the owner\'s check with a phone)');

// ------------------------------------------------------------------------------------------------------------
T::section('DEP5 computer 1: backups');
$r = $c->post('/backup/create.php', ['_csrf' => $c->get('/backup/index.php')->token()]);
preg_match('/made=(rencille-backup-[0-9-]+\.sql)/', $r->location(), $m);
$name = $m[1] ?? '';
$dl = $c->get("/backup/download.php?file=$name");
T::check($name !== '' && $dl->status === 200 && $dl->body === file_get_contents("$work/pc1/rencille/storage/backups/$name") && str_contains((string) $dl->header('content-disposition'), $name), 'Create backup now, Download it: one file', $r->location());
file_put_contents("$work/flash-drive.sql", $dl->body);
sleep(1);
[$rc, $o] = $bat(1, 'backup.bat');
$all = glob("$work/pc1/rencille/storage/backups/rencille-backup-*.sql");
T::check($rc === 0 && count($all) === 2, 'backup.bat makes one without a login', $o);

// ------------------------------------------------------------------------------------------------------------
T::section('DEP6 computer 2: a new installation, then the backup of computer 1');
[$rc, $o] = $setup(2);
T::check($rc === 0 && str_contains($o, "READY: database '$DBS[2]'"), "setup.bat: exit $rc, READY", $o);
$c1 = $c;
$c = new Client($B[2]);
$r = $send('/setup.php', ['full_name' => 'Somebody', 'username' => 'temporary', 'password' => test_password('computer 2'), 'password_confirm' => test_password('computer 2')]);
T::check($r->status === 303 && $c->get('/index.php')->has('Somebody'), 'any administrator will do');
$r = $c->postRaw('/backup/restore.php', ['_csrf' => $c->get('/backup/index.php')->token(), 'backup' => new CURLFile("$work/flash-drive.sql", 'application/sql', $name)]);
$page = substr($r->location(), strlen('/rencille'));
$r = $c->get($page);
T::check($r->status === 200 && $r->has('RESTORE'), 'the file is accepted; the page shows what is in it and asks for RESTORE', "$r->status $page " . substr($text($r), 0, 300));
$r = $send($page, ['confirm' => 'RESTORE']);
T::check(in_array($r->status, [200, 303], true), 'restored', "$r->status " . substr($text($r), 0, 400));
$try = static function (int $n, string $u, string $p) use ($B): array {
    $x = new Client($B[$n]);
    $r = $x->post('/login.php', ['_csrf' => $x->get('/login.php')->token(), 'username' => $u, 'password' => $p]);
    return [$r->status, $x];
};
T::check($try(2, 'temporary', test_password('computer 2'))[0] === 401, 'the administrator of computer 2 is gone');
[$st, $c] = $try(2, 'shop', test_password('computer 1'));
T::check($st === 303, 'the login is now the one of computer 1');
$diff = [];
foreach (array_diff(Installer::SCHEMA_TABLES, ['login_attempts', 'schema_migrations']) as $t) {   // who tried to log in where, and when each was installed
    $cols = $root->query("SELECT GROUP_CONCAT(CONCAT('`', column_name, '`') ORDER BY ordinal_position) FROM information_schema.columns WHERE table_schema = '$DBS[1]' AND table_name = '$t' AND column_name <> 'last_login_at' AND NOT (table_name = 'users' AND column_name = 'updated_at')")->fetchColumn();
    $where = $t === 'system_settings' ? " WHERE setting_key <> 'last_backup_at'" : '';
    $rows = array_map(static fn(string $db): array => $root->query("SELECT $cols FROM $db.$t$where ORDER BY 1, 2")->fetchAll(PDO::FETCH_NUM), $DBS);
    if ($rows[1] !== $rows[2]) {
        $diff[] = "$t: " . substr((string) json_encode([array_udiff($rows[1], $rows[2], static fn($a, $b) => $a <=> $b), array_udiff($rows[2], $rows[1], static fn($a, $b) => $a <=> $b)]), 0, 400);
    }
}
T::check($diff === [], 'all business data of both computers is identical, row by row (11 tables)', implode("\n", $diff));
$r = $c->get('/settings/check.php');
T::check($r->has('Everything matches.') && substr_count($r->body, 'badge-ok') === 4, 'Check data on computer 2: everything matches, and the code rules belong to its own maintenance account');
$r = $send('/items/create.php', ['name' => 'Battery A12', 'subcategory_id' => (string) $sub, 'capital_price' => '200', 'retail_price' => '350', 'opening_qty' => '4']);
if ($r->status !== 303) {   // a similar item is listed: confirm that this one is different
    $f = array_values(array_filter(post_forms($r, '/rencille'), static fn(array $f): bool => isset($f[1]['name'])))[0];
    $r = $c->post($f[0], ['confirm_different' => '1'] + $f[1]);
}
T::check($r->status === 303 && $one(2, 'SELECT item_code FROM inventory_items ORDER BY id DESC LIMIT 1') === 'CP-00002' && (int) $one(1, 'SELECT COUNT(*) FROM inventory_items') === 1, 'work goes on there with the next code, CP-00002; computer 1 is not affected', "$r->status " . substr($text($r), 0, 500));

// ------------------------------------------------------------------------------------------------------------
T::section('DEP7 computer 1: forgotten password');
[$rc, $o] = $bat(1, 'reset-password.bat', 'NO');
T::check($rc === 1 && $try(1, 'shop', test_password('computer 1'))[0] === 303, 'reset-password.bat without YES changes nothing', $o);
[$rc, $o] = $bat(1, 'reset-password.bat', 'YES');
preg_match('/password:\s+(\S{8,})\s*$/im', $o, $m);
$temp = $m[1] ?? '';
[$st, $c] = $try(1, 'shop', $temp);
$r = $c->get('/items/index.php');
T::check($rc === 0 && $try(1, 'shop', test_password('computer 1'))[0] === 401 && $st === 303 && $r->status === 303 && str_contains($r->location(), 'password.php') && $c1->get('/index.php')->status === 303,
    'with YES: a temporary password, a new one must be chosen, old logins have ended', "$rc $st $r->status " . $r->location() . ' ' . preg_replace('/\S{12,}/', '(hidden)', $o));
$pw = array_values(array_filter(post_forms($c->get('/settings/password.php'), '/rencille'), static fn(array $f): bool => str_contains($f[0], 'password.php')))[0];
$fields = $pw[1];
foreach (array_keys($fields) as $k) {
    if (str_contains($k, 'password')) {
        $fields[$k] = str_contains($k, 'current') ? $temp : test_password('new');
    }
}
$c->post($pw[0], $fields);
T::check($c->get('/items/index.php')->status === 200 && $try(1, 'shop', test_password('new'))[0] === 303, 'after choosing it the system opens', implode(', ', array_keys($fields)));

// ------------------------------------------------------------------------------------------------------------
T::section('DEP8 computer 1: a newer version copied over, and a lost config.php');
$rows = static fn(): array => array_map(static fn(string $t): array => $root->query("SELECT * FROM $DBS[1].$t ORDER BY 1, 2")->fetchAll(PDO::FETCH_NUM), array_combine(Installer::SCHEMA_TABLES, Installer::SCHEMA_TABLES));
$before = $rows();
$cfgHash = hash_file('sha256', "$work/pc1/rencille/app/config.php");
$backups = scandir("$work/pc1/rencille/storage/backups");
[$rc, $o] = run_cmd(['C:/Windows/System32/tar.exe', '-xf', $zip, '-C', "$work/pc1"]);
$point(1);
T::check($rc === 0 && hash_file('sha256', "$work/pc1/rencille/app/config.php") === $cfgHash && scandir("$work/pc1/rencille/storage/backups") === $backups, 'the files of the ZIP over the old ones: config.php and the backups stay', $o);
[$rc, $o] = $setup(1);
T::check($rc === 0 && str_contains($o, 'up to date') && $rows() === $before && $c->get('/items/index.php')->has('LCD Galaxy A12'), 'setup.bat: up to date, no data changed, still logged in', $o);
// config.php is lost: setup.bat makes a new one and gives both accounts its new passwords. In the same step the old file and, by
// another setup.bat, the old passwords are put back: the run's registry knows its accounts by their passwords.
$old = (string) file_get_contents("$work/pc1/rencille/app/config.php");
$lost = [];
observed_install($DBS[1], "$work/pc1/rencille", static function () use ($bat, $work, $old, $cfgHash, $try, &$lost): array {
    unlink("$work/pc1/rencille/app/config.php");
    [$rc, $o] = $bat(1, 'setup.bat');
    sleep(3);   // PHP keeps config.php in memory and looks for a changed file at most every 2 seconds (opcache.revalidate_freq)
    [$st, $x] = $try(1, 'shop', test_password('new'));
    $lost = [$rc, substr_count($o, 'Updated the password of '), $st, $x->get('/settings/check.php')->has('Everything matches.'), hash_file('sha256', "$work/pc1/rencille/app/config.php") !== $cfgHash, $o];
    file_put_contents("$work/pc1/rencille/app/config.php", $old);
    return $bat(1, 'setup.bat');
});
T::check(array_slice($lost, 0, 5) === [0, 2, 303, true, true], 'config.php lost: setup.bat makes a new one with new passwords, and the system opens with all its data', json_encode(array_slice($lost, 0, 5)) . "\n" . $lost[5]);
$kept = $rows();
unset($kept['users'], $kept['login_attempts'], $before['users'], $before['login_attempts']);   // the login just made is recorded there
T::check($kept === $before, 'every row of the business data is unchanged');

// ------------------------------------------------------------------------------------------------------------
T::section('DEP9 afterwards');
$log = '';
foreach ([1, 2] as $n) {
    $log .= is_file("$work/pc$n/rencille/storage/logs/php-errors.log") ? (string) file_get_contents("$work/pc$n/rencille/storage/logs/php-errors.log") : '';
}
$stop();
$errors = implode("\n", array_filter(explode("\n", (string) file_get_contents("$work/apache/error.log")), static fn(string $l): bool => preg_match('/PHP (Warning|Fatal|Parse|Notice|Deprecated)/', $l) === 1 && !str_contains($l, "dynamic library 'curl'")));
T::check(trim($log) === '' && $errors === '' && $PHP_ERRORS_IN_PAGES === [], 'no PHP error in either copy', substr($log . $errors, 0, 1500));
TestRun::release($root, [['dir', norm_path($work)]]);
T::check($real() === $realBefore && !file_exists($work), 'the real installation, its name and its accounts were not touched; the copies are gone');
T::done();
