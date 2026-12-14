<?php
declare(strict_types=1);

// Add or edit a main category (docs/PLAN.md M4, C1): name, code, detail type, description, order, active.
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
$cat = null;
if ($id > 0) {
    $cat = $cats->findCategory($id);
    if ($cat === null) {
        View::notFound('Category not found', 'This main category does not exist. It may have been deleted.', 'Back to Categories', 'categories/index.php', 'categories');
    }
}
$values = $cat !== null
    ? ['name' => $cat['name'], 'code' => $cat['code'], 'detail_type' => $cat['detail_type'], 'description' => (string) $cat['description'],
        'sort_order' => (string) $cat['sort_order'], 'is_active' => (int) $cat['is_active'] === 1]
    : ['name' => '', 'code' => '', 'detail_type' => 'specifications', 'description' => '', 'sort_order' => '', 'is_active' => true];
$errors = [];
$formError = null;

if (Web::isPost()) {
    foreach (['name', 'code', 'detail_type', 'description', 'sort_order'] as $k) {
        $values[$k] = is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    }
    $v = new Validator($_POST);
    $values['is_active'] = $v->ticked('is_active');
    $d = [
        'name' => $v->text('name', 'Name', 1, CategoryService::NAME_MAX),
        'code' => strtoupper($v->text('code', 'Code', 2, 6)),
        'detail_type' => $v->choice('detail_type', 'detail type', array_keys(CategoryService::DETAIL_TYPES)),
        'description' => $v->optionalText('description', 'Description', CategoryService::DESCRIPTION_MAX),
        'sort_order' => $v->optionalInt('sort_order', 'Order', 0, CategoryService::SORT_MAX) ?? 0,
        'is_active' => $values['is_active'],
    ];
    if (!$v->has('code') && !preg_match(CategoryService::CODE_PATTERN, $d['code'])) {
        $v->error('code', 'Code must be 2 to 6 letters A–Z (no digits, spaces or other signs).');
    }
    $errors = $v->errors();
    if ($errors === []) {
        try {
            $newId = $cats->saveCategory($cat !== null ? $id : null, $d);
            Flash::success($cat !== null ? "Main category \"{$d['name']}\" was saved." : "Main category \"{$d['name']}\" was added. Add its subcategories next.");
            Web::redirect($cat !== null ? 'categories/index.php' : 'categories/subcategory-edit.php?category=' . $newId);
        } catch (Refused $r) {
            if ($r->field !== '') {
                $errors[$r->field] = $r->getMessage();
            } else {
                $formError = $r->getMessage();
            }
        }
    }
    http_response_code(422);
}

View::page('categories/category-form', [
    'title' => $cat !== null ? 'Edit main category' : 'Add main category',
    'subtitle' => $cat !== null ? $cat['name'] : null,
    'cat' => $cat, 'values' => $values, 'errors' => $errors, 'formError' => $formError,
    'crumbs' => [['Dashboard', 'index.php'], ['Categories', 'categories/index.php']],
], 'categories');
