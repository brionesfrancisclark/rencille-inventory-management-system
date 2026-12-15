<?php
declare(strict_types=1);

// Delete a phone model (docs/PLAN.md Section 7, DATABASE.md): GET shows the confirmation with every part linked to
// it; POST (carrying the list that was shown) removes the links first, then the model. The parts are kept.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\View;
use App\Core\Web;
use App\Services\CompatibilityService;
use App\Services\Refused;
use App\Services\SettingsService;

Auth::requirePermission('compat.view', 'compat.models');
$db = Database::app();
$compat = new CompatibilityService($db);
$id = request_id(Web::isPost() ? $_POST : $_GET, 'id');

if (Web::isPost()) {
    // The ids of the linked parts the confirmation page showed: "" or "12,15,40" (each a positive whole number).
    $seenRaw = $_POST['seen'] ?? null;
    $seen = null;
    if (is_string($seenRaw) && strlen($seenRaw) <= 500000) {
        $ids = $seenRaw === '' ? [] : explode(',', $seenRaw);
        $valid = array_filter($ids, static fn (string $s): bool => preg_match('/^[1-9]\d{0,9}$/', $s) === 1);
        $seen = count($valid) === count($ids) ? array_map('intval', $ids) : null;
    }
    try {
        if ($seen === null) {
            throw new Refused('The list of linked parts was not sent correctly. Check the list again before deleting.', '', ['changed' => true]);
        }
        $r = $compat->deleteModel($id, $seen);
        $m = $r['model'];
        Flash::success("Phone model \"{$m['brand_name']} {$m['name']}\" was deleted"
            . ($r['links'] > 0 ? ", with its {$r['links']} link" . ($r['links'] === 1 ? '' : 's') . ' to parts. The parts themselves were kept.' : '.'));
        Web::redirect('compatibility/brands.php?brand=' . $m['brand_id']);
    } catch (Refused $r) {
        if (($r->data['changed'] ?? false) && $compat->findModel($id) !== null) {
            Flash::warning('Not deleted: ' . $r->getMessage());
            Web::redirect('compatibility/model-delete.php?id=' . $id);
        }
        Flash::error('Not deleted: ' . $r->getMessage());
        Web::redirect('compatibility/brands.php');
    }
}

$model = $compat->findModel($id);
if ($model === null) {
    View::notFound('Phone model not found', 'This phone model does not exist. It may have been deleted already.',
        'Back to Brands & Models', 'compatibility/brands.php', 'brands');
}
View::page('compatibility/model-delete', [
    'title' => 'Delete phone model', 'subtitle' => $model['brand_name'] . ' ' . $model['name'],
    'model' => $model, 'parts' => $compat->linkedParts($id, (new SettingsService($db))->int('low_stock_default')),
    'crumbs' => [['Dashboard', 'index.php'], ['Brands & Models', 'compatibility/brands.php']],
], 'brands');
