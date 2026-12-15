<?php
declare(strict_types=1);

// Restore an archived item (B7). POST only; opening it in the browser goes to the item page.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Web;
use App\Services\ItemService;
use App\Services\Refused;

Auth::requirePermission('items.view', 'items.archive');
$items = new ItemService(Database::app());
if (!Web::isPost()) {
    $id = request_id($_GET, 'id');
    Web::redirect($id > 0 ? 'items/view.php?id=' . $id : 'items/index.php');
}
$id = request_id($_POST, 'id');
try {
    $item = $items->restore($id);
    Flash::success("{$item['item_code']} \"{$item['name']}\" was restored and is back in the lists.");
} catch (Refused $r) {
    Flash::error('Not restored: ' . $r->getMessage());
}
Web::redirect($items->find($id) !== null ? 'items/view.php?id=' . $id : 'items/index.php');
