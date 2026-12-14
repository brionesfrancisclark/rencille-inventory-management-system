<?php
declare(strict_types=1);

/*
 * Phase 6 helper for suite L: one change, started at once, so that two of these processes act at the same time.
 * Called only by tests/phase6-unit.php, in test mode (RENCILLE_DB_NAME=rencille_test...). The calling test holds the
 * item's row lock with the TEST database's root connection while both start, so both really wait for the same row.
 * Arguments: <action> <item id> [capital retail seen_capital seen_retail]
 *   action price   -> PriceService::change(item, new capital, new retail, the prices the form showed)
 *   action delete  -> ItemService::delete(item)
 *   action archive -> ItemService::archive(item)
 * Prints one JSON line: {"ok":true,"history_id":N}, {"refused":"<message>"} or {"pdo":<MariaDB error number>,"message":"..."}
 * (a database error the services did not turn into a message: always a test failure).
 */

require __DIR__ . '/lib.php';

use App\Core\Database;
use App\Services\ItemService;
use App\Services\PriceService;
use App\Services\Refused;

require_test_mode();
$action = (string) ($argv[1] ?? '');
$item = (int) ($argv[2] ?? 0);
$db = Database::app();
$db->exec('SET SESSION innodb_lock_wait_timeout = 20');
$uid = (int) $db->query('SELECT MIN(id) FROM users')->fetchColumn();
try {
    if ($action === 'price') {
        $res = (new PriceService($db))->change($item, [
            'capital' => (string) ($argv[3] ?? ''), 'retail' => (string) ($argv[4] ?? ''), 'note' => 'race',
            'seen_capital' => (string) ($argv[5] ?? ''), 'seen_retail' => (string) ($argv[6] ?? ''),
        ], $uid);
        echo json_encode(['ok' => true, 'history_id' => $res['history_id']]), "\n";
    } elseif ($action === 'delete') {
        (new ItemService($db))->delete($item);
        echo json_encode(['ok' => true]), "\n";
    } elseif ($action === 'archive') {
        (new ItemService($db))->archive($item);
        echo json_encode(['ok' => true]), "\n";
    } else {
        throw new RuntimeException("unknown action $action");
    }
} catch (Refused $e) {
    echo json_encode(['refused' => $e->getMessage()], JSON_UNESCAPED_UNICODE), "\n";
} catch (PDOException $e) {
    echo json_encode(['pdo' => (int) ($e->errorInfo[1] ?? 0), 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE), "\n";
}
