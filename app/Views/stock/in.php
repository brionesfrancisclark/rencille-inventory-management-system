<?php
/**
 * Stock In (docs/PLAN.md M9, D2, Section 10). Works without JavaScript ("Preview" asks the server); stock-forms.js
 * updates "Before and after" while typing. Expects: $item (StockPage::item), $values (field => text as typed, plus the
 * one-time form_token), $errors, $formError (or null), $previewed (true after "Preview").
 * Update 0004: $cap / $pro (View Capital Cost / View Profit Information): without them no capital, average or profit is in
 * the page (rows, hints and data attributes); $perform (Perform Stock In): without it the page only looks.
 */
use App\Core\Money;
use App\Core\OnceToken;
use App\Services\InventoryService;
use App\Services\ItemService;
use App\Services\PriceService;

$qty = (int) $item['quantity'];
$oldC = (string) $item['capital_price'];
$retail = (string) $item['retail_price'];
$typed = trim($values['quantity']);
$n = preg_match('/^\d{1,9}$/', $typed) && (int) $typed >= 1 && $qty + (int) $typed <= ItemService::QTY_MAX ? (int) $typed : null;
$cost = Money::parse($values['unit_cost']);
$newC = $n !== null && $cost !== null ? PriceService::weightedAverage($qty, $oldC, $n, $cost) : null;
$changed = $newC !== null && Money::toCentavos($newC) !== Money::toCentavos($oldC);
$diff = static function (string $old, ?string $new): string {
    if ($new === null) {
        return '';
    }
    $d = Money::toCentavos($new) - Money::toCentavos($old);
    return $d === 0 ? 'unchanged' : ($d > 0 ? '+' : '') . Money::format(Money::fromCentavos($d));
};
$neg = static fn (?string $a): string => $a !== null && str_starts_with($a, '-') ? ' money-negative' : '';
$input = static function (string $field, string $label, array $attrs, string $help) use ($values, $errors): string {
    $a = '';
    foreach ($attrs as $k => $v) {
        $a .= ' ' . $k . ($v === true ? '' : '="' . e($v) . '"');
    }
    return '<label class="form-label" for="' . e($field) . '">' . $label . '</label>'
        . '<input class="form-control' . invalid($errors, $field) . '" id="' . e($field) . '" name="' . e($field) . '" value="' . e($values[$field]) . '"'
        . $a . aria_error($errors, $field) . (isset($errors[$field]) ? '' : ' aria-describedby="' . e($field) . '-help"') . '>'
        . '<div class="form-text" id="' . e($field) . '-help">' . $help . '</div>'
        . field_error($errors, $field);
};
$oldProfit = Money::subtract($retail, $oldC);
$newProfit = $newC === null ? null : Money::subtract($retail, $newC);
?>
<?= App\Core\View::partial('stock-item', ['item' => $item, 'path' => 'stock/in.php']) ?>

<?php if ($formError !== null): ?>
    <div class="alert alert-danger" role="alert"><i class="bi bi-x-octagon" aria-hidden="true"></i> <?= e($formError) ?></div>
<?php endif; ?>
<?php if (!$perform): ?>
    <div class="alert alert-secondary" role="note"><i class="bi bi-eye" aria-hidden="true"></i> You may look at this page, but recording a stock in needs the permission Perform Stock In.</div>
<?php endif; ?>
<?php if ($previewed): ?>
    <div class="alert alert-info" role="status"><i class="bi bi-eye" aria-hidden="true"></i> Preview only — nothing was saved yet. Check the figures, then choose <strong>Record stock in</strong>.</div>
<?php endif; ?>

<form method="post" action="<?= e(url('stock/in.php')) ?>" novalidate data-once id="stock-form" class="stock-form price-form" data-stock-form="in"
      data-qty="<?= e($qty) ?>" data-qty-max="<?= e(ItemService::QTY_MAX) ?>"<?php if ($cap): ?> data-capital="<?= e(Money::toCentavos($oldC)) ?>"<?php endif; ?>
      <?php if ($cap && $pro): ?>data-retail="<?= e(Money::toCentavos($retail)) ?>" <?php endif; ?>data-level="<?= e($item['level']) ?>" data-unit="<?= e($item['unit']) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="item" value="<?= e($item['id']) ?>">
    <input type="hidden" name="<?= e(OnceToken::FIELD) ?>" value="<?= e($values[OnceToken::FIELD]) ?>">
    <div class="row g-3">
        <div class="col-12 col-lg-6">
            <section class="card h-100" aria-labelledby="in-title">
                <div class="card-header"><h2 class="card-title" id="in-title"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> Stock received</h2></div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-12 col-sm-6">
                            <?= $input('quantity', 'Quantity received', ['type' => 'number', 'min' => '1', 'max' => (string) (ItemService::QTY_MAX - $qty), 'step' => '1',
                                'inputmode' => 'numeric', 'autocomplete' => 'off', 'required' => true, 'data-field' => 'quantity'],
                                'In ' . e($item['unit']) . '. Now on hand: ' . e(number_format($qty)) . '.') ?>
                        </div>
                        <div class="col-12 col-sm-6">
                            <?= $input('unit_cost', 'Cost per unit of this batch (₱)', ['type' => 'text', 'inputmode' => 'decimal', 'autocomplete' => 'off', 'required' => true, 'data-field' => 'cost'],
                                $cap ? 'What you paid for one unit. Pre-filled with the capital price (' . e(peso($oldC)) . ').' : 'What you paid for one unit of this delivery.') ?>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label" for="reason">Reason</label>
                            <select class="form-select<?= invalid($errors, 'reason') ?>" id="reason" name="reason"<?= aria_error($errors, 'reason') ?>>
                                <?php foreach (InventoryService::REASONS['stock_in'] as $k => $label): ?>
                                    <option value="<?= e($k) ?>"<?= $values['reason'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?= field_error($errors, 'reason') ?>
                        </div>
                        <div class="col-12 col-sm-6">
                            <?= $input('movement_date', 'Date received', ['type' => 'date', 'min' => '2000-01-01', 'max' => date('Y-m-d'), 'required' => true],
                                'Today unless you are recording an earlier delivery. Never in the future.') ?>
                        </div>
                        <div class="col-12">
                            <?= $input('reference', 'Supplier / reference <span class="optional">(optional)</span>', ['type' => 'text', 'maxlength' => (string) InventoryService::REFERENCE_MAX, 'autocomplete' => 'off'],
                                'E.g. the supplier and receipt no. Shown in the movement history.') ?>
                        </div>
                        <div class="col-12">
                            <?= $input('notes', 'Notes <span class="optional">(required when the reason is Other)</span>', ['type' => 'text', 'maxlength' => (string) InventoryService::NOTE_MAX, 'autocomplete' => 'off'],
                                'Anything worth remembering about this delivery.') ?>
                        </div>
                    </div>
                </div>
            </section>
        </div>

        <div class="col-12 col-lg-6">
            <section class="card h-100" aria-labelledby="preview-title">
                <div class="card-header"><h2 class="card-title" id="preview-title"><i class="bi bi-arrow-left-right" aria-hidden="true"></i> Before and after</h2></div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0 price-compare" aria-labelledby="preview-title">
                        <thead><tr><th scope="col"><span class="visually-hidden">Figure</span></th><th scope="col" class="text-end">Now</th><th scope="col" class="text-end">After</th></tr></thead>
                        <tbody>
                        <tr>
                            <th scope="row">On hand</th>
                            <td class="text-end text-nowrap"><?= e(number_format($qty)) ?> <?= e($item['unit']) ?></td>
                            <td class="text-end text-nowrap"><output data-out="qty-after" aria-live="polite"><?= e($n === null ? '—' : number_format($qty + $n) . ' ' . $item['unit']) ?></output>
                                <span class="cell-note" data-out="qty-diff"><?= e($n === null ? '' : '+' . number_format($n)) ?></span></td>
                        </tr>
                        <?php if ($cap): ?>
                        <tr>
                            <th scope="row">Capital price <span class="cell-note">weighted average</span></th>
                            <td class="text-end text-nowrap"><?= e(peso($oldC)) ?></td>
                            <td class="text-end text-nowrap"><output data-out="capital-after" aria-live="polite"><?= e($newC === null ? '—' : peso($newC)) ?></output>
                                <span class="cell-note" data-out="capital-diff"><?= e($diff($oldC, $newC)) ?></span></td>
                        </tr>
                        <?php endif; ?>
                        <?php if ($cap && $pro): ?>
                        <tr class="profit-row">
                            <th scope="row">Profit per unit <span class="cell-note">at retail <?= e(peso($retail)) ?></span></th>
                            <td class="text-end text-nowrap<?= $neg($oldProfit) ?>"><?= e(peso($oldProfit)) ?></td>
                            <td class="text-end text-nowrap<?= $neg($newProfit) ?>" data-out-cell="profit-after"><output data-out="profit-after"><?= e($newProfit === null ? '—' : peso($newProfit)) ?></output></td>
                        </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <div class="card-body pt-2">
                    <?php if ($cap): ?>
                    <p class="price-hint mb-1" data-out="formula"<?= $n === null || $cost === null ? ' hidden' : '' ?>>
                        <i class="bi bi-calculator" aria-hidden="true"></i>
                        <span data-out="formula-text"><?php if ($n !== null && $cost !== null): ?><?= $qty === 0
                            ? e('Nothing on hand, so the capital price becomes this batch\'s cost.')
                            : e('(' . number_format($qty) . ' × ' . peso($oldC) . ' + ' . number_format($n) . ' × ' . peso($cost) . ') ÷ ' . number_format($qty + $n) . ' = ' . peso((string) $newC)) ?><?php endif; ?></span>
                    </p>
                    <p class="price-hint mb-1" data-out="same-cost"<?= $newC !== null && !$changed ? '' : ' hidden' ?>>
                        <i class="bi bi-info-circle" aria-hidden="true"></i> The capital price stays the same, so no price change is recorded.
                    </p>
                    <p class="price-hint mb-1" data-out="price-row"<?= $changed ? '' : ' hidden' ?>>
                        <i class="bi bi-journal-text" aria-hidden="true"></i> The new capital price is recorded in the price history (source: Stock in). The retail price does not change.
                    </p>
                    <p class="price-warning mb-1" data-out="loss"<?= $newProfit !== null && Money::isNegative($newProfit) ? '' : ' hidden' ?>>
                        <i class="bi bi-exclamation-triangle" aria-hidden="true"></i> The new capital price is above the retail price: change the retail price after saving.
                    </p>
                    <?php endif; ?>
                    <p class="price-hint mb-0" data-out="invalid"<?= $n === null || $cost === null ? '' : ' hidden' ?>>
                        <i class="bi bi-info-circle" aria-hidden="true"></i> Type the quantity (a whole number, at most <?= e(number_format(ItemService::QTY_MAX - $qty)) ?>) and the cost per unit, like 1500 or 1,500.50<?= $cap ? ', to see the result' : '' ?>.
                    </p>
                </div>
            </section>
        </div>
    </div>

    <div class="d-flex flex-wrap gap-2 mt-3">
        <?php if ($perform): ?>
        <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> Record stock in</button>
        <button class="btn btn-outline-primary preview-button" type="submit" name="preview" value="1"><i class="bi bi-eye" aria-hidden="true"></i> Preview</button>
        <?php endif; ?>
        <a class="btn btn-outline-secondary" href="<?= e(url(can('items.view') ? 'items/view.php?id=' . $item['id'] : 'stock/in.php')) ?>">Cancel</a>
    </div>
</form>
