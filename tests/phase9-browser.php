<?php
declare(strict_types=1);

/*
 * Phase 9, suite T: Backup & Restore in a real browser (headless Chrome) at 360, 768, 1280 and 1920 px wide, dark and
 * light. Every page view gets the checks of Phase 3 suite K (tests/browser-lib.php): no sideways scroll, no
 * console/script/load/CSP errors, contrast WCAG AA from the real colours, labels and names, one h1; and the list of
 * backups is not cut off. It makes a backup, downloads it, chooses it in the upload form, types the confirmation word
 * wrongly and correctly, and logs in again, all by clicking and typing; then the pages shown during a restore and after
 * one that could not be undone.
 *
 * Run through tests/phase3-web.sh (temporary Apache in test mode) on a freshly installed test database, with
 * RENCILLE_TEST_OUT set to the run's results folder. Chrome runs with its own profile inside the run's temporary
 * folder and is closed at the end (only the processes it started are ever stopped). Screenshots of views that passed
 * are kept only when named in $KEEP; a view that fails always keeps its screenshot.
 */

require __DIR__ . '/lib.php';
require __DIR__ . '/browser-lib.php';   // Cdp, BrowserSession

use App\Core\Database;
use App\Core\Validator;
use App\Services\BackupService;
use App\Services\ItemService;
use App\Services\UserService;

$DB = require_test_mode();
$BASE = rtrim((string) getenv('RENCILLE_TEST_BASE'), '/');
$TDIR = (string) getenv('RENCILLE_TEST_DIR');
$OUT = (string) getenv('RENCILLE_TEST_OUT');
if (!preg_match('#^http://127\.0\.0\.1:\d+/rencille$#', $BASE) || !str_starts_with(basename($TDIR), 'rencille-test-') || !is_dir($TDIR)
    || !str_contains(str_replace('\\', '/', $OUT), '/tests/results/runs/') || !is_dir($OUT)) {
    fwrite(STDERR, "Run through tests/phase3-web.sh with RENCILLE_TEST_OUT set to the run's results folder.\n");
    exit(1);
}
$SHOTS = "$OUT/screenshots";
if (!is_dir($SHOTS) && !mkdir($SHOTS)) {
    fwrite(STDERR, "cannot create $SHOTS\n");
    exit(1);
}
$root = root_pdo($DB);
$app = Database::app();
$items = new ItemService($app);
$uid = (int) (new UserService($app))->create('Rencille Owner', 'owner', test_password())['id'];
$add = static function (string $name, int $qty) use ($items, $uid, $root): void {
    $v = new Validator(['name' => $name, 'subcategory_id' => (string) $root->query('SELECT MIN(id) FROM subcategories')->fetchColumn(), 'item_code' => '', 'brand' => '', 'model_number' => '', 'unit' => 'pc',
        'capital_price' => '100', 'retail_price' => '150', 'opening_qty' => (string) $qty, 'low_stock_level' => '', 'description' => '', 'specifications' => '', 'compatibility_notes' => '', 'confirm_different' => '1']);
    $items->create(ItemService::readForm($v, true), $uid);
};
foreach (['LCD iPhone 11 Incell' => 3, 'Battery Samsung A12' => 8, 'Charging flex A02' => 0] as $name => $n) { $add($name, $n); }
$svc = new BackupService($app, $bdir = BackupService::dir());

$b = new BrowserSession($BASE, $TDIR, $SHOTS);
$set = static function (string $id, string $value) use ($b): void {
    $b->js('(() => { const el = document.getElementById(' . json_encode($id) . '); el.value = ' . json_encode($value) . '; el.dispatchEvent(new Event("input", {bubbles: true})); })()');
};
$body = static fn(): string => (string) $b->js('document.body.innerText');
$path = static fn(): string => (string) $b->js('location.pathname + location.search');
$login = static function () use ($b, $set): void {
    $b->go('/login.php');
    $set('username', 'owner');
    $set('password', test_password());
    $b->submit('form button[type=submit]');
};
$KEEP = ['backup-0360-dark', 'backup-1280-light', 'restore-0360-light', 'restore-1280-dark', 'restored-login-1280-dark', 'restoring-1280-light', 'restore-failed-0360-dark'];

try {
    $b->start();

    T::section('T1 before the first backup');
    $b->viewport(1280, 800);
    $login();
    T::check(str_ends_with($path(), '/index.php') && str_contains($body(), 'No backup has been made yet.'), 'logged in; the dashboard reminds', $path());
    $b->submit('.alert-warning a.alert-link');
    T::check(str_ends_with($path(), '/backup/index.php') && str_contains($body(), 'No backup yet.'), '"Back up now" opens Backup & Restore');
    $b->problems();
    $b->everyView('backup-empty', '/backup/index.php', null, [360, 1280]);

    T::section('T2 make a backup and download it');
    $b->viewport(1280, 800);
    $b->go('/backup/index.php');
    $b->js('window.__n = 0; document.querySelector("form[action$=\'create.php\']").addEventListener("submit", () => { window.__n++; });');
    $b->load(static fn() => $b->js('(() => { const btn = document.querySelector("form[action$=\'create.php\'] button"); btn.click(); btn.click(); btn.click(); })()'));
    $files = array_column($svc->all(), 'name');
    T::check(count($files) === 1 && str_contains($body(), 'Backup made.') && str_contains($body(), $files[0]), 'three quick clicks on "Create backup now" make one backup; the page says so', json_encode($files));
    $B0 = $files[0];
    mkdir("$TDIR/downloads");
    $b->cdp->send('Browser.setDownloadBehavior', ['behavior' => 'allow', 'downloadPath' => str_replace('/', '\\', realpath("$TDIR/downloads"))]);
    $b->js('document.querySelector("a[href*=\'download.php\']").click()');
    for ($i = 0; $i < 50 && !is_file("$TDIR/downloads/$B0"); $i++) { usleep(100000); clearstatcache(); }
    T::check(is_file("$TDIR/downloads/$B0") && sha1_file("$TDIR/downloads/$B0") === sha1_file("$bdir/$B0"), '"Download it" saves the same file under its name');
    $b->problems();

    T::section('T3 the page with every kind of backup');
    $add('Added after the backup', 1);
    $svc->addUpload("$bdir/$B0");
    copy("$bdir/$B0", "$bdir/before-upgrade-20261201-080000.sql");
    copy("$bdir/$B0", "$bdir/rencille-safety-20261205-173000.sql");
    $b->everyView('backup', '/backup/index.php', static function (int $w) use ($b): void {
        $cut = $b->js('JSON.stringify([...document.querySelectorAll(".table-responsive")].filter(e => e.scrollWidth > e.clientWidth + 1).map(e => e.scrollWidth + " > " + e.clientWidth))');
        T::check($cut === '[]' && (int) $b->js('[...document.querySelectorAll(".backup-table a")].filter(a => a.offsetParent !== null).length') === 12, "the list at $w px: nothing cut off, all three buttons on each row", (string) $cut);
    }, [], true);

    T::section('T4 the confirmation page');
    $b->everyView('restore', "/backup/restore.php?file=$B0");
    $b->everyView('delete', "/backup/delete.php?file=$B0", null, [360, 1280]);
    $b->viewport(1280, 800);
    $b->go("/backup/restore.php?file=$B0");
    $set('confirm', 'restore');
    $b->submit('form[action$="restore.php"] button[type=submit]');
    T::check(str_contains($body(), 'Type the word RESTORE in capital letters to confirm. Nothing was changed.') && $b->js('document.getElementById("confirm").classList.contains("is-invalid")') === true, 'the word in small letters: explained at the field');
    $b->inspect('restore-wrong-word', 1280, (string) $b->js('document.documentElement.dataset.bsTheme'));
    file_put_contents("$bdir/rencille-uploaded-20261202-090000.sql", substr((string) file_get_contents("$bdir/$B0"), 0, 4000));
    $b->everyView('restore-refused', '/backup/restore.php?file=rencille-uploaded-20261202-090000.sql', null, [360, 1280]);
    T::check(str_contains($body(), 'This backup file is incomplete') && $b->js('document.getElementById("confirm") === null') === true, 'a damaged file of the list: says why, offers no restore');

    T::section('T5 choose the downloaded file and restore it');
    $b->viewport(1280, 800);
    $b->go('/backup/index.php');
    $b->theme('dark');
    $obj = $b->cdp->send('Runtime.evaluate', ['expression' => 'document.getElementById("backup")'], $b->S)['result']['objectId'];
    $b->cdp->send('DOM.setFileInputFiles', ['files' => [str_replace('/', '\\', realpath("$TDIR/downloads/$B0"))], 'objectId' => $obj], $b->S);
    $b->submit('#restore-file button[type=submit]');
    T::check(str_contains($path(), '/backup/restore.php?file=rencille-uploaded-') && str_contains($body(), 'This replaces ALL current data.'), 'the chosen file is checked and its confirmation page opens', $path());
    $set('confirm', 'RESTORE');
    $b->submit('form[action$="restore.php"] button[type=submit]');
    T::check(str_ends_with($path(), '/login.php') && str_contains($body(), 'was restored. 1 item code used since then stays reserved.'), 'after RESTORE: the login page with the result', $path() . ' ' . substr($body(), 0, 300));
    $b->inspect('restored-login', 1280, 'dark');
    $login();
    $b->go('/items/index.php');
    T::check(str_contains($body(), 'LCD iPhone 11 Incell') && !str_contains($body(), 'Added after the backup'), 'logged in again: the items of the backup');
    $b->problems();

    T::section('T6 the pages during a restore and when putting back did not work');
    foreach (['dark', 'light'] as $th) {
        $b->viewport(1280, 800);
        $b->go('/index.php');
        $b->theme($th);
        $p = proc_open([PHP_BINARY, __DIR__ . '/phase9-child.php', 'alone'], [1 => ['pipe', 'w']], $pipes);
        fgets($pipes[1]);
        foreach ([360, 1280] as $w) { $b->viewport($w, 800); $b->go('/index.php'); $b->inspect('restoring', $w, $th); }
        exec('taskkill /F /PID ' . (int) proc_get_status($p)['pid'] . ' 2>NUL');
        fclose($pipes[1]);
        proc_close($p);
        file_put_contents("$bdir/restore-running.json", '{"safety":"rencille-safety-20200101-000000.sql"}');
        foreach ([360, 1280] as $w) { $b->viewport($w, 800); $b->go('/index.php'); $b->inspect('restore-failed', $w, $th); }
        unlink("$bdir/restore-running.json");
    }
    T::check(str_contains($body(), 'Your data is not lost.'), 'it names the file that holds the data');
    $b->submit('a.btn-primary');
    T::check(str_ends_with($path(), '/index.php') && str_contains($body(), 'Dashboard'), '"Try again" leads back once it works');

    foreach ($b->summary as [$name, $w, $th, $ok, , , $file]) {   // only this run's own files, in its own folder
        if ($ok && !in_array(basename($file, '.png'), $KEEP, true)) {
            unlink("$SHOTS/$file");
        }
    }
    echo "\nscreenshots: " . count(glob("$SHOTS/*.png")) . ' kept of ' . count($b->summary) . " page views in $SHOTS\n";
} catch (Throwable $e) {
    T::check(false, 'browser checks ran to the end', $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $b->close();
}
T::done();
