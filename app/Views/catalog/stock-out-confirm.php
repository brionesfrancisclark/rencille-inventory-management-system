<?php
/**
 * The confirmation step of Stock Out on the retail page (owner only): what will be saved, then "Confirm stock out" sends
 * the same fields again; "Change" goes back to the form with the values kept. Nothing is saved before "Confirm". No
 * capital price or profit. Expects: $item (RetailStockService::item), $values (the fields as typed, plus the one-time
 * form_token), $review (the checked values: RetailStockService::readForm), $back (the retail page to go back to).
 */
use App\Core\Money;
use App\Core\OnceToken;
use App\Core\StockPage;
use App\Services\RetailStockService;

$qty = $item['quantity'];
$unit = $item['unit'];
$n = $review['quantity'];
$after = $qty - $n;
$price = $review['unit_price'];
$alert = StockPage::alertAfter($after, $item['level']);
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-2">
        <li class="breadcrumb-item"><a href="<?= e($back) ?>">Products and parts</a></li>
        <li class="breadcrumb-item active" aria-current="page">Confirm stock out</li>
    </ol>
</nav>
<h1 class="page-title mb-3"><i class="bi bi-shield-check" aria-hidden="true"></i> Confirm stock out</h1>

<div class="alert alert-warning" role="status">
    <i class="bi bi-shield-exclamation" aria-hidden="true"></i>
    <strong>Check before saving.</strong> Nothing is saved until you choose <strong>Confirm stock out</strong>. The quantity is taken
    from the main inventory. A stock movement cannot be deleted later; a mistake is corrected with an adjustment.
</div>

<section class="card mb-3 confirm-card" aria-labelledby="confirm-title">
    <div class="card-header"><h2 class="card-title" id="confirm-title"><i class="bi bi-box-arrow-up" aria-hidden="true"></i>
        Stock out of <?= e(number_format($n)) ?> <?= e($unit) ?></h2></div>
    <div class="card-body">
        <dl class="stock-confirm mb-0">
            <div><dt>Item</dt><dd><span class="code-chip"><?= e($item['item_code']) ?></span> <?= e($item['name']) ?></dd></div>
            <div><dt>Stock on hand</dt><dd><strong><?= e(number_format($qty)) ?> → <?= e(number_format($after)) ?></strong> <?= e($unit) ?>
                <span class="qty-minus">(<?= e(Money::MINUS . number_format($n)) ?>)</span></dd></div>
            <div><dt>Reason</dt><dd><?= e(RetailStockService::REASONS[$review['reason']]) ?></dd></div>
            <?php if ($price !== null): ?>
                <div><dt>Price charged</dt><dd><?= e(peso($price)) ?> per <?= e($unit) ?> · total <?= e(peso(Money::times($price, $n))) ?></dd></div>
            <?php else: ?>
                <div><dt>Price charged</dt><dd>None (not a sale)</dd></div>
            <?php endif; ?>
            <div><dt>Reference</dt><dd><?= $review['reference'] === null ? '<span class="text-body-secondary">—</span>' : e($review['reference']) ?></dd></div>
            <div><dt>Date</dt><dd><?= e(date('M j, Y', (int) strtotime($review['movement_date']))) ?></dd></div>
            <div><dt>Remarks</dt><dd><?= $review['notes'] === null ? '<span class="text-body-secondary">—</span>' : e($review['notes']) ?></dd></div>
        </dl>
        <?php if ($alert !== null): ?>
            <p class="price-warning mt-3 mb-0"><i class="bi bi-bell" aria-hidden="true"></i> After this, <?= e(lcfirst(str_replace('It is now ', 'the item will be ', $alert))) ?></p>
        <?php endif; ?>
    </div>
</section>

<form method="post" action="<?= e(url('catalog/stock-out.php')) ?>" data-once class="d-flex flex-wrap gap-2">
    <?= csrf_field() ?>
    <input type="hidden" name="item" value="<?= e($item['id']) ?>">
    <input type="hidden" name="return" value="<?= e($back) ?>">
    <input type="hidden" name="<?= e(OnceToken::FIELD) ?>" value="<?= e($values[OnceToken::FIELD]) ?>">
    <input type="hidden" name="step" value="confirm">
    <?php foreach (['quantity', 'reason', 'unit_price', 'reference', 'movement_date', 'notes'] as $k): ?>
        <input type="hidden" name="<?= e($k) ?>" value="<?= e($values[$k]) ?>">
    <?php endforeach; ?>
    <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> Confirm stock out</button>
    <button class="btn btn-outline-primary" type="submit" name="edit" value="1"><i class="bi bi-pencil" aria-hidden="true"></i> Change</button>
    <a class="btn btn-outline-secondary" href="<?= e($back) ?>">Cancel</a>
</form>
