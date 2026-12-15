<?php
declare(strict_types=1);

// Add or rename a phone brand (docs/PLAN.md M5, D9). The name is unique (capitals ignored).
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
$brand = null;
if ($id > 0) {
    $brand = $compat->findBrand($id);
    if ($brand === null) {
        View::notFound('Brand not found', 'This phone brand does not exist. It may have been deleted.',
            'Back to Brands & Models', 'compatibility/brands.php', 'brands');
    }
}
$values = ['name' => $brand['name'] ?? ''];
$errors = [];

if (Web::isPost()) {
    $values['name'] = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
    $v = new Validator($_POST);
    $name = CompatibilityService::cleanName($v->text('name', 'Brand name', 1, CompatibilityService::BRAND_MAX));
    $errors = $v->errors();
    if ($errors === []) {
        try {
            $saved = $compat->saveBrand($brand !== null ? $id : null, $name);
            Flash::success($brand !== null ? "Brand \"{$brand['name']}\" was renamed to \"$name\"." : "Brand \"$name\" was added. Add its models now.");
            Web::redirect('compatibility/brands.php?brand=' . $saved);
        } catch (Refused $r) {
            $errors['name'] = $r->getMessage();
        }
    }
    http_response_code(422);
}

View::page('compatibility/brand-form', [
    'title' => $brand !== null ? 'Rename brand' : 'Add brand',
    'subtitle' => $brand !== null ? $brand['name'] : null,
    'brand' => $brand, 'values' => $values, 'errors' => $errors,
    'crumbs' => [['Dashboard', 'index.php'], ['Brands & Models', 'compatibility/brands.php']],
], 'brands');
