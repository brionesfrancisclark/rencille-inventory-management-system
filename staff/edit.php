<?php
declare(strict_types=1);

// Edit a staff account (update 0004): full name, username and Active / Inactive. Switching an account off ends its open
// logins at their next click. The administrator account can never be reached here (StaffPage::target finds staff only),
// and staff with Manage Staff Accounts reach only the accounts StaffPage::manageable allows.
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
$id = (int) $target['id'];
$values = ['full_name' => $target['full_name'], 'username' => $target['username'], 'status' => (int) $target['is_active'] === 1 ? 'active' : 'inactive'];
$errors = [];
$formError = null;
if (Web::isPost()) {
    $v = new Validator($_POST);
    $values['full_name'] = $v->text('full_name', 'Full name', 1, 100);
    $values['username'] = $v->username('username');
    $values['status'] = $v->choice('status', 'Status', ['active', 'inactive']);
    $errors = $v->errors();
    if ($errors === []) {
        try {
            $users->updateStaff($id, $values['full_name'], $values['username'], $values['status'] === 'active', (int) $me['id']);
            Flash::success("The account of {$values['full_name']} was saved"
                . ((int) $target['is_active'] === 1 && $values['status'] === 'inactive' ? ' and switched off: its open logins have ended.' : '.'));
            Web::redirect('staff/index.php');
        } catch (Refused $r) {
            if ($r->field !== '') {
                $errors[$r->field] = $r->getMessage();
            } else {
                $formError = $r->getMessage();
            }
        }
    }
    $formError ??= 'The changes were not saved. Please correct the fields marked in red.';
    http_response_code(422);
}
View::page('staff/form', [
    'title' => 'Edit staff account', 'subtitle' => $target['full_name'] . ' · ' . $target['username'],
    'mode' => 'edit', 'target' => $target, 'values' => $values, 'errors' => $errors, 'formError' => $formError,
    'isAdmin' => false, 'selected' => [], 'unsaved' => false,
    'crumbs' => [['Dashboard', 'index.php'], ['Staff Accounts', 'staff/index.php']],
], 'staff');
