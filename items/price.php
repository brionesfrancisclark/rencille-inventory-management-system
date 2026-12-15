<?php
declare(strict_types=1);

// Change price (docs/PLAN.md M7 and the "Change price" workflow): new capital and retail price and a note; the page
// shows old → new and the new profit before saving (live with JavaScript; without it, "Preview" asks the server).
// Saving goes through PriceService::change, which records the change in the price history in the same transaction.
// Update 0004: staff with Change Retail Price change the RETAIL price only. Whatever a request sends, the capital price of a
// staff change is the item's current one (only the administrator changes capital prices), and the capital price, profit
// and loss are shown to staff only with View Capital Cost / View Profit Information.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Money;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\ItemService;
use App\Services\PriceService;
use App\Services\Refused;

$user = Auth::requirePermission('prices.change_retail');
$retailOnly = !Auth::isAdmin();
$cap = Auth::can('capital.view');
$pro = Auth::can('profit.view');
$db = Database::app();
$items = new ItemService($db);
$id = request_id(Web::isPost() ? $_POST + $_GET : $_GET, 'id');
$item = $items->find($id);
if ($item === null) {
    View::notFound('Item not found', 'This item does not exist. It may have been deleted.', 'Back to All Items', 'items/index.php', 'items');
}
if ((int) $item['is_archived'] === 1) {
    Flash::warning('Archived items cannot have their prices changed. Restore it first.');
    Web::redirect('items/view.php?id=' . $id);
}
$current = static fn (array $it): array => ['seen_capital' => (string) $it['capital_price'], 'seen_retail' => (string) $it['retail_price']];
$values = ['capital_price' => (string) $item['capital_price'], 'retail_price' => (string) $item['retail_price'], 'note' => ''] + $current($item);
$errors = [];
$formError = null;
$previewed = false;

if (Web::isPost()) {
    $input = $_POST;
    if ($retailOnly) {   // never a capital price from a staff request
        $input['capital_price'] = $input['seen_capital'] = (string) $item['capital_price'];
    }
    foreach (array_keys($values) as $k) {
        $values[$k] = is_string($input[$k] ?? null) ? $input[$k] : '';
    }
    $v = new Validator($input);
    $d = PriceService::readForm($v);
    $errors = $v->errors();
    if (isset($errors['seen_capital']) || isset($errors['seen_retail'])) {
        // The hidden fields were missing or altered: the form cannot tell what the owner saw.
        unset($errors['seen_capital'], $errors['seen_retail']);
        $values = $current($item) + $values;
        $formError = 'This form was incomplete, so nothing was saved. The current prices are shown again: check them and save once more.';
    } elseif ($errors !== []) {
        $formError = 'The new prices were not saved. Please correct the fields marked in red.';
    } elseif (isset($_POST['preview'])) {
        $previewed = true;   // show the figures below; nothing is saved
    } else {
        try {
            $res = (new PriceService($db))->change($id, $d, (int) $user['id']);
            $part = static fn (string $label, string $old, string $new): string => $old === $new
                ? "$label " . Money::format($new) . ' (unchanged)'
                : "$label " . Money::format($old) . ' → ' . Money::format($new);
            $text = "New prices of {$item['item_code']} \"{$item['name']}\" saved: "
                . ($cap ? $part('capital', $res['old_capital'], $res['new_capital']) . ', ' : '') . $part('retail', $res['old_retail'], $res['new_retail'])
                . ($pro ? '; profit per unit ' . Money::format($res['new_profit']) : '') . '. Recorded in the price history.';
            if ($res['loss'] && ($cap || $pro)) {
                Flash::warning($text . ' Retail is below capital: each unit sells at a loss of '
                    . Money::format(Money::subtract($res['new_capital'], $res['new_retail'])) . '.');
            } else {
                Flash::success($text);
            }
            Web::redirect(Auth::can('items.view') ? 'items/view.php?id=' . $id . '#pane-prices' : 'index.php');
        } catch (Refused $r) {
            $fresh = $items->find($id);
            if ($fresh === null || (int) $fresh['is_archived'] === 1) {
                Flash::error('Prices not changed: ' . $r->getMessage());
                Web::redirect($fresh === null ? 'items/index.php' : 'items/view.php?id=' . $id);
            }
            $formError = $r->getMessage();
            if (!empty($r->data['stale'])) {
                $item = $fresh;   // show the prices as they are now; the typed new prices are kept
                $values = $current($item) + $values;
            }
        }
    }
    if (!$previewed) {
        http_response_code(422);
    }
}

View::page('items/price', [
    'title' => 'Change price', 'subtitle' => $item['item_code'] . ' · ' . $item['name'],
    'item' => $item, 'values' => $values, 'errors' => $errors, 'formError' => $formError, 'previewed' => $previewed,
    'retailOnly' => $retailOnly, 'cap' => $cap, 'pro' => $pro,
    'scripts' => ['js/price-form.js'],
    'crumbs' => [['Dashboard', 'index.php'], ['All Items', 'items/index.php'], [$item['name'], 'items/view.php?id=' . $id]],
], 'items');
