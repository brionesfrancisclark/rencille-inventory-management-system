<?php
declare(strict_types=1);

// R1 Inventory Valuation (docs/PLAN.md M14): per main category and subcategory; the grand total is the dashboard's.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\ReportPage;
use App\Services\ItemService;
use App\Services\ReportService;

Auth::requirePermission('reports.valuation');
$db = Database::app();
$f = ['q' => '', 'archived' => 'active', 'status' => ''] + ItemService::filters($_GET);
$r = (new ReportService($db))->valuationByCategory($f, 0);
ReportPage::show($db, 'valuation', ['category'], $f, ['r' => $r, 'count' => number_format($r['total']['items']) . ' items']);
