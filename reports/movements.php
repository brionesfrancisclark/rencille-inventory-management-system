<?php
declare(strict_types=1);

// R4 Stock Movements (docs/PLAN.md M14): a period (this month when opened), type, reason and category; totals in and out.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\ReportPage;
use App\Services\InventoryService;
use App\Services\ReportService;

Auth::requirePermission('reports.stock');
$db = Database::app();
$f = ['q' => '', 'item' => null] + InventoryService::filters(ReportPage::withMonth($_GET));
$r = (new ReportService($db))->movements($f);
ReportPage::show($db, 'movements', ['from-to', 'type', 'reason', 'category'], $f, ['r' => $r, 'count' => number_format($r['total']['movements']) . ' movements']);
