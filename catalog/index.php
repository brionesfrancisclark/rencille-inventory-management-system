<?php
declare(strict_types=1);

// The retail page for customers (client-facing): active items with picture, description, specifications, availability and,
// when Settings -> Retail page allows it, the retail price. No login; this computer only (.htaccess: Require local).
// Built only from CatalogService, which never reads capital prices, profit, stock values or item codes: none of these can
// reach this page's HTML or its pictures' addresses. It has no link into the administrator's pages.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\View;
use App\Core\Web;
use App\Services\CatalogService;

$catalog = new CatalogService(Database::app());
$shop = $catalog->shop();
if (!$catalog->enabled()) {
    http_response_code(404);
    View::render('catalog/off', ['title' => 'Not available', 'shop' => $shop, 'theme' => Web::theme()], 'catalog-layout');
    exit;
}
$prices = $catalog->showsPrices();
$f = CatalogService::filters($_GET, $prices);
View::render('catalog/index', [
    'title' => 'Products and parts', 'shop' => $shop, 'theme' => Web::theme(),
    'f' => $f, 'r' => $catalog->search($f), 'cats' => $catalog->categories(), 'prices' => $prices,
], 'catalog-layout');
