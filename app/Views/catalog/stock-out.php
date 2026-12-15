<?php
/**
 * Stock Out on the retail page (catalog/stock-out.php: the administrator, or staff with the stock out permissions). Works without JavaScript; retail-stock-out.js hides
 * the price field for Lost / Missing and shows the stock after the stock out while typing. No capital price or profit.
 * Expects: $item (RetailStockService::item), $values (field => text as typed, plus the one-time form_token), $errors,
 * $formError (or null), $back (the retail page to go back to), $reasons (code => label: the reasons this account may record).
 */
use App\Core\OnceToken;
use App\Services\InventoryService;
use App\Services\RetailStockService;

$qty = $item['quantity'];
$typed = trim($values['quantity']);
$n = preg_match('/^\d{1,9}$/', $typed) && (int) $typed >= 1 ? (int) $typed : null;
$after = $n !== null && $n <= $qty ? $qty - $n : null;
$extra = array_filter([$item['brand'], $item['model_number']], static fn ($v) => $v !== null && $v !== '');
$field = static function (string $name, string $label, array $attrs, string $help) use ($values, $errors): string {
    $a = '';
    foreach ($attrs as $k => $v) {
        $a .= ' ' . $k . ($v === true ? '' : '="' . e($v) . '"');
    }
    return '<label class="form-label" for="' . e($name) . '">' . $label . '</label>'
        . '<input class="form-control' . invalid($errors, $name) . '" id="' . e($name) . '" name="' . e($name) . '" value="' . e($values[$name]) . '"'
        . $a . aria_error($errors, $name) . (isset($errors[$name]) ? '' : ' aria-describedby="' . e($name) . '-help"') . '>'
        . '<div class="form-text" id="' . e($name) . '-help">' . $help . '</div>'
        . field_error($errors, $name);
};
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-2">
        <li class="breadcrumb-item"><a href="<?= e($back) ?>">Products and parts</a></li>
        <li class="breadcrumb-item active" aria-current="page">Stock Out</li>
    </ol>
</nav>
<h1 class="page-title mb-3"><i class="bi bi-box-arrow-up" aria-hidden="true"></i> Stock Out</h1>

<section class="card retail-out-item mb-3" aria-labelledby="out-item-title">
    <div class="card-body">
        <div class="retail-out-head">
            <?= item_image($item, 'item-thumb', 'admin') ?>
            <div class="retail-out-text">
                <h2 class="retail-out-name" id="out-item-title"><?= e($item['name']) ?></h2>
                <p class="cell-note mb-0"><?= e($item['category_name']) ?> › <?= e($item['subcategory_name']) ?><?= $extra === [] ? '' : ' · ' . e(implode(' · ', $extra)) ?></p>
            </div>
        </div>
        <dl class="stock-figures mb-0 mt-3">
            <div><dt>Item code</dt><dd><span class="code-chip"><?= e($item['item_code']) ?></span></dd></div>
            <div><dt>Available now</dt><dd><strong><?= e(number_format($qty)) ?></strong> <?= e($item['unit']) ?> <?= status_badge(stock_status($qty, $item['level'])) ?></dd></div>
            <div><dt>Retail price</dt><dd><?= e(peso($item['retail_price'])) ?> per <?= e($item['unit']) ?></dd></div>
        </dl>
    </div>
</section>

<?php if ($formError !== null): ?>
    <div class="alert alert-danger" role="alert"><i class="bi bi-x-octagon" aria-hidden="true"></i> <?= e($formError) ?></div>
<?php endif; ?>
<?php if ($qty === 0): ?>
    <div class="alert alert-warning" role="status"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
        This item is out of stock: there is nothing to stock out.</div>
<?php endif; ?>

<form method="post" action="<?= e(url('catalog/stock-out.php')) ?>" novalidate data-once class="card retail-out-form" data-retail-out
      data-qty="<?= e($qty) ?>" data-unit="<?= e($item['unit']) ?>" data-priced="<?= e(implode(' ', InventoryService::PRICED)) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="item" value="<?= e($item['id']) ?>">
    <input type="hidden" name="return" value="<?= e($back) ?>">
    <input type="hidden" name="<?= e(OnceToken::FIELD) ?>" value="<?= e($values[OnceToken::FIELD]) ?>">
    <input type="hidden" name="step" value="review">
    <div class="card-body">
        <div class="row g-3">
            <div class="col-12 col-sm-6">
                <?= $field('quantity', 'Quantity to deduct', ['type' => 'number', 'min' => '1', 'max' => (string) max(1, $qty), 'step' => '1',
                    'inputmode' => 'numeric', 'autocomplete' => 'off', 'required' => true, 'data-field' => 'quantity'],
                    'In ' . e($item['unit']) . '. At most ' . e(number_format($qty)) . ' (available now).') ?>
                <p class="retail-out-after mb-0" aria-live="polite">After this: <output data-out="after"><?= e($after === null ? '—' : number_format($after) . ' ' . $item['unit']) ?></output></p>
            </div>
            <div class="col-12 col-sm-6">
                <?= $field('movement_date', 'Date of the transaction', ['type' => 'date', 'min' => '2000-01-01', 'max' => date('Y-m-d'), 'required' => true],
                    'The day the stock left. Never in the future.') ?>
            </div>
            <fieldset class="col-12"<?= isset($errors['reason']) ? ' aria-describedby="reason-error"' : '' ?>>
                <legend class="form-label">Stock Out reason</legend>
                <div class="retail-out-reasons">
                    <?php foreach ($reasons as $k => $label): ?>
                        <div class="form-check">
                            <input class="form-check-input<?= invalid($errors, 'reason') ?>" type="radio" name="reason" id="reason_<?= e($k) ?>" value="<?= e($k) ?>"
                                   data-field="reason"<?= $values['reason'] === $k ? ' checked' : '' ?>>
                            <label class="form-check-label" for="reason_<?= e($k) ?>"><?= e($label) ?></label>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="form-text">Sold and Used in Repair record the price charged, as in the main inventory. Lost / Missing is not a sale:
                    no price is recorded (it appears as “Lost” in Movement History).</div>
                <?php if (isset($errors['reason'])): ?><div class="invalid-feedback d-block" id="reason-error"><?= e($errors['reason']) ?></div><?php endif; ?>
            </fieldset>
            <div class="col-12 col-sm-6" data-price-field>
                <?= $field('unit_price', 'Price charged per unit (₱)', ['type' => 'text', 'inputmode' => 'decimal', 'autocomplete' => 'off', 'maxlength' => '20'],
                    'Only for Sold and Used in Repair. Pre-filled with the retail price (' . e(peso($item['retail_price'])) . ').') ?>
            </div>
            <div class="col-12 col-sm-6">
                <?= $field('reference', 'Reference <span class="optional">(optional)</span>', ['type' => 'text', 'maxlength' => (string) InventoryService::REFERENCE_MAX, 'autocomplete' => 'off'],
                    'E.g. the receipt no. or job order no. (JO-0045).') ?>
            </div>
            <div class="col-12">
                <?= $field('notes', 'Remarks <span class="optional">(optional)</span>', ['type' => 'text', 'maxlength' => (string) InventoryService::NOTE_MAX, 'autocomplete' => 'off'],
                    'E.g. the customer, or where the item went missing.') ?>
            </div>
        </div>
    </div>
    <div class="card-footer d-flex flex-wrap gap-2">
        <button class="btn btn-primary" type="submit"<?= $qty === 0 ? ' disabled' : '' ?>><i class="bi bi-eye" aria-hidden="true"></i> Review stock out</button>
        <a class="btn btn-outline-secondary" href="<?= e($back) ?>">Cancel</a>
        <span class="small text-body-secondary align-self-center">Nothing is saved before you confirm.</span>
    </div>
</form>
