<?php
declare(strict_types=1);

/*
 * Phase 5 helper for suite P: one compatibility change, started at an agreed moment so that two of these
 * processes act at the same time. Called only by tests/phase5-unit.php, in test mode (RENCILLE_DB_NAME=rencille_test...).
 * Arguments: <start time as Unix microtime, 0 = at once> <action> <item id> <model id or subcategory id> [extra].
 *   action link   -> CompatibilityService::addLinks(item, [model], null)
 *   action delete -> CompatibilityService::deleteModel(model, seen)        extra: seen item ids, comma separated
 *   action move   -> ItemService::update(item, its current details with the subcategory changed), as Edit Item
 *                    does (Phase 5 corrections, F-01)                      extra: lock wait timeout in seconds (optional)
 * Prints one JSON line: {"ok":true}, {"refused":"<message>"} or {"pdo":<MariaDB error number>,"message":"..."}
 * (a database error the services did not turn into a message: always a test failure).
 */

require __DIR__ . '/lib.php';

use App\Core\Database;
use App\Core\Validator;
use App\Services\CompatibilityService;
use App\Services\ItemService;
use App\Services\Refused;

require_test_mode();
[$start, $action, $item, $model, $extra] = [(float) ($argv[1] ?? 0), (string) ($argv[2] ?? ''), (int) ($argv[3] ?? 0), (int) ($argv[4] ?? 0), (string) ($argv[5] ?? '')];
$db = Database::app();
$compat = new CompatibilityService($db);   // connect before waiting, so both changes really start together
$items = new ItemService($db);
if ($action === 'move' && $extra !== '') {
    $db->exec('SET SESSION innodb_lock_wait_timeout = ' . max(1, (int) $extra));
}
while (microtime(true) < $start) {
    usleep(1000);
}
try {
    if ($action === 'link') {
        $compat->addLinks($item, [$model], null);
    } elseif ($action === 'delete') {
        $compat->deleteModel($model, $extra === '' ? [] : array_map('intval', explode(',', $extra)));
    } elseif ($action === 'move') {
        $it = $items->find($item) ?? throw new RuntimeException("item $item not found");
        $f = ['subcategory_id' => (string) $model];
        foreach (['name', 'brand', 'model_number', 'unit', 'low_stock_level', 'description', 'specifications', 'compatibility_notes'] as $k) {
            $f[$k] = (string) ($it[$k] ?? '');
        }
        $v = new Validator($f);
        $d = ItemService::readForm($v, false);
        if ($v->errors() !== []) {
            throw new RuntimeException('item form not valid: ' . json_encode($v->errors()));
        }
        $items->update($item, $d);
    } else {
        throw new RuntimeException("unknown action $action");
    }
    echo json_encode(['ok' => true]), "\n";
} catch (Refused $e) {
    echo json_encode(['refused' => $e->getMessage()], JSON_UNESCAPED_UNICODE), "\n";
} catch (PDOException $e) {
    echo json_encode(['pdo' => (int) ($e->errorInfo[1] ?? 0), 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE), "\n";
}
