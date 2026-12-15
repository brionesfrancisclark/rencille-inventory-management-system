<?php
declare(strict_types=1);

// Price History (docs/PLAN.md M12, Section 10): every capital and retail price change with filters (date range, item,
// category, source), newest first, in pages; printable (D10).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\CategoryService;
use App\Services\PriceService;
use App\Services\SettingsService;

Auth::requirePermission('prices.history');
$db = Database::app();
$prices = new PriceService($db);
$f = PriceService::filters($_GET);
View::page('prices/history', [
    'title' => 'Price History',
    'f' => $f,
    'r' => $prices->history($f),
    'forItem' => $f['item'] !== null ? $prices->itemLabel($f['item']) : null,
    'cats' => (new CategoryService($db))->filterChoices(),
    'business' => (new SettingsService($db))->get('business_name'),
    'crumbs' => [['Dashboard', 'index.php']],
    'actions' => Auth::can('reports.print') ? '<button type="button" class="btn btn-outline-primary js-only" hidden data-print><i class="bi bi-printer" aria-hidden="true"></i> Print</button>' : '',
], 'price-history');
