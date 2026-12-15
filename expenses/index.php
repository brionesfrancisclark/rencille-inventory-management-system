<?php
declare(strict_types=1);

// Expenses overview (update 0003): business operating expenses today, this week, this month and this year, the owner's
// personal withdrawals kept apart, the cash outflow (the two together), the breakdown by category, the remaining monthly
// budget (only when a budget is set in Settings) and the latest expenses. Recorded expenses only: not the cash on hand.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Money;
use App\Core\View;
use App\Services\ExpenseService;
use App\Services\SettingsService;

Auth::requirePermission('expenses.view');
$db = Database::app();
$expenses = new ExpenseService($db);
$budget = Money::parse((new SettingsService($db))->get('expense_monthly_budget'));
$period = ($_GET['period'] ?? '') === 'year' ? 'year' : 'month';
$today = date('Y-m-d');
View::page('expenses/index', [
    'title' => 'Expenses & Cash Outflow',
    'subtitle' => 'Money taken out of the business: operating expenses and the owner’s personal withdrawals, kept apart.',
    's' => $expenses->summary($budget),
    'period' => $period,
    'breakdown' => $expenses->byCategory($period === 'year' ? date('Y-01-01') : date('Y-m-01'), $today),
    'latest' => $expenses->latest(8),
    'crumbs' => [['Dashboard', 'index.php']],
    'actions' => (Auth::can('expenses.add') ? '<a class="btn btn-primary" href="' . e(url('expenses/create.php')) . '"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add expense</a> ' : '')
        . (Auth::can('expenses.reports') ? '<a class="btn btn-outline-primary" href="' . e(url('reports/expenses.php')) . '"><i class="bi bi-bar-chart" aria-hidden="true"></i> Report</a>' : ''),
], 'expenses');
