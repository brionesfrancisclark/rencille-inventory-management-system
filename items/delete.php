<?php
declare(strict_types=1);

// Delete an item added by mistake (D4, B8): GET shows the confirmation, POST deletes.
// Only an item without history beyond its opening stock; every other item is archived instead.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\View;
use App\Core\Web;
use App\Services\ItemImageService;
use App\Services\ItemService;
use App\Services\Refused;

Auth::requirePermission('items.view', 'items.delete');
$db = Database::app();
$items = new ItemService($db);
$id = request_id(Web::isPost() ? $_POST : $_GET, 'id');

if (Web::isPost()) {
    try {
        $item = $items->delete($id);
        (new ItemImageService($db))->delete($item['image_file'] ?? null);   // its uploaded picture goes with it
        Flash::success("{$item['item_code']} \"{$item['name']}\" was deleted. Its code {$item['item_code']} stays reserved and will not be used again.");
        Web::redirect('items/index.php');
    } catch (Refused $r) {
        Flash::error('Not deleted: ' . $r->getMessage());
        Web::redirect($items->find($id) !== null ? 'items/view.php?id=' . $id : 'items/index.php');
    }
}

$item = $items->find($id);
if ($item === null) {
    View::notFound('Item not found', 'This item does not exist. It may have been deleted already.', 'Back to All Items', 'items/index.php', 'items');
}
$why = $items->deleteBlocker($id);
View::page('items/confirm', [
    'title' => 'Delete item', 'mode' => 'delete', 'item' => $item,
    'blocker' => $why === null ? null : "This item cannot be deleted. $why Items with history are archived instead, so the history stays complete.",
    'canArchive' => (int) $item['is_archived'] === 0 && (int) $item['quantity'] === 0,
    'crumbs' => [['Dashboard', 'index.php'], ['All Items', 'items/index.php'], [$item['name'], 'items/view.php?id=' . $id]],
], 'items');
