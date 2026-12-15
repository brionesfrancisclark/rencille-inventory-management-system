<?php
declare(strict_types=1);

// Add Item (docs/PLAN.md M3, D5): the item, its opening stock and its initial price in one save; optionally its image
// (an image address or an uploaded picture, checked and stored by ItemImageService).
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

$user = Auth::requirePermission('items.add');
$db = Database::app();
$items = new ItemService($db);
$images = new ItemImageService($db);
$fields = ['item_code', 'name', 'subcategory_id', 'brand', 'model_number', 'unit', 'capital_price', 'retail_price',
    'opening_qty', 'low_stock_level', 'description', 'specifications', 'compatibility_notes'];
$values = array_fill_keys($fields, '');
$values['unit'] = 'pc';
$values['opening_qty'] = '0';
$values += ['image_mode' => 'none', 'image_url' => '', 'image_pending' => ''];
$sub = request_id($_GET, 'subcategory');
$values['subcategory_id'] = $sub > 0 ? (string) $sub : '';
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
    $d = ItemService::readForm($v, true);
    $image = $images->readForm($_POST, $_FILES['image_file'] ?? null, null);
    $values['image_mode'] = $image['mode'];
    $values['image_url'] = $image['url'];
    $values['image_pending'] = $image['pending'] ?? '';
    $different = $v->ticked('different');
    $errors = $v->errors() + $image['errors'];
    if ($errors === []) {
        $d += $image['columns'];
        $c = $items->check($d);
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
                $new = $items->create($d, (int) $user['id']);
                $images->finish($d['image_file'], null);
                $msg = "Item {$new['item_code']} \"{$d['name']}\" was added";
                $msg .= $d['opening_qty'] > 0 ? " with an opening stock of {$d['opening_qty']} {$d['unit']}." : ' (no opening stock).';
                Flash::success($msg);
                Web::redirect('items/view.php?id=' . $new['id'] . '&added=1');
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
        $formError = 'The item was not saved. Please correct the fields marked in red.';
    }
    http_response_code(422);
}

View::page('items/form', [
    'title' => 'Add item', 'mode' => 'create', 'values' => $values, 'errors' => $errors,
    'choices' => (new CategoryService($db))->choices(null, true),
    'duplicate' => $duplicate, 'similar' => $similar, 'different' => $different, 'formError' => $formError,
    'lowDefault' => (new SettingsService($db))->int('low_stock_default'),
    'scripts' => ['js/item-form.js', 'js/item-image.js'],
    'crumbs' => [['Dashboard', 'index.php'], ['All Items', 'items/index.php']],
], 'item-add');
