<?php
declare(strict_types=1);

/*
 * The test-run registry (see tests/lib.php, "SAFETY RULE").
 *
 *   php tests/test-run.php new [<folder>]            create a registry (default: tests/results/runs/<time>-<random>/)
 *                                                    and print its path
 *   php tests/test-run.php preflight                 claim EVERY fixed name the Phase 2 suites use, all or nothing
 *   php tests/test-run.php claim-install <db> [<project>]   claim what the installer creates for <db>
 *   php tests/test-run.php claim <type> <key> [<type> <key> ...]   claim resources, all or nothing
 *   php tests/test-run.php install <db> [<project>]  run the project's installer for test database <db>; what it
 *                                                    reports creating (and was absent before) is recorded as this run's
 *   php tests/test-run.php create-dir <path>         create a NEW folder / file / database / account (refused if the
 *   php tests/test-run.php create-file <path> [<content>]          name exists) and record it as created by this run
 *   php tests/test-run.php create-database <name> [<charset> <collation>]
 *   php tests/test-run.php create-account <user@host>   (random password)
 *   php tests/test-run.php create-role <name>          (identity marker, see TestRun::createRole)
 *   php tests/test-run.php release <type> <key> [<type> <key> ...]   remove resources this run can prove it created
 *   php tests/test-run.php list                      registered resources and whether they still exist
 *   php tests/test-run.php close                     seal the finished run (it then claims and records nothing more)
 *
 * Commands other than "new" use the registry named by RENCILLE_TEST_REGISTRY. Every record is signed with
 * the run's own key (registry.key); see TestRun in tests/lib.php.
 * Exit codes: 0 ok; 3 name collision (nothing registered, created or deleted); 1 other error;
 * "install" passes on the installer's own exit code (0 ready, 1 refused/failed, 2 installed with problems).
 */

require __DIR__ . '/lib.php';

$cmd = $argv[1] ?? '';
$pairs = static function (array $args, string $usage): array {
    $pairs = array_chunk($args, 2);
    if ($pairs === [] || count(end($pairs)) !== 2) {
        throw new InvalidArgumentException("usage: $usage <type> <key> [<type> <key> ...]");
    }
    return $pairs;
};
$arg = static fn(int $i, string $usage): string => $argv[$i] ?? throw new InvalidArgumentException("usage: $usage");
try {
    switch ($cmd) {
        case 'new':
            $dir = $argv[2] ?? (APP_ROOT . '/tests/results/runs/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)));
            echo TestRun::create($dir), "\n";
            exit(0);
        case 'preflight':
            $root = root_pdo();
            $planned = planned_resources($root);
            TestRun::claim($root, $planned);
            echo 'preflight: ' . count($planned) . " planned test resources claimed; none of them existed before this run\n";
            exit(0);
        case 'claim-install':
            claim_install($arg(2, 'claim-install <db> [<project>]'), $argv[3] ?? APP_ROOT);
            echo "claimed: install resources of {$argv[2]}\n";
            exit(0);
        case 'claim':
            $list = $pairs(array_slice($argv, 2), 'claim');
            TestRun::claim(null, $list);
            echo 'claimed: ' . count($list) . " resource(s)\n";
            exit(0);
        case 'install':
            [$rc, $out] = run_installer($argv[3] ?? APP_ROOT, $arg(2, 'install <db> [<project>]'));
            echo $out;
            exit($rc);
        case 'create-dir':
            echo 'created: dir ' . TestRun::createDir($arg(2, 'create-dir <path>')) . "\n";
            exit(0);
        case 'create-file':
            echo 'created: file ' . TestRun::createFile($arg(2, 'create-file <path> [<content>]'), $argv[3] ?? "created by a test run\n") . "\n";
            exit(0);
        case 'create-database':
            echo 'created: database ' . TestRun::createDatabase(root_pdo(), $arg(2, 'create-database <name> [<charset> <collation>]'),
                $argv[3] ?? 'utf8mb4', $argv[4] ?? 'utf8mb4_unicode_ci') . "\n";
            exit(0);
        case 'create-account':
            TestRun::createAccount(root_pdo(), $arg(2, 'create-account <user@host>'));
            echo "created: account {$argv[2]}\n";
            exit(0);
        case 'create-role':
            echo 'created: role ' . TestRun::createRole(root_pdo(), $arg(2, 'create-role <name>')) . "\n";
            exit(0);
        case 'release':
            foreach (TestRun::release(null, $pairs(array_slice($argv, 2), 'release')) as $r) {
                echo "removed: $r\n";
            }
            exit(0);
        case 'list':
            $path = TestRun::path();
            $left = array_flip(TestRun::remaining(null, $path));
            foreach (TestRun::resources($path) as $r) {
                $id = $r['type'] . ' ' . $r['key'];
                echo (isset($left[$id]) ? 'EXISTS  ' : 'gone    ') . $id . "\n";
            }
            exit(0);
        case 'close':
            TestRun::close();
            echo "run closed\n";
            exit(0);
        default:
            fwrite(STDERR, "usage: php tests/test-run.php new|preflight|claim-install|claim|install|create-dir|create-file|create-database|create-account|create-role|release|list|close\n");
            exit(1);
    }
} catch (TestCollision $e) {
    echo $e->getMessage(), "\n";
    exit(3);
} catch (Throwable $e) {
    echo 'ERROR: ', $e->getMessage(), "\n";
    exit(1);
}
