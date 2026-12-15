<?php
/**
 * Staff mode on the retail page: an item's code, its stock on hand (the main inventory's quantity) and the Stock Out
 * button. Rendered only in staff mode (catalog/index.php, catalog/item.php). Expects: $id (the item), $s (its
 * RetailStockService::onHand entry, or null), $large (true on the item page), $shows (RetailStockService::staffShows:
 * the code and on hand need View Retail Item Details, the button the stock out permissions; update 0004).
 */
$back = (string) ($_SERVER['REQUEST_URI'] ?? '');
?>
<?php if ($s !== null): ?>
    <div class="catalog-stock<?= $large ? ' catalog-stock-lg' : '' ?>">
        <?php if ($shows['details']): ?>
        <div class="catalog-stock-figures">
            <span class="code-chip"><?= e($s['item_code']) ?></span>
            <span class="catalog-onhand">On hand: <strong><?= e(number_format($s['quantity'])) ?></strong> <?= e($s['unit']) ?></span>
            <?= status_badge(stock_status($s['quantity'], $s['level'])) ?>
        </div>
        <?php endif; ?>
        <?php if (!$shows['stockOut']): ?>
        <?php elseif ($s['quantity'] > 0): ?>
            <a class="btn btn-sm btn-primary catalog-stock-out" href="<?= e(url('catalog/stock-out.php') . query_with(['item' => $id, 'return' => $back])) ?>">
                <i class="bi bi-box-arrow-up" aria-hidden="true"></i> Stock Out<span class="visually-hidden"> of <?= e($s['item_code']) ?></span></a>
        <?php else: ?>
            <button type="button" class="btn btn-sm btn-outline-secondary" disabled title="Nothing on hand to stock out"><i class="bi bi-box-arrow-up" aria-hidden="true"></i> Stock Out</button>
        <?php endif; ?>
    </div>
<?php endif; ?>
