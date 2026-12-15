<?php
declare(strict_types=1);

// Archive an item (D4, B7): GET shows the confirmation, POST archives. Only items with quantity 0.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\View;
use App\Core\Web;
use App\Services\ItemService;
use App\Services\Refused;

Auth::requirePermission('items.view', 'items.archive');
$items = new ItemService(Database::app());
$id = request_id(Web::isPost() ? $_POST : $_GET, 'id');

if (Web::isPost()) {
    try {
        $item = $items->archive($id);
        Flash::success("{$item['item_code']} \"{$item['name']}\" was archived. It is hidden from the lists; restore it any time.");
    } catch (Refused $r) {
        Flash::error('Not archived: ' . $r->getMessage());
    }
    Web::redirect($items->find($id) !== null ? 'items/view.php?id=' . $id : 'items/index.php');
}

$item = $items->find($id);
if ($item === null) {
    View::notFound('Item not found', 'This item does not exist. It may have been deleted.', 'Back to All Items', 'items/index.php', 'items');
}
if ((int) $item['is_archived'] === 1) {
    Flash::info('This item is already archived.');
    Web::redirect('items/view.php?id=' . $id);
}
View::page('items/confirm', [
    'title' => 'Archive item', 'mode' => 'archive', 'item' => $item,
    'blocker' => (int) $item['quantity'] > 0
        ? "It still has {$item['quantity']} {$item['unit']} in stock. Only items with quantity 0 can be archived: record the remaining stock as Stock Out or Adjust Stock first."
        : null,
    'canDelete' => $items->deleteBlocker($id) === null,
    'crumbs' => [['Dashboard', 'index.php'], ['All Items', 'items/index.php'], [$item['name'], 'items/view.php?id=' . $id]],
], 'items');
