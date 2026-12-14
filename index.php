<?php
declare(strict_types=1);

// Dashboard (docs/PLAN.md M2).
require __DIR__ . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\DashboardService;
use App\Services\SettingsService;

Auth::requireLogin();
$db = Database::app();
$settings = new SettingsService($db);
View::page('dashboard', [
    'title' => 'Dashboard',
    'subtitle' => $settings->get('business_name'),
    'd' => (new DashboardService($db, $settings))->summary(),
], 'dashboard');
