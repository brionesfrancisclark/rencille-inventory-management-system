<?php
declare(strict_types=1);

// Activity of one staff account (update 0004): its account events (logins, changes, refused pages) and what it recorded
// in the inventory, prices and expenses. Who may open it: as for Edit (StaffPage::target). The recorded work is listed
// only for the parts the viewer may see themselves (movement history, price history, expenses); no money is shown.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\StaffPage;
use App\Core\View;
use App\Services\UserService;

$me = StaffPage::requireManager();
$users = new UserService(Database::app());
$target = StaffPage::target($users, $me);
$show = ['movement' => Auth::can('movements.view'), 'price' => Auth::can('prices.history'), 'expense' => Auth::can('expenses.view')];
$work = array_values(array_filter($users->recentWork((int) $target['id'], 50), static fn (array $w): bool => $show[$w['kind']] ?? false));
View::page('staff/activity', [
    'title' => 'Staff activity', 'subtitle' => $target['full_name'] . ' · ' . $target['username'],
    'target' => $target, 'events' => $users->activity((int) $target['id'], 100), 'work' => $work,
    'permissionCount' => count($users->permissions((int) $target['id'])),
    'crumbs' => [['Dashboard', 'index.php'], ['Staff Accounts', 'staff/index.php']],
], 'staff');
