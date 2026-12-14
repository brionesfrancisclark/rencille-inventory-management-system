<?php
declare(strict_types=1);

// My account: full name and username (M17). The current password is required to save.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\UserService;

$user = Auth::requireLogin();
$users = new UserService(Database::app());
$errors = [];
$values = ['full_name' => $user['full_name'], 'username' => $user['username']];
if (Web::isPost()) {
    $v = new Validator($_POST);
    $values['full_name'] = $v->text('full_name', 'Full name', 1, 100);
    $values['username'] = $v->username('username');
    $current = $v->currentPassword('current_password');
    if (!$v->has('current_password') && $users->checkPassword($user['username'], $current) === null) {
        $v->error('current_password', 'The current password is not correct.');
    }
    $errors = $v->errors();
    if ($errors === []) {
        $users->updateAccount((int) $user['id'], $values['full_name'], $values['username']);
        Flash::success('Your account details were saved.');
        Web::redirect('settings/account.php');
    }
    http_response_code(422);
}

View::page('settings/account', [
    'title' => 'My account', 'values' => $values, 'errors' => $errors,
    'crumbs' => [['Dashboard', 'index.php'], ['Settings', 'settings/index.php']],
], 'settings');
