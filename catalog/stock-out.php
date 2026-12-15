<?php
declare(strict_types=1);

// Stock Out from the retail page. The one page under catalog/ that needs a login: the administrator, or staff with View
// Retail Page, Perform Retail Stock Out and Perform Stock Out (update 0004), checked here on the server; each reason also
// needs its own permission (Record Sold Items, Record Lost Items, Record Used in Repair). The retail pages show its button
// only to such an account in staff mode. Quantity (at most the stock on hand), reason (Sold, Lost / Missing, Used in Repair), the price
// charged per unit for Sold and Used in Repair (pre-filled with the retail price), date and remarks; "Review stock out"
// shows what will be saved, "Confirm stock out" saves it.
//
// It is saved by InventoryService::stockOut, exactly like Stock Out in the main inventory: one transaction locks the item,
// checks the quantity again, writes the stock movement and lowers inventory_items.quantity, the only stock quantity there
// is. So the main inventory, Movement History, the reports and the low-stock alerts show the new quantity at once. A
// one-time form token saves a form only once (double click, refresh, Back). No capital price or profit is shown here.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Money;
use App\Core\OnceToken;
use App\Core\StockPage;
use App\Core\Validator;
use App\Core\View;
use App\Core\Web;
use App\Services\CatalogService;
use App\Services\InventoryService;
use App\Services\Refused;
use App\Services\RetailStockService;

$user = Auth::requirePermission('retail.view', 'retail.stock_out', 'stock_out.perform');
$reasons = StockPage::outReasons(RetailStockService::REASONS);
if ($reasons === []) {
    Auth::deny(['stock_out.sold', 'stock_out.lost', 'stock_out.repair'], true);
}
$db = Database::app();
$retail = new RetailStockService($db);
$catalog = new CatalogService($db);
$in = Web::isPost() ? $_POST : $_GET;
$id = request_id($in, 'item');
$back = RetailStockService::returnTo($in['return'] ?? null);
$backTo = static fn (int $itemId): string => $back . ($itemId > 0 && !str_contains($back, '#') ? '#item-' . $itemId : '');

if (!$catalog->enabled()) {   // the retail page is turned off: the main inventory's Stock Out does the same
    Flash::info('The retail page is turned off (Settings → Retail page). Use Stock Out here instead.');
    Web::redirect('stock/out.php' . ($id > 0 ? '?item=' . $id : ''));
}
$token = Web::isPost() ? OnceToken::read($_POST) : null;
if ($token !== null && ($m = (new InventoryService($db))->byToken($token)) !== null) {   // sent twice: say so first
    Flash::info(StockPage::alreadySaved($m));
    Web::redirect($backTo((int) $m['item_id']));
}
$item = $id > 0 ? $retail->item($id) : null;
if ($item === null || (int) $item['is_archived'] === 1) {
    Flash::error($item === null ? 'This item does not exist. It may have been deleted. Nothing was saved.'
        : 'This item is archived, so it is not on the retail page. Nothing was saved.');
    Web::redirect($back);
}
RetailStockService::setCustomerView(false);   // the owner is working with stock: staff mode on the way back
$values = [
    'quantity' => '', 'reason' => '', 'unit_price' => (string) $item['retail_price'], 'reference' => '',
    'movement_date' => date('Y-m-d'), 'notes' => '', OnceToken::FIELD => OnceToken::create(),
];
$errors = [];
$formError = null;
$review = null;

if (Web::isPost()) {
    foreach (array_keys($values) as $k) {
        $values[$k] = is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    }
    // "Change" has its own name: app.js disables the first button of a sent form, and a disabled button sends no value
    $step = isset($_POST['edit']) ? 'edit' : (is_string($_POST['step'] ?? null) ? $_POST['step'] : 'review');
    $v = new Validator($_POST);
    $d = RetailStockService::readForm($v);
    if (!$v->has('reason') && !isset($reasons[$d['reason']])) {   // a reason this account may not record: refused on the server
        $v->error('reason', 'You do not have permission to record stock out as "' . RetailStockService::REASONS[$d['reason']] . '". Ask the administrator.');
    }
    $errors = $v->errors();
    if ($token === null) {
        $values[OnceToken::FIELD] = OnceToken::create();
        $formError = 'This form was incomplete, so nothing was saved. Check the figures and send it once more.';
    } elseif ($step === 'edit') {
        $errors = [];   // back from the review to change something: the form as it was typed
    } elseif ($errors !== []) {
        $formError = 'The stock out was not saved. Please correct the fields marked in red.';
    } elseif ($d['quantity'] > $item['quantity']) {
        $formError = $item['quantity'] === 0
            ? 'This item is out of stock (0 ' . $item['unit'] . ' on hand): there is nothing to stock out.'
            : 'Only ' . number_format($item['quantity']) . " {$item['unit']} on hand: you cannot stock out " . number_format($d['quantity']) . '.';
        $errors['quantity'] = $formError;
    } elseif ($step !== 'confirm') {
        $review = $d;   // the confirmation page; nothing is saved yet
    } else {
        try {
            $res = (new InventoryService($db))->stockOut($id, $d, $token, (int) $user['id']);
            if ($res['duplicate']) {
                Flash::info(StockPage::alreadySaved($res['movement']));
                Web::redirect($backTo($id));
            }
            // No capital price or profit in this message: the retail page shows neither.
            $text = "Stock out saved: {$item['item_code']} \"{$item['name']}\" " . Money::MINUS . number_format($d['quantity']) . " {$item['unit']}, "
                . RetailStockService::REASONS[$d['reason']]
                . ($res['unit_price'] !== null ? ' at ' . Money::format($res['unit_price']) . ' each' : '')
                . '. On hand: ' . number_format($res['before']) . ' → ' . number_format($res['after']) . " {$item['unit']}"
                . ' (the same quantity in the main inventory; added to Movement History).';
            $alert = StockPage::alertAfter($res['after'], $item['level']);
            if ($alert === null) {
                Flash::success($text);
            } else {
                Flash::warning($text . ' ' . $alert);
            }
            Web::redirect($backTo($id));
        } catch (Refused $r) {
            $item = $retail->item($id) ?? $item;   // the figures as they are now
            if ((int) $item['is_archived'] === 1) {
                Flash::error('Not saved: ' . $r->getMessage());
                Web::redirect($back);
            }
            $formError = $r->getMessage();
            if ($r->field !== '') {
                $errors[$r->field] = $r->getMessage();
            }
        }
    }
    if ($review === null && $step !== 'edit') {
        http_response_code(422);
    }
}

View::render($review === null ? 'catalog/stock-out' : 'catalog/stock-out-confirm', [
    'title' => ($review === null ? 'Stock Out: ' : 'Confirm stock out: ') . $item['name'],
    'shop' => $catalog->shop(), 'theme' => Web::theme($user), 'staff' => true, 'flash' => Flash::take(),
    'scripts' => $review === null ? ['js/retail-stock-out.js'] : [],
    'item' => $item, 'values' => $values, 'errors' => $errors, 'formError' => $formError, 'review' => $review, 'back' => $back,
    'reasons' => $reasons, 'shows' => RetailStockService::staffShows(),
], 'catalog-layout');
