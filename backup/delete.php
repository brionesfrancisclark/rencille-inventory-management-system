<?php
declare(strict_types=1);

// Delete a backup file: GET shows the confirmation, POST deletes.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\View;
use App\Core\Web;
use App\Services\BackupService;
use App\Services\Refused;

Auth::requireAdmin();
$backups = BackupService::open();
$b = $backups->find((Web::isPost() ? $_POST : $_GET)['file'] ?? null);
if ($b === null) {
    View::notFound('Backup not found', 'This backup does not exist. It may have been deleted already.', 'Back to Backup & Restore', 'backup/index.php', 'backup');
}
if (Web::isPost()) {
    try {
        $backups->delete($b['name']);
        Flash::success($b['label'] . ' of ' . when($b['at']) . ' deleted.');
    } catch (Refused $r) {
        Flash::error('Not deleted: ' . $r->getMessage());
    }
    Web::redirect('backup/index.php');
}
View::page('backup/delete', [
    'title' => 'Delete backup', 'b' => $b, 'only' => count($backups->all()) === 1,
    'crumbs' => [['Dashboard', 'index.php'], ['Backup & Restore', 'backup/index.php']],
], 'backup');
