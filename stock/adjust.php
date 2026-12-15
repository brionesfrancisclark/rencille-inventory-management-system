<?php
declare(strict_types=1);

// Adjust Stock (docs/PLAN.md M10 and the "Adjust" workflow): choose an item, enter the quantity actually counted, a
// reason and notes (required); the system computes the difference. "Review adjustment" shows it (the confirmation step of
// Section 10, as a page); "Confirm adjustment" saves it through InventoryService::adjust, which refuses when the stock
// changed after the form was opened (the hidden seen_quantity) and when nothing changes. One-time token: saved once.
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

$user = Auth::requirePermission('stock.adjust');
$db = Database::app();
$id = request_id(Web::isPost() ? $_POST : $_GET, 'item');
if ($id === 0) {
    StockPage::picker($db, 'adjust');
}
$item = StockPage::item($db, 'adjust', $id);
$values = [
    'counted' => '', 'reason' => 'physical_count', 'notes' => '', 'seen_quantity' => (string) $item['quantity'],
    OnceToken::FIELD => OnceToken::create(),
];
$errors = [];
$formError = null;
$review = null;

if (Web::isPost()) {
    foreach (array_keys($values) as $k) {
        $values[$k] = is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    }
    // "Change" on the confirmation page has its own name (see stock/out.php).
    $step = isset($_POST['edit']) ? 'edit' : (is_string($_POST['step'] ?? null) ? $_POST['step'] : 'review');
    $token = OnceToken::read($_POST);
    StockPage::leaveIfSent($db, $token);   // this form was already recorded: say so first (checklist F6)
    $v = new Validator($_POST);
    $d = InventoryService::readAdjust($v);
    $errors = $v->errors();
    $now = (int) $item['quantity'];
    if ($token === null || isset($errors['seen_quantity'])) {
        // The hidden fields were missing or altered: the form cannot tell what the owner saw.
        unset($errors['seen_quantity']);
        $values[OnceToken::FIELD] = $token ?? OnceToken::create();
        $values['seen_quantity'] = (string) $now;
        $formError = 'This form was incomplete, so nothing was saved. The current stock is shown again: check your count and send it once more.';
    } elseif ($step === 'edit') {
        $errors = [];   // back from the review to change something: the form as it was typed
    } elseif ($d['seen_quantity'] !== $now) {
        $values['seen_quantity'] = (string) $now;   // show the stock as it is now; the count typed is kept
        $formError = 'The stock of this item changed after this form was opened: it is now ' . number_format($now) . " {$item['unit']}, not "
            . number_format($d['seen_quantity']) . '. Nothing was saved. Check your count against the new figure and save again.';
    } elseif ($errors !== []) {
        $formError = 'The adjustment was not saved. Please correct the fields marked in red.';
    } elseif ($d['counted'] === $now) {
        $formError = 'No change: the counted quantity is the same as the stock on hand (' . number_format($now) . " {$item['unit']}). There is nothing to adjust.";
        $errors['counted'] = $formError;
    } elseif ($step !== 'confirm') {
        $review = $d;   // the confirmation page; nothing is saved yet
    } else {
        try {
            $res = (new InventoryService($db))->adjust($id, $d, $token, (int) $user['id']);
            if ($res['duplicate']) {
                Flash::info(StockPage::alreadySaved($res['movement']));
                Web::redirect(StockPage::itemOr((int) $res['movement']['item_id'], 'stock/adjust.php'));
            }
            $text = "Adjustment saved: {$item['item_code']} \"{$item['name']}\" " . ($res['change'] > 0 ? '+' : Money::MINUS) . number_format(abs($res['change']))
                . " {$item['unit']}, " . mb_strtolower(InventoryService::reasonLabel($d['reason'])) . ' (' . number_format($res['before']) . ' → '
                . number_format($res['after']) . ' on hand).';
            $alert = StockPage::alertAfter($res['after'], $item['level']);
            $alert === null ? Flash::success($text) : Flash::warning($text . ' ' . $alert);
            Web::redirect(StockPage::itemOr($id, 'stock/adjust.php'));
        } catch (Refused $r) {
            $item = StockPage::item($db, 'adjust', $id);   // the figures as they are now; gone or archived: leaves the page
            $formError = $r->getMessage();
            if (!empty($r->data['stale'])) {
                $values['seen_quantity'] = (string) $item['quantity'];
            } elseif ($r->field !== '') {
                $errors[$r->field] = $r->getMessage();
            }
        }
    }
    if ($review === null && $step !== 'edit') {
        http_response_code(422);
    }
}

View::page($review === null ? 'stock/adjust' : 'stock/confirm', [
    'title' => $review === null ? 'Adjust Stock' : 'Confirm adjustment', 'subtitle' => $item['item_code'] . ' · ' . $item['name'],
    'mode' => 'adjust', 'item' => $item, 'values' => $values, 'errors' => $errors, 'formError' => $formError, 'review' => $review,
    'scripts' => ['js/stock-forms.js'],
    'crumbs' => $review === null ? [['Dashboard', 'index.php']] : [['Dashboard', 'index.php'], ['Adjust Stock', 'stock/adjust.php?item=' . $id]],
], 'adjust');
