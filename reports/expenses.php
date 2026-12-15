<?php
declare(strict_types=1);

// R8 Expenses & Cash Outflow (update 0003): a period (this month when opened): its totals, business operating expenses by
// category (highest first), the owner's personal withdrawals on their own, and a month-by-month comparison. Recorded
// expenses only: not the cash on hand, not sales, and nothing here changes the inventory.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\ReportPage;
use App\Services\ExpenseService;

Auth::requirePermission('expenses.reports');
$db = Database::app();
$expenses = new ExpenseService($db);
$q = ReportPage::withMonth($_GET);
unset($q['period']);   // dates only: the report's period is From and To
$g = ExpenseService::filters($q);
$f = ['from' => $g['from'], 'to' => $g['to'], 'notice' => $g['notice']];
$today = date('Y-m-d');
$to = $f['to'] !== '' && $f['to'] < $today ? $f['to'] : $today;   // expenses are never dated after today
$from = $f['from'] !== '' ? $f['from'] : ($expenses->firstDate() ?? $today);
$from = min($from, $to);
$t = $expenses->totals($from, $to);
ReportPage::show($db, 'expenses', ['from-to'], $f, [
    'r' => ['from' => $from, 'to' => $to, 'totals' => $t, 'categories' => $expenses->byCategory($from, $to), 'months' => $expenses->byMonth($from, $to)],
    'count' => number_format($t['entries']) . ' expense' . ($t['entries'] === 1 ? '' : 's') . ($t['voided'] > 0 ? ' (' . number_format($t['voided']) . ' voided, not counted)' : ''),
]);
