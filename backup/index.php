<?php
declare(strict_types=1);

// Backup & Restore (docs/PLAN.md M16): make a backup, the list of backups, restore from a file, the history.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\BackupService;
use App\Services\SettingsService;

Auth::requirePermission('backup.view');
$backups = BackupService::open();
$settings = new SettingsService(Database::app());
View::page('backup/index', [
    'title' => 'Backup & Restore', 'list' => $backups->all(), 'history' => $backups->history(), 'made' => $backups->find($_GET['made'] ?? null),
    'last' => $settings->get('last_backup_at'), 'days' => $settings->int('backup_reminder_days'), 'limit' => BackupService::uploadLimit(),
    'crumbs' => [['Dashboard', 'index.php']],
], 'backup');
