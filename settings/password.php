<?php
declare(strict_types=1);

// Change password (M1; test A10). Also where a temporary password from tools\reset-password.bat must be replaced (A13).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\UserService;

$user = Auth::requireLogin(passwordPage: true);
$users = new UserService(Database::app());
$mustChange = Auth::mustChangePassword();
$errors = [];
if (Web::isPost()) {
    $v = new Validator($_POST);
    $current = $v->currentPassword('current_password', $mustChange ? 'Temporary password' : 'Current password');
    $new = $v->newPassword('new_password', 'New password');
    if (!$v->has('current_password') && $users->checkPassword($user['username'], $current) === null) {
        $v->error('current_password', ($mustChange ? 'The temporary password' : 'The current password') . ' is not correct.');
    }
    if (!$v->has('new_password')) {
        if (($_POST['new_password_confirm'] ?? null) !== $new) {
            $v->error('new_password_confirm', 'The two new passwords are not the same.');
        } elseif (!$v->has('current_password') && hash_equals($current, $new)) {
            $v->error('new_password', 'Choose a password different from the ' . ($mustChange ? 'temporary' : 'current') . ' one.');
        }
    }
    $errors = $v->errors();
    if ($errors === []) {
        $updated = $users->changePassword((int) $user['id'], $new);
        Auth::passwordChanged($updated);
        Flash::success('Your password was changed. Any other open login of this account has ended.');
        Web::redirect('index.php');
    }
    http_response_code(422);
}

View::page('settings/password', [
    'title' => $mustChange ? 'Choose a new password' : 'Change password', 'errors' => $errors, 'mustChange' => $mustChange,
    'crumbs' => $mustChange ? [] : (Auth::can('settings.view') ? [['Dashboard', 'index.php'], ['Settings', 'settings/index.php']] : [['Dashboard', 'index.php']]),
], 'settings');
