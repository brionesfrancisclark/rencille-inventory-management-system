<?php
declare(strict_types=1);

// Edit Expense (update 0003): corrects a recorded expense. What changed is written to its change history; a voided expense
// cannot be edited. The receipt can be kept, replaced or removed. The inventory is never touched.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\ExpenseService;
use App\Services\ReceiptService;
use App\Services\Refused;

$user = Auth::requirePermission('expenses.view', 'expenses.edit');
$db = Database::app();
$expenses = new ExpenseService($db);
$receipts = new ReceiptService($db);
$id = request_id(Web::isPost() ? $_POST + $_GET : $_GET, 'id');
$expense = $expenses->find($id);
if ($expense === null) {
    View::notFound('Expense not found', 'This expense does not exist.', 'Back to Expense History', 'expenses/history.php', 'expense-history');
}
if ((int) $expense['is_void'] === 1) {
    Flash::info('This expense was voided, so it can no longer be changed. It stays in the history.');
    Web::redirect('expenses/view.php?id=' . $id);
}
$values = [
    'title' => $expense['title'], 'category_id' => (string) $expense['category_id'], 'amount' => (string) $expense['amount'],
    'expense_date' => $expense['expense_date'], 'payment_method' => $expense['payment_method'], 'remarks' => (string) ($expense['remarks'] ?? ''),
    'receipt_pending' => '', 'receipt_remove' => '',
];
$errors = [];
$formError = null;

if (Web::isPost()) {
    foreach (array_keys($values) as $k) {
        $values[$k] = is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    }
    $v = new Validator($_POST);
    $d = ExpenseService::readForm($v);
    $receipt = $receipts->readForm($_POST, $_FILES['receipt_file'] ?? null, $expense);
    $values['receipt_pending'] = $receipt['pending'] ?? '';
    $errors = $v->errors() + $receipt['errors'];
    if ($errors !== []) {
        $formError = 'The changes were not saved. Please correct the fields marked in red.';
    } else {
        try {
            $changes = $expenses->update($id, $d, $receipt['file'], (int) $user['id']);
            if ($changes === []) {
                Flash::info('Nothing was changed.');
            } else {
                $receipts->finish($receipt['file'], $expense['receipt_file']);
                Flash::success('Changes saved and added to the change history: ' . implode('; ', str_replace("\n", ' ', $changes)) . '.');
            }
            Web::redirect('expenses/view.php?id=' . $id);
        } catch (Refused $r) {
            $formError = $r->getMessage();
            if ($r->field !== '') {
                $errors[$r->field] = $r->getMessage();
            }
        }
    }
    http_response_code(422);
}

View::page('expenses/form', [
    'title' => 'Edit Expense',
    'mode' => 'edit', 'values' => $values, 'errors' => $errors, 'formError' => $formError, 'expense' => $expense,
    'choices' => $expenses->choices((int) $expense['category_id']),
    'scripts' => ['js/expense-form.js'],
    'crumbs' => [['Dashboard', 'index.php'], ['Expenses', 'expenses/index.php'], [$expense['title'], 'expenses/view.php?id=' . $id]],
], 'expense-history');
