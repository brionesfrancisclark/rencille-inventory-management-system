<?php
declare(strict_types=1);

// Expense categories (update 0003): the ten starting categories and custom ones. Each has a kind fixed when it is made: a
// business operating expense or an owner's personal withdrawal, so withdrawals are never counted as business expenses.
// A category can be renamed and switched off (left out of the Add Expense form); it can be deleted only while no expense
// (voided ones included) uses it. POST do=add|rename|active|delete.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\ExpenseService;
use App\Services\Refused;

Auth::requirePermission('expenses.categories');
$expenses = new ExpenseService(Database::app());
$values = ['name' => '', 'kind' => 'operating'];
$errors = [];

if (Web::isPost()) {
    $do = is_string($_POST['do'] ?? null) ? $_POST['do'] : '';
    $id = request_id($_POST, 'id');
    $v = new Validator($_POST);
    try {
        switch ($do) {
            case 'add':
                $values = ['name' => is_string($_POST['name'] ?? null) ? $_POST['name'] : '', 'kind' => is_string($_POST['kind'] ?? null) ? $_POST['kind'] : ''];
                $name = $v->text('name', 'Category name', 1, ExpenseService::NAME_MAX);
                $kind = $v->choice('kind', 'kind', array_keys(ExpenseService::KINDS));
                $errors = $v->errors();
                if ($errors === []) {
                    $expenses->addCategory($name, $kind);
                    Flash::success("Category \"$name\" added as " . mb_strtolower(ExpenseService::KINDS[$kind]) . '.');
                    Web::redirect('expenses/categories.php');
                }
                break;
            case 'rename':
                $name = $v->text('name', 'Category name', 1, ExpenseService::NAME_MAX);
                if ($v->errors() !== []) {
                    Flash::error('Not renamed: ' . implode(' ', $v->errors()));
                } else {
                    $old = $expenses->category($id);
                    $expenses->renameCategory($id, $name);
                    Flash::success('Category ' . ($old !== null && $old['name'] !== $name ? "\"{$old['name']}\" renamed to \"$name\"." : "\"$name\" saved.")
                        . ' Its expenses keep their kind.');
                }
                Web::redirect('expenses/categories.php');
            case 'active':
                $on = ($_POST['active'] ?? '') === '1';
                $expenses->setCategoryActive($id, $on);
                $c = $expenses->category($id);
                Flash::success('"' . ($c['name'] ?? '') . '" ' . ($on ? 'is in use again: it is shown on the Add Expense form.' : 'is no longer in use: it is left out of the Add Expense form. Its expenses stay as they are.'));
                Web::redirect('expenses/categories.php');
            case 'delete':
                $name = $expenses->deleteCategory($id);
                Flash::success("Category \"$name\" deleted.");
                Web::redirect('expenses/categories.php');
            default:
                Flash::error('Nothing was changed.');
                Web::redirect('expenses/categories.php');
        }
    } catch (Refused $r) {
        if ($do === 'add' && $r->field !== '') {
            $errors[$r->field] = $r->getMessage();
        } else {
            Flash::error('Not changed: ' . $r->getMessage());
            Web::redirect('expenses/categories.php');
        }
    }
    http_response_code(422);
}

View::page('expenses/categories', [
    'title' => 'Expense Categories',
    'categories' => $expenses->categories(), 'values' => $values, 'errors' => $errors,
    'crumbs' => [['Dashboard', 'index.php'], ['Expenses', 'expenses/index.php']],
    'actions' => Auth::can('expenses.add') ? '<a class="btn btn-primary" href="' . e(url('expenses/create.php')) . '"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add expense</a>' : '',
], 'expense-categories');
