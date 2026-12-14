<?php
declare(strict_types=1);

// All Items: the item list with search, filters, sorting and pages (docs/PLAN.md M3, Section 10).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\CategoryService;
use App\Services\ItemService;
use App\Services\SettingsService;

Auth::requireLogin();
$db = Database::app();
$f = ItemService::filters($_GET);
$level = (new SettingsService($db))->int('low_stock_default');
View::page('items/index', [
    'title' => 'All Items',
    'f' => $f,
    'r' => (new ItemService($db))->search($f, $level),
    'cats' => (new CategoryService($db))->filterChoices(),
    'crumbs' => [['Dashboard', 'index.php']],
    'actions' => '<a class="btn btn-primary" href="' . e(url('items/create.php')) . '"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add item</a>',
], 'items');
