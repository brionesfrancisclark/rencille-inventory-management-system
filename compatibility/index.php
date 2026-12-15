<?php
declare(strict_types=1);

// Search by Phone Model (docs/PLAN.md Section 7, M5): brand and/or model name or other name -> matching models;
// one model (?model=ID) -> every part registered for it, and separately the parts that only mention it.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\CompatibilityService;
use App\Services\SettingsService;

Auth::requirePermission('compat.view');
$db = Database::app();
$compat = new CompatibilityService($db);
$lowDefault = (new SettingsService($db))->int('low_stock_default');

$q = search_text($_GET, 'q');
$brandId = request_id($_GET, 'brand');
$modelId = request_id($_GET, 'model');
$brand = null;
$model = null;
$results = null;
$back = [['Dashboard', 'index.php'], ['Search by Phone Model', 'compatibility/index.php']];

if ($modelId > 0) {
    $model = $compat->findModel($modelId);
    if ($model === null) {
        View::notFound('Phone model not found', 'This phone model does not exist. It may have been deleted.',
            'Back to Search by Phone Model', 'compatibility/index.php', 'phone-search');
    }
} else {
    if ($brandId > 0) {
        $brand = $compat->findBrand($brandId);
        if ($brand === null) {
            View::notFound('Brand not found', 'This phone brand does not exist. It may have been deleted.',
                'Back to Search by Phone Model', 'compatibility/index.php', 'phone-search');
        }
    }
    if ($q !== '') {
        $results = $compat->searchModels($q, $brand !== null ? (int) $brand['id'] : null, 100);
        if (count($results['rows']) === 1 && !$results['more']) {
            $model = $compat->findModel((int) $results['rows'][0]['id']);   // one match: show its parts at once
        }
    } elseif ($brand !== null) {
        $rows = array_map(static fn ($m) => $m + ['brand_name' => $brand['name']], $compat->modelsOfBrand((int) $brand['id']));
        $results = ['rows' => $rows, 'more' => false];
    }
}

View::page('compatibility/search', [
    'title' => $model !== null && $modelId > 0 ? $model['brand_name'] . ' ' . $model['name'] : 'Search by Phone Model',
    'subtitle' => $modelId > 0 ? null : 'Find the parts registered as compatible with a phone model.',
    'q' => $q, 'brand' => $brand, 'model' => $model, 'results' => $results, 'brands' => $compat->brands(),
    'parts' => $model !== null ? $compat->linkedParts((int) $model['id'], $lowDefault) : [],
    'suggest' => $model !== null ? $compat->unregisteredForModel($model, $lowDefault) : [],
    'scripts' => ['js/compatibility.js'],
    'crumbs' => $modelId > 0 ? $back : [['Dashboard', 'index.php']],
], 'phone-search');
