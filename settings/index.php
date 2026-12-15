<?php
declare(strict_types=1);

// Settings: business details, inventory defaults, security, backup reminder, retail page (M17). Staff with View Settings
// see them read-only; only the administrator saves them (update 0004).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\View;
use App\Core\Web;
use App\Services\SettingsService;

Auth::requirePermission('settings.view');
$settings = new SettingsService(Database::app());
$tab = is_string($_GET['tab'] ?? null) ? $_GET['tab'] : 'business';
if (!isset(SettingsService::SECTIONS[$tab])) {
    $tab = 'business';
}

$errors = [];
$values = $settings->all();
if (Web::isPost()) {
    Auth::requireAdmin();
    $section = is_string($_POST['section'] ?? null) ? $_POST['section'] : '';
    if (!isset(SettingsService::SECTIONS[$section])) {
        Flash::error('Unknown settings section. Nothing was saved.');
        Web::redirect('settings/index.php');
    }
    $tab = $section;
    [$submitted, $errors] = $settings->validate($section, $_POST);
    if ($errors === []) {
        $settings->save($submitted);
        Flash::success('Settings saved.');
        Web::redirect('settings/index.php?tab=' . $section);
    }
    $values = $submitted + $values;
    foreach (array_keys($errors) as $key) {   // show what was typed, not the cleaned value
        $values[$key] = is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
    }
    http_response_code(422);
}

View::page('settings/index', [
    'title' => 'Settings', 'tab' => $tab, 'values' => $values, 'errors' => $errors,
    'crumbs' => [['Dashboard', 'index.php']],
], 'settings');
