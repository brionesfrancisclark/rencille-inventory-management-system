<?php
declare(strict_types=1);

// R6 Recorded Parts Profit (docs/PLAN.md M14, D3): parts sold or used in repairs in a period (this month when opened).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\ReportPage;
use App\Services\InventoryService;
use App\Services\ReportService;

Auth::requirePermission('reports.profit');
$db = Database::app();
$f = InventoryService::filters(array_diff_key(ReportPage::withMonth($_GET), ['type' => 1]));
if (!in_array($f['reason'], InventoryService::PRICED, true)) {
    $f['reason'] = '';   // sold and used in repair: the other reasons have no price
}
$r = (new ReportService($db))->partsProfit($f);
ReportPage::show($db, 'parts-profit', ['from-to', 'priced', 'category'], $f, ['r' => $r, 'count' => number_format($r['count']) . ' items, ' . number_format($r['total']['units']) . ' units']);
