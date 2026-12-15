<?php
declare(strict_types=1);

// Brands & Models (docs/PLAN.md Section 10, M5, D8, D9): the brands with an add form; the models of the chosen
// brand (name, other names, number of linked parts) with an add form. Both lists start empty (D9).
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\CompatibilityService;

Auth::requirePermission('compat.view');
$compat = new CompatibilityService(Database::app());
$brands = $compat->brands();
$brandId = request_id($_GET, 'brand');
$brand = null;
if ($brandId > 0) {
    $brand = $compat->findBrand($brandId);
    if ($brand === null) {
        View::notFound('Brand not found', 'This phone brand does not exist. It may have been deleted.',
            'Back to Brands & Models', 'compatibility/brands.php', 'brands');
    }
} elseif ($brands !== []) {
    $brand = $compat->findBrand((int) $brands[0]['id']);
}
$mq = search_text($_GET, 'mq');
$models = $brand !== null ? $compat->modelsOfBrand((int) $brand['id']) : [];
$shown = $mq === '' ? $models : array_values(array_filter($models, static fn ($m) =>
    mb_stripos($m['name'] . ' ' . ($m['other_names'] ?? ''), $mq) !== false));

View::page('compatibility/brands', [
    'title' => 'Brands & Models',
    'subtitle' => 'Phone brands and models that cellphone parts can be linked to.',
    'brands' => $brands, 'brand' => $brand, 'models' => $models, 'shown' => $shown, 'mq' => $mq,
    'crumbs' => [['Dashboard', 'index.php']],
], 'brands');
