<?php
declare(strict_types=1);

// Item page (docs/PLAN.md M3, Section 10): details, figures, specifications or compatible models (Phase 5), history
// (Phase 6: the Price history tab with profit before and after, and Change price; Phase 7: Stock in / out / Adjust and the
// Movements tab with before, after and the price charged). Also the item's picture and a link to its retail page.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\CatalogService;
use App\Services\CompatibilityService;
use App\Services\InventoryService;
use App\Services\ItemService;
use App\Services\PriceService;
use App\Services\SettingsService;

Auth::requireLogin();
$db = Database::app();
$items = new ItemService($db);
$id = request_id($_GET, 'id');
$item = $items->find($id);
if ($item === null) {
    View::notFound('Item not found', 'This item does not exist. It may have been deleted.', 'Back to All Items', 'items/index.php', 'items');
}
$lowDefault = (new SettingsService($db))->int('low_stock_default');
$compat = null;
if ($item['detail_type'] === 'phone_compatibility') {   // Phase 5: the Compatible phone models panel
    $cs = new CompatibilityService($db);
    $blocker = CompatibilityService::linkBlocker($item);
    $find = $blocker === null ? search_text($_GET, 'find') : '';
    $compat = [
        'links' => $cs->linksOfItem($id), 'blocker' => $blocker, 'find' => $find,
        'found' => $find !== '' ? $cs->searchModels($find, null, CompatibilityService::PICK_LIMIT, $id) : null,
        'suggest' => $blocker === null ? $cs->unregisteredForItem($item) : [],
        'brands' => $blocker === null ? $cs->brands() : [],
    ];
}
View::page('items/view', [
    'title' => $item['name'],
    'item' => $item,
    'level' => $item['low_stock_level'] !== null ? (int) $item['low_stock_level'] : $lowDefault,
    'levelIsDefault' => $item['low_stock_level'] === null,
    'movements' => ($inv = new InventoryService($db))->recentForItem($id),
    'moveCount' => $inv->countForItem($id),
    'prices' => ($ps = new PriceService($db))->recentForItem($id),
    'priceCount' => $ps->countForItem($id),
    'canDelete' => $items->deleteBlocker($id) === null,
    'justAdded' => isset($_GET['added']),
    'compat' => $compat,
    'onCatalog' => (int) $item['is_archived'] === 0 && (new CatalogService($db))->enabled(),
    'scripts' => $compat !== null ? ['js/compatibility.js'] : [],
    'crumbs' => [['Dashboard', 'index.php'], ['All Items', 'items/index.php']],
], 'items');
