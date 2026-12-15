<?php
declare(strict_types=1);

// Stock In (docs/PLAN.md M9, D2 and the "Stock In" workflow): choose an item, then the quantity received, the cost per
// unit of this batch (pre-filled with the current capital), reason, supplier / reference, date and notes. The page shows
// the new quantity and the new average capital before saving (live with JavaScript; without it, "Preview" asks the
// server). Saving goes through InventoryService::stockIn: the movement, the quantity and any capital change (written by
// PriceService with its price-history row) in one transaction. The form's one-time token makes a double submit save once.
// Update 0004: opening the page needs View Stock In; recording (any POST) also Perform Stock In. Without View Capital Cost the
// cost field starts empty and no capital price, average or profit is shown or sent to the page.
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
use App\Services\InventoryService;
use App\Services\Refused;

$user = Auth::requirePermission('stock_in.view');
if (Web::isPost()) {
    Auth::requirePermission('stock_in.view', 'stock_in.perform');
}
$cap = Auth::can('capital.view');
$db = Database::app();
$id = request_id(Web::isPost() ? $_POST : $_GET, 'item');
if ($id === 0) {
    StockPage::picker($db, 'in');
}
$item = StockPage::item($db, 'in', $id);
$values = [
    'quantity' => '', 'unit_cost' => $cap ? (string) $item['capital_price'] : '', 'reason' => 'purchase', 'reference' => '',
    'movement_date' => date('Y-m-d'), 'notes' => '', OnceToken::FIELD => OnceToken::create(),
];
$errors = [];
$formError = null;
$previewed = false;

if (Web::isPost()) {
    foreach (array_keys($values) as $k) {
        $values[$k] = is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    }
    $token = OnceToken::read($_POST);
    StockPage::leaveIfSent($db, $token);   // this form was already recorded: say so first (checklist F6)
    $v = new Validator($_POST);
    $d = InventoryService::readStockIn($v);
    $errors = $v->errors();
    if ($token === null) {
        $values[OnceToken::FIELD] = OnceToken::create();
        $formError = 'This form was incomplete, so nothing was saved. Check the figures and save once more.';
    } elseif ($errors !== []) {
        $formError = 'The stock in was not saved. Please correct the fields marked in red.';
    } elseif (isset($_POST['preview'])) {
        $previewed = true;   // show the figures; nothing is saved
    } else {
        try {
            $res = (new InventoryService($db))->stockIn($id, $d, $token, (int) $user['id']);
            if ($res['duplicate']) {
                Flash::info(StockPage::alreadySaved($res['movement']));
                Web::redirect(StockPage::itemOr((int) $res['movement']['item_id'], 'stock/in.php'));
            }
            $text = "Stock in saved: {$item['item_code']} \"{$item['name']}\" +" . number_format($d['quantity']) . " {$item['unit']} at "
                . Money::format($d['unit_cost']) . ' each (' . number_format($res['before']) . ' → ' . number_format($res['after']) . ' on hand).';
            if ($cap) {
                $text .= $res['price_history_id'] !== null
                    ? ' Capital price ' . Money::format($res['old_capital']) . ' → ' . Money::format($res['new_capital'])
                        . ' (weighted average); recorded in the price history.'
                    : ' Capital price unchanged (' . Money::format($res['old_capital']) . ').';
            }
            $alert = StockPage::alertAfter($res['after'], $item['level'], true);
            $alert === null ? Flash::success($text) : Flash::warning($text . ' ' . $alert);
            Web::redirect(StockPage::itemOr($id, 'stock/in.php'));
        } catch (Refused $r) {
            $item = StockPage::item($db, 'in', $id);   // the figures as they are now; gone or archived: leaves the page
            $formError = $r->getMessage();
            if ($r->field !== '') {
                $errors[$r->field] = $r->getMessage();
            }
        }
    }
    if (!$previewed) {
        http_response_code(422);
    }
}

View::page('stock/in', [
    'title' => 'Stock In', 'subtitle' => $item['item_code'] . ' · ' . $item['name'],
    'item' => $item, 'values' => $values, 'errors' => $errors, 'formError' => $formError, 'previewed' => $previewed,
    'cap' => $cap, 'pro' => Auth::can('profit.view'), 'perform' => Auth::can('stock_in.perform'),
    'scripts' => ['js/stock-forms.js'],
    'crumbs' => [['Dashboard', 'index.php']],
], 'stock-in');
