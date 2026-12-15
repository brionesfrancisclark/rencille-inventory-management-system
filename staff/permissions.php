<?php
declare(strict_types=1);

// Permissions of one staff account (update 0004). The ADMINISTRATOR ONLY: no staff member can open or send this page,
// whatever permissions they have (Manage Staff Accounts included), so nobody but the administrator can give permissions,
// to anyone or to themselves. The administrator account has no permissions to set: it may always do everything.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Permissions;
use App\Core\StaffPage;
use App\Core\View;
use App\Core\Web;
use App\Services\Refused;
use App\Services\UserService;

$me = Auth::requireAdmin();
$users = new UserService(Database::app());
$id = request_id(Web::isPost() ? $_POST + $_GET : $_GET, 'id');
$target = $users->findStaff($id);   // never the administrator
if ($target === null) {
    View::notFound('Staff account not found', 'This staff account does not exist.', 'Back to Staff Accounts', 'staff/index.php', 'staff');
}
$selected = $users->permissions($id);
$unsaved = false;
if (Web::isPost()) {
    $selected = StaffPage::postedPermissions();
    $bulk = StaffPage::bulk($selected);
    if ($bulk !== null) {
        $selected = $bulk;
        $unsaved = true;
    } else {
        try {
            [$added, $removed] = $users->setPermissions($id, $selected, (int) $me['id']);
            Flash::success($added === [] && $removed === []
                ? "The permissions of {$target['full_name']} were not changed."
                : "The permissions of {$target['full_name']} were saved: " . count($added) . ' given, ' . count($removed) . ' taken away. '
                  . 'They apply from their next click.');
            Web::redirect('staff/permissions.php?id=' . $id);
        } catch (Refused $r) {
            Flash::error('Permissions not saved: ' . $r->getMessage());
            Web::redirect('staff/index.php');
        }
    }
}
View::page('staff/permissions', [
    'title' => 'Permissions', 'subtitle' => $target['full_name'] . ' · ' . $target['username'],
    'target' => $target, 'selected' => $selected, 'unsaved' => $unsaved, 'total' => count(Permissions::all()),
    'scripts' => ['js/staff-permissions.js'],
    'crumbs' => [['Dashboard', 'index.php'], ['Staff Accounts', 'staff/index.php']],
], 'staff');
