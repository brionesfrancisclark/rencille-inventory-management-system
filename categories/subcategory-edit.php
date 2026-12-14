<?php
declare(strict_types=1);

// Add or edit a subcategory (docs/PLAN.md M4, C2): main category (when adding), name, order, active.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\CategoryService;
use App\Services\Refused;

Auth::requireLogin();
$cats = new CategoryService(Database::app());
$id = request_id($_GET, 'id');
$sub = null;
if ($id > 0) {
    $sub = $cats->findSubcategory($id);
    if ($sub === null) {
        View::notFound('Subcategory not found', 'This subcategory does not exist. It may have been deleted.', 'Back to Categories', 'categories/index.php', 'categories');
    }
}
$values = $sub !== null
    ? ['category_id' => (string) $sub['category_id'], 'name' => $sub['name'], 'sort_order' => (string) $sub['sort_order'], 'is_active' => (int) $sub['is_active'] === 1]
    : ['category_id' => (string) request_id($_GET, 'category'), 'name' => '', 'sort_order' => '', 'is_active' => true];
$errors = [];

if (Web::isPost()) {
    $v = new Validator($_POST);
    foreach (['category_id', 'name', 'sort_order'] as $k) {
        $values[$k] = is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    }
    if ($sub !== null) {
        $values['category_id'] = (string) $sub['category_id'];   // fixed once added
    }
    $values['is_active'] = $v->ticked('is_active');
    $categoryId = $sub !== null ? (int) $sub['category_id'] : $v->id('category_id', 'main category');
    $name = $v->text('name', 'Name', 1, CategoryService::NAME_MAX);
    $order = $v->optionalInt('sort_order', 'Order', 0, CategoryService::SORT_MAX) ?? 0;
    $errors = $v->errors();
    if ($errors === []) {
        try {
            $cats->saveSubcategory($sub !== null ? $id : null, $categoryId, $name, $order, $values['is_active']);
            Flash::success($sub !== null ? "Subcategory \"$name\" was saved." : "Subcategory \"$name\" was added.");
            Web::redirect('categories/index.php');
        } catch (Refused $r) {
            $errors[$r->field !== '' ? $r->field : 'name'] = $r->getMessage();
        }
    }
    http_response_code(422);
}

View::page('categories/subcategory-form', [
    'title' => $sub !== null ? 'Edit subcategory' : 'Add subcategory',
    'subtitle' => $sub !== null ? $sub['category_name'] . ' › ' . $sub['name'] : null,
    'sub' => $sub, 'values' => $values, 'errors' => $errors,
    'categories' => $cats->filterChoices(),
    'crumbs' => [['Dashboard', 'index.php'], ['Categories', 'categories/index.php']],
], 'categories');
