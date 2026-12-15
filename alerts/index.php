<?php
declare(strict_types=1);

// Alerts (docs/PLAN.md M15, Section 10): two tabs, Out of stock and Low stock, each row with a "Stock in" button.
// Computed from the items every time (AlertService); archived items are ignored.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\AlertService;
use App\Services\SettingsService;

Auth::requirePermission('alerts.view');
$db = Database::app();
$alerts = new AlertService($db, new SettingsService($db));
$counts = $alerts->counts();
$tab = is_string($_GET['tab'] ?? null) && isset(AlertService::TABS[$_GET['tab']]) ? $_GET['tab'] : null;
$tab ??= $counts['out'] === 0 && $counts['low'] > 0 ? 'low' : 'out';   // open the tab that has something
View::page('alerts/index', [
    'title' => 'Alerts',
    'tab' => $tab,
    'counts' => $counts,
    'level' => $alerts->defaultLevel(),
    'r' => $alerts->items($tab, request_id($_GET, 'page') ?: 1),
    'crumbs' => [['Dashboard', 'index.php']],
], 'alerts');
