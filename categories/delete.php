<?php
declare(strict_types=1);

// Delete a main category or subcategory (docs/PLAN.md M4, C3): only when no item uses it. A used
// subcategory offers to move all its items to another subcategory first.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\CategoryService;
use App\Services\Refused;

Auth::requireAdmin();
$cats = new CategoryService(Database::app());
$src = Web::isPost() ? $_POST : $_GET;
$isCategory = request_id($src, 'category') > 0;
$id = $isCategory ? request_id($src, 'category') : request_id($src, 'subcategory');
$record = $isCategory ? $cats->findCategory($id) : $cats->findSubcategory($id);
if ($record === null) {
    View::notFound($isCategory ? 'Category not found' : 'Subcategory not found', 'It does not exist. It may have been deleted already.',
        'Back to Categories', 'categories/index.php', 'categories');
}
$self = 'categories/delete.php?' . ($isCategory ? 'category=' : 'subcategory=') . $id;
$errors = [];

if (Web::isPost()) {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    try {
        if ($action === 'move' && !$isCategory) {
            $v = new Validator($_POST);
            $target = $v->id('target_id', 'subcategory to move the items to');
            if (!$v->ok()) {
                throw new Refused($v->errors()['target_id'], 'target_id');
            }
            $n = $cats->moveItems($id, $target);
            $to = $cats->findSubcategory($target);
            Flash::success("$n item" . ($n === 1 ? ' was' : 's were') . " moved to {$to['category_name']} › {$to['name']}. "
                . "\"{$record['name']}\" is now empty and can be deleted.");
            Web::redirect($self);
        }
        if ($action === 'delete') {
            if ($isCategory) {
                $cats->deleteCategory($id);
                Flash::success("Main category \"{$record['name']}\" was deleted.");
            } else {
                $cats->deleteSubcategory($id);
                Flash::success("Subcategory \"{$record['name']}\" was deleted.");
            }
            Web::redirect('categories/index.php');
        }
        Web::redirect($self);
    } catch (Refused $r) {
        if ($r->field !== '') {
            $errors[$r->field] = $r->getMessage();
            http_response_code(422);
        } else {
            Flash::error($r->getMessage());
            Web::redirect($self);
        }
    }
}

$subCount = 0;
if ($isCategory) {
    foreach ($cats->tree() as $c) {
        if ((int) $c['id'] === $id) {
            $subCount = count($c['subcategories']);
        }
    }
}
View::page('categories/delete', [
    'title' => $isCategory ? 'Delete main category' : ((int) $record['items'] > 0 ? 'Move items and delete subcategory' : 'Delete subcategory'),
    'isCategory' => $isCategory, 'record' => $record, 'subCount' => $subCount, 'errors' => $errors,
    'targets' => $isCategory ? [] : $cats->choices(),
    'crumbs' => [['Dashboard', 'index.php'], ['Categories', 'categories/index.php']],
], 'categories');
