<?php
declare(strict_types=1);

// Add staff account (update 0004). The administrator, or staff with Manage Staff Accounts. Always a STAFF account: nothing
// here can make an administrator (UserService::createStaff writes role 'staff' only). The password is stored only as a
// hash. A new account has no permission at all, except those the administrator ticks on this form; permissions sent by
// anyone else are ignored.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\StaffPage;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\Refused;
use App\Services\UserService;

$me = StaffPage::requireManager();
$isAdmin = Auth::isAdmin();
$users = new UserService(Database::app());
$values = ['full_name' => '', 'username' => '', 'status' => 'active'];
$selected = [];
$errors = [];
$formError = null;
$unsaved = false;
if (Web::isPost()) {
    $v = new Validator($_POST);
    $values['full_name'] = $v->text('full_name', 'Full name', 1, 100);
    $values['username'] = $v->username('username');
    $values['status'] = $v->choice('status', 'Status', ['active', 'inactive']);
    $selected = $isAdmin ? StaffPage::postedPermissions() : [];
    $bulk = $isAdmin ? StaffPage::bulk($selected) : null;
    if ($bulk !== null) {
        $selected = $bulk;
        $unsaved = true;
        $errors = [];
    } else {
        $password = $v->newPassword('password');
        if (!$v->has('password') && ($_POST['password_confirm'] ?? null) !== $password) {
            $v->error('password_confirm', 'The two passwords are not the same.');
        }
        $errors = $v->errors();
        if ($errors === []) {
            try {
                $new = $users->createStaff($values['full_name'], $values['username'], $password, $values['status'] === 'active', (int) $me['id']);
                $given = $isAdmin && $selected !== [] ? count($users->setPermissions((int) $new['id'], $selected, (int) $me['id'])[0]) : 0;
                Flash::success("The staff account of {$new['full_name']} (username {$new['username']}) was added"
                    . ($values['status'] === 'active' ? '' : ', switched off')
                    . ($given > 0 ? " with $given permission" . ($given === 1 ? '' : 's') . '.' : ' with no permission yet.')
                    . ' Tell them the password in person.');
                Web::redirect($isAdmin && $given === 0 ? 'staff/permissions.php?id=' . $new['id'] : 'staff/index.php');
            } catch (Refused $r) {
                if ($r->field !== '') {
                    $errors[$r->field] = $r->getMessage();
                } else {
                    $formError = $r->getMessage();
                }
            }
        }
        $formError ??= $errors === [] ? null : 'The account was not added. Please correct the fields marked in red.';
        http_response_code(422);
    }
}
View::page('staff/form', [
    'title' => 'Add staff account', 'mode' => 'create', 'values' => $values, 'errors' => $errors, 'formError' => $formError,
    'isAdmin' => $isAdmin, 'selected' => $selected, 'unsaved' => $unsaved,
    'scripts' => $isAdmin ? ['js/staff-permissions.js'] : [],
    'crumbs' => [['Dashboard', 'index.php'], ['Staff Accounts', 'staff/index.php']],
], 'staff');
