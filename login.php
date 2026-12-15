<?php
declare(strict_types=1);

// Login (docs/PLAN.md M1; tests A3-A5). The same message for a wrong username and a wrong password.
// Update 0004: staff accounts log in here too. A staff account the administrator switched off is refused (only after the
// right password, so the message tells nothing to someone guessing), and counts as a failed attempt.
require __DIR__ . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\View;
use App\Core\Web;
use App\Services\UserService;

$users = new UserService(Database::app());
if (!$users->exists()) {
    Web::redirect('setup.php');
}
if (Auth::user() !== null) {
    Web::redirect('index.php');
}

$error = null;
$username = '';
if (Web::isPost()) {
    $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $ip = Web::clientIp();
    $wait = $users->lockedSeconds($ip);
    if ($wait > 0) {
        $error = Auth::lockMessage($wait);   // not checked and not recorded: the right password does not help now
        http_response_code(429);
    } elseif ($username === '' || $password === '') {
        $error = 'Enter your username and password.';
        http_response_code(422);
    } else {
        $user = $users->checkPassword($username, $password);
        $off = $user !== null && $user['role'] !== 'admin' && (int) $user['is_active'] !== 1;
        $users->recordAttempt($username, $ip, $user !== null && !$off);
        if ($user !== null && !$off) {
            Auth::login($user);
            $users->recordLogin((int) $user['id']);
            $users->log((int) $user['id'], null, 'login', null);
            Flash::success('Welcome, ' . $user['full_name'] . '.');
            Web::redirect(Auth::takeNext());
        }
        $wait = $users->lockedSeconds($ip);
        $error = $wait > 0 ? Auth::lockMessage($wait)
            : ($off ? 'This account is switched off. Ask the administrator to switch it on again.' : 'Wrong username or password.');
        http_response_code($wait > 0 ? 429 : ($off ? 403 : 401));
    }
}

View::render('auth/login', [
    'title' => 'Log in', 'error' => $error, 'username' => $username,
    'flash' => Flash::take(), 'theme' => Web::theme(),
], 'auth-layout');
