<?php
declare(strict_types=1);

/*
 * Phase 2, suite R: the test-safety rules themselves (tests/lib.php "SAFETY RULE", tests/cleanup.php).
 *
 * This suite plants DECOYS - a database with data, accounts, credential-shaped files, a folder and a web
 * probe file, all with names the old pattern cleanup ("rencille_test*") would have deleted. The decoys
 * are created and recorded by the GATE's registry (this run made them, so the gate may remove them at
 * the end). Second, independent INNER registries then play "a test run": from their point of view the
 * decoys already existed. The suite proves that an inner run never touches them: empty cleanup removes
 * nothing, colliding claims are refused without registering or deleting anything, an inner run's own
 * resources are removed exactly, cleanup is idempotent, leftovers make the check fail, forged registry
 * records are rejected, and ownership is proven by the resource's identity - never by a time.
 */

require __DIR__ . '/lib.php';

use App\Core\Config;

$P = APP_ROOT;
$root = root_pdo();
$O = TestRun::path();   // the gate's registry

// ------------------------------------------------------------------------------------------------ decoys
$decoyFiles = [
    norm_path(Config::testCredentialsPath($P, 'rencille_test_decoy')),
    norm_path(Config::testCredentialsPath($P, 'rencille_test_file')),
    norm_path("$P/zz-http-probe.html"),
];
$decoyAccounts = ['rencille_test_decoy_app@localhost', 'rencille_test_decoy_maint@localhost', 'rencille_test_other@%', 'rencille_test_acct_maint@localhost'];
$decoys = [['database', 'rencille_test_decoy']];
foreach ($decoyAccounts as $acc) {
    $decoys[] = ['account', $acc];
}
foreach ($decoyFiles as $f) {
    $decoys[] = ['file', $f];
}
TestRun::claim($root, $decoys);   // all or nothing, in the gate's registry: refused (deleting nothing) if any already exists
TestRun::createDatabase($root, 'rencille_test_decoy');
$root->exec('CREATE TABLE rencille_test_decoy.keep_me (id INT PRIMARY KEY, note VARCHAR(40)) ENGINE=InnoDB');
$root->exec("INSERT INTO rencille_test_decoy.keep_me VALUES (1, 'must survive'), (2, 'another project''s data')");
foreach ($decoyAccounts as $acc) {
    TestRun::createAccount($root, $acc);
}
$root->exec("GRANT SELECT ON rencille_test_decoy.* TO 'rencille_test_decoy_app'@'localhost'");
foreach ($decoyFiles as $f) {
    TestRun::createFile($f, "decoy - not created by the inner test run\n");
}
$decoyDir = temp_copy_dir('decoy');   // created and recorded by the gate's registry as well
file_put_contents("$decoyDir/keep.txt", "decoy folder content\n");

$decoyState = static function () use ($root, $decoyFiles, $decoyDir, $decoyAccounts): array {
    $s = ['db' => db_fingerprint($root, 'rencille_test_decoy')];
    $s['rows'] = $root->query('SELECT * FROM rencille_test_decoy.keep_me ORDER BY id')->fetchAll(PDO::FETCH_NUM);
    foreach ($decoyAccounts as $acc) {
        [$u, $h] = explode('@', $acc);
        $s["account $acc"] = in_array($h, account_hosts($root, $u), true) ? $root->query("SHOW CREATE USER '$u'@'$h'")->fetchAll(PDO::FETCH_COLUMN) : 'MISSING';
    }
    foreach ($decoyFiles as $f) {
        $s["file $f"] = is_file($f) ? hash_file('sha256', $f) : 'MISSING';
    }
    $s['dir'] = is_file("$decoyDir/keep.txt") ? hash_file('sha256', "$decoyDir/keep.txt") : 'MISSING';
    return $s;
};
$initial = $decoyState();
$intact = static function (string $after) use ($decoyState, $initial): void {
    $now = $decoyState();
    $diff = [];
    foreach ($initial as $k => $v) {
        if (($now[$k] ?? null) !== $v) {
            $diff[] = $k;
        }
    }
    T::check($diff === [], "decoys untouched $after (database + rows, 4 accounts, 3 files, folder)", implode(', ', $diff));
};

T::section('R1 the decoys are exactly what the old pattern cleanup would have deleted');
foreach (['rencille_test_decoy', 'rencille_test_decoy_app', 'rencille_test_other', 'rencille_test_acct_maint'] as $n) {
    T::check((bool) preg_match('/^rencille_test/', $n), "'$n' matches the old pattern rencille_test*");
}
T::check(!in_array(false, array_map('is_file', $decoyFiles), true) && is_dir($decoyDir), 'decoy files and folder are in place');

// ------------------------------------------------------------------------------------------------ inner run
$innerDir = temp_copy_dir('inner');
$I = TestRun::create("$innerDir/run");
$inner = static fn(array $cmd): array => run_cmd(array_merge([PHP_BINARY], $cmd), [TestRun::ENV => $I, 'RENCILLE_DB_NAME' => null]);

T::section('R2 cleanup of a run that registered nothing removes nothing');
[$rc, $out] = $inner(["$P/tests/cleanup.php"]);
T::check($rc === 0 && str_contains($out, 'remaining=0') && !str_contains($out, 'removed:'), "exit $rc, nothing removed", $out);
$intact('after cleanup of an empty run');

T::section('R3 name collisions are refused; nothing is registered and nothing is deleted');
foreach ([
    'existing database (and its accounts and file)' => ['claim-install', 'rencille_test_decoy'],
    'existing account only (rencille_test_acct_maint)' => ['claim-install', 'rencille_test_acct'],
    'existing credential file only' => ['claim-install', 'rencille_test_file'],
    "existing account on host '%'" => ['claim', 'account', 'rencille_test_other@%'],
    'existing folder' => ['claim', 'dir', $decoyDir],
    'existing web probe file' => ['claim', 'file', "$P/zz-http-probe.html"],
    'all-or-nothing: one free name together with one existing name' => ['claim', 'database', 'rencille_test_inner', 'database', 'rencille_test_decoy'],
    'the full preflight' => ['preflight'],
] as $label => $args) {
    [$rc, $out] = $inner(array_merge(["$P/tests/test-run.php"], $args));
    T::check($rc === 3 && str_contains($out, 'NAME COLLISION') && str_contains($out, 'Nothing was registered and nothing was deleted'), "$label: refused (exit $rc)", $out);
    T::check(TestRun::resources($I) === [], "$label: the inner registry is still empty");
}
$intact('after the refused claims');

T::section('R4 a run removes exactly what it created');
[$rc, $out] = $inner(["$P/tests/test-run.php", 'install', 'rencille_test_inner']);
T::check($rc === 0 && str_contains($out, 'READY'), "the inner run installed rencille_test_inner with the real installer (exit $rc)", $out);
$created = ['database rencille_test_inner', 'account rencille_test_inner_app@localhost', 'account rencille_test_inner_maint@localhost',
    'file ' . norm_path(Config::testCredentialsPath($P, 'rencille_test_inner'))];
$left = TestRun::remaining($root, $I);
sort($left);
$want = $created;
sort($want);
T::check($left === $want, 'the inner run registered exactly its 4 resources, and they exist', implode(', ', $left));
$recorded = array_map(static fn(array $b): string => $b['type'] . ' ' . $b['key'], TestRun::creations($I));
sort($recorded);
T::check($recorded === $want, 'and holds a creation record (its identity) for each of the 4, because the installer reported creating them', implode(', ', $recorded));
[$rc, $out] = $inner(["$P/tests/cleanup.php"]);
T::check($rc === 0 && substr_count($out, 'removed:') === 4 && str_contains($out, 'remaining=0'), "cleanup removed exactly those 4 (exit $rc)", $out);
T::check(!db_exists($root, 'rencille_test_inner') && account_hosts($root, 'rencille_test_inner_app') === [] && !is_file(Config::testCredentialsPath($P, 'rencille_test_inner')), 'they are gone');
$intact('after the inner run cleaned up');

T::section('R5 cleanup is idempotent');
[$rc, $out] = $inner(["$P/tests/cleanup.php"]);
T::check($rc === 0 && !str_contains($out, 'removed:') && str_contains($out, 'remaining=0'), "second cleanup: nothing to remove, exit $rc", $out);
[$rc, $out] = $inner(["$P/tests/cleanup.php"]);
T::check($rc === 0 && str_contains($out, 'remaining=0'), "third cleanup: still exit $rc", $out);

T::section('R6 the gate check fails while the run\'s own resources remain');
[$rc, $out] = $inner(["$P/tests/test-run.php", 'install', 'rencille_test_inner']);
T::check($rc === 0, "re-created rencille_test_inner (exit $rc)", $out);
[$rc, $out] = $inner(["$P/tests/cleanup.php", '--check']);
T::check($rc === 1 && str_contains($out, 'remaining=4') && !str_contains($out, 'removed:'), "check reports remaining=4 and exits 1 (removing nothing)", $out);
[$rc, $out] = $inner(["$P/tests/cleanup.php"]);
[$rc2, $out2] = $inner(["$P/tests/cleanup.php", '--check']);
T::check($rc === 0 && $rc2 === 0 && str_contains($out2, 'remaining=0'), 'after cleanup the check passes', $out . $out2);

T::section('R7 lower-level guards');
putenv(TestRun::ENV . "=$I");   // in-process: act as the inner run
try {
    remove_tree($decoyDir);
    T::check(false, 'remove_tree() refuses a folder the run did not register');
} catch (RuntimeException $e) {
    T::check(str_contains($e->getMessage(), 'not registered by this test run') && is_dir($decoyDir), 'remove_tree() refuses a folder the run did not register', $e->getMessage());
}
try {
    TestRun::release($root, [['database', 'rencille_test_decoy']]);
    T::check(false, 'release() refuses a database the run did not register');
} catch (RuntimeException $e) {
    T::check(str_contains($e->getMessage(), 'not registered by this test run') && db_exists($root, 'rencille_test_decoy'), 'release() refuses a database the run did not register', $e->getMessage());
}
foreach ([['database', 'unrelated_guard_fixture'], ['database', 'rencille'], ['account', 'root@localhost'], ['account', 'rencille_app@localhost'],
          ['file', "$P/app/config.php"], ['dir', 'C:/xampp/htdocs/rencille'], ['dir', norm_path(sys_get_temp_dir())]] as [$t, $k]) {
    try {
        TestRun::claim($root, [[$t, $k]], $I);
        T::check(false, "a non-test name can never be claimed: $t $k");
    } catch (InvalidArgumentException $e) {
        T::check(true, "a non-test name can never be claimed: $t $k");
    } catch (Throwable $e) {
        T::check(false, "a non-test name can never be claimed: $t $k", get_class($e) . ' ' . strtok($e->getMessage(), "\n"));
    }
}
putenv(TestRun::ENV . "=$O");   // back to the gate's registry
[$rc, $out] = run_cmd(['bash', "$P/tests/http-test.sh"]);
T::check($rc === 3 && str_contains($out, 'already exists and was not created by this test'), "the web test refuses to touch an existing probe file (exit $rc)", $out);
$intact('after all checks');

// ------------------------------------------------------------------------------------------------ paths
T::section('R8 file and folder paths: matching names outside the approved folders can never be claimed, released or deleted');
$tag = bin2hex(random_bytes(4));
$tmpRoot = norm_path(sys_get_temp_dir());
$madeFiles = [];   // path => identity: this section removes only what it made, and only while it is still that
$madeDirs = [];
$madeLinks = [];
$idOf = static function (string $type, string $p): string {
    try {
        return TestRun::identity(null, $type, $p);
    } catch (RuntimeException) {
        return 'UNREADABLE';
    }
};
$ensureDir = static function (string $d) use (&$ensureDir, &$madeDirs, $idOf): void {   // records only folders it creates
    if (is_dir($d)) {
        return;
    }
    $ensureDir(dirname($d));
    mkdir($d);
    $madeDirs[$d] = $idOf('dir', $d);
};
$plant = static function (string $f) use ($ensureDir, &$madeFiles, $idOf): void {   // never overwrites anything
    if (file_exists($f) || is_link($f)) {
        throw new TestCollision("NAME COLLISION - $f already exists and was not created by this test. Nothing was registered and nothing was deleted.");
    }
    $ensureDir(dirname($f));
    $fh = fopen($f, 'xb');
    fwrite($fh, "outside decoy $f - must survive\n");
    fclose($fh);
    $madeFiles[$f] = $idOf('file', $f);
};
$junction = static function (string $link, string $target) use (&$madeLinks): bool {   // any user may create junctions on Windows
    if (file_exists($link) || is_link($link)) {
        throw new TestCollision("NAME COLLISION - $link already exists. Nothing was changed.");
    }
    exec('cmd /c mklink /J ' . escapeshellarg(str_replace('/', '\\', $link)) . ' ' . escapeshellarg(str_replace('/', '\\', $target)) . ' 2>&1', $o, $rc);
    clearstatcache();
    if ($rc === 0) {
        $madeLinks[$link] = (string) (lstat($link)['ino'] ?? '');   // the junction's own file ID
    }
    return $rc === 0;
};

// A folder OUTSIDE every approved place that copies the project layout (its name is not rencille-test-*,
// so it can never be a registered test folder), wrong places inside the project, and a wrong place inside
// a registered project copy.
$outside = "$tmpRoot/rencille-outside-$tag";
$regDir = temp_copy_dir('pathcheck');   // created by this run: a legitimate project-copy root
$targets = [
    "$outside/rencille_test.php", "$outside/zz-http-probe.html", "$outside/storage/test-db/rencille_test.php",
    "$P/rencille_test_out$tag.php", "$P/storage/rencille_test_out$tag.php", "$P/storage/test-db/sub$tag/rencille_test.php",
    "$P/storage/test-db/zz-http-probe.html", "$P/tests/zz-http-probe.html",
    "$regDir/rencille_test.php", "$regDir/elsewhere/storage/test-db/rencille_test.php", "$regDir/elsewhere/zz-http-probe.html",
];
foreach ($targets as $f) {
    $plant($f);
}
$hashes = static function () use ($targets): array {
    return array_map(static fn(string $f): string => is_file($f) ? hash_file('sha256', $f) : 'MISSING', array_combine($targets, $targets));
};
$before = $hashes();

// Registries made for these checks with CORRECT signatures (TestRun::signUncheckedForTests - what someone
// holding the run's key could write), so the signature check passes and every refusal below can only come
// from the path rules themselves. Each lists the registered copy folder, so it IS an approved copy root.
$tamperNo = 0;
$handRegistry = static function (array $entries, ?array $roots = null) use ($innerDir, &$tamperNo, $regDir): string {
    $X = TestRun::create("$innerDir/hand-" . (++$tamperNo));
    foreach ($roots ?? [$regDir] as $r) {   // registered copy folders = approved project-copy roots
        TestRun::signUncheckedForTests($X, 'dir', norm_path($r));
    }
    foreach ($entries as [$type, $key]) {
        TestRun::signUncheckedForTests($X, $type, $key);
    }
    return $X;
};
$Y = $handRegistry([]);   // for claims

// Every case below: claim refused (registry unchanged); a TAMPERED registry naming it makes release()
// refuse and cleanup.php stop with an error before removing anything; the planted file is unchanged.
$refusedEverywhere = static function (string $type, string $key, string $label, ?array $roots = null) use ($root, $Y, $handRegistry, $P): void {
    $claimOk = false;
    $reason = 'accepted!';
    $Y = $roots === null ? $Y : $handRegistry([], $roots);
    $before = TestRun::resources($Y);
    try {
        TestRun::claim($root, [[$type, $key]], $Y);
    } catch (InvalidArgumentException $e) {
        $claimOk = TestRun::resources($Y) === $before;
        $reason = preg_replace('/^(.{0,70}).*$/s', '$1', preg_replace('/: [A-Za-z]:[^ ]*|: \/\/\S*|: \S+$/', '', $e->getMessage()));
    } catch (Throwable $e) {   // anything else (e.g. treated as a valid name that collides) is a failure, not a crash
        $reason = 'not refused as an invalid path: ' . get_class($e) . ' ' . strtok($e->getMessage(), "\n");
    }
    $X = $handRegistry([[$type, $key]], $roots);
    $releaseOk = false;
    try {
        TestRun::release($root, [[$type, $key]], $X);
    } catch (InvalidArgumentException|RuntimeException) {
        $releaseOk = true;
    }
    [$rc, $out] = run_cmd([PHP_BINARY, "$P/tests/cleanup.php", "--registry=$X"]);
    $cleanupOk = $rc === 1 && str_contains($out, 'ERROR') && !str_contains($out, 'removed:');
    T::check($claimOk && $releaseOk && $cleanupOk, "$label: claim refused, release refused, cleanup.php refused (exit $rc)\n          reason: $reason",
        'claim ' . var_export($claimOk, true) . ', release ' . var_export($releaseOk, true) . ", cleanup: $out");
};

foreach ([
    "$outside/rencille_test.php" => 'credential name in a folder outside the project',
    "$outside/storage/test-db/rencille_test.php" => 'credential name in an outside folder that copies the project layout',
    "$P/rencille_test_out$tag.php" => 'credential name in the project folder itself',
    "$P/storage/rencille_test_out$tag.php" => 'credential name in storage/ instead of storage/test-db/',
    "$P/storage/test-db/sub$tag/rencille_test.php" => 'credential name in a sub-folder of storage/test-db/',
    "$regDir/rencille_test.php" => 'credential name directly in a registered project copy (not in its storage/test-db/)',
    "$regDir/elsewhere/storage/test-db/rencille_test.php" => 'credential name in a nested layout inside a registered copy',
    "$outside/zz-http-probe.html" => 'web probe name in a folder outside the project',
    "$P/storage/test-db/zz-http-probe.html" => 'web probe name in storage/test-db/ instead of the project folder',
    "$P/tests/zz-http-probe.html" => 'web probe name in tests/ instead of the project folder',
    "$regDir/elsewhere/zz-http-probe.html" => 'web probe name in a sub-folder of a registered copy',
] as $key => $label) {
    $refusedEverywhere('file', $key, $label);
}

T::section('R8b path traversal and other spellings of a path');
foreach ([
    "$P/storage/test-db/../rencille_test_out$tag.php" => "'..' out of storage/test-db/ (to a real file)",
    str_replace('/', '\\', "$P/storage/test-db/../rencille_test_out$tag.php") => "'..' written with backslashes",
    "$regDir/storage/test-db/../../../rencille-outside-$tag/rencille_test.php" => "'..' from a registered copy to the outside folder",
    "$P/storage/test-db/./rencille_test_x$tag.php" => "a '.' segment",
    "$P/storage/test-db./rencille_test_x$tag.php" => "a folder name with a trailing dot (Windows ignores it)",
    "$P/storage/test-db /rencille_test_x$tag.php" => 'a folder name with a trailing space',
    "$P/storage/test-db/rencille_test_x$tag.php:evil" => "an NTFS stream name (':')",
    "$P/storage/test-db//rencille_test_x$tag.php" => 'an empty path segment',
    "storage/test-db/rencille_test_rel$tag.php" => 'a relative path',
    "//127.0.0.1/c$/xampp/htdocs/rencille/storage/test-db/rencille_test_unc$tag.php" => 'a network (UNC) path',
] as $key => $label) {
    $refusedEverywhere('file', $key, $label);
}
foreach ([
    "$tmpRoot/rencille-test-x$tag/../rencille-outside-$tag" => "folder: '..' from a test-named folder to the outside folder",
    $outside => 'folder: not named rencille-test-*',
    "$tmpRoot/rencille-outside-$tag/rencille-test-nested" => 'folder: test-named but not directly in the temp folder',
    $tmpRoot => 'folder: the temp folder itself',
    'C:/xampp/htdocs/rencille' => 'folder: the installed project folder',
] as $key => $label) {
    $refusedEverywhere('dir', $key, $label);
}

T::section('R8c links and junctions');
if (@symlink("$outside/rencille_test.php", "$P/storage/test-db/rencille_test_lnk$tag.php")) {
    $madeLinks["$P/storage/test-db/rencille_test_lnk$tag.php"] = (string) (lstat("$P/storage/test-db/rencille_test_lnk$tag.php")['ino'] ?? '');
    $refusedEverywhere('file', "$P/storage/test-db/rencille_test_lnk$tag.php", 'symbolic link in storage/test-db/ pointing to an outside file');
} else {
    echo "  skip  symbolic links: this PC does not allow creating them (Windows needs a special privilege), so no symlink can occur here; junctions are tested instead\n";
}
$jroot = temp_copy_dir('jroot');   // a registered project copy ...
mkdir("$jroot/storage");
if ($junction("$jroot/storage/test-db", "$outside/storage/test-db")) {   // ... whose storage/test-db is a junction to the outside folder
    $refusedEverywhere('file', "$jroot/storage/test-db/rencille_test.php", 'a registered copy whose storage/test-db is a junction to an outside folder', [$regDir, $jroot]);
    unset($madeLinks["$jroot/storage/test-db"]);   // removed with $jroot below
    $jdir = "$tmpRoot/rencille-test-jdir-$tag";
    if ($junction($jdir, $outside)) {   // a test-named folder that is really a junction to the outside folder
        $refusedEverywhere('dir', $jdir, 'a test-named folder that is a junction to an outside folder');
    }
    $removed = TestRun::release(null, [['dir', $jroot]]);   // registered: removing it must remove the junction, not its target
    T::check($removed === ['dir ' . norm_path($jroot)] && !file_exists($jroot) && is_file("$outside/storage/test-db/rencille_test.php"),
        'removing a registered folder that contains a junction removes the junction only; the outside files survive');
} else {
    T::check(false, 'could not create a junction for the test');
}

T::section('R8d the approved places still work');
$okFile = norm_path("$P/storage/test-db/rencille_test_ok$tag.php");
$okCopyFile = norm_path("$regDir/storage/test-db/rencille_test.php");
$okProbe = norm_path("$regDir/zz-http-probe.html");
try {
    TestRun::claim($root, [['file', $okFile], ['file', $okCopyFile], ['file', $okProbe]], $Y);
    T::check(TestRun::isRegistered($Y, 'file', $okFile) && TestRun::isRegistered($Y, 'file', $okCopyFile) && TestRun::isRegistered($Y, 'file', $okProbe),
        'claims in <project>/storage/test-db/, in a registered copy\'s storage/test-db/ and directly in a registered copy are accepted');
} catch (Throwable $e) {
    T::check(false, 'claims in the approved places are accepted', $e->getMessage());
}
T::check($hashes() === $before, 'every planted file is unchanged (' . count($targets) . ' files)', json_encode(array_diff_assoc($hashes(), $before)));

// remove what this section planted - only its own junctions, files and folders, each only while it is still
// the one this section made (same file ID), newest first
$notMine = [];
foreach (array_reverse($madeLinks, true) as $l => $ino) {
    clearstatcache();
    if ((string) (@lstat($l)['ino'] ?? '') === $ino) {
        if (!@rmdir($l)) {
            @unlink($l);
        }
    } else {
        $notMine[] = $l;
    }
}
foreach (array_reverse($madeFiles, true) as $f => $id) {
    $idOf('file', $f) === $id ? unlink($f) : $notMine[] = $f;
}
foreach (array_reverse($madeDirs, true) as $d => $id) {
    $idOf('dir', $d) === $id ? rmdir($d) : $notMine[] = $d;
}
remove_tree($regDir);
T::check($notMine === [] && !file_exists($outside) && !file_exists("$P/rencille_test_out$tag.php") && !file_exists("$P/storage/test-db/sub$tag")
    && !file_exists("$P/tests/zz-http-probe.html") && !file_exists($regDir), 'the planted files, junctions and folders are removed again (each checked by its file ID first)', implode(', ', $notMine));

// ------------------------------------------------------------------------------------------------ integrity + ownership
T::section('R9 being listed in registry.json is not deletion authority: signatures and creation records come first');
// PRE-EXISTING resources with VALID test names: made now by this gate run and recorded in the GATE's
// registry only. For the inner run below they already existed, so none of them is the inner run's.
$fdb = 'rencille_test_forge';
$facc = 'rencille_test_forge_app@localhost';
$ffile = norm_path(Config::testCredentialsPath($P, $fdb));
TestRun::claim($root, [['database', $fdb], ['account', $facc], ['file', $ffile]]);   // refused, deleting nothing, if any exists
TestRun::createDatabase($root, $fdb);
$root->exec("CREATE TABLE $fdb.keep_me (id INT PRIMARY KEY, note VARCHAR(40)) ENGINE=InnoDB");
$root->exec("INSERT INTO $fdb.keep_me VALUES (1, 'pre-existing: must survive')");
TestRun::createAccount($root, $facc);
TestRun::createFile($ffile, "pre-existing credential-shaped file - must survive\n");
$fdir = temp_copy_dir('forgedecoy');
file_put_contents("$fdir/keep.txt", "pre-existing folder content - must survive\n");

// A LEGITIMATE inner run J that creates its own database (+ 2 accounts + credential file, through the real
// installer) and its own folder - and is never closed, like an interrupted run.
$runDir = temp_copy_dir('forgerun');
$J = TestRun::create("$runDir/run");
$ownDb = 'rencille_test_own';
$ownCred = norm_path(Config::testCredentialsPath($P, $ownDb));
$ownDir = norm_path(sys_get_temp_dir()) . '/rencille-test-own-' . bin2hex(random_bytes(5));
[$rc, $out] = run_installer($P, $ownDb, [], [$O, $J]);   // recorded in the gate's registry too, so a crash here still gets cleaned
TestRun::createDir($ownDir, [$O, $J]);
file_put_contents("$ownDir/own.txt", "the inner run's own folder\n");
$legit = ["database $ownDb", "account {$ownDb}_app@localhost", "account {$ownDb}_maint@localhost", "file $ownCred", "dir $ownDir"];
sort($legit);
$born = array_map(static fn(array $b): string => $b['type'] . ' ' . $b['key'], TestRun::creations($J));
sort($born);
T::check($rc === 0 && $born === $legit && count(TestRun::resources($J)) === 5,
    'the legitimate inner run created and recorded its 5 resources (database, 2 accounts, credential file, folder)', "$out " . implode(', ', $born));
// A second legitimate run L that claimed a folder name while it was free, but never created it: someone
// else (here: the gate) created a folder with that name afterwards.
$lateDir = norm_path(sys_get_temp_dir()) . '/rencille-test-late-' . bin2hex(random_bytes(5));
$L = TestRun::create("$runDir/claimed-only/run");
TestRun::claim(null, [['dir', $lateDir]], $L);   // free: claimed by L ...
TestRun::createDir($lateDir);                     // ... then created by someone else (the gate)
file_put_contents("$lateDir/late.txt", "someone else's folder at a name another run claimed\n");
$idOrMissing = static function (?PDO $r, string $type, string $key): string {
    try {
        return TestRun::identity($r, $type, $key);
    } catch (RuntimeException) {
        return 'MISSING';
    }
};
$forgeState = static fn(): array => [db_fingerprint($root, $fdb), $idOrMissing($root, 'account', $facc), is_file($ffile) ? hash_file('sha256', $ffile) : 'MISSING',
    is_file("$fdir/keep.txt") ? hash_file('sha256', "$fdir/keep.txt") : 'MISSING', is_file("$lateDir/late.txt") ? $idOrMissing(null, 'dir', $lateDir) : 'MISSING'];
$forgeBefore = $forgeState();
$legitState = static fn(): array => [db_fingerprint($root, $ownDb), is_file($ownCred) ? hash_file('sha256', $ownCred) : 'MISSING',
    is_file("$ownDir/own.txt") ? hash_file('sha256', "$ownDir/own.txt") : 'MISSING'];
$legitBefore = $legitState();

// Variants of a run's registry (J's by default: its real records + one change), each in its own folder.
$variantNo = 0;
$variant = static function (callable $edit, ?string $keyText = 'same', ?string $from = null) use ($J, $runDir, &$variantNo): string {
    $from ??= $J;
    $d = "$runDir/variant-" . (++$variantNo);
    mkdir($d);
    file_put_contents("$d/registry.json", json_encode($edit(json_decode((string) file_get_contents($from), true)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $key = $keyText === 'same' ? (string) file_get_contents(dirname($from) . '/registry.key') : $keyText;
    if ($key !== null) {
        file_put_contents("$d/registry.key", $key);
    }
    return "$d/registry.json";
};
$find = static function (array $records, string $type, string $key): array {
    foreach ($records as $r) {
        if ($r['type'] === $type && $r['key'] === $key) {
            return $r;
        }
    }
    throw new RuntimeException("no $type $key record");
};
// cleanup.php must refuse the WHOLE operation, TestRun::cleanup() must refuse too, and BOTH the inner run's
// own resources and the pre-existing ones must be left exactly as they were.
$refusesAll = static function (string $V, string $label, string $expect) use ($root, $P, $forgeState, $forgeBefore, $legitState, $legitBefore): void {
    [$rc, $out] = run_cmd([PHP_BINARY, "$P/tests/cleanup.php", "--registry=$V"]);
    $releaseRefused = false;
    try {   // in-process: the whole registry, as cleanup.php does - the forged record must stop everything
        TestRun::cleanup($root, $V);
    } catch (RegistryRefused) {
        $releaseRefused = true;
    }
    $untouched = $forgeState() === $forgeBefore && $legitState() === $legitBefore;
    $why = trim((string) strtok(preg_replace('/^.*?(REGISTRY REFUSED|OWNERSHIP NOT PROVEN)/s', '$1', $out), "\n"));
    if (preg_match('/^  - (.*)$/m', $out, $m)) {
        $why .= ' ' . $m[1];
    }
    T::check($rc === 1 && str_contains($out, $expect) && !str_contains($out, 'removed:') && $releaseRefused && $untouched,
        "$label: cleanup.php refused (exit $rc), TestRun::cleanup() refused, legitimate AND pre-existing resources untouched\n          reason: "
        . mb_strimwidth(preg_replace('/\(C:[^)]*\)|C:\/\S+/', '…', $why), 0, 170, '…'),
        "untouched=" . var_export($untouched, true) . " release=" . var_export($releaseRefused, true) . "\n$out");
};

T::section('R9a forged or altered records are rejected before anything is deleted (signature check)');
$bogus = str_repeat('0', 64);
$now = sprintf('%.6F', microtime(true));
$fdbId = TestRun::identity($root, 'database', $fdb);   // what a forger can read without the key
$lateId = TestRun::identity(null, 'dir', $lateDir);
$ownDirMac = $find(TestRun::creations($J), 'dir', $ownDir)['mac'];
$K = TestRun::create("$runDir/other-run/run");   // a different run, with its own key and a valid claim + creation record
TestRun::signUncheckedForTests($K, 'database', $fdb);
TestRun::signCreationUncheckedForTests($K, 'database', $fdb, $fdbId);
$otherEntry = TestRun::resources($K)[0];
$otherBirth = TestRun::creations($K)[0];
$handBirth = static fn(string $type, string $key, string $evidence, string $mac): array => ['type' => $type, 'key' => $key, 'evidence' => $evidence, 'at' => $now, 'by' => 'hand', 'mac' => $mac];
// [label, edit of the registry, expected reason, key file ('same' = the run's own), registry edited (default: J)]
foreach ([
    ['a database claim added by hand (pre-existing rencille_test_forge)', static fn(array $d): array => array_merge($d, ['resources' => array_merge($d['resources'],
        [['type' => 'database', 'key' => $fdb, 'claimed' => $now, 'by' => 'hand', 'mac' => $bogus]])]), 'has no valid signature'],
    ['an account claim added with a signature copied from a real claim', static function (array $d) use ($find, $facc, $ownDb): array {
        $e = $find($d['resources'], 'account', "{$ownDb}_app@localhost");
        $d['resources'][] = ['type' => 'account', 'key' => $facc, 'claimed' => $e['claimed'], 'by' => 'hand', 'mac' => $e['mac']];
        return $d;
    }, 'has no valid signature'],
    ['a file claim added with a signature copied from a real claim', static function (array $d) use ($find, $ffile, $ownCred): array {
        $e = $find($d['resources'], 'file', $ownCred);
        $d['resources'][] = ['type' => 'file', 'key' => $ffile, 'claimed' => $e['claimed'], 'by' => 'hand', 'mac' => $e['mac']];
        return $d;
    }, 'has no valid signature'],
    ['a folder claim added by hand (pre-existing folder)', static fn(array $d): array => array_merge($d, ['resources' => array_merge($d['resources'],
        [['type' => 'dir', 'key' => norm_path($fdir), 'claimed' => $now, 'by' => 'hand', 'mac' => $bogus]])]), 'has no valid signature'],
    ['a real claim changed to name the pre-existing database (signature kept)', static function (array $d) use ($fdb, $ownDb): array {
        foreach ($d['resources'] as &$r) {
            if ($r['type'] === 'database' && $r['key'] === $ownDb) {
                $r['key'] = $fdb;
            }
        }
        return $d;
    }, 'has no valid signature'],
    ['a real claim with its claim time moved back (signature kept)', static function (array $d) use ($ownDb): array {
        foreach ($d['resources'] as &$r) {
            if ($r['type'] === 'database' && $r['key'] === $ownDb) {
                $r['claimed'] = '1000000000.000000';
            }
        }
        return $d;
    }, 'has no valid signature'],
    ["a claim copied from another run's registry (valid there)", static fn(array $d): array => array_merge($d, ['resources' => array_merge($d['resources'], [$otherEntry])]),
        'has no valid signature'],
    // creation records - each carries the resource's REAL identity, so it would pass the ownership check; only its signature stops it
    ["a creation record added by hand to run L's registry for the folder someone else made at L's claimed name, with that folder's real identity",
        static fn(array $d): array => array_merge($d, ['births' => [$handBirth('dir', $lateDir, $lateId, $bogus)]]), 'creation record #1', 'same', $L],
    ['the same, with a signature copied from a real creation record of run J', static fn(array $d): array => array_merge($d, ['births' => [$handBirth('dir', $lateDir, $lateId, $ownDirMac)]]),
        'creation record #1', 'same', $L],
    ['a real creation record changed to name the pre-existing database, with its identity (signature kept)', static function (array $d) use ($ownDb, $fdb, $fdbId): array {
        foreach ($d['births'] as &$b) {
            if ($b['type'] === 'database' && $b['key'] === $ownDb) {
                [$b['key'], $b['evidence']] = [$fdb, $fdbId];
            }
        }
        return $d;
    }, 'creation record'],
    ["a claim and a creation record copied from another run's registry (valid there; the pre-existing database's real identity)",
        static fn(array $d): array => array_merge($d, ['resources' => array_merge($d['resources'], [$otherEntry]), 'births' => array_merge($d['births'], [$otherBirth])]),
        'has no valid signature'],
    ["the key file replaced by another run's key", static fn(array $d): array => $d, 'header signature does not match', (string) file_get_contents(dirname($K) . '/registry.key')],
    ['the key file missing', static fn(array $d): array => $d, 'key file is missing', null],
    ['the run id in the header changed', static fn(array $d): array => array_merge($d, ['run' => 'another-run']), 'header signature does not match'],
    ['a closing record added by hand', static fn(array $d): array => array_merge($d, ['closed' => ['at' => $now, 'mac' => $bogus]]), 'closing record has no valid signature'],
    ['a claim listed twice', static function (array $d): array {
        $d['resources'][] = $d['resources'][0];
        return $d;
    }, 'listed twice'],
    ['a creation record listed twice', static function (array $d): array {
        $d['births'][] = $d['births'][0];
        return $d;
    }, 'listed twice'],
    ['the registry turned into the old format 2 (no creation records)', static function (array $d): array {
        unset($d['births']);
        $d['format'] = 2;
        return $d;
    }, 'format 2 registry holds no creation records'],
] as $case) {
    $refusesAll($variant($case[1], array_key_exists(3, $case) ? $case[3] : 'same', $case[4] ?? null), $case[0], $case[2]);
}
// A claim whose signature was damaged by hand, next to a CORRECTLY signed creation record carrying the
// pre-existing database's real identity: everything else would prove ownership; only the claim's signature stops it.
$V = $variant(static fn(array $d): array => $d);
TestRun::signUncheckedForTests($V, 'database', $fdb);
TestRun::signCreationUncheckedForTests($V, 'database', $fdb, $fdbId);
$data = json_decode((string) file_get_contents($V), true);
$data['resources'][count($data['resources']) - 1]['mac'] = $bogus;
file_put_contents($V, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$refusesAll($V, "a claim with a damaged signature next to a correctly signed creation record with the pre-existing database's real identity", 'has no valid signature');

T::section('R9b correctly signed records still need a matching creation record (what a key holder or a tooling bug could write)');
$refusesAll($L, "run L's own registry, unchanged: a folder name it claimed while free was then taken by someone else", 'no record of creating it');
foreach ([['database', $fdb], ['account', $facc], ['file', $ffile], ['dir', norm_path($fdir)]] as [$type, $key]) {
    $V = $variant(static fn(array $d): array => $d);
    TestRun::signUncheckedForTests($V, $type, $key);   // valid signature, but the run never created it
    $refusesAll($V, "a correctly signed claim for the pre-existing $type", 'no record of creating it');
}
$V = $variant(static fn(array $d): array => $d);
TestRun::signUncheckedForTests($V, 'database', $fdb);
TestRun::signCreationUncheckedForTests($V, 'database', $fdb, TestRun::identity($root, 'database', $ownDb));   // the identity of ANOTHER database
$refusesAll($V, "a correctly signed claim and creation record for the pre-existing database, carrying the identity of the run's own database", 'is not the database this run created');
$V = $variant(static fn(array $d): array => $d);
TestRun::signCreationUncheckedForTests($V, 'dir', norm_path($fdir), TestRun::identity(null, 'dir', $fdir));   // real identity, but never claimed
$refusesAll($V, 'a correctly signed creation record with the real identity of the pre-existing folder, for a name the run never claimed', 'never claimed');
$V = $variant(static fn(array $d): array => $d, 'same', $L);
TestRun::close($V);
$refusesAll($V, 'run L closed, and the folder someone else made at its claimed name', 'no record of creating it');
$removed = TestRun::release($root, [['dir', $lateDir]]);   // the gate made it, so the gate removes it
T::check($removed === ["dir $lateDir"], 'the gate removes the folder it made at the name run L had claimed');

T::section('R9c recovery of the interrupted inner run still works, with its own registry');
[$rc, $out] = run_cmd([PHP_BINARY, "$P/tests/cleanup.php", "--registry=$J"]);
preg_match_all('/^removed: (.*)$/m', $out, $m);
$removed = $m[1];
sort($removed);
T::check($rc === 0 && $removed === $legit && str_contains($out, 'remaining=0'), 'cleanup removed exactly the inner run\'s 5 resources (exit ' . $rc . ')', $out);
T::check(array_slice($forgeState(), 0, 4) === array_slice($forgeBefore, 0, 4), 'the pre-existing database, account, file and folder are still untouched');
[$rc, $out] = run_cmd([PHP_BINARY, "$P/tests/cleanup.php", "--registry=$J"]);
T::check($rc === 0 && !str_contains($out, 'removed:') && str_contains($out, 'remaining=0'), "a second recovery removes nothing (exit $rc)", $out);
TestRun::close($J);
[$rc, $out] = run_cmd([PHP_BINARY, "$P/tests/cleanup.php", "--registry=$J"]);
T::check($rc === 0 && TestRun::isClosed($J) && str_contains($out, 'remaining=0'), "after closing it, the registry is still valid and removes nothing more (exit $rc)", $out);
$removed = TestRun::release($root, [['database', $fdb], ['account', $facc], ['file', $ffile], ['dir', $fdir], ['dir', $runDir]]);
T::check(count($removed) === 5 && !db_exists($root, $fdb) && !is_file($ffile) && !is_dir($fdir) && !is_dir($runDir),
    "the gate's own registry removes the pre-existing resources it made (" . count($removed) . ')', implode(', ', $removed));

// ------------------------------------------------------------------------------------------------ identity, never time
T::section('R10 ownership is proven by identity, never by a time');
$tdir = temp_copy_dir('identity');   // holds this section's run registries
$runNo = 0;
$newRun = static function () use ($tdir, &$runNo): string {
    return TestRun::create("$tdir/run-" . (++$runNo));
};
$rnd = static fn(): string => bin2hex(random_bytes(3));
$cred = static fn(string $name): string => norm_path(Config::testCredentialsPath($P, $name));
$fourNames = static fn(string $tag): array => [['database', "rencille_test_$tag"], ['account', "rencille_test_$tag@localhost"],
    ['file', $cred("rencille_test_$tag")], ['dir', norm_path(sys_get_temp_dir()) . "/rencille-test-$tag"]];
$make = static function (string $type, string $key, array $paths) use ($root): void {
    match ($type) {
        'database' => TestRun::createDatabase($root, $key, 'utf8mb4', 'utf8mb4_unicode_ci', $paths),
        'account' => TestRun::createAccount($root, $key, $paths),
        'file' => TestRun::createFile($key, "made by the test\n", $paths),
        'dir' => TestRun::createDir($key, $paths),
    };
};
// the creation time as the OLD ownership rule read it (whole seconds) - only to show what that rule would have decided
$oldTime = static function (string $type, string $key) use ($root): int {
    clearstatcache();
    if ($type === 'account') {
        $at = strrpos($key, '@');
        $st = $root->prepare("SELECT JSON_VALUE(Priv, '$.password_last_changed') FROM mysql.global_priv WHERE User = ? AND Host = ?");
        $st->execute([substr($key, 0, $at), substr($key, $at + 1)]);
        return (int) $st->fetchColumn();
    }
    return (int) filectime($type === 'database' ? norm_path((string) realpath((string) $root->query('SELECT @@datadir')->fetchColumn())) . "/$key" : $key);
};
$state = static function (string $type, string $key) use ($root, $idOrMissing): string {   // identity + content: "untouched" means both unchanged
    clearstatcache();
    switch ($type) {
        case 'database':
            return db_exists($root, $key) ? $idOrMissing($root, $type, $key) . ' ' . json_encode(db_fingerprint($root, $key)) : 'MISSING';
        case 'account':
            [$u, $h] = explode('@', $key);
            return in_array($h, account_hosts($root, $u), true) ? json_encode($root->query("SHOW CREATE USER '$u'@'$h'")->fetchAll(PDO::FETCH_NUM)) : 'MISSING';
        case 'role':   // its rights (the marker included) and who holds it
            $st = $root->prepare("SELECT COUNT(*) FROM mysql.global_priv WHERE User = ? AND Host = ''");
            $st->execute([$key]);
            if ((int) $st->fetchColumn() === 0) {
                return 'MISSING';
            }
            $st = $root->prepare('SELECT Host, User, Admin_option FROM mysql.roles_mapping WHERE Role = ? ORDER BY User, Host');
            $st->execute([$key]);
            return json_encode([$root->query("SHOW GRANTS FOR `$key`")->fetchAll(PDO::FETCH_COLUMN), $st->fetchAll(PDO::FETCH_NUM)]);
        case 'file':
            return is_file($key) ? $idOrMissing(null, $type, $key) . ' ' . hash_file('sha256', $key) . ' ' . filemtime($key) : 'MISSING';
        default:
            return is_dir($key) ? $idOrMissing(null, $type, $key) : 'MISSING';
    }
};
// Runs $setup starting just after a whole second, until it also ENDS within that second (a slow moment can
// push it into the next one: then $undo removes what that try made, and it runs again - at most 5 tries).
// Returns $setup's result. The checks below still read each resource's own creation time.
$inOneSecond = static function (callable $setup, callable $undo): array {
    for ($try = 1; ; $try++) {
        do {
            usleep(2000);
            $f = fmod(microtime(true), 1.0);
        } while ($f < 0.03 || $f > 0.10);
        $start = microtime(true);
        $result = $setup();
        if ((int) floor(microtime(true)) === (int) floor($start) || $try === 5) {
            return $result;
        }
        $undo($result);
    }
};
$clock = static fn(float $t): string => date('H:i:s', (int) $t) . sprintf('.%03d', (int) (fmod($t, 1.0) * 1000));
$refuses = static function (string $X, string $label, string $expect, array $keep) use ($root, $P, $state): void {
    $before = array_map(static fn(array $r): string => $state($r[0], $r[1]), $keep);
    [$rc, $out] = run_cmd([PHP_BINARY, "$P/tests/cleanup.php", "--registry=$X"]);
    $inProcess = false;
    try {
        TestRun::cleanup($root, $X);
    } catch (RegistryRefused $e) {
        $inProcess = str_contains($e->getMessage(), $expect);
    }
    $after = array_map(static fn(array $r): string => $state($r[0], $r[1]), $keep);
    $why = preg_match('/^  - (.*)$/m', $out, $m) ? $m[1] : trim($out);
    T::check($rc === 1 && str_contains($out, 'OWNERSHIP NOT PROVEN') && str_contains($out, $expect) && !str_contains($out, 'removed:') && $inProcess && $after === $before,
        "$label: refused (exit $rc), nothing removed, " . count($keep) . " resource(s) untouched\n          reason: "
        . mb_strimwidth(preg_replace('/C:\/\S+/', '…', $why), 0, 170, '…'), "in-process refused: " . var_export($inProcess, true) . ', untouched: ' . var_export($after === $before, true) . "\n$out");
};

T::section('R10a resources a run creates at once after claiming them are its own and are removed - even in the same second');
$X = $newRun();
$dbI = 'rencille_test_i' . $rnd();   // the installer's test-name rule: rencille_test_ + at most 12 letters/digits
[$res, $madeBy] = $inOneSecond(static function () use ($fourNames, $rnd, $root, $X, $O, $make): array {
    $res = $fourNames('im' . $rnd());
    TestRun::claim($root, $res, $X);
    foreach ($res as [$type, $key]) {
        $make($type, $key, [$O, $X]);   // the gate's registry too, so a crash here still gets cleaned
    }
    return [$res, microtime(true)];
}, static fn(array $made): array => TestRun::release($root, $made[0], $X));
$claimedAt = (float) $find(TestRun::resources($X), ...$res[0])['claimed'];
$sameSecond = true;
foreach ($res as [$type, $key]) {
    $sameSecond = $sameSecond && $oldTime($type, $key) === (int) floor((float) $find(TestRun::resources($X), $type, $key)['claimed']);
}
T::check($sameSecond, 'database, account, file and folder were created in the same second as their claim (claimed at ' . $clock($claimedAt)
    . ', all four made by ' . $clock($madeBy) . ')');
[$rc, $out] = run_installer($P, $dbI, [], [$O, $X]);   // claims, then creates at once
$installed = array_filter(TestRun::creations($X), static fn(array $b): bool => str_contains($b['key'], $dbI));
T::check($rc === 0 && count($installed) === 4, "the real installer, right after the claim: exit $rc, its 4 resources recorded", $out);
// Windows file-name tunneling: a file the run re-creates within 15 s of deleting one with the same name
// gets the OLD file's creation time - older than the claim. Its identity is new, so it is still the run's.
$tun = $cred('rencille_test_tn' . $rnd());
TestRun::createFile($tun, "an earlier file with this name\n");   // made and removed by the gate
$oldCtime = $oldTime('file', $tun);
usleep(1_100_000);
TestRun::release($root, [['file', $tun]]);
TestRun::claim(null, [['file', $tun]], $X);
$claims = TestRun::resources($X);
$tunClaim = (float) $claims[count($claims) - 1]['claimed'];
TestRun::createFile($tun, "this run's own file, re-created at once\n", [$O, $X]);
T::check($oldTime('file', $tun) === $oldCtime && $oldCtime < (int) floor($tunClaim),
    'tunneling observed: the re-created file carries the deleted file\'s creation time, older than its claim (the old time rule would have refused it)');
[$rc, $out] = run_cmd([PHP_BINARY, "$P/tests/cleanup.php", "--registry=$X"]);
T::check($rc === 0 && substr_count($out, 'removed:') === 9 && str_contains($out, 'remaining=0') && str_contains($out, "removed: file $tun"),
    "cleanup removed all 9: the 4 made in the claim's second, the installer's 4, the tunneled file (exit $rc)", $out);

T::section('R10b a resource someone else made in the same second as a claim is never taken for the run\'s');
// What a claim that raced with another program looks like: the name was free when checked, the other
// program created it, and the claim was written a moment later - all in one second. A rule "created in or
// after the claim's second" accepts these; the identity rule refuses them, since the run never recorded them.
[$res, $runs, $madeBy] = $inOneSecond(static function () use ($fourNames, $rnd, $make, $O, $newRun): array {
    $res = $fourNames('ss' . $rnd());
    foreach ($res as [$type, $key]) {
        $make($type, $key, [$O]);   // someone else's (from the run's point of view): made just now, recorded by the gate only
    }
    $madeBy = microtime(true);
    $runs = [];
    foreach ($res as [$type, $key]) {
        $runs[$type] = $newRun();
        TestRun::signUncheckedForTests($runs[$type], $type, $key);   // a correctly signed claim, written just after
    }
    return [$res, $runs, $madeBy];
}, static fn(array $made): array => TestRun::release($root, $made[0]));
foreach ($res as [$type, $key]) {
    $claimed = (float) TestRun::resources($runs[$type])[0]['claimed'];
    $t = $oldTime($type, $key);
    T::check($t === (int) floor($claimed) && $madeBy < $claimed,
        "$type: created in the same second as the claim, before it (made by " . $clock($madeBy) . ', claim signed at ' . $clock($claimed) . ')');
}
$ownF = $cred('rencille_test_ok' . $rnd());
TestRun::createFile($ownF, "the run's own file\n", [$O, $runs['file']]);   // one run also holds a resource of its own
foreach ($res as [$type, $key]) {
    $refuses($runs[$type], "$type made by someone else in the claim's second", 'no record of creating it', $type === 'file' ? [[$type, $key], ['file', $ownF]] : [[$type, $key]]);
}
TestRun::release($root, [['file', $ownF]], $runs['file']);   // the run's own file alone: proven, so removable
TestRun::release($root, $res);   // the gate made the others, so the gate removes them
T::check(!is_file($ownF) && !db_exists($root, $res[0][1]), 'afterwards the run removes its own file, and the gate what it made');

T::section('R10c a pre-existing file written to after the claim is never taken for the run\'s');
$pf = $cred('rencille_test_md' . $rnd());
TestRun::createFile($pf, "someone else's file\n");   // the gate's: pre-existing for the run below
usleep(1_100_000);
$X = $newRun();
TestRun::signUncheckedForTests($X, 'file', $pf);   // a correctly signed claim, written later than the file
$claimed = (float) TestRun::resources($X)[0]['claimed'];
usleep(1_100_000);
file_put_contents($pf, "changed after the claim\n", FILE_APPEND);
touch($pf);
clearstatcache();
T::check(filectime($pf) < (int) floor($claimed) && filemtime($pf) > (int) floor($claimed),
    'set-up: created before the claim, last written after it (the old rule "creation or last write, whichever is later" would have accepted it)');
$refuses($X, 'pre-existing file modified after the claim', 'no record of creating it', [['file', $pf]]);
// the run's OWN file replaced by someone else's pre-existing file (moved over it), then written to
$X = $newRun();
$g = $cred('rencille_test_rp' . $rnd());
$h = $cred('rencille_test_hh' . $rnd());
TestRun::createFile($g, "the run's own file\n", [$O, $X]);
TestRun::createFile($h, "someone else's file\n");
rename($h, $g);   // replaces the run's file; the file now at $g keeps its own identity
file_put_contents($g, "written after the claim\n", FILE_APPEND);
$refuses($X, "the run's own file replaced by a pre-existing file moved over it, then written to", 'is not the file this run created', [['file', $g]]);
rename($g, $h);   // put it back where the gate made it, and let the gate remove it
TestRun::release($root, [['file', $h]]);
// the run's OWN file deleted and re-created at once by someone else: tunneling copies the run's file's
// creation time to the new file, so every time rule would take it for the run's file
$X = $newRun();
$k = $cred('rencille_test_tu' . $rnd());
TestRun::createFile($k, "the run's own file\n", [$O, $X]);
$runsCtime = $oldTime('file', $k);
usleep(1_100_000);
TestRun::release($root, [['file', $k]]);   // gone (the gate removes it, as "someone else") ...
TestRun::createFile($k, "someone else's new file\n");   // ... and someone else creates a file with that name at once
T::check($oldTime('file', $k) === $runsCtime, 'set-up: the new file carries the creation time of the run\'s deleted file (tunneling)');
$refuses($X, "the run's own file replaced at once by someone else's (same creation time through tunneling)", 'is not the file this run created', [['file', $k]]);
TestRun::release($root, [['file', $pf], ['file', $k]]);

T::section('R10d a name someone else takes right after the claim: the run\'s creation is refused and nothing is recorded');
[$X, $res, $takenBy] = $inOneSecond(static function () use ($newRun, $fourNames, $rnd, $root, $make, $O): array {
    $X = $newRun();
    $res = $fourNames('tk' . $rnd());
    TestRun::claim($root, $res, $X);   // free: claimed
    foreach ($res as [$type, $key]) {
        $make($type, $key, [$O]);   // someone else creates each one at once - AFTER the claim, in the same second
    }
    return [$X, $res, microtime(true)];
}, static fn(array $made): array => TestRun::release($root, $made[1]));
$claimed = (float) TestRun::resources($X)[0]['claimed'];
foreach ($res as [$type, $key]) {
    try {
        $make($type, $key, [$X]);
        T::check(false, "$type: the run's own creation is refused");
    } catch (TestCollision $e) {
        T::check(str_contains($e->getMessage(), 'although this run claimed the name') && $oldTime($type, $key) === (int) floor($claimed),
            "$type: the run's own creation is refused (the name was taken in the claim's second, after the claim)", $e->getMessage());
    }
}
T::check(TestRun::creations($X) === [], 'nothing was recorded as the run\'s (claimed at ' . $clock($claimed) . ', all four taken by ' . $clock($takenBy)
    . ') - created after the claim, yet not by the run: no time rule could tell');
$refuses($X, 'cleanup of that run', 'no record of creating it', $res);
TestRun::release($root, $res);
// the installer: someone else's database appears between the claim and the installer run
$X = $newRun();
$db = 'rencille_test_t' . $rnd();
TestRun::claim($root, install_resources($root, $db), $X);
TestRun::createDatabase($root, $db);   // someone else's
$stateBefore = $state('database', $db);
try {
    // the gate's registry too (it made the database, so it alone would allow the run): if this check were
    // broken, whatever the installer then made would still be recorded where the gate can remove it
    run_installer($P, $db, [], [$O, $X]);
    T::check(false, 'the installer is not run on a database the run cannot prove it created');
} catch (RegistryRefused $e) {
    T::check(str_contains($e->getMessage(), 'REFUSING TO RUN') && $state('database', $db) === $stateBefore && account_hosts($root, "{$db}_app") === []
        && !is_file(Config::testCredentialsPath($P, $db)), 'the installer is not run on a database the run cannot prove it created; nothing changed', $e->getMessage());
}
// a program that reports creating something that already existed is not believed
$X = $newRun();
$db2 = 'rencille_test_r' . $rnd();
TestRun::claim($root, [['database', $db2]], $X);
TestRun::createDatabase($root, $db2);   // someone else's
try {
    TestRun::observe($root, [['database', $db2]], static fn(): array => [0, "Created database '$db2'.\n"],
        static fn(string $t, string $k, array $r): bool => installer_reported($t, $k, $r[1]), [$X]);
    T::check(false, 'a program that claims to have created an existing database is not believed');
} catch (RegistryRefused $e) {
    T::check(str_contains($e->getMessage(), 'REFUSING TO RUN') && TestRun::creations($X) === [], 'a program that claims to have created an existing database is not believed (not even run)', $e->getMessage());
}
// a resource that appears while the program runs, without the program reporting it, is not recorded
$X = $newRun();
$db3 = 'rencille_test_q' . $rnd();
try {
    TestRun::observe($root, [['database', $db3]], static function () use ($root, $db3): array {
        TestRun::createDatabase($root, $db3);   // someone else, while the program runs
        return [0, "(the program reports creating nothing)\n"];
    }, static fn(string $t, string $k, array $r): bool => installer_reported($t, $k, $r[1]), [$X]);
    T::check(false, 'a database that appears while the program runs, unreported, is not recorded');
} catch (RegistryRefused $e) {
    T::check(str_contains($e->getMessage(), 'did not report creating it') && TestRun::creations($X) === [], 'a database that appears while the program runs, unreported by it, is not recorded', $e->getMessage());
}
$refuses($X, 'cleanup of that run', 'no record of creating it', [['database', $db3]]);
TestRun::release($root, [['database', $db], ['database', $db2], ['database', $db3]]);

T::section('R10e when an identity cannot be read reliably, ownership is not proven and nothing is removed');
$X = $newRun();
$ef = $cred('rencille_test_dv' . $rnd());
$ed = norm_path(sys_get_temp_dir()) . '/rencille-test-dv' . $rnd();
TestRun::createFile($ef, "the run's own file\n", [$O, $X]);
TestRun::createDir($ed, [$O, $X]);
foreach ([['FAT32', 'Removable'], ['exFAT', 'Fixed'], ['NTFS', 'Network'], ['ReFS', 'Fixed']] as [$fs, $kind]) {
    TestRun::useDriveAnswerForTests(static fn(string $letter): array => [$fs, $kind]);   // in-process only
    $why = '';
    try {
        TestRun::cleanup($root, $X);
    } catch (RegistryRefused $e) {
        $why = $e->getMessage();
    }
    $made = $cred('rencille_test_dw' . $rnd());
    try {
        TestRun::createFile($made, "x\n", [$O, $X]);
        $createRefused = false;
    } catch (RegistryRefused) {
        $createRefused = !file_exists($made);
    }
    T::check(str_contains($why, "is $fs ($kind)") && substr_count($why, 'cannot be read reliably') === 2 && is_file($ef) && is_dir($ed) && $createRefused,
        "a drive reported as $fs ($kind): cleanup refused (the run's own file and folder kept), and nothing new is created there", $why);
}
TestRun::useDriveAnswerForTests(null);
$acc = 'rencille_test_np' . $rnd() . '@localhost';
TestRun::createAccount($root, $acc, [$O, $X]);
[$u, $h] = explode('@', $acc);
$hash = (string) $root->query("SELECT authentication_string FROM mysql.user WHERE User = '$u' AND Host = '$h'")->fetchColumn();
$root->exec("ALTER USER '$u'@'$h' IDENTIFIED BY ''");   // its password removed: nothing tells it apart from another account of that name
$refuses($X, 'an account whose password was removed', 'has no password', [['account', $acc], ['file', $ef], ['dir', $ed]]);
$root->exec("ALTER USER '$u'@'$h' IDENTIFIED BY PASSWORD " . $root->quote($hash));   // the same password hash back: identified again
// a program that leaves an account it creates WITHOUT a password: the run cannot record it as its own,
// since nothing would tell it apart later from another password-less account of that name
$np = 'rencille_test_nq' . $rnd();
$npHash = '';
try {
    TestRun::observe($root, [['account', "$np@localhost"]], static function () use ($root, $np, $O, &$npHash): array {
        TestRun::createAccount($root, "$np@localhost", [$O]);   // made through the gate's registry, so the gate can remove it afterwards
        $npHash = (string) $root->query("SELECT authentication_string FROM mysql.user WHERE User = '$np' AND Host = 'localhost'")->fetchColumn();
        $root->exec("ALTER USER '$np'@'localhost' IDENTIFIED BY ''");
        return [0, "Created database account '$np'.\n"];
    }, static fn(string $t, string $k, array $r): bool => installer_reported($t, $k, $r[1]), [$X]);
    T::check(false, 'an account a program leaves without a password is not recorded as the run\'s');
} catch (RegistryRefused $e) {
    T::check(str_contains($e->getMessage(), 'has no password') && !in_array("$np@localhost", array_column(TestRun::creations($X), 'key'), true),
        'an account a program leaves without a password is not recorded as the run\'s (creation not proven)', $e->getMessage());
}
$root->exec("ALTER USER '$np'@'localhost' IDENTIFIED BY PASSWORD " . $root->quote($npHash));   // its password back ...
TestRun::release($root, [['account', "$np@localhost"]]);   // ... and the gate, which made it, removes it
[$rc, $out] = run_cmd([PHP_BINARY, "$P/tests/cleanup.php", "--registry=$X"]);
T::check($rc === 0 && substr_count($out, 'removed:') === 3 && str_contains($out, 'remaining=0'), "with Windows' real answer and the password hash back, the same cleanup removes the run's file, folder and account (exit $rc)", $out);

T::section('R10f roles: proven by their identity marker, never by their name');
// A role has no password and no file ID. Each role a run creates gets a marker: a privilege on a database
// with a random name that exists nowhere. The registry keeps only the marker's hash.
$X = $newRun();
$ro = 'rencille_test_ro' . $rnd();
$isRole = static function (string $name) use ($root): bool {
    $st = $root->prepare("SELECT COUNT(*) FROM mysql.global_priv WHERE User = ? AND Host = ''");
    $st->execute([$name]);
    return (int) $st->fetchColumn() === 1;
};
// A GRANT to a missing name must never create an account (found by the sixth review's first gate run, when a
// mutated cleanup removed this role and the marker was then granted back to its name).
T::check(in_array('NO_AUTO_CREATE_USER', explode(',', (string) $root->query('SELECT @@SESSION.sql_mode')->fetchColumn()), true),
    "the tests' root connection has NO_AUTO_CREATE_USER: a GRANT to a name that does not exist fails instead of creating an account");
TestRun::createRole($root, $ro, [$O, $X]);
$marker = (string) $root->query("SELECT Db FROM mysql.db WHERE User = '$ro' AND Host = ''")->fetchColumn();
T::check(preg_match('/^' . TestRun::ROLE_MARKER . '[0-9a-f]{32}$/', $marker) === 1 && $find(TestRun::creations($X), 'role', $ro)['evidence'] === 'role:' . hash('sha256', $marker)
    && !str_contains((string) file_get_contents($X), $marker),
    'a role the run creates carries a marker (a privilege on a randomly named database); the registry holds only its hash');
$root->exec("REVOKE SELECT ON `$marker`.* FROM `$ro`");   // the marker removed: nothing tells this role apart from another of that name
$refuses($X, "the run's own role with its marker removed", 'has no identity marker', [['role', $ro]]);
if ($isRole($ro)) {   // the marker back: identified again (broken cleanup code may have removed the role: then grant nothing)
    $root->exec("GRANT SELECT ON `$marker`.* TO `$ro`");
}
TestRun::release($root, [['role', $ro]]);   // gone (the gate removes it, as "someone else") ...
TestRun::createRole($root, $ro);   // ... and someone else creates a role with that name at once (with a marker of its own)
$refuses($X, "the run's own role replaced by someone else's role of the same name", 'is not the role this run created', [['role', $ro]]);
$Y = $newRun();
$before = $state('role', $ro);
try {
    TestRun::claim($root, [['role', $ro]], $Y);
    T::check(false, 'a role that already exists cannot be claimed');
} catch (TestCollision $e) {
    T::check(str_contains($e->getMessage(), "role $ro") && $state('role', $ro) === $before && TestRun::resources($Y) === [],
        'a role that already exists cannot be claimed: collision, nothing registered, the role untouched', $e->getMessage());
}
$Z = $newRun();
$rt = 'rencille_test_rt' . $rnd();
TestRun::claim($root, [['role', $rt]], $Z);   // free: claimed
TestRun::createRole($root, $rt);   // someone else takes the name right after the claim
$before = $state('role', $rt);
$markersOf = static function (string $role) use ($root): array {
    $st = $root->prepare("SELECT Db FROM mysql.db WHERE User = ? AND Host = '' AND Db LIKE ?");
    $st->execute([$role, str_replace('_', '\\_', TestRun::ROLE_MARKER) . '%']);
    return $st->fetchAll(PDO::FETCH_COLUMN);
};
$markersBefore = $markersOf($rt);
$e = null;
try {
    TestRun::createRole($root, $rt, [$Z]);
} catch (Throwable $e) {
}
T::check($e instanceof TestCollision && str_contains($e->getMessage(), 'although this run claimed the name') && TestRun::creations($Z) === [] && $state('role', $rt) === $before,
    "a role name taken right after the claim: the run's CREATE ROLE is refused, nothing recorded, the other role untouched",
    $e === null ? 'not refused' : get_class($e) . ': ' . $e->getMessage());
foreach (array_diff($markersOf($rt), $markersBefore) as $added) {   // only if broken code marked the other role: take back exactly that
    $root->exec("REVOKE SELECT ON `$added`.* FROM `$rt`");
}
$refuses($Z, 'cleanup of that run', 'no record of creating it', [['role', $rt]]);
TestRun::release($root, [['role', $ro], ['role', $rt]]);   // the gate made both, so the gate removes them
$st = $root->prepare("SELECT CONCAT(User, '@', Host) FROM mysql.global_priv WHERE User IN (?, ?) ORDER BY 1");
$st->execute([$ro, $rt]);
$left = $st->fetchAll(PDO::FETCH_COLUMN);
T::check($left === [], 'R10f left no role and no account with these names behind', implode(', ', $left));
[$rc, $out] = run_cmd([PHP_BINARY, "$P/tests/cleanup.php", "--registry=$X"]);
T::check($rc === 0 && !str_contains($out, 'removed:') && str_contains($out, 'remaining=0'), "with the other role gone, the run's cleanup has nothing left to remove (exit $rc)", $out);
remove_tree($tdir);

// ------------------------------------------------------------------------------------------------ done
T::section('R11 the decoys belong to this gate run, so it removes them');
$removed = TestRun::release($root, array_merge($decoys, [['dir', $decoyDir]]));
T::check(count($removed) === 9, 'released the 9 decoy resources created by this run (' . count($removed) . ')', implode(', ', $removed));
remove_tree($innerDir);
T::check(!db_exists($root, 'rencille_test_decoy') && !is_dir($decoyDir) && !is_dir($innerDir) && !is_file("$P/zz-http-probe.html"), 'decoys and the inner run folder are gone');

T::done();
