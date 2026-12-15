<?php
declare(strict_types=1);

// Add or edit a phone model (docs/PLAN.md M5, D8): brand, name (unique within the brand), optional other names /
// model codes (searchable). Editing can also move a model to another brand (a model entered under the wrong one).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\CompatibilityService;
use App\Services\Refused;

Auth::requirePermission('compat.view', 'compat.models');
$compat = new CompatibilityService(Database::app());
$id = request_id($_GET, 'id');
$model = null;
if ($id > 0) {
    $model = $compat->findModel($id);
    if ($model === null) {
        View::notFound('Phone model not found', 'This phone model does not exist. It may have been deleted.',
            'Back to Brands & Models', 'compatibility/brands.php', 'brands');
    }
}
$src = Web::isPost() ? $_POST : $_GET;
$return = isset($src['return']) ? Web::safeReturn($src['return'], 'compatibility/brands.php') : null;
$values = $model !== null
    ? ['brand_id' => (string) $model['brand_id'], 'name' => $model['name'], 'other_names' => (string) $model['other_names']]
    : ['brand_id' => (string) request_id($_GET, 'brand'), 'name' => '', 'other_names' => ''];
$errors = [];

if (Web::isPost()) {
    foreach (['brand_id', 'name', 'other_names'] as $k) {
        $values[$k] = is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    }
    $v = new Validator($_POST);
    $brandId = $v->id('brand_id', 'brand');
    $name = $v->text('name', 'Model name', 1, CompatibilityService::MODEL_MAX);
    $other = $v->optionalText('other_names', 'Other names / model codes', CompatibilityService::OTHER_MAX);
    $errors = $v->errors();
    if ($errors === []) {
        try {
            $saved = $compat->saveModel($model !== null ? $id : null, $brandId, $name, $other);
            $m = $compat->findModel($saved);
            Flash::success($model !== null ? "Phone model \"{$m['brand_name']} {$m['name']}\" was saved."
                : "Phone model \"{$m['brand_name']} {$m['name']}\" was added.");
            Web::redirect($return ?? url('compatibility/brands.php?brand=' . $m['brand_id']));
        } catch (Refused $r) {
            $errors[$r->field !== '' ? $r->field : 'name'] = $r->getMessage();
        }
    }
    http_response_code(422);
}

View::page('compatibility/model-form', [
    'title' => $model !== null ? 'Edit phone model' : 'Add phone model',
    'subtitle' => $model !== null ? $model['brand_name'] . ' ' . $model['name'] : null,
    'model' => $model, 'values' => $values, 'errors' => $errors, 'return' => $return,
    'brands' => $compat->brands(),
    'crumbs' => [['Dashboard', 'index.php'], ['Brands & Models', 'compatibility/brands.php']],
], 'brands');
