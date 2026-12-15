<?php
declare(strict_types=1);

// One item on the retail page (client-facing): picture, description, specifications, compatible phone models, availability
// and, when allowed, the retail price. Only active items; built only from CatalogService (see catalog/index.php).
// Staff mode (a login with View Retail Page; what it shows depends on its permissions): also the item code, the stock on hand and the Stock Out button (RetailStockService).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Flash;
use App\Core\View;
use App\Core\Web;
use App\Services\CatalogService;
use App\Services\RetailStockService;

$db = Database::app();
$catalog = new CatalogService($db);
$shop = $catalog->shop();
$item = $catalog->enabled() ? $catalog->find(request_id($_GET, 'id')) : null;
if ($item === null) {
    http_response_code(404);
    View::render('catalog/off', [
        'title' => 'Not available', 'shop' => $shop, 'theme' => Web::theme(), 'missing' => $catalog->enabled(),
    ], 'catalog-layout');
    exit;
}
$staff = RetailStockService::staffUser() !== null;
$shows = $staff ? RetailStockService::staffShows() : ['details' => false, 'stockOut' => false];
$staff = $staff && ($shows['details'] || $shows['stockOut']);   // nothing extra to show: the customer's page
View::render('catalog/item', [
    'title' => $item['name'], 'shop' => $shop, 'theme' => Web::theme(), 'item' => $item,
    'staff' => $staff, 'staffHidden' => !$staff && RetailStockService::customerView() && RetailStockService::loginOpen(),
    'onHand' => $staff ? (new RetailStockService($db))->onHand([$item['id']]) : [],
    'flash' => $staff ? Flash::take() : [], 'shows' => $shows,
], 'catalog-layout');
