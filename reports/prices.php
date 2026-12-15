<?php
declare(strict_types=1);

// R5 Price Changes (docs/PLAN.md M14): a period (this month when opened), source and category.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\ReportPage;
use App\Services\PriceService;
use App\Services\ReportService;

Auth::requirePermission('prices.reports');
$db = Database::app();
$f = ['q' => '', 'item' => null] + PriceService::filters(ReportPage::withMonth($_GET));
$r = (new ReportService($db))->prices($f);
ReportPage::show($db, 'prices', ['from-to', 'source', 'category'], $f, ['r' => $r, 'count' => number_format($r['total']) . ' price rows']);
