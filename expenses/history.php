<?php
declare(strict_types=1);

// Expense History (update 0003): every recorded expense, newest first, with search and filters (today, this week, this
// month, this year, custom dates, category, kind, payment method, recorded / voided), the totals of the filtered list kept
// apart by kind (business expenses, owner withdrawals) and a printout. Voided expenses are listed on request with their
// reason and are never counted.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\ExpenseService;
use App\Services\SettingsService;

Auth::requirePermission('expenses.view');
$db = Database::app();
$expenses = new ExpenseService($db);
$f = ExpenseService::filters($_GET);
View::page('expenses/history', [
    'title' => 'Expense History',
    'f' => $f,
    'r' => $expenses->search($f),
    'categories' => $expenses->categories(),
    'business' => (new SettingsService($db))->get('business_name'),
    'crumbs' => [['Dashboard', 'index.php'], ['Expenses', 'expenses/index.php']],
    'actions' => (Auth::can('expenses.add') ? '<a class="btn btn-primary" href="' . e(url('expenses/create.php')) . '"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add expense</a> ' : '')
        . (Auth::can('reports.print') ? '<button type="button" class="btn btn-outline-primary js-only" hidden data-print><i class="bi bi-printer" aria-hidden="true"></i> Print</button>' : ''),
], 'expense-history');
