<?php
declare(strict_types=1);

// Make a backup now (POST only).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\Web;
use App\Services\BackupService;

Auth::requirePermission('backup.view', 'backup.create');
if (!Web::isPost()) {
    Web::redirect('backup/index.php');
}
try {
    $name = BackupService::open()->create();
} catch (\Throwable $e) {
    error_log('RENCILLE: backup failed: ' . $e->getMessage());
    Flash::error('The backup could not be made, and no file was saved. Check that the disk is not full, then try again.');
    Web::redirect('backup/index.php');
}
Web::redirect('backup/index.php?made=' . $name);
