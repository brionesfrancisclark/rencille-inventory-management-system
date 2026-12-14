<?php
declare(strict_types=1);

// Logout (M1; test A6). POST only, with the CSRF token (checked in Web::start), so another site cannot log you out.
require __DIR__ . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\Web;

if (!Web::isPost()) {
    Web::redirect('index.php');
}
Auth::logout();
Flash::success('You have logged out.');
Web::redirect('login.php');
