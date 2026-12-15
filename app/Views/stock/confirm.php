<?php
/**
 * The confirmation step of Stock Out and Adjust (docs/PLAN.md Section 10: "confirmation ... before stock out, adjust";
 * a page instead of a pop-up, as for archive and delete, so it works without JavaScript). Shows what will be saved and
 * sends the same fields again with "Confirm"; "Change" goes back to the form with the values kept. Nothing is saved
 * before "Confirm". Expects: $mode ('out' or 'adjust'), $item (StockPage::item), $values (the fields as typed, plus the
 * one-time form_token), $review (the checked values: InventoryService::readStockOut / readAdjust).
 * Update 0004: cost and capital only with View Capital Cost, profit only with View Profit Information.
 */
use App\Core\Money;
use App\Core\OnceToken;
use App\Core\StockPage;
use App\Services\InventoryService;

$qty = (int) $item['quantity'];
$unit = $item['unit'];
$cost = (string) $item['capital_price'];
if ($mode === 'out') {
    $n = $review['quantity'];
    $after = $qty - $n;
    $change = -$n;
    $price = $review['unit_price'];
    $sales = $price === null ? null : Money::times($price, $n);
    $costTotal = Money::times($cost, $n);
    $profit = $price === null ? null : Money::times(Money::subtract($price, $cost), $n);
    $fields = ['quantity', 'reason', 'unit_price', 'reference', 'movement_date', 'notes'];
    $path = 'stock/out.php';
    $verb = 'Confirm stock out';
} else {
    $after = $review['counted'];
    $change = $after - $qty;
    $price = null;
    $fields = ['counted', 'reason', 'notes', 'seen_quantity'];
    $path = 'stock/adjust.php';
    $verb = 'Confirm adjustment';
}
$alert = StockPage::alertAfter($after, $item['level']);
$signed = static fn (int $c): string => ($c > 0 ? '+' : Money::MINUS) . number_format(abs($c));
$cap = can('capital.view');
$pro = can('profit.view');
?>
<?= App\Core\View::partial('stock-item', ['item' => $item, 'path' => $path]) ?>

<div class="alert alert-warning" role="status">
    <i class="bi bi-shield-exclamation" aria-hidden="true"></i>
    <strong>Check before saving.</strong> Nothing is saved until you choose <strong><?= e($verb) ?></strong>. A stock movement cannot be deleted later; a mistake is corrected with an adjustment.
</div>

<section class="card mb-3 confirm-card" aria-labelledby="confirm-title">
    <div class="card-header"><h2 class="card-title" id="confirm-title"><i class="bi bi-<?= $mode === 'out' ? 'box-arrow-up' : 'sliders' ?>" aria-hidden="true"></i>
        <?= $mode === 'out' ? 'Stock out' : 'Adjustment' ?> of <?= e(number_format(abs($change))) ?> <?= e($unit) ?></h2></div>
    <div class="card-body">
        <dl class="stock-confirm mb-0">
            <div><dt>Stock on hand</dt><dd><strong><?= e(number_format($qty)) ?> → <?= e(number_format($after)) ?></strong> <?= e($unit) ?>
                <span class="<?= $change < 0 ? 'qty-minus' : 'qty-plus' ?>">(<?= e($signed($change)) ?>)</span></dd></div>
            <?php if ($mode === 'adjust'): ?>
                <div><dt>Counted quantity</dt><dd><?= e(number_format($review['counted'])) ?> <?= e($unit) ?></dd></div>
            <?php endif; ?>
            <div><dt>Reason</dt><dd><?= e(InventoryService::reasonLabel($review['reason'])) ?></dd></div>
            <?php if ($mode === 'out'): ?>
                <?php if ($price !== null): ?>
                    <div><dt>Price charged</dt><dd><?= e(peso($price)) ?> per <?= e($unit) ?> · sales value <?= e(peso($sales)) ?></dd></div>
                    <?php if ($cap): ?>
                    <div><dt>Cost</dt><dd><?= e(peso($costTotal)) ?> <span class="cell-note d-inline">(capital <?= e(peso($cost)) ?> × <?= e(number_format($n)) ?>)</span></dd></div>
                    <?php endif; ?>
                    <?php if ($pro): ?>
                    <div class="profit-row"><dt>Recorded parts profit</dt><dd class="<?= str_starts_with($profit, '-') ? 'money-negative' : '' ?>"><?= e(peso($profit)) ?>
                        <span class="cell-note d-inline">parts only — repair labor is not included</span></dd></div>
                    <?php endif; ?>
                <?php else: ?>
                    <div><dt>Price charged</dt><dd>None (not a sale)<?= $cap ? ' · cost ' . e(peso($costTotal)) . ' at capital ' . e(peso($cost)) : '' ?></dd></div>
                <?php endif; ?>
                <div><dt>Reference</dt><dd><?= $review['reference'] === null ? '<span class="text-body-secondary">—</span>' : e($review['reference']) ?></dd></div>
                <div><dt>Date</dt><dd><?= e(date('M j, Y', strtotime($review['movement_date']))) ?></dd></div>
            <?php else: ?>
                <div><dt>Date</dt><dd><?= e(date('M j, Y')) ?> (today)</dd></div>
            <?php endif; ?>
            <div><dt>Notes</dt><dd><?= $review['notes'] === null ? '<span class="text-body-secondary">—</span>' : e($review['notes']) ?></dd></div>
        </dl>
        <?php if ($price !== null && str_starts_with((string) $profit, '-') && ($cap || $pro)): ?>
            <p class="price-warning mt-3 mb-0"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> The price charged is below the capital price: this part is sold at a loss.</p>
        <?php endif; ?>
        <?php if ($alert !== null): ?>
            <p class="price-warning mt-3 mb-0"><i class="bi bi-bell" aria-hidden="true"></i> After this, <?= e(lcfirst(str_replace('It is now ', 'the item will be ', $alert))) ?></p>
        <?php endif; ?>
    </div>
</section>

<form method="post" action="<?= e(url($path)) ?>" data-once class="d-flex flex-wrap gap-2">
    <?= csrf_field() ?>
    <input type="hidden" name="item" value="<?= e($item['id']) ?>">
    <input type="hidden" name="<?= e(OnceToken::FIELD) ?>" value="<?= e($values[OnceToken::FIELD]) ?>">
    <input type="hidden" name="step" value="confirm">
    <?php foreach ($fields as $k): ?>
        <input type="hidden" name="<?= e($k) ?>" value="<?= e($values[$k]) ?>">
    <?php endforeach; ?>
    <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> <?= e($verb) ?></button>
    <button class="btn btn-outline-primary" type="submit" name="edit" value="1"><i class="bi bi-pencil" aria-hidden="true"></i> Change</button>
    <a class="btn btn-outline-secondary" href="<?= e(url(can('items.view') ? 'items/view.php?id=' . $item['id'] : $path)) ?>">Cancel</a>
</form>
