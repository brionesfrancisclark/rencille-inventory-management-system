<?php
declare(strict_types=1);

/*
 * Phase 9 helper for suites F and G: one action of the backup system in a process of its own, always in test mode
 * (RENCILLE_DB_NAME=rencille_test..., RENCILLE_TEST_DIR=a rencille-test-* folder of the calling test).
 *   create                        -> BackupService::create(); prints time and peak memory
 *   restore <name> [event number] -> BackupService::restore(); with an event ('line' 20, 'loaded' 0, 'merge' 2, ...) this
 *                                    process is killed by Windows at that moment, like a power cut: no PHP code runs afterwards
 *   enter                         -> BackupService::enter(), what every page does first
 *   hold                          -> holds the lock like a page that is still working, until the test ends this process
 *   alone                         -> holds the lock like a running restore, until the test ends this process
 *   write <stop file>             -> books stock movements as fast as it can until the stop file exists
 * Prints one JSON line.
 */

require __DIR__ . '/lib.php';

use App\Core\Database;
use App\Core\OnceToken;
use App\Core\RestoreLock;
use App\Services\BackupService;
use App\Services\InventoryService;
use App\Services\Refused;
use App\Services\RestoreFailed;

require_test_mode();
ini_set('error_log', getenv('RENCILLE_TEST_DIR') . '/php-errors.log');
$say = static function (array $r): void {
    echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
};
try {
    $b = new BackupService(Database::app(), BackupService::dir());
    $t = microtime(true);
    switch ($argv[1] ?? '') {
        case 'create':
            $name = $b->create();
            $say(['name' => $name, 'seconds' => round(microtime(true) - $t, 2), 'mb' => round(memory_get_peak_usage(true) / 1048576)]);
            break;
        case 'restore':
            $event = $argv[3] ?? null;
            $n = (int) ($argv[4] ?? 0);
            $r = $b->restore((string) ($argv[2] ?? ''), 'RESTORE', $event === null ? null : static function (string $what, int $i) use ($event, $n): void {
                if ($what === $event && $i === $n) {
                    fwrite(STDOUT, "killed at $what $i\n");
                    exec('taskkill /F /PID ' . getmypid());
                    sleep(30);   // never reached
                }
            });
            $say($r + ['seconds' => round(microtime(true) - $t, 2), 'mb' => round(memory_get_peak_usage(true) / 1048576)]);
            break;
        case 'enter':
            $say(['entered' => BackupService::enter()]);
            break;
        case 'hold':
        case 'alone':
            $say(['held' => $argv[1] === 'hold' ? RestoreLock::shared(BackupService::dir()) : RestoreLock::exclusive(BackupService::dir())]);
            sleep(60);
            break;
        case 'write':
            $db = Database::app();
            $uid = (int) $db->query('SELECT MIN(id) FROM users')->fetchColumn();
            $ids = $db->query('SELECT id FROM inventory_items WHERE is_archived = 0 ORDER BY id LIMIT 50')->fetchAll(PDO::FETCH_COLUMN);
            $inv = new InventoryService($db);
            $say(['started' => true]);
            for ($i = 0; !is_file((string) $argv[2]) && microtime(true) - $t < 90; $i++) {
                $inv->stockIn((int) $ids[$i % count($ids)], ['quantity' => 1, 'unit_cost' => '100.00', 'reason' => 'purchase', 'reference' => null,
                    'movement_date' => date('Y-m-d'), 'notes' => null], OnceToken::create(), $uid);
            }
            $say(['movements' => $i]);
            break;
        default:
            throw new RuntimeException('unknown action');
    }
} catch (Refused $e) {
    $say(['refused' => $e->getMessage()]);
} catch (RestoreFailed $e) {
    $say(['failed' => $e->getMessage(), 'put_back' => $e->putBack, 'safety' => $e->safety]);
} catch (Throwable $e) {
    $say(['error' => get_class($e) . ': ' . $e->getMessage()]);
}
