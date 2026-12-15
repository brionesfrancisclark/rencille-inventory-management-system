<?php
declare(strict_types=1);

// Add Expense (update 0003): one amount taken out of the business, with its category (a business operating expense or an
// owner's personal withdrawal), date, payment method, remarks and an optional receipt picture. It never touches the
// inventory: no stock, capital price, average cost or parts profit changes. A one-time form token records it only once.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Money;
use App\Core\OnceToken;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\ExpenseService;
use App\Services\ReceiptService;
use App\Services\Refused;

$user = Auth::requirePermission('expenses.add');
$db = Database::app();
$expenses = new ExpenseService($db);
$receipts = new ReceiptService($db);
$cat = request_id($_GET, 'category');
$values = [
    'title' => '', 'category_id' => $cat > 0 ? (string) $cat : '', 'amount' => '', 'expense_date' => date('Y-m-d'),
    'payment_method' => 'cash', 'remarks' => '', 'receipt_pending' => '', OnceToken::FIELD => OnceToken::create(),
];
$errors = [];
$formError = null;
// after saving: the expense's page, or a new empty form for a staff member who may add expenses but not view them (update 0004)
$after = static fn (int $id): string => Auth::can('expenses.view') ? 'expenses/view.php?id=' . $id : 'expenses/create.php';
$already = static function (array $done) use ($after): never {
    Flash::info('This expense was already saved ("' . $done['title'] . '", ' . Money::format((string) $done['amount']) . '). It was not recorded twice.');
    Web::redirect($after((int) $done['id']));
};

if (Web::isPost()) {
    foreach (array_keys($values) as $k) {
        $values[$k] = is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    }
    $token = OnceToken::read($_POST);
    if ($token !== null && ($done = $expenses->byToken($token)) !== null) {
        $already($done);   // a double click, a refresh or the Back button: say so first
    }
    $v = new Validator($_POST);
    $d = ExpenseService::readForm($v);
    $receipt = $receipts->readForm($_POST, $_FILES['receipt_file'] ?? null, null);
    $values['receipt_pending'] = $receipt['pending'] ?? '';
    $errors = $v->errors() + $receipt['errors'];
    if ($token === null) {
        $values[OnceToken::FIELD] = OnceToken::create();
        $formError = 'This form was incomplete, so nothing was saved. Check the fields and save once more.';
    } elseif ($errors !== []) {
        $formError = 'The expense was not saved. Please correct the fields marked in red.';
    } else {
        try {
            $res = $expenses->create($d, $receipt['file'], $token, (int) $user['id']);
            if ($res['duplicate']) {
                $already($expenses->byToken($token) ?? ['id' => $res['id'], 'title' => $d['title'], 'amount' => $d['amount']]);
            }
            $receipts->finish($receipt['file'], null);
            $c = $expenses->category($d['category_id']);
            $kind = $c !== null && $c['kind'] === 'withdrawal'
                ? 'It is recorded as an owner’s personal withdrawal, not as a business expense.'
                : 'It is recorded as a business operating expense.';
            Flash::success('Expense saved: "' . $d['title'] . '", ' . Money::format($d['amount']) . ' on ' . ExpenseService::day($d['expense_date'])
                . ($c !== null ? ' (' . $c['name'] . ')' : '') . ". $kind The inventory was not changed.");
            Web::redirect($after((int) $res['id']));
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
    'title' => 'Add Expense',
    'mode' => 'create', 'values' => $values, 'errors' => $errors, 'formError' => $formError, 'expense' => null,
    'choices' => $expenses->choices(),
    'scripts' => ['js/expense-form.js'],
    'crumbs' => [['Dashboard', 'index.php'], ['Expenses', 'expenses/index.php']],
], 'expense-add');
