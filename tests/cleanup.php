<?php
declare(strict_types=1);

/*
 * Removes what ONE test run created: only the resources registered in that run's registry
 * (tests/lib.php, "SAFETY RULE"). Nothing is ever deleted because of its name alone: an existing
 * database, account, file or folder that the run did not register is never touched.
 *
 *   php tests/cleanup.php [--registry=<path>]           remove the run's registered resources that still exist
 *   php tests/cleanup.php --check [--registry=<path>]   remove nothing; report the ones that still exist
 *
 * Default registry: RENCILLE_TEST_REGISTRY. Safe to run any number of times (idempotent).
 * To clean up after an interrupted run, pass that run's registry:
 *   php tests/cleanup.php --registry=tests/results/runs/<run>/registry.json
 * Prints "remaining=N"; exit code 0 only when N = 0.
 */

require __DIR__ . '/lib.php';

$checkOnly = in_array('--check', $argv, true);
$path = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--registry=')) {
        $path = norm_path(substr($a, 11));
    }
}
try {
    $path ??= TestRun::path();
    if (!is_file($path)) {
        throw new RuntimeException("registry not found: $path");
    }
    $root = root_pdo();
    if (!$checkOnly) {
        foreach (TestRun::cleanup($root, $path) as $r) {
            echo "removed: $r\n";
        }
    }
    $left = TestRun::remaining($root, $path);
    foreach ($left as $r) {
        echo "still exists (created by this run): $r\n";
    }
    echo 'remaining=' . count($left) . "\n";
    exit($left === [] ? 0 : 1);
} catch (Throwable $e) {
    echo 'ERROR: ', $e->getMessage(), "\n";
    exit(1);
}
