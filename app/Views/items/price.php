<?php
/**
 * Change price (docs/PLAN.md M7, Section 10). Works without JavaScript ("Preview" asks the server); price-form.js
 * updates "Before and after" while typing. Expects: $item (ItemService::find, current prices), $values (field =>
 * text as typed, plus seen_capital / seen_retail: the prices this form was opened with), $errors, $formError (or
 * null), $previewed (true after "Preview").
 */
use App\Core\Money;
use App\Services\PriceService;

$qty = (int) $item['quantity'];
$oldC = (string) $item['capital_price'];
$oldR = (string) $item['retail_price'];
$oldP = Money::subtract($oldR, $oldC);
$newC = Money::parse($values['capital_price']);
$newR = Money::parse($values['retail_price']);
$newP = $newC !== null && $newR !== null ? Money::subtract($newR, $newC) : null;
$loss = $newP !== null && Money::isNegative($newP);
$nothing = $newC !== null && $newR !== null && Money::toCentavos($newC) === Money::toCentavos($oldC) && Money::toCentavos($newR) === Money::toCentavos($oldR);
$diff = static function (string $old, ?string $new): string {
    if ($new === null) {
        return '';
    }
    $d = Money::toCentavos($new) - Money::toCentavos($old);
    return $d === 0 ? 'unchanged' : ($d > 0 ? '+' : '') . Money::format(Money::fromCentavos($d));
};
// the sign from the text: stock totals can have more digits than Money::isNegative() reads (it is for unit prices)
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
?>
<?php if ($formError !== null): ?>
    <div class="alert alert-danger" role="alert"><i class="bi bi-x-octagon" aria-hidden="true"></i> <?= e($formError) ?></div>
<?php endif; ?>
<?php if ($previewed): ?>
    <div class="alert alert-info" role="status"><i class="bi bi-eye" aria-hidden="true"></i> Preview only — nothing was saved yet. Check the figures, then choose <strong>Save new prices</strong>.</div>
<?php endif; ?>

<form method="post" action="<?= e(url('items/price.php?id=' . $item['id'])) ?>" novalidate data-once id="price-form" class="price-form"
      data-current-capital="<?= e(Money::toCentavos($oldC)) ?>" data-current-retail="<?= e(Money::toCentavos($oldR)) ?>" data-qty="<?= e($qty) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= e($item['id']) ?>">
    <input type="hidden" name="seen_capital" value="<?= e($values['seen_capital']) ?>">
    <input type="hidden" name="seen_retail" value="<?= e($values['seen_retail']) ?>">
    <div class="row g-3">
        <div class="col-12 col-lg-6">
            <section class="card h-100" aria-labelledby="new-title">
                <div class="card-header"><h2 class="card-title" id="new-title"><i class="bi bi-tag" aria-hidden="true"></i> New prices</h2></div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-12 col-sm-6">
                            <?= $input('capital_price', 'New capital price (₱)', ['type' => 'text', 'inputmode' => 'decimal', 'autocomplete' => 'off', 'required' => true, 'data-money' => 'capital'],
                                'Now ' . e(peso($oldC)) . '. What one unit costs you.') ?>
                        </div>
                        <div class="col-12 col-sm-6">
                            <?= $input('retail_price', 'New retail price (₱)', ['type' => 'text', 'inputmode' => 'decimal', 'autocomplete' => 'off', 'required' => true, 'data-money' => 'retail'],
                                'Now ' . e(peso($oldR)) . '. What you sell one unit for.') ?>
                        </div>
                        <div class="col-12">
                            <?= $input('note', 'Note <span class="optional">(optional)</span>', ['type' => 'text', 'maxlength' => (string) PriceService::NOTE_MAX, 'autocomplete' => 'off'],
                                'Why the prices change, e.g. "Supplier raised the price". Shown in the price history.') ?>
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
                        <thead><tr><th scope="col">Per unit</th><th scope="col" class="text-end">Now</th><th scope="col" class="text-end">New</th></tr></thead>
                        <tbody>
                        <tr>
                            <th scope="row">Capital price</th>
                            <td class="text-end text-nowrap"><?= e(peso($oldC)) ?></td>
                            <td class="text-end text-nowrap"><output data-new="capital"><?= e($newC === null ? '—' : peso($newC)) ?></output>
                                <span class="cell-note" data-diff="capital"><?= e($diff($oldC, $newC)) ?></span></td>
                        </tr>
                        <tr>
                            <th scope="row">Retail price</th>
                            <td class="text-end text-nowrap"><?= e(peso($oldR)) ?></td>
                            <td class="text-end text-nowrap"><output data-new="retail"><?= e($newR === null ? '—' : peso($newR)) ?></output>
                                <span class="cell-note" data-diff="retail"><?= e($diff($oldR, $newR)) ?></span></td>
                        </tr>
                        <tr class="profit-row">
                            <th scope="row">Profit per unit</th>
                            <td class="text-end text-nowrap<?= $neg($oldP) ?>"><?= e(peso($oldP)) ?></td>
                            <td class="text-end text-nowrap<?= $neg($newP) ?>" data-new-cell="profit"><output id="new-profit" data-new="profit" aria-live="polite"><?= e($newP === null ? '—' : peso($newP)) ?></output></td>
                        </tr>
                        <?php if ($qty > 0): ?>
                            <tr>
                                <th scope="row">Potential profit <span class="cell-note">of the <?= e(number_format($qty)) ?> <?= e($item['unit']) ?> on hand</span></th>
                                <td class="text-end text-nowrap<?= $neg(Money::times($oldP, $qty)) ?>"><?= e(peso(Money::times($oldP, $qty))) ?></td>
                                <td class="text-end text-nowrap<?= $neg($newP === null ? null : Money::times($newP, $qty)) ?>" data-new-cell="stock-profit"><output data-new="stock-profit"><?= e($newP === null ? '—' : peso(Money::times($newP, $qty))) ?></output></td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <div class="card-body pt-2">
                    <p class="price-warning mb-1" data-loss-warning<?= $loss ? '' : ' hidden' ?>>
                        <i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Retail price is below capital: this item would be sold at a loss.
                    </p>
                    <p class="price-hint mb-0" data-nothing-hint<?= $nothing ? '' : ' hidden' ?>>
                        <i class="bi bi-info-circle" aria-hidden="true"></i> Both prices are the same as now: change at least one before saving.
                    </p>
                    <p class="price-hint mb-0" data-invalid-hint<?= $newC === null || $newR === null ? '' : ' hidden' ?>>
                        <i class="bi bi-info-circle" aria-hidden="true"></i> Type both prices as amounts in pesos, like 1500 or 1,500.50, to see the new profit.
                    </p>
                </div>
            </section>
        </div>
    </div>

    <div class="d-flex flex-wrap gap-2 mt-3">
        <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> Save new prices</button>
        <button class="btn btn-outline-primary preview-button" type="submit" name="preview" value="1"><i class="bi bi-eye" aria-hidden="true"></i> Preview</button>
        <a class="btn btn-outline-secondary" href="<?= e(url('items/view.php?id=' . $item['id'])) ?>">Cancel</a>
    </div>
</form>
