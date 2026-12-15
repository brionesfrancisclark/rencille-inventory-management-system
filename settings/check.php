<?php
declare(strict_types=1);

// Settings -> Check data: compares stock, prices and item codes with their history. Read-only; repairs nothing.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\DataCheckService;

Auth::requirePermission('settings.view');
View::page('settings/check', [
    'title' => 'Check data', 'r' => (new DataCheckService(Database::app()))->run(),
    'crumbs' => [['Dashboard', 'index.php'], ['Settings', 'settings/index.php']],
], 'settings');
