<?php
declare(strict_types=1);

/*
 * Phase 7 helper for suite S: one stock movement, started at once, so that two of these processes act at the same time.
 * Called only by tests/phase7-unit.php, in test mode (RENCILLE_DB_NAME=rencille_test...). The calling test holds the
 * item rows' locks with the TEST database's root connection while both start, so both really wait for the same rows.
 * Arguments: <action> <item id> <number> <form token> [seen quantity]
 *   action in     -> InventoryService::stockIn(item, quantity <number> at ₱100.00, reason purchase)
 *   action out    -> InventoryService::stockOut(item, quantity <number>, reason sold at ₱150.00)
 *   action adjust -> InventoryService::adjust(item, counted <number>, reason physical_count, seen quantity)
 *   action archive -> ItemService::archive(item)
 * Prints one JSON line: {"ok":true,"movement":N,"after":N}, {"duplicate":N} (the form was already saved: its movement),
 * {"refused":"<message>"} or {"pdo":<MariaDB error number>,"message":"..."} (a database error the services did not turn
 * into a message: always a test failure).
 */

require __DIR__ . '/lib.php';

use App\Core\Database;
use App\Services\InventoryService;
use App\Services\ItemService;
use App\Services\Refused;

require_test_mode();
$action = (string) ($argv[1] ?? '');
$item = (int) ($argv[2] ?? 0);
$n = (int) ($argv[3] ?? 0);
$token = (string) ($argv[4] ?? '');
$db = Database::app();
$db->exec('SET SESSION innodb_lock_wait_timeout = 20');
$uid = (int) $db->query('SELECT MIN(id) FROM users')->fetchColumn();
$inv = new InventoryService($db);
try {
    $res = match ($action) {
        'in' => $inv->stockIn($item, ['quantity' => $n, 'unit_cost' => '100.00', 'reason' => 'purchase', 'reference' => 'race',
            'movement_date' => date('Y-m-d'), 'notes' => null], $token, $uid),
        'out' => $inv->stockOut($item, ['quantity' => $n, 'reason' => 'sold', 'unit_price' => '150.00', 'reference' => 'race',
            'movement_date' => date('Y-m-d'), 'notes' => null], $token, $uid),
        'adjust' => $inv->adjust($item, ['counted' => $n, 'reason' => 'physical_count', 'notes' => 'race count',
            'seen_quantity' => (int) ($argv[5] ?? -1)], $token, $uid),
        'archive' => ['archived' => (new ItemService($db))->archive($item)],
        default => throw new RuntimeException("unknown action $action"),
    };
    if (isset($res['archived'])) {
        echo json_encode(['ok' => true]), "\n";
    } elseif ($res['duplicate']) {
        echo json_encode(['duplicate' => (int) $res['movement']['id']]), "\n";
    } else {
        echo json_encode(['ok' => true, 'movement' => $res['movement_id'], 'after' => $res['after']]), "\n";
    }
} catch (Refused $e) {
    echo json_encode(['refused' => $e->getMessage()], JSON_UNESCAPED_UNICODE), "\n";
} catch (PDOException $e) {
    echo json_encode(['pdo' => (int) ($e->errorInfo[1] ?? 0), 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE), "\n";
}
