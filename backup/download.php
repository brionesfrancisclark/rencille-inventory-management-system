<?php
declare(strict_types=1);

// Download one backup of the list.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\RestoreLock;
use App\Core\View;
use App\Services\BackupService;

Auth::requireLogin();
$backups = BackupService::open();
$b = $backups->find($_GET['file'] ?? null);
$fh = $b === null ? false : @fopen($backups->path($b['name']), 'rb');
if ($fh === false) {
    View::notFound('Backup not found', 'This backup does not exist. It may have been deleted already.', 'Back to Backup & Restore', 'backup/index.php', 'backup');
}
session_write_close();   // a long download does not block the other pages ...
RestoreLock::release();  // ... or a restore
set_time_limit(0);
while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $b['name'] . '"');
header('Content-Length: ' . $b['size']);
fpassthru($fh);
