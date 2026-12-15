<?php
declare(strict_types=1);

// Dashboard (docs/PLAN.md M2). Update 0004: a staff account without View Dashboard gets a simple start page with links to
// the pages it may use; on the Dashboard each tile and list shows only with its permission (the figures it would not show
// are not even sent to the page).
require __DIR__ . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\DashboardService;
use App\Services\SettingsService;

$user = Auth::requireLogin();
$db = Database::app();
$settings = new SettingsService($db);
if (!Auth::can('dashboard.view')) {
    View::page('home', ['title' => 'Welcome, ' . $user['full_name'], 'subtitle' => $settings->get('business_name')], 'dashboard');
    exit;
}
$d = (new DashboardService($db, $settings))->summary();
$hide = [   // figures this account may not see: removed before the view gets them
    'capital' => !Auth::can('capital.view'), 'retail' => !Auth::can('retail_price.view'), 'potential_profit' => !Auth::can('profit.view'),
    'parts_profit_month' => !Auth::can('profit.view'),
];
foreach ($hide as $k => $no) {
    if ($no) {
        $d[$k] = null;
    }
}
if (!Auth::can('dashboard.summary')) {
    $d['items'] = $d['units'] = $d['low'] = $d['out'] = null;
    $d['capital'] = $d['retail'] = $d['potential_profit'] = $d['parts_profit_month'] = null;
}
if (!Auth::can('alerts.view')) {
    $d['low_list'] = null;
}
if (!Auth::can('movements.view')) {
    $d['movements'] = null;
}
if (!Auth::can('prices.history')) {
    $d['prices'] = null;
}
if (!Auth::canAny('backup.create')) {
    $d['backup'] = null;
}
View::page('dashboard', [
    'title' => 'Dashboard',
    'subtitle' => $settings->get('business_name'),
    'd' => $d,
], 'dashboard');
