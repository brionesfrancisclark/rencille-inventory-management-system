<?php
/**
 * Stock Out (docs/PLAN.md M9, D3, Section 10). Works without JavaScript: "Review stock out" shows the figures on the
 * confirmation page; stock-forms.js also shows them while typing and hides the price field for reasons without a price.
 * Expects: $item (StockPage::item), $values (field => text as typed, plus the one-time form_token), $errors,
 * $formError (or null).
 * Update 0004: $reasons (the reasons this account may record), $cap / $pro (View Capital Cost / View Profit Information:
 * without them no capital, cost or profit is in the page), $perform (Perform Stock Out: without it the page only looks).
 */
use App\Core\Money;
use App\Core\OnceToken;
use App\Services\InventoryService;

$qty = (int) $item['quantity'];
$cost = (string) $item['capital_price'];
$typed = trim($values['quantity']);
$n = preg_match('/^\d{1,9}$/', $typed) && (int) $typed >= 1 ? (int) $typed : null;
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
$after = $n !== null && $n <= $qty ? $qty - $n : null;
?>
<?= App\Core\View::partial('stock-item', ['item' => $item, 'path' => 'stock/out.php']) ?>

<?php if ($formError !== null): ?>
    <div class="alert alert-danger" role="alert"><i class="bi bi-x-octagon" aria-hidden="true"></i> <?= e($formError) ?></div>
<?php endif; ?>
<?php if ($qty === 0): ?>
    <div class="alert alert-warning" role="status"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
        This item is out of stock: there is nothing to stock out.<?php if (can('stock_in.view')): ?> <a href="<?= e(url('stock/in.php?item=' . $item['id'])) ?>">Record a stock in</a> first, or choose another item.<?php else: ?> Choose another item.<?php endif; ?></div>
<?php endif; ?>
<?php if (!$perform): ?>
    <div class="alert alert-secondary" role="note"><i class="bi bi-eye" aria-hidden="true"></i> You may look at this page, but recording a stock out needs the permission Perform Stock Out.</div>
<?php endif; ?>

<form method="post" action="<?= e(url('stock/out.php')) ?>" novalidate data-once id="stock-form" class="stock-form" data-stock-form="out"
      data-qty="<?= e($qty) ?>"<?php if ($cap): ?> data-capital="<?= e(Money::toCentavos($cost)) ?>"<?php endif; ?><?php if (can('retail_price.view')): ?> data-retail="<?= e(Money::toCentavos((string) $item['retail_price'])) ?>"<?php endif; ?>
      data-level="<?= e($item['level']) ?>" data-unit="<?= e($item['unit']) ?>" data-priced="<?= e(implode(' ', InventoryService::PRICED)) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="item" value="<?= e($item['id']) ?>">
    <input type="hidden" name="<?= e(OnceToken::FIELD) ?>" value="<?= e($values[OnceToken::FIELD]) ?>">
    <input type="hidden" name="step" value="review">
    <div class="row g-3">
        <div class="col-12 col-lg-6">
            <section class="card h-100" aria-labelledby="out-title">
                <div class="card-header"><h2 class="card-title" id="out-title"><i class="bi bi-box-arrow-up" aria-hidden="true"></i> Stock leaving</h2></div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-12 col-sm-6">
                            <?= $input('quantity', 'Quantity', ['type' => 'number', 'min' => '1', 'max' => (string) max(1, $qty), 'step' => '1',
                                'inputmode' => 'numeric', 'autocomplete' => 'off', 'required' => true, 'data-field' => 'quantity'],
                                'In ' . e($item['unit']) . '. At most ' . e(number_format($qty)) . ' (on hand).') ?>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label" for="reason">Reason</label>
                            <select class="form-select<?= invalid($errors, 'reason') ?>" id="reason" name="reason" required data-field="reason"<?= aria_error($errors, 'reason') ?>>
                                <option value=""<?= $values['reason'] === '' ? ' selected' : '' ?>>Choose…</option>
                                <?php foreach ($reasons as $k => $label): ?>
                                    <option value="<?= e($k) ?>"<?= $values['reason'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?= field_error($errors, 'reason') ?>
                        </div>
                        <div class="col-12 col-sm-6" data-price-field>
                            <?= $input('unit_price', 'Price charged per unit (₱)', ['type' => 'text', 'inputmode' => 'decimal', 'autocomplete' => 'off', 'data-field' => 'price'],
                                'Only for Sold and Used in repair: the price you really charged for the part.' . (can('retail_price.view') ? ' Pre-filled with the retail price (' . e(peso($item['retail_price'])) . ').' : '')) ?>
                        </div>
                        <div class="col-12 col-sm-6">
                            <?= $input('movement_date', 'Date', ['type' => 'date', 'min' => '2000-01-01', 'max' => date('Y-m-d'), 'required' => true],
                                'The day the stock left. Never in the future.') ?>
                        </div>
                        <div class="col-12">
                            <?= $input('reference', 'Reference <span class="optional">(optional)</span>', ['type' => 'text', 'maxlength' => (string) InventoryService::REFERENCE_MAX, 'autocomplete' => 'off'],
                                'E.g. the job order no. (JO-0045) or the receipt no.') ?>
                        </div>
                        <div class="col-12">
                            <?= $input('notes', 'Notes <span class="optional">(required when the reason is Other)</span>', ['type' => 'text', 'maxlength' => (string) InventoryService::NOTE_MAX, 'autocomplete' => 'off'],
                                'E.g. the customer, or what was defective.') ?>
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
                            <td class="text-end text-nowrap"><output data-out="qty-after" aria-live="polite"><?= e($after === null ? '—' : number_format($after) . ' ' . $item['unit']) ?></output>
                                <span class="cell-note" data-out="qty-diff"><?= e($after === null ? '' : Money::MINUS . number_format((int) $n)) ?></span></td>
                        </tr>
                        </tbody>
                    </table>
                </div>
                <div class="card-body pt-2">
                    <?php if ($cap): ?>
                    <dl class="sale-figures mb-2" data-out="sale" hidden>
                        <div><dt>Sales value</dt><dd data-out="sales">—</dd></div>
                        <div><dt>Cost <span class="cell-note d-inline">at capital <?= e(peso($cost)) ?></span></dt><dd data-out="cost">—</dd></div>
                        <?php if ($pro): ?><div class="profit-row"><dt>Recorded parts profit</dt><dd data-out="profit">—</dd></div><?php endif; ?>
                    </dl>
                    <?php endif; ?>
                    <p class="price-hint mb-1" data-out="no-price" hidden><i class="bi bi-info-circle" aria-hidden="true"></i> No price is recorded for this reason: it is not a sale.</p>
                    <p class="price-warning mb-1" data-out="too-many" hidden><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> More than the <?= e(number_format($qty)) ?> <?= e($item['unit']) ?> on hand.</p>
                    <?php if ($cap): ?><p class="price-warning mb-1" data-out="loss" hidden><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> The price charged is below the capital price: this part is sold at a loss.</p><?php endif; ?>
                    <p class="price-warning mb-1" data-out="alert" hidden><i class="bi bi-bell" aria-hidden="true"></i> <span data-out="alert-text"></span></p>
                    <p class="price-hint mb-0" data-out="invalid"><i class="bi bi-info-circle" aria-hidden="true"></i> Type the quantity (at most <?= e(number_format($qty)) ?>) and choose a reason to see the result. Nothing is saved before you confirm.</p>
                </div>
            </section>
        </div>
    </div>

    <div class="d-flex flex-wrap gap-2 mt-3">
        <?php if ($perform): ?>
        <button class="btn btn-primary" type="submit"<?= $qty === 0 ? ' disabled' : '' ?>><i class="bi bi-eye" aria-hidden="true"></i> Review stock out</button>
        <?php endif; ?>
        <a class="btn btn-outline-secondary" href="<?= e(url(can('items.view') ? 'items/view.php?id=' . $item['id'] : 'stock/out.php')) ?>">Cancel</a>
    </div>
</form>
