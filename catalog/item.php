<?php
declare(strict_types=1);

// One item on the retail page (client-facing): picture, description, specifications, compatible phone models, availability
// and, when allowed, the retail price. Only active items; built only from CatalogService (see catalog/index.php).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\View;
use App\Core\Web;
use App\Services\CatalogService;

$catalog = new CatalogService(Database::app());
$shop = $catalog->shop();
$item = $catalog->enabled() ? $catalog->find(request_id($_GET, 'id')) : null;
if ($item === null) {
    http_response_code(404);
    View::render('catalog/off', [
        'title' => 'Not available', 'shop' => $shop, 'theme' => Web::theme(), 'missing' => $catalog->enabled(),
    ], 'catalog-layout');
    exit;
}
View::render('catalog/item', ['title' => $item['name'], 'shop' => $shop, 'theme' => Web::theme(), 'item' => $item], 'catalog-layout');
