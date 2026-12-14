<?php
declare(strict_types=1);

// First-run setup (FR-01; tests A1, A2): creates the one administrator, then closes itself.
require __DIR__ . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\AlreadySetUp;
use App\Services\UserService;

$users = new UserService(Database::app());
$closed = static function (): never {
    Web::errorPage(403, 'auth/already-set-up', ['title' => 'Already set up']);
};
if ($users->exists()) {
    $closed();
}

$errors = [];
$old = ['full_name' => '', 'username' => ''];
if (Web::isPost()) {
    $v = new Validator($_POST);
    $old['full_name'] = $v->text('full_name', 'Full name', 1, 100);
    $old['username'] = $v->username('username');
    $password = $v->newPassword('password');
    if (!$v->has('password') && ($_POST['password_confirm'] ?? null) !== $password) {
        $v->error('password_confirm', 'The two passwords are not the same.');
    }
    $errors = $v->errors();
    if ($errors === []) {
        try {
            $user = $users->create($old['full_name'], $old['username'], $password);
        } catch (AlreadySetUp) {
            $closed();
        }
        Auth::login($user);
        $users->recordLogin((int) $user['id']);
        Flash::success('Your administrator account is ready. Welcome to RENCILLE Inventory, ' . $user['full_name'] . '.');
        Web::redirect('index.php');
    }
    http_response_code(422);
}

View::render('auth/setup', [
    'title' => 'First-time setup', 'errors' => $errors, 'old' => $old,
    'flash' => Flash::take(), 'theme' => Web::theme(),
], 'auth-layout');
