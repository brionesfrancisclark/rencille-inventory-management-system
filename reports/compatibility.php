<?php
declare(strict_types=1);

// R7 Phone Compatibility (docs/PLAN.md M14): each phone model with its registered parts, and parts with no model yet.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\ReportPage;
use App\Services\CompatibilityService;
use App\Services\ReportService;
use App\Services\SettingsService;

Auth::requirePermission('reports.inventory');
$db = Database::app();
$level = (new SettingsService($db))->int('low_stock_default');
$brands = (new CompatibilityService($db))->brands();
$brand = request_id($_GET, 'brand');
$f = [
    'brand' => in_array($brand, array_map('intval', array_column($brands, 'id')), true) ? $brand : null,
    'show' => is_string($_GET['show'] ?? null) && isset(ReportPage::SHOW[$_GET['show']]) ? $_GET['show'] : '',
    'notice' => null,
];
$reports = new ReportService($db);
$models = $f['show'] === 'without' ? null : $reports->compatibility($f['brand'], $level);
$without = $f['show'] === 'models' ? null : $reports->partsWithoutModel($level);
$count = implode(', ', array_filter([
    $models === null ? null : number_format($models['models']) . ' models',
    $without === null ? null : number_format($without['total']) . ' parts without a model',
]));
ReportPage::show($db, 'compatibility', ['brand', 'show'], $f, ['models' => $models, 'without' => $without, 'brands' => $brands, 'count' => $count]);
