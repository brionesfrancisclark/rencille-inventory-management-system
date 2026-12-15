<?php
declare(strict_types=1);

// Edit Item (docs/PLAN.md M3): details only. The code, quantity and prices never change here (B6). The image can be kept,
// replaced (image address or uploaded picture) or removed; a replaced or removed picture file is deleted after the save.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\CategoryService;
use App\Services\ItemImageService;
use App\Services\ItemService;
use App\Services\Refused;
use App\Services\SettingsService;

Auth::requirePermission('items.view', 'items.edit');
$db = Database::app();
$items = new ItemService($db);
$images = new ItemImageService($db);
$id = request_id(Web::isPost() ? $_POST + $_GET : $_GET, 'id');
$item = $items->find($id);
if ($item === null) {
    View::notFound('Item not found', 'This item does not exist. It may have been deleted.', 'Back to All Items', 'items/index.php', 'items');
}
if ((int) $item['is_archived'] === 1) {
    Flash::warning('Archived items cannot be edited. Restore it first.');
    Web::redirect('items/view.php?id=' . $id);
}
$fields = ['name', 'subcategory_id', 'brand', 'model_number', 'unit', 'low_stock_level', 'description', 'specifications', 'compatibility_notes'];
$values = [];
foreach ($fields as $k) {
    $values[$k] = (string) ($item[$k] ?? '');
}
$values += ['image_mode' => ItemImageService::modeOf($item), 'image_url' => (string) ($item['image_url'] ?? ''), 'image_pending' => ''];
$errors = [];
$duplicate = null;
$similar = [];
$formError = null;
$different = false;

if (Web::isPost()) {
    foreach ($fields as $k) {
        $values[$k] = is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    }
    $v = new Validator($_POST);
    $d = ItemService::readForm($v, false);
    $image = $images->readForm($_POST, $_FILES['image_file'] ?? null, $item);
    $values['image_mode'] = $image['mode'];
    $values['image_url'] = $image['url'];
    $values['image_pending'] = $image['pending'] ?? '';
    $different = $v->ticked('different');
    $errors = $v->errors() + $image['errors'];
    if ($errors === []) {
        $d += $image['columns'];
        $c = $items->check($d, $item);
        $errors = $c['errors'];
        $duplicate = $c['duplicate'];
        $similar = $c['similar'];
        if ($duplicate !== null) {
            $errors['name'] ??= 'An item with these details already exists (see the message above).';
        } elseif ($errors === [] && $similar !== [] && !$different) {
            $errors['different'] = 'Similar items exist (listed above). Tick "This is a different item" to save it anyway.';
        }
        if ($errors === []) {
            try {
                $items->update($id, $d);
                $images->finish($d['image_file'], $item['image_file'] ?? null);
                Flash::success("The details of {$item['item_code']} \"{$d['name']}\" were saved.");
                Web::redirect('items/view.php?id=' . $id);
            } catch (Refused $r) {
                if (isset($r->data['duplicate'])) {
                    $duplicate = $r->data['duplicate'];
                    $errors['name'] = 'An item with these details already exists (see the message above).';
                } elseif ($r->field !== '') {
                    $errors[$r->field] = $r->getMessage();
                } else {
                    $formError = $r->getMessage();
                }
            }
        }
    }
    if ($errors !== [] && $formError === null && $duplicate === null) {
        $formError = 'The changes were not saved. Please correct the fields marked in red.';
    }
    http_response_code(422);
}

View::page('items/form', [
    'title' => 'Edit item', 'subtitle' => $item['item_code'] . ' · ' . $item['name'],
    'mode' => 'edit', 'item' => $item, 'values' => $values, 'errors' => $errors,
    'choices' => (new CategoryService($db))->choices((int) $item['subcategory_id']),
    'duplicate' => $duplicate, 'similar' => $similar, 'different' => $different, 'formError' => $formError,
    'lowDefault' => (new SettingsService($db))->int('low_stock_default'),
    'scripts' => ['js/item-form.js', 'js/item-image.js'],
    'crumbs' => [['Dashboard', 'index.php'], ['All Items', 'items/index.php'], [$item['name'], 'items/view.php?id=' . $id]],
], 'items');
