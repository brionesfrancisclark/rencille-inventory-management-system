<?php
declare(strict_types=1);

// Change the password of a staff account (update 0004). The administrator, or staff with Manage Staff Accounts for the
// accounts StaffPage::manageable allows; never the administrator account (StaffPage::target finds staff only). The old
// password is never needed, read or shown: only a new one is typed twice and stored as a hash. Every open login of the
// account ends at its next click. Recorded in the account's activity. There is no e-mail recovery.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Flash;
use App\Core\StaffPage;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\Refused;
use App\Services\UserService;

$me = StaffPage::requireManager();
$users = new UserService(Database::app());
$target = StaffPage::target($users, $me);
$errors = [];
if (Web::isPost()) {
    $v = new Validator($_POST);
    $new = $v->newPassword('new_password', 'New password');
    if (!$v->has('new_password') && ($_POST['new_password_confirm'] ?? null) !== $new) {
        $v->error('new_password_confirm', 'The two passwords are not the same.');
    }
    $errors = $v->errors();
    if ($errors === []) {
        try {
            $users->setStaffPassword((int) $target['id'], $new, (int) $me['id']);
            Flash::success("The password of {$target['full_name']} was changed. Any open login of that account has ended. "
                . 'Tell them the new password in person.');
            Web::redirect('staff/index.php');
        } catch (Refused $r) {
            Flash::error('Password not changed: ' . $r->getMessage());
            Web::redirect('staff/index.php');
        }
    }
    http_response_code(422);
}
View::page('staff/password', [
    'title' => 'Change staff password', 'subtitle' => $target['full_name'] . ' · ' . $target['username'],
    'target' => $target, 'errors' => $errors,
    'crumbs' => [['Dashboard', 'index.php'], ['Staff Accounts', 'staff/index.php']],
], 'staff');
