<?php
declare(strict_types=1);

// Dark / light mode switch (M18). POST only. Saved on the administrator's account when logged in, and in a
// cookie, so the login page matches. app.js sends it in the background; without JavaScript the page reloads.
require __DIR__ . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Web;
use App\Services\UserService;

if (!Web::isPost()) {
    Web::redirect('index.php');
}
$theme = ($_POST['theme'] ?? '') === 'light' ? 'light' : 'dark';
Web::setThemeCookie($theme);
if (isset($_SESSION['uid'])) {
    $user = Auth::user();
    if ($user !== null) {
        (new UserService(Database::app()))->setTheme((int) $user['id'], $theme);
    }
}
if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
    header('Content-Type: application/json');
    echo json_encode(['theme' => $theme]);
    exit;
}
Web::redirect(Web::safeReturn($_POST['return'] ?? ''));
