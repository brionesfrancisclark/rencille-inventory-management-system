<?php
/**
 * Adjust Stock (docs/PLAN.md M10, Section 10). Works without JavaScript: "Review adjustment" shows the difference on the
 * confirmation page; stock-forms.js also shows it while typing. Expects: $item (StockPage::item), $values (field => text
 * as typed, plus seen_quantity: the stock this form was opened with, and the one-time form_token), $errors, $formError.
 */
use App\Core\Money;
use App\Core\OnceToken;
use App\Services\InventoryService;
use App\Services\ItemService;

$qty = (int) $item['quantity'];
$typed = trim($values['counted']);
$counted = preg_match('/^\d{1,9}$/', $typed) && (int) $typed <= ItemService::QTY_MAX ? (int) $typed : null;
$change = $counted === null ? null : $counted - $qty;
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
?>
<?= App\Core\View::partial('stock-item', ['item' => $item, 'path' => 'stock/adjust.php']) ?>

<?php if ($formError !== null): ?>
    <div class="alert alert-danger" role="alert"><i class="bi bi-x-octagon" aria-hidden="true"></i> <?= e($formError) ?></div>
<?php endif; ?>

<form method="post" action="<?= e(url('stock/adjust.php')) ?>" novalidate data-once id="stock-form" class="stock-form" data-stock-form="adjust"
      data-qty="<?= e($qty) ?>" data-level="<?= e($item['level']) ?>" data-unit="<?= e($item['unit']) ?>" data-qty-max="<?= e(ItemService::QTY_MAX) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="item" value="<?= e($item['id']) ?>">
    <input type="hidden" name="<?= e(OnceToken::FIELD) ?>" value="<?= e($values[OnceToken::FIELD]) ?>">
    <input type="hidden" name="seen_quantity" value="<?= e($values['seen_quantity']) ?>">
    <input type="hidden" name="step" value="review">
    <div class="row g-3">
        <div class="col-12 col-lg-6">
            <section class="card h-100" aria-labelledby="adjust-title">
                <div class="card-header"><h2 class="card-title" id="adjust-title"><i class="bi bi-sliders" aria-hidden="true"></i> Counted stock</h2></div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-12 col-sm-6">
                            <?= $input('counted', 'Counted quantity', ['type' => 'number', 'min' => '0', 'max' => (string) ItemService::QTY_MAX, 'step' => '1',
                                'inputmode' => 'numeric', 'autocomplete' => 'off', 'required' => true, 'data-field' => 'counted'],
                                'How many ' . e($item['unit']) . ' you really have. The system shows ' . e(number_format((int) $values['seen_quantity'])) . '.') ?>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label" for="reason">Reason</label>
                            <select class="form-select<?= invalid($errors, 'reason') ?>" id="reason" name="reason"<?= aria_error($errors, 'reason') ?>>
                                <?php foreach (InventoryService::REASONS['adjustment'] as $k => $label): ?>
                                    <option value="<?= e($k) ?>"<?= $values['reason'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?= field_error($errors, 'reason') ?>
                        </div>
                        <div class="col-12">
                            <?= $input('notes', 'Notes', ['type' => 'text', 'maxlength' => (string) InventoryService::NOTE_MAX, 'autocomplete' => 'off', 'required' => true],
                                'Required: why the stock differs, e.g. "Monthly count: 1 found cracked".') ?>
                        </div>
                    </div>
                    <p class="form-text mb-0 mt-3"><i class="bi bi-calendar" aria-hidden="true"></i> An adjustment is dated today (<?= e(date('M j, Y')) ?>).</p>
                </div>
            </section>
        </div>

        <div class="col-12 col-lg-6">
            <section class="card h-100" aria-labelledby="preview-title">
                <div class="card-header"><h2 class="card-title" id="preview-title"><i class="bi bi-arrow-left-right" aria-hidden="true"></i> Before and after</h2></div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0 price-compare" aria-labelledby="preview-title">
                        <thead><tr><th scope="col"><span class="visually-hidden">Figure</span></th><th scope="col" class="text-end">In the system</th><th scope="col" class="text-end">Counted</th></tr></thead>
                        <tbody>
                        <tr>
                            <th scope="row">On hand</th>
                            <td class="text-end text-nowrap"><?= e(number_format($qty)) ?> <?= e($item['unit']) ?></td>
                            <td class="text-end text-nowrap"><output data-out="qty-after" aria-live="polite"><?= e($counted === null ? '—' : number_format($counted) . ' ' . $item['unit']) ?></output></td>
                        </tr>
                        <tr class="profit-row">
                            <th scope="row">Adjustment</th>
                            <td></td>
                            <td class="text-end text-nowrap"><output data-out="qty-diff"><?= e($change === null ? '—' : ($change === 0 ? 'no change' : ($change > 0 ? '+' : Money::MINUS) . number_format(abs($change)))) ?></output></td>
                        </tr>
                        </tbody>
                    </table>
                </div>
                <div class="card-body pt-2">
                    <p class="price-hint mb-1" data-out="nothing"<?= $change === 0 ? '' : ' hidden' ?>><i class="bi bi-info-circle" aria-hidden="true"></i> The count is the same as the system: there is nothing to adjust.</p>
                    <p class="price-warning mb-1" data-out="alert" hidden><i class="bi bi-bell" aria-hidden="true"></i> <span data-out="alert-text"></span></p>
                    <p class="price-hint mb-0" data-out="invalid"<?= $counted === null ? '' : ' hidden' ?>><i class="bi bi-info-circle" aria-hidden="true"></i> Type the counted quantity (a whole number, 0 or more) to see the adjustment.</p>
                </div>
            </section>
        </div>
    </div>

    <div class="d-flex flex-wrap gap-2 mt-3">
        <button class="btn btn-primary" type="submit"><i class="bi bi-eye" aria-hidden="true"></i> Review adjustment</button>
        <a class="btn btn-outline-secondary" href="<?= e(url(can('items.view') ? 'items/view.php?id=' . $item['id'] : 'stock/adjust.php')) ?>">Cancel</a>
    </div>
</form>
