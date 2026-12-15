<?php
declare(strict_types=1);

// Restore (docs/PLAN.md M16). POST with a file: check it and add it to the list. GET ?file=: what the backup holds, the
// warnings and the RESTORE confirmation. POST with confirm: replace all data, then log out. Update 0004: uploading is for the
// administrator only; a staff member with Restore Database restores only backups made on this computer, and the accounts,
// passwords and permissions stay as they are now (BackupService::restore $keepAccounts).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\View;
use App\Core\Web;
use App\Services\BackupService;
use App\Services\Refused;
use App\Services\RestoreFailed;

Auth::requirePermission('backup.view', 'backup.restore');
$admin = Auth::isAdmin();
$backups = BackupService::open();

if (Web::isPost() && isset($_FILES['backup'])) {
    Auth::requireAdmin();
    $up = $_FILES['backup'];
    $error = is_int($up['error'] ?? null) ? $up['error'] : UPLOAD_ERR_NO_FILE;   // an array means several files: refused
    if ($error === UPLOAD_ERR_OK && is_uploaded_file((string) $up['tmp_name'])) {
        try {
            $name = $backups->addUpload((string) $up['tmp_name']);
            Web::redirect('backup/restore.php?file=' . $name);
        } catch (Refused $r) {
            Flash::error($r->getMessage() . ' Nothing was changed.');
        }
    } else {
        Flash::error(match ($error) {
            UPLOAD_ERR_NO_FILE => 'Choose a backup file first.',
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'This file is larger than ' . file_size(BackupService::uploadLimit()) . ', the limit of the upload form. '
                . 'Copy it into the folder storage\backups instead, without changing its name.',
            default => 'The file did not arrive completely. Please try again.',
        });
    }
    Web::redirect('backup/index.php#restore-file');
}

$b = $backups->find((Web::isPost() ? $_POST : $_GET)['file'] ?? null);
if ($b === null) {
    View::notFound('Backup not found', 'This backup does not exist. It may have been deleted already.', 'Back to Backup & Restore', 'backup/index.php', 'backup');
}
if (!$admin && $b['kind'] === 'rencille-uploaded') {
    Auth::deny(['backup.restore'], text: 'Only the administrator can restore a backup file that was uploaded. Staff can restore the backups made on this computer.');
}
$errors = [];
$blocker = $info = null;
if (Web::isPost()) {
    try {
        $typed = $_POST['confirm'] ?? '';
        $done = $backups->restore($b['name'], is_string($typed) ? trim($typed) : '', keepAccounts: !$admin);
        Auth::logout();
        Flash::info('The backup of ' . when($done['made']) . ' was restored.'
            . ($done['codes'] === 0 ? '' : ' ' . number_format($done['codes']) . ' item code' . ($done['codes'] === 1 ? '' : 's') . ' used since then stay' . ($done['codes'] === 1 ? 's' : '') . ' reserved.')
            . ($admin ? ' Log in with the user name and password from that backup.' : ' The accounts, passwords and permissions were kept as they were. Log in again.'));
        Web::redirect('login.php');
    } catch (Refused $r) {
        if ($r->field !== '') {
            $errors[$r->field] = $r->getMessage();
        } else {
            $blocker = $r->getMessage();
        }
        http_response_code(422);
    } catch (RestoreFailed $r) {
        if (!$r->putBack) {
            throw $r;   // the error page of Web::fail()
        }
        Flash::error('The restore failed, and the data from before was put back. Nothing was changed. Reason: ' . $r->getMessage() . '.');
        Web::redirect('backup/index.php');
    }
}
try {
    $info = $blocker === null ? $backups->inspect($b['name']) : null;
} catch (Refused $r) {
    $blocker = $r->getMessage();
}
View::page('backup/restore', [
    'title' => 'Restore a backup', 'b' => $b, 'info' => $info, 'now' => $info === null ? [] : $backups->countsNow(), 'blocker' => $blocker, 'errors' => $errors,
    'keepAccounts' => !$admin,
    'crumbs' => [['Dashboard', 'index.php'], ['Backup & Restore', 'backup/index.php']],
], 'backup');
