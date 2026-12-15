<?php
declare(strict_types=1);

// Movement History (docs/PLAN.md M11, Section 10): every stock movement with filters (date range, item, category,
// subcategory, type, reason), the latest recorded first, in pages, each with before → after; printable (D10).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\CategoryService;
use App\Services\InventoryService;
use App\Services\PriceService;
use App\Services\SettingsService;

Auth::requirePermission('movements.view');
$db = Database::app();
$f = InventoryService::filters($_GET);
View::page('stock/movements', [
    'title' => 'Movement History',
    'f' => $f,
    'r' => (new InventoryService($db))->history($f),
    'forItem' => $f['item'] !== null ? (new PriceService($db))->itemLabel($f['item']) : null,
    'cats' => (new CategoryService($db))->filterChoices(),
    'business' => (new SettingsService($db))->get('business_name'),
    'crumbs' => [['Dashboard', 'index.php']],
    'actions' => Auth::can('reports.print') ? '<button type="button" class="btn btn-outline-primary js-only" hidden data-print><i class="bi bi-printer" aria-hidden="true"></i> Print</button>' : '',
], 'movements');
