<?php
declare(strict_types=1);

// Staff Accounts (update 0004): the list of staff accounts, for the administrator and for staff with Manage Staff Accounts.
// The administrator account is never listed here and can never be changed from these pages.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\StaffPage;
use App\Core\View;
use App\Services\UserService;

$me = StaffPage::requireManager();
$users = new UserService(Database::app());
$list = $users->staff();
$manageable = [];
foreach ($list as $s) {
    $manageable[(int) $s['id']] = StaffPage::manageable($s + ['role' => 'staff'], $me, $users);
}
View::page('staff/index', [
    'title' => 'Staff Accounts',
    'subtitle' => 'Each staff member logs in with their own account and may do only what you allow.',
    'list' => $list, 'manageable' => $manageable, 'isAdmin' => Auth::isAdmin(), 'meId' => (int) $me['id'],
    'actions' => '<a class="btn btn-primary" href="' . e(url('staff/create.php')) . '"><i class="bi bi-person-plus" aria-hidden="true"></i> Add staff account</a>',
    'crumbs' => [['Dashboard', 'index.php']],
], 'staff');
