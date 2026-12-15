<?php
declare(strict_types=1);

// R3 Reorder List (docs/PLAN.md M14): items that are low or out of stock, with an empty column for the owner to write the order in.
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
if ($f['status'] === '' || $f['status'] === 'ok') {
    $f['status'] = '';   // both
}
$r = (new ReportService($db))->stock(['status' => $f['status'] === '' ? 'alert' : $f['status']] + $f, $level, true);
ReportPage::show($db, 'reorder', ['category', 'status'], $f, ['r' => $r, 'count' => number_format($r['counts']['items']) . ' items']);
