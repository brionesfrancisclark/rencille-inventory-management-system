<?php
declare(strict_types=1);

// Stock Out (docs/PLAN.md M9, D3 and the "Stock Out" workflow): choose an item, then the quantity (at most the stock on
// hand), reason, the price charged per unit for Sold / Used in repair (pre-filled with the retail price), reference such
// as a job order no., date and notes. "Review stock out" shows what will be saved (the confirmation step of Section 10,
// a page instead of a pop-up, so it works without JavaScript); "Confirm stock out" saves it through
// InventoryService::stockOut, which checks the quantity again with the item row locked. One-time token: saved once.
// Update 0004: opening the page needs View Stock Out; review and saving (any POST) also Perform Stock Out, and the reasons
// Sold, Lost and Used in Repair their own permission (StockPage::outReasons), checked here on the server. Without View
// Capital Cost no capital price, cost or profit is shown or sent to the page; the price charged starts empty without View
// Retail Price.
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

$user = Auth::requirePermission('stock_out.view');
if (Web::isPost()) {
    Auth::requirePermission('stock_out.view', 'stock_out.perform');
}
$cap = Auth::can('capital.view');
$pro = Auth::can('profit.view');
$reasons = StockPage::outReasons(InventoryService::REASONS['stock_out']);
$db = Database::app();
$id = request_id(Web::isPost() ? $_POST : $_GET, 'item');
if ($id === 0) {
    StockPage::picker($db, 'out');
}
$item = StockPage::item($db, 'out', $id);
$values = [
    'quantity' => '', 'reason' => '', 'unit_price' => Auth::can('retail_price.view') ? (string) $item['retail_price'] : '', 'reference' => '',
    'movement_date' => date('Y-m-d'), 'notes' => '', OnceToken::FIELD => OnceToken::create(),
];
$errors = [];
$formError = null;
$review = null;

if (Web::isPost()) {
    foreach (array_keys($values) as $k) {
        $values[$k] = is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    }
    // "Change" on the confirmation page has its own name: app.js disables the first button of a sent form, and a disabled
    // button sends no value, so the step is a hidden field.
    $step = isset($_POST['edit']) ? 'edit' : (is_string($_POST['step'] ?? null) ? $_POST['step'] : 'review');
    $token = OnceToken::read($_POST);
    StockPage::leaveIfSent($db, $token);   // this form was already recorded: say so first (checklist F6)
    $v = new Validator($_POST);
    $d = InventoryService::readStockOut($v);
    if (!$v->has('reason') && !isset($reasons[$d['reason']])) {   // a reason this account may not record, whatever was sent
        $v->error('reason', 'You do not have permission to record stock out as "' . InventoryService::reasonLabel($d['reason']) . '". Ask the administrator.');
    }
    $errors = $v->errors();
    if ($token === null) {
        $values[OnceToken::FIELD] = OnceToken::create();
        $formError = 'This form was incomplete, so nothing was saved. Check the figures and send it once more.';
    } elseif ($step === 'edit') {
        $errors = [];   // back from the review to change something: the form as it was typed
    } elseif ($errors !== []) {
        $formError = 'The stock out was not saved. Please correct the fields marked in red.';
    } elseif ($d['quantity'] > (int) $item['quantity']) {
        $formError = (int) $item['quantity'] === 0
            ? 'This item is out of stock (0 ' . $item['unit'] . ' on hand): there is nothing to stock out.'
            : 'Only ' . number_format((int) $item['quantity']) . " {$item['unit']} on hand: you cannot stock out " . number_format($d['quantity']) . '.';
        $errors['quantity'] = $formError;
    } elseif ($step !== 'confirm') {
        $review = $d;   // the confirmation page; nothing is saved yet
    } else {
        try {
            $res = (new InventoryService($db))->stockOut($id, $d, $token, (int) $user['id']);
            if ($res['duplicate']) {
                Flash::info(StockPage::alreadySaved($res['movement']));
                Web::redirect(StockPage::itemOr((int) $res['movement']['item_id'], 'stock/out.php'));
            }
            $text = "Stock out saved: {$item['item_code']} \"{$item['name']}\" " . Money::MINUS . number_format($d['quantity']) . " {$item['unit']}, "
                . mb_strtolower(InventoryService::reasonLabel($d['reason']))
                . ($res['unit_price'] !== null ? ' at ' . Money::format($res['unit_price']) . ' each' : '')
                . ' (' . number_format($res['before']) . ' → ' . number_format($res['after']) . ' on hand).'
                . ($res['profit'] !== null && $pro ? ' Recorded parts profit ' . Money::format($res['profit']) . ' (parts only, repair labor not included).' : '');
            $alert = StockPage::alertAfter($res['after'], $item['level']);
            $loss = $res['profit'] !== null && str_starts_with($res['profit'], '-') && ($cap || $pro);
            if ($alert === null && !$loss) {
                Flash::success($text);
            } else {
                Flash::warning($text . ($loss ? ' The price charged was below the capital price.' : '') . ($alert === null ? '' : ' ' . $alert));
            }
            Web::redirect(StockPage::itemOr($id, 'stock/out.php'));
        } catch (Refused $r) {
            $item = StockPage::item($db, 'out', $id);   // the figures as they are now; gone or archived: leaves the page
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

View::page($review === null ? 'stock/out' : 'stock/confirm', [
    'title' => $review === null ? 'Stock Out' : 'Confirm stock out', 'subtitle' => $item['item_code'] . ' · ' . $item['name'],
    'mode' => 'out', 'item' => $item, 'values' => $values, 'errors' => $errors, 'formError' => $formError, 'review' => $review,
    'reasons' => $reasons, 'cap' => $cap, 'pro' => $pro, 'perform' => Auth::can('stock_out.perform'),
    'scripts' => ['js/stock-forms.js'],
    'crumbs' => $review === null ? [['Dashboard', 'index.php']] : [['Dashboard', 'index.php'], ['Stock Out', 'stock/out.php?item=' . $id]],
], 'stock-out');
