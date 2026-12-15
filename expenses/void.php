<?php
declare(strict_types=1);

// Void (cancel) an expense (update 0003): GET shows the confirmation with the reason field, POST voids. Nothing is deleted:
// the expense stays in the history with the reason, who and when, and it is left out of every total. It cannot be undone,
// so a mistaken void is put right by recording the expense again.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\ExpenseService;
use App\Services\Refused;

$user = Auth::requirePermission('expenses.view', 'expenses.void');
$expenses = new ExpenseService(Database::app());
$id = request_id(Web::isPost() ? $_POST : $_GET, 'id');
$expense = $expenses->find($id);
if ($expense === null) {
    View::notFound('Expense not found', 'This expense does not exist.', 'Back to Expense History', 'expenses/history.php', 'expense-history');
}
if ((int) $expense['is_void'] === 1) {
    Flash::info('This expense was already voided.');
    Web::redirect('expenses/view.php?id=' . $id);
}
$values = ['reason' => ''];
$errors = [];

if (Web::isPost()) {
    $values['reason'] = is_string($_POST['reason'] ?? null) ? $_POST['reason'] : '';
    $v = new Validator($_POST);
    $reason = $v->text('reason', 'Reason', 3, ExpenseService::REASON_MAX);
    $errors = $v->errors();
    if ($errors === []) {
        try {
            $e = $expenses->void($id, $reason, (int) $user['id']);
            Flash::success('Voided: "' . $e['title'] . '", ' . peso($e['amount']) . '. It stays in the Expense History with the reason and is no longer counted in any total.');
            Web::redirect('expenses/view.php?id=' . $id);
        } catch (Refused $r) {
            Flash::error('Not voided: ' . $r->getMessage());
            Web::redirect('expenses/view.php?id=' . $id);
        }
    }
    http_response_code(422);
}

View::page('expenses/void', [
    'title' => 'Void expense',
    'expense' => $expense, 'values' => $values, 'errors' => $errors,
    'crumbs' => [['Dashboard', 'index.php'], ['Expenses', 'expenses/index.php'], [$expense['title'], 'expenses/view.php?id=' . $id]],
], 'expense-history');
