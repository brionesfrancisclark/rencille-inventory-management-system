<?php
declare(strict_types=1);

/*
 * Phase 9, suite G: the Backup & Restore pages through a real web server, like a browser WITHOUT JavaScript.
 * tests/phase3-web.sh starts a TEMPORARY Apache on 127.0.0.1:8099 in test mode and runs this.
 * Login and form token on every page, create, download, the reminder (J6), upload (good, bad, missing, too large), the word
 * RESTORE (J5), a complete restore with logout (J2, J7), a failed restore (J4), the pages shown during and after an
 * interrupted restore, delete, history, refused addresses, and page times with 10,000 items and 100,000 movements.
 * The restore itself is tested in depth in suite F (tests/phase9-unit.php). Needs a freshly installed rencille_test.
 */

require __DIR__ . '/lib.php';
require __DIR__ . '/web-lib.php';   // Resp, Client

use App\Core\Database;
use App\Core\Validator;
use App\Services\BackupService;
use App\Services\ItemService;
use App\Services\SettingsService;
use App\Services\UserService;

$DB = require_test_mode();
$BASE = rtrim((string) getenv('RENCILLE_TEST_BASE'), '/');
$TDIR = (string) getenv('RENCILLE_TEST_DIR');
if (!preg_match('#^http://127\.0\.0\.1:\d+/rencille$#', $BASE) || !str_starts_with(basename($TDIR), 'rencille-test-') || !is_dir("$TDIR/sessions")) {
    fwrite(STDERR, "Run through tests/phase3-web.sh (needs RENCILLE_TEST_BASE and RENCILLE_TEST_DIR).\n");
    exit(1);
}
$PATH = (string) parse_url($BASE, PHP_URL_PATH);
$PROJECT = dirname(__DIR__);
$root = root_pdo($DB);
$one = static function (string $sql, array $p = []) use ($root): mixed { $st = $root->prepare($sql); $st->execute($p); return $st->fetchColumn(); };
$print = static fn(): array => db_fingerprint($root, $DB);
$realBackups = scandir("$PROJECT/storage/backups");

$app = Database::app();
$uid = (int) (new UserService($app))->create('Rencille Owner', 'owner', test_password())['id'];
$itemsSvc = new ItemService($app);
$add = static function (string $name, string $cat = 'CP', int $qty = 0) use ($itemsSvc, $uid, $one): string {
    $v = new Validator(['name' => $name, 'subcategory_id' => (string) $one('SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = ? ORDER BY s.sort_order LIMIT 1', [$cat]),
        'item_code' => '', 'brand' => '', 'model_number' => '', 'unit' => 'pc', 'capital_price' => '100', 'retail_price' => '150', 'opening_qty' => (string) $qty, 'low_stock_level' => '',
        'description' => '', 'specifications' => '', 'compatibility_notes' => '', 'confirm_different' => '1']);
    return $itemsSvc->create(ItemService::readForm($v, true), $uid)['item_code'];
};
$login = static function () use ($BASE): Client {
    $cl = new Client($BASE);
    $cl->post('/login.php', ['_csrf' => $cl->get('/login.php')->token(), 'username' => 'owner', 'password' => test_password()]);
    return $cl;
};
$text = static fn(Resp $r): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode((string) preg_replace('/<[^>]*>/', ' ', $r->body), ENT_QUOTES)));
$bdir = BackupService::dir();
$b = new BackupService($app, $bdir);
$names = static fn(): array => array_column($b->all(), 'name');
$child = static fn(array $args): string => run_cmd([PHP_BINARY, __DIR__ . '/phase9-child.php', ...$args])[1];
$c = $login();
$tok = $c->get('/index.php')->token();
T::check(strlen($tok) === 64, 'logged in as the owner');
$idx = static function () use (&$c): Resp { return $c->get('/backup/index.php'); };   // $c changes after every restore
foreach (['LCD iPhone 11', 'Battery A12', 'Charging flex'] as $i => $name) { $add($name, 'CP', $i); }

// ------------------------------------------------------------------------------------------------------------
T::section('G1 every page needs a login, every change needs the form token');
$anon = new Client($BASE);
foreach (['index', 'create', 'download', 'restore', 'delete'] as $k) {
    $r = $anon->get("/backup/$k.php?file=rencille-backup-20260101-000000.sql");
    T::check($r->status === 303 && str_contains($r->location(), '/login.php'), "backup/$k.php sends to the login page", $r->status . ' ' . $r->location());
}
$bad = [];
foreach ([['create', []], ['restore', ['file' => 'x', 'confirm' => 'RESTORE']], ['delete', ['file' => 'x']]] as [$k, $f]) {
    foreach ([[], ['_csrf' => str_repeat('0', 64)]] as $t) { $r = $c->post("/backup/$k.php", $f + $t); $r->status === 403 || $bad[] = "$k $r->status"; }
}
$r = $anon->post('/backup/create.php', ['_csrf' => $anon->get('/login.php')->token()]);
T::check($bad === [] && $r->status === 303 && $names() === [], 'without the token, with a wrong one, or without a login nothing is made', json_encode([$bad, $r->status, $names()]));

T::section('G2 before the first backup (J6)');
$r = $idx();
T::check($r->status === 200 && str_contains($text($r), 'Last backup: never Time for a new one') && $r->has('No backup yet.') && $r->has('Nothing yet.'), 'the page says so');
T::check($r->has('href="' . $PATH . '/backup/index.php" aria-current="page"') || preg_match('#backup/index\.php"[^>]*aria-current="page"#', $r->body) === 1, 'Backup & Restore is the marked entry of the menu');
T::check($r->has('settings/index.php?tab=backup">change') && $c->get('/settings/index.php?tab=backup')->has('name="backup_reminder_days"'), 'the link to change the number of days opens that setting');
$d = $c->get('/index.php');
T::check($d->has('No backup has been made yet.') && $d->has("href=\"$PATH/backup/index.php\">Back up now"), 'the dashboard reminds, with a link to the page');
T::check($c->get('/backup/create.php')->status === 303 && $names() === [], 'opening the create address makes no backup');

T::section('G3 create and download');
$r = $c->post('/backup/create.php', ['_csrf' => $tok]);
$B0 = $names()[0] ?? '';
T::check($r->status === 303 && $r->location() === "$PATH/backup/index.php?made=$B0" && count($names()) === 1, 'the button makes one file and returns to the page');
$r = $c->get("/backup/index.php?made=$B0");
T::check($r->has('Backup made.') && $r->has('copy it off this computer') && $r->has("download.php?file=$B0") && $r->has($B0) && str_contains($text($r), 'Last backup: ' . when((new SettingsService($app))->get('last_backup_at')))
    && !$r->has('Time for a new one') && $r->has('bi-database-down') && !$r->has('Nothing yet.'), 'it says so, offers the download, shows the date, the list and the history');
T::check(!$c->get('/index.php')->has('Back up now'), 'the dashboard reminder is gone (J6)');
$r = $c->get("/backup/download.php?file=$B0");
T::check($r->status === 200 && $r->body === file_get_contents("$bdir/$B0") && $r->header('content-disposition') === "attachment; filename=\"$B0\"" && $r->header('content-type') === 'application/octet-stream'
    && $r->header('content-length') === (string) strlen($r->body) && str_contains((string) $r->header('cache-control'), 'no-store') && $r->header('x-content-type-options') === 'nosniff', 'the download is the same file, byte for byte, as an attachment and never cached', json_encode($r->headers));
$bad = [];
foreach (['', '../config.php', '..%2F..%2Fapp%2Fconfig.php', '..%5C..%5Capp%5Cbootstrap.php', 'history.jsonl', 'restore.lock', 'rencille-backup-20200101-000000.sql', "$B0%00.txt", "..%2Fbackups%2F$B0", 'C:%2Fxampp%2Fphp%2Fphp.ini'] as $f) {
    foreach (['download', 'restore', 'delete'] as $k) { $r = $c->get("/backup/$k.php?file=$f"); $r->status === 404 || $bad[] = "$k $f: $r->status"; }
    foreach (['restore', 'delete'] as $k) { $r = $c->post("/backup/$k.php", ['_csrf' => $tok, 'file' => urldecode($f), 'confirm' => 'RESTORE']); $r->status === 404 || $bad[] = "POST $k $f: $r->status"; }
}
$r = $c->get('/backup/download.php?file[]=x');
T::check($bad === [] && $r->status === 404 && count($names()) === 1, 'any other name or path is "not found", on every page', implode('; ', $bad));

T::section('J6 the reminder after the number of days in Settings');
$set = static fn(string $k, string $v) => (new SettingsService($app))->set($k, $v);
$last = (new SettingsService($app))->get('last_backup_at');
$set('last_backup_at', date('Y-m-d H:i:s', time() - 8 * 86400));
$r = $c->get('/index.php');
T::check($r->has('Last backup was 8 days ago.') && $r->has('at least every 7 days') && $idx()->has('Time for a new one'), '8 days after a backup, reminder at 7: shown');
$set('backup_reminder_days', '9');
T::check(!$c->get('/index.php')->has('Back up now') && !$idx()->has('Time for a new one'), 'reminder at 9 days: not shown');
$set('backup_reminder_days', '7');
$set('last_backup_at', $last);

T::section('G4 restore: what the page says, and the word RESTORE (J5)');
$B0 = $b->create();
$atBackup = $print();
$code = $add('Added later', 'CP', 5);
$add('Added too', 'PC');
$itemsSvc->delete((int) $one('SELECT id FROM inventory_items WHERE name = ?', ['Battery A12']));
$root->exec("UPDATE users SET full_name = 'Changed'");
$r = $c->get("/backup/restore.php?file=$B0");
$t = $text($r);
T::check($r->status === 200 && str_contains($t, 'it is complete and undamaged') && str_contains($t, 'This replaces ALL current data.') && str_contains($t, 'saved first as a safety backup')
    && str_contains($t, 'Item codes used since then stay reserved') && str_contains($t, 'You are logged out.'), 'the confirmation says that everything is replaced, and what is kept');
T::check(str_contains($t, 'Only restore backups that you made yourself with this system and kept in a safe place. The system checks that a backup file is complete and undamaged, '
    . 'but it cannot tell who made the file. Do not restore backup files you received from someone else.'), 'the approved warning is there, word for word');
T::check(str_contains($t, 'Items 3 4') && str_contains($t, 'Stock movements 2 2') && str_contains($t, 'Price changes 3 4'), 'it compares the backup with now', $t);
$now = $print();
$bad = [];
foreach ([null, '', 'restore', 'RESTORE!', 'yes', ['RESTORE']] as $w) {
    $r = $c->post('/backup/restore.php', ['_csrf' => $tok, 'file' => $B0] + ($w === null ? [] : ['confirm' => $w]));
    $r->status === 422 && $r->has('Type the word RESTORE in capital letters to confirm. Nothing was changed.') && $r->has('is-invalid') || $bad[] = json_encode($w) . " $r->status";
}
T::check($bad === [] && $print() === $now && count($names()) === 2, 'nothing, small letters or another word: an explanation at the field, nothing changed', implode('; ', $bad));

T::section('G5 a complete restore through the page (J2, J7)');
$other = $login();   // a second browser
$now = $print();
$r = $c->post('/backup/restore.php', ['_csrf' => $tok, 'file' => $B0, 'confirm' => ' RESTORE ']);
T::check($r->status === 303 && $r->location() === "$PATH/login.php", 'it ends at the login page', $r->status . ' ' . $r->location());
$after = $print();
$diff = fingerprint_diff($atBackup, $after);
T::check($diff === 'differs: rows:item_codes' && (int) $one('SELECT COUNT(*) FROM item_codes WHERE code = ?', [$code]) === 1, "the database is the backup again, plus $code and the other newer code, still reserved", $diff);
T::check($c->get('/index.php')->status === 303 && str_contains($text($c->get('/login.php')), 'was restored. 2 item codes used since then stay reserved. Log in with the user name and password from that backup.'), 'logged out, and the login page says what happened');
$c = $login();
$tok = $c->get('/index.php')->token();
$r = $idx();
$t = $text($r);
T::check(strlen($tok) === 64 && str_contains($t, 'Restored') && str_contains($t, '2 newer item codes kept reserved') && str_contains($t, 'Safety backup') && $one('SELECT full_name FROM users') === 'Rencille Owner', 'logging in works; list and history show the restore and the safety backup');
$safety = array_values(array_filter($names(), static fn($n) => str_starts_with($n, 'rencille-safety')))[0];
$r = $c->post('/backup/restore.php', ['_csrf' => $tok, 'file' => $safety, 'confirm' => 'RESTORE']);
T::check($r->status === 303 && fingerprint_diff($now, $print()) === '', 'restoring the safety backup undoes the restore completely', fingerprint_diff($now, $print()));
$c = $login();
$root->exec("UPDATE users SET password_hash = '" . password_hash(test_password('new'), PASSWORD_DEFAULT) . "'");
$c = new Client($BASE);
$c->post('/login.php', ['_csrf' => $c->get('/login.php')->token(), 'username' => 'owner', 'password' => test_password('new')]);
$r = $c->post('/backup/restore.php', ['_csrf' => $c->get('/index.php')->token(), 'file' => $B0, 'confirm' => 'RESTORE']);
$c = $login();
$tok = $c->get('/index.php')->token();
T::check($r->location() === "$PATH/login.php" && strlen($tok) === 64 && $other->get('/index.php')->status === 200, 'after a password change, the password from the time of the backup works again, as the page said');

T::section('G6 a file from a flash drive');
$upload = static function (array|string|null $path, string $field = 'backup') use (&$c, &$tok): Resp {   // multipart, as the form sends it
    $f = ['_csrf' => $tok];
    foreach ((array) $path as $i => $p) { $f[$field . (is_array($path) ? "[$i]" : '')] = new CURLFile($p, 'application/octet-stream', '../../evil name.sql'); }
    $path === null && $f[$field] = new CURLStringFile('', '');
    return $c->postRaw('/backup/restore.php', $f);
};
$copy = "$TDIR/from-flash-drive.sql";
copy("$bdir/$B0", $copy);
$now = $print();
$r = $upload($copy);
$up = substr((string) strrchr($r->location(), '='), 1);
T::check($r->status === 303 && preg_match('/^rencille-uploaded-\d{8}-\d{6}\.sql$/', $up) === 1 && sha1_file("$bdir/$up") === sha1_file($copy) && $c->get("/backup/restore.php?file=$up")->has('Uploaded file of') && $print() === $now,
    'a good file is checked, added to the list under a name of this system, and the confirmation page opens; nothing is replaced yet', $r->status . ' ' . $r->location());
$count = count($names());
file_put_contents("$TDIR/damaged.sql", str_replace('LCD iPhone 11', 'LCD iPhone 99', (string) file_get_contents($copy)));
file_put_contents("$TDIR/cut.sql", substr((string) file_get_contents($copy), 0, 5000));
file_put_contents("$TDIR/other.sql", "<?php echo 'hello';\n");
foreach ([["$TDIR/damaged.sql", 'This backup file is damaged or was changed: its checksum does not match its content. Nothing was changed.'], ["$TDIR/cut.sql", 'This backup file is incomplete'],
    ["$TDIR/other.sql", 'This is not a RENCILLE backup file. Nothing was changed.'], [null, 'Choose a backup file first.'], [[$copy, $copy], 'Choose a backup file first.']] as [$p, $want]) {
    $r = $upload($p);
    $s = $text($idx());
    T::check($r->status === 303 && str_contains($s, $want) && count($names()) === $count && $print() === $now, (is_string($p) ? basename($p) : ($p === null ? 'no file' : 'two files')) . ": \"$want\"", $r->status . ' ' . substr($s, 0, 400));
}
$r = $c->postRaw('/backup/restore.php', ['_csrf' => 'wrong', 'backup' => new CURLFile($copy)]);
T::check($r->status === 403 && count($names()) === $count, 'an upload without the form token is refused');
$big = "$TDIR/too-big.sql";
$fh = fopen($big, 'wb');
ftruncate($fh, ini_parse_quantity((string) ini_get('post_max_size')) + 1048576);
fclose($fh);
$r = $upload($big);
unlink($big);
T::check($r->status === 413 && $r->has('This file is too large') && str_contains($text($r), 'storage\backups') && count($names()) === $count, 'a file larger than the limit of PHP: a clear page (not "form expired") with another way', (string) $r->status);

T::section('G7 a restore that fails (J4)');
$raw = (string) file_get_contents("$bdir/$B0");
$badRow = (string) preg_replace("/^(INSERT INTO `inventory_items`.*?)'100\\.00'/m", "$1'-5.00'", $raw, 1);
$body = substr($badRow, 0, (int) strrpos($badRow, '-- RENCILLE-IMS-BACKUP-END'));
file_put_contents("$bdir/rencille-uploaded-20200101-000001.sql", $body . '-- RENCILLE-IMS-BACKUP-END sha256=' . hash('sha256', $body) . "\n");
$r = $c->post('/backup/restore.php', ['_csrf' => $tok, 'file' => 'rencille-uploaded-20200101-000001.sql', 'confirm' => 'RESTORE']);
$s = $text($idx());
T::check($r->location() === "$PATH/backup/index.php" && str_contains($s, 'The restore failed, and the data from before was put back. Nothing was changed.') && str_contains($s, 'error 4025') && str_contains($s, 'Restore failed, nothing changed')
    && fingerprint_diff($now, $print()) === '', 'the page says it failed and why; still logged in; every table as before', $r->location() . ' ' . fingerprint_diff($now, $print()));

T::section('G8 the pages during a restore and after an interrupted one');
$p = proc_open([PHP_BINARY, __DIR__ . '/phase9-child.php', 'alone'], [1 => ['pipe', 'w']], $pipes);
fgets($pipes[1]);
$bad = [];
foreach (['/index.php', '/items/index.php', '/login.php', '/backup/index.php'] as $u) {
    $r = $c->get($u);
    $r->status === 503 && $r->header('retry-after') === '10' && $r->has('A backup is being restored') && $r->has('What you just did was not saved.') || $bad[] = "$u $r->status";
}
$r = $c->post('/backup/create.php', ['_csrf' => $tok]);
$n0 = count($names());
exec('taskkill /F /PID ' . (int) proc_get_status($p)['pid'] . ' 2>NUL');
fclose($pipes[1]);
proc_close($p);
T::check($bad === [] && $r->status === 503 && count($names()) === $n0 && $c->get('/index.php')->status === 200, 'while one runs: "a backup is being restored" on every page, nothing is saved; afterwards the pages work again', implode('; ', $bad));
$out = $child(['restore', $B0, 'line', '20']);
$broken = fingerprint_diff($now, $print()) !== '';
$r = $c->get('/items/index.php');
T::check(str_contains($out, 'killed at line 20') && $broken && $r->status === 200 && $r->has('LCD iPhone 11') && fingerprint_diff($now, $print()) === '' && str_contains($text($idx()), 'Interrupted restore undone'),
    'a restore cut off half-way: the next page puts everything back, then shows itself as usual', $out . fingerprint_diff($now, $print()));
file_put_contents("$bdir/restore-running.json", '{"safety":"rencille-safety-20200101-000000.sql","from":"x"}');
$r = $c->get('/index.php');
T::check($r->status === 503 && $r->has('Your data is not lost.') && $r->has('storage\backups\rencille-safety-20200101-000000.sql') && is_file("$bdir/restore-running.json"), 'if that is not possible: a page that names the file with the data, until it works');
unlink("$bdir/restore-running.json");
T::check($c->get('/index.php')->status === 200, 'after that the pages work again');

T::section('G9 delete');
$r = $c->get("/backup/delete.php?file=$up");
T::check($r->status === 200 && $r->has('Your inventory does not change.') && is_file("$bdir/$up") && !$r->has('only backup on this computer'), 'a confirmation page first');
$r = $c->post('/backup/delete.php', ['_csrf' => $tok, 'file' => $up]);
$s = $text($idx());
clearstatcache();   // deleted by the web server, not by this program
T::check($r->status === 303 && !is_file("$bdir/$up") && preg_match('/Uploaded file of \w+ \d+, \d+ [\d:]+ [AP]M deleted\./', $s) === 1 && $c->get("/backup/delete.php?file=$up")->status === 404, 'the file is deleted, the page says so', "$r->status " . substr($s, 0, 700));
foreach ($names() as $n) { $n === $B0 || $b->delete($n); }
T::check($c->get("/backup/delete.php?file=$B0")->has('This is the only backup on this computer.'), 'a warning before deleting the last one');

T::section('G10 the backup folder and the tools cannot be opened from outside');
foreach (['/storage/backups/', '/storage/backups/rencille-backup-20260101-000000.sql', '/storage/backups/history.jsonl', '/tools/backup.php', '/tools/backup.bat', '/app/Services/BackupService.php', '/app/Views/backup/index.php'] as $u) {
    T::check($c->get($u)->status === 403, "$u: refused");
}
T::check(scandir("$PROJECT/storage/backups") === $realBackups, 'this test left nothing in the real backup folder');

T::section('page times with 10,000 items and 100,000 movements');
$ids = $root->query('SELECT id FROM subcategories ORDER BY id LIMIT 1')->fetchColumn();
$root->exec("INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, capital_price, retail_price, quantity, description)
             SELECT CONCAT('PF-', LPAD(seq, 5, '0')), CONCAT('Perf item ', seq), CONCAT('perfitem', seq), SHA2(CONCAT('perf|', seq), 256), $ids, 100, 150, 10, REPEAT('Good condition, tested. ', 8) FROM seq_1_to_10000");
$root->exec("INSERT INTO price_history (item_id, new_capital_price, new_retail_price, source, user_id) SELECT id, capital_price, retail_price, 'initial', $uid FROM inventory_items WHERE item_code LIKE 'PF-%'");
$root->exec("INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, movement_date, user_id)
             SELECT i.id, IF(s.seq = 1, 'opening', 'stock_in'), IF(s.seq = 1, 'initial_stock', 'purchase'), 1, s.seq - 1, s.seq, 100, CURDATE(), $uid
               FROM inventory_items i JOIN seq_1_to_10 s WHERE i.item_code LIKE 'PF-%' ORDER BY s.seq, i.id");
$t0 = microtime(true);
$r = $c->post('/backup/create.php', ['_csrf' => $tok]);
$big = $names()[0];
printf("timing: create a backup of %s: %.1f s\n", file_size((int) filesize("$bdir/$big")), microtime(true) - $t0);
T::check($r->status === 303, 'the backup is made');
foreach (['/backup/index.php', '/index.php', "/backup/delete.php?file=$big", "/backup/restore.php?file=$big"] as $u) {
    $times = [];
    for ($k = 0; $k < 3; $k++) { $t0 = microtime(true); $r = $c->get($u); $times[] = microtime(true) - $t0; }
    sort($times);
    $ms = (int) round($times[1] * 1000);
    printf("timing: %-60s %4d ms\n", strtok($u, '?'), $ms);
    T::check($r->status === 200 && $times[1] < 1.0, strtok($u, '?') . ": $ms ms" . (str_contains($u, 'restore') ? ' (it checks the whole file)' : ''), (string) $r->status);
}
$t0 = microtime(true);
$r = $c->post('/backup/restore.php', ['_csrf' => $tok, 'file' => $big, 'confirm' => 'RESTORE']);
printf("timing: restore it, with the safety backup: %.1f s\n", microtime(true) - $t0);
T::check($r->location() === "$PATH/login.php" && microtime(true) - $t0 < 60, sprintf('a restore of this size through the page: %.1f s', microtime(true) - $t0));

T::section('nothing else: no PHP errors, no files outside the test folder');
T::check($PHP_ERRORS_IN_PAGES === [], 'no PHP warning or error appeared in any page', implode(', ', array_unique($PHP_ERRORS_IN_PAGES)));
$log = array_filter(explode("\n", is_file("$TDIR/php-errors.log") ? trim((string) file_get_contents("$TDIR/php-errors.log")) : ''));
$expected = array_filter($log, static fn($l) => preg_match('/RENCILLE: (restore of rencille-uploaded-20200101-000001\.sql failed|undoing an interrupted restore with rencille-safety-20200101-000000\.sql failed|The restore was interrupted|refused a POST without a valid CSRF token: \/rencille\/backup\/)/', $l) === 1);
T::check($log !== [] && count($expected) === count($log), "the error log names the refused forms and the failures made on purpose, nothing else", substr(implode("\n", array_diff($log, $expected)), 0, 1500));
T::done();
