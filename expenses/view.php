<?php
declare(strict_types=1);

// Expense details (update 0003): what was recorded, its kind (business operating expense or owner's personal withdrawal),
// the receipt picture and the change history (recorded, every edit with what changed, voided with the reason).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\ExpenseService;

Auth::requirePermission('expenses.view');
$expenses = new ExpenseService(Database::app());
$id = request_id($_GET, 'id');
$expense = $expenses->find($id);
if ($expense === null) {
    View::notFound('Expense not found', 'This expense does not exist.', 'Back to Expense History', 'expenses/history.php', 'expense-history');
}
View::page('expenses/view', [
    'title' => $expense['title'],
    'expense' => $expense,
    'changes' => $expenses->changes($id),
    'crumbs' => [['Dashboard', 'index.php'], ['Expenses', 'expenses/index.php'], ['Expense History', 'expenses/history.php']],
], 'expense-history');
