<?php
declare(strict_types=1);

// Delete a phone brand (docs/PLAN.md Section 7): only when it has no models. GET shows the confirmation (or why
// it is not possible, with its models), POST deletes.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\View;
use App\Core\Web;
use App\Services\CompatibilityService;
use App\Services\Refused;

Auth::requirePermission('compat.view', 'compat.models');
$compat = new CompatibilityService(Database::app());
$id = request_id(Web::isPost() ? $_POST : $_GET, 'id');

if (Web::isPost()) {
    try {
        $brand = $compat->deleteBrand($id);
        Flash::success("Brand \"{$brand['name']}\" was deleted.");
        Web::redirect('compatibility/brands.php');
    } catch (Refused $r) {
        Flash::error('Not deleted: ' . $r->getMessage());
        Web::redirect($compat->findBrand($id) !== null ? 'compatibility/brand-delete.php?id=' . $id : 'compatibility/brands.php');
    }
}

$brand = $compat->findBrand($id);
if ($brand === null) {
    View::notFound('Brand not found', 'This phone brand does not exist. It may have been deleted already.',
        'Back to Brands & Models', 'compatibility/brands.php', 'brands');
}
View::page('compatibility/brand-delete', [
    'title' => 'Delete brand', 'subtitle' => $brand['name'],
    'brand' => $brand, 'models' => $compat->modelsOfBrand($id),
    'crumbs' => [['Dashboard', 'index.php'], ['Brands & Models', 'compatibility/brands.php']],
], 'brands');
