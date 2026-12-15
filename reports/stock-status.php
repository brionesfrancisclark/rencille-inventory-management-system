<?php
declare(strict_types=1);

// R2 Stock Status (docs/PLAN.md M14): every active item with its quantity and status.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\ReportPage;
use App\Services\ItemService;
use App\Services\ReportService;
use App\Services\SettingsService;

Auth::requirePermission('reports.stock');
$db = Database::app();
$level = (new SettingsService($db))->int('low_stock_default');
$f = ['q' => '', 'archived' => 'active'] + ItemService::filters($_GET);
$r = (new ReportService($db))->stock($f, $level, false);
ReportPage::show($db, 'stock-status', ['category', 'status'], $f, ['r' => $r, 'count' => number_format($r['counts']['items']) . ' items']);
