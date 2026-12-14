<?php
declare(strict_types=1);

/*
 * Phase 4 helper for B3d: one "save" of an item, started at an agreed moment so that two of these processes save
 * at the same time. Called only by tests/phase4-unit.php, in test mode (RENCILLE_DB_NAME=rencille_test...).
 * Arguments: <start time as Unix microtime> <item fields as JSON> <user id>. Prints one JSON line:
 * {"ok":true,"id":..,"code":..} or {"refused":"<message>","field":".."}.
 */

require __DIR__ . '/lib.php';

use App\Core\Database;
use App\Services\ItemService;
use App\Services\Refused;

require_test_mode();
[$start, $json, $uid] = [(float) ($argv[1] ?? 0), (string) ($argv[2] ?? ''), (int) ($argv[3] ?? 0)];
$d = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
$items = new ItemService(Database::app());   // connect before waiting, so both saves really start together
while (microtime(true) < $start) {
    usleep(1000);
}
try {
    $r = $items->create($d, $uid);
    echo json_encode(['ok' => true, 'id' => $r['id'], 'code' => $r['item_code']]), "\n";
} catch (Refused $e) {
    echo json_encode(['refused' => $e->getMessage(), 'field' => $e->field], JSON_UNESCAPED_UNICODE), "\n";
}
