<?php
declare(strict_types=1);

// Links between a cellphone part and phone models (docs/PLAN.md Section 7, M5, FR-09, FR-10).
//  POST action=add      model_ids[] (one or more), notes          -> link them (all or nothing)
//       action=add-new  brand_id (or "new" + new_brand), name, other_names, new_notes -> add the model, link it
//       action=edit     model_id, notes                           -> change the link's note
//       action=remove   model_id                                  -> remove the link (part and model are kept)
//  GET  ?item=…                         the "Add compatible models" page (search, tick, link; add a new model)
//       ?do=add|edit|remove&item=…&model=…  the confirmation pages (Register from a suggestion, Edit note, Remove)
// Links are created only by these POSTs, which the owner sends: never by viewing, searching or suggesting.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\CompatibilityService as C;
use App\Services\ItemService;
use App\Services\Refused;

Auth::requirePermission('compat.links');
$db = Database::app();
$items = new ItemService($db);
$compat = new C($db);
$post = Web::isPost();
$src = $post ? $_POST : $_GET;
$itemId = request_id($src, $post ? 'item_id' : 'item');
$item = $items->find($itemId);
if ($item === null) {
    if ($post) {
        Flash::error('Nothing was changed: this part no longer exists.');
        Web::redirect('items/index.php');
    }
    View::notFound('Part not found', 'This part does not exist. It may have been deleted.', 'Back to All Items', 'items/index.php', 'items');
}
$return = Web::safeReturn($src['return'] ?? null, 'items/view.php?id=' . $itemId . '#compat');
$action = $post ? (is_string($_POST['action'] ?? null) ? $_POST['action'] : '') : (is_string($_GET['do'] ?? null) ? $_GET['do'] : '');
$modelId = request_id($src, $post ? 'model_id' : 'model');
$label = "{$item['item_code']} \"{$item['name']}\"";
$str = static fn (string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
$values = ['notes' => '', 'brand_id' => '', 'new_brand' => '', 'name' => '', 'other_names' => '', 'new_notes' => ''];
$errors = [];

if ($post) {
    foreach (array_keys($values) as $k) {
        $values[$k] = $str($k);
    }
    $v = new Validator($_POST);
    switch ($action) {
        case 'add':
            $note = $v->optionalText('notes', 'Note', C::NOTE_MAX);
            $raw = $_POST['model_ids'] ?? [];
            $ids = [];
            foreach (is_array($raw) ? $raw : [null] as $x) {
                if (!is_string($x) || !preg_match('/^[1-9]\d{0,9}$/', $x)) {
                    $v->error('model_ids', 'Choose the phone models from the list.');
                    break;
                }
                $ids[] = (int) $x;
            }
            if ($ids === []) {
                $v->error('model_ids', 'Tick at least one phone model to link.');
            }
            $errors = $v->errors();
            if ($errors === []) {
                try {
                    $linked = $compat->addLinks($itemId, $ids, $note);
                    Flash::success("$label is now registered as compatible with "
                        . C::listNames(array_map(static fn ($m) => $m['brand_name'] . ' ' . $m['name'], $linked)) . '.');
                    Web::redirect($return);
                } catch (Refused $r) {
                    $errors[$r->field !== '' ? $r->field : 'model_ids'] = $r->getMessage();
                }
            }
            $fromRegister = $str('from') === 'register' && count($ids) === 1;
            $page = $fromRegister ? 'add-confirm' : 'add';
            $modelId = $fromRegister ? $ids[0] : $modelId;
            break;

        case 'add-new':
            $brandChoice = $str('brand_id');
            $brandId = $brandChoice === 'new' ? null : $v->id('brand_id', 'brand, or "New brand…"');
            $newBrand = $brandChoice === 'new' ? $v->text('new_brand', 'New brand name', 1, C::BRAND_MAX) : null;
            $name = $v->text('name', 'Model name', 1, C::MODEL_MAX);
            $other = $v->optionalText('other_names', 'Other names / model codes', C::OTHER_MAX);
            $note = $v->optionalText('new_notes', 'Note', C::NOTE_MAX);
            $errors = $v->errors();
            if ($errors === []) {
                try {
                    $r = $compat->addModelAndLink($itemId, $brandId, $newBrand, $name, $other, $note);
                    Flash::success("Phone model \"{$r['brand_name']} {$r['name']}\" was added"
                        . ($brandId === null ? " (with the new brand {$r['brand_name']})" : '')
                        . " and $label is now registered as compatible with it.");
                    Web::redirect($return);
                } catch (Refused $r) {
                    $errors[$r->field === 'notes' ? 'new_notes' : ($r->field !== '' ? $r->field : 'name')] = $r->getMessage();
                }
            }
            $page = 'add';
            break;

        case 'edit':
            $note = $v->optionalText('notes', 'Note', C::NOTE_MAX);
            $errors = $v->errors();
            if ($errors === []) {
                try {
                    $m = $compat->updateNote($itemId, $modelId, $note);
                    Flash::success($note === null ? "The note of the link to {$m['brand_name']} {$m['name']} was cleared."
                        : "The note of the link to {$m['brand_name']} {$m['name']} was saved.");
                    Web::redirect($return);
                } catch (Refused $r) {
                    if ($r->field !== 'notes') {
                        Flash::error('Not saved: ' . $r->getMessage());
                        Web::redirect($return);
                    }
                    $errors['notes'] = $r->getMessage();
                }
            }
            $page = 'edit';
            break;

        case 'remove':
            try {
                $m = $compat->removeLink($itemId, $modelId);
                Flash::success("The link between $label and {$m['brand_name']} {$m['name']} was removed. The part and the phone model are kept.");
            } catch (Refused $r) {
                Flash::error('Not removed: ' . $r->getMessage());
            }
            Web::redirect($return);

        default:
            Flash::error('Nothing was changed: unknown action.');
            Web::redirect($return);
    }
    http_response_code(422);
} else {
    $page = match ($action) { 'add' => 'add-confirm', 'edit' => 'edit', 'remove' => 'remove', default => 'add' };
}

$crumbs = [['Dashboard', 'index.php'], ['All Items', 'items/index.php'], [$item['name'], 'items/view.php?id=' . $itemId]];
$blocker = C::linkBlocker($item);

if ($page === 'add') {
    $find = $post ? '' : search_text($_GET, 'find');
    View::page('compatibility/link-add', [
        'title' => 'Add compatible models', 'subtitle' => $item['item_code'] . ' · ' . $item['name'],
        'item' => $item, 'links' => $compat->linksOfItem($itemId), 'blocker' => $blocker,
        'find' => $find, 'found' => $find !== '' && $blocker === null ? $compat->searchModels($find, null, C::PICK_LIMIT, $itemId) : null,
        'brands' => $compat->brands(), 'errors' => $errors, 'values' => $values, 'return' => $return,
        'scripts' => ['js/compatibility.js'], 'crumbs' => $crumbs,
    ], 'items');
    exit;
}

$model = $compat->findModel($modelId);
$link = $model !== null ? $compat->findLink($itemId, (int) $model['id']) : null;
if ($model === null || ($page !== 'add-confirm' && $link === null)) {
    View::notFound('Link not found', 'This part is not linked to that phone model. The link or the model may have been removed already.',
        'Back to the part', 'items/view.php?id=' . $itemId . '#compat', 'items');
}
if (!$post && $page === 'edit') {
    $values['notes'] = (string) $link['notes'];
}
View::page('compatibility/link-confirm', [
    'title' => match ($page) { 'add-confirm' => 'Register compatibility', 'edit' => 'Edit link note', default => 'Remove link' },
    'mode' => $page, 'item' => $item, 'model' => $model, 'link' => $link, 'blocker' => $blocker,
    'errors' => $errors, 'values' => $values, 'return' => $return, 'crumbs' => $crumbs,
], 'items');
