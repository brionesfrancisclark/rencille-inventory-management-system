<?php
declare(strict_types=1);

// The retail page for customers (client-facing): active items with picture, description, specifications, availability and,
// when Settings -> Retail page allows it, the retail price. No login; this computer only (.htaccess: Require local).
// Built only from CatalogService, which never reads capital prices, profit, stock values or item codes: none of these can
// reach this page's HTML or its pictures' addresses. It has no link into the administrator's pages.
// Staff mode (only for a login with View Retail Page, checked on the server: RetailStockService::staffUser): each item also shows
// its code, the stock on hand and a Stock Out button (catalog/stock-out.php). These figures come from RetailStockService,
// never through CatalogService, and are not read at all for anyone else.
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
if (!$catalog->enabled()) {
    http_response_code(404);
    View::render('catalog/off', ['title' => 'Not available', 'shop' => $shop, 'theme' => Web::theme()], 'catalog-layout');
    exit;
}
$prices = $catalog->showsPrices();
$f = CatalogService::filters($_GET, $prices);
$r = $catalog->search($f);
$staff = RetailStockService::staffUser() !== null;
$shows = $staff ? RetailStockService::staffShows() : ['details' => false, 'stockOut' => false];
$staff = $staff && ($shows['details'] || $shows['stockOut']);   // nothing extra to show: the customer's page
View::render('catalog/index', [
    'title' => 'Products and parts', 'shop' => $shop, 'theme' => Web::theme(),
    'f' => $f, 'r' => $r, 'cats' => $catalog->categories(), 'prices' => $prices,
    'staff' => $staff, 'staffHidden' => !$staff && RetailStockService::customerView() && RetailStockService::loginOpen(),
    'onHand' => $staff ? (new RetailStockService($db))->onHand(array_column($r['rows'], 'id')) : [],
    'flash' => $staff ? Flash::take() : [], 'shows' => $shows,
], 'catalog-layout');
