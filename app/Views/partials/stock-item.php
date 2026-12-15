<?php
/**
 * The item a stock form is for (docs/PLAN.md Section 10: "current quantity shown"). Expects: $item (StockPage::item:
 * ItemService::find plus 'level'), $path (the page, to choose another item).
 * Update 0004: capital and retail price only with View Capital Cost / View Retail Price.
 */
$qty = (int) $item['quantity'];
$extra = array_filter([$item['brand'] ?? null, $item['model_number'] ?? null], static fn ($v) => $v !== null && $v !== '');
?>
<section class="card stock-item mb-3" aria-labelledby="stock-item-title">
    <div class="card-body">
        <div class="stock-item-head">
            <div>
                <h2 class="stock-item-name" id="stock-item-title">
                    <span class="code-chip"><?= e($item['item_code']) ?></span>
                    <?php if (can('items.view')): ?><a class="item-link" href="<?= e(url('items/view.php?id=' . $item['id'])) ?>"><?= e($item['name']) ?></a><?php else: ?><span class="item-link"><?= e($item['name']) ?></span><?php endif; ?>
                </h2>
                <p class="stock-item-meta mb-0"><?= e($item['category_name']) ?> › <?= e($item['subcategory_name']) ?><?= $extra === [] ? '' : ' · ' . e(implode(' · ', $extra)) ?></p>
            </div>
            <a class="btn btn-sm btn-outline-secondary stock-item-change" href="<?= e(url($path)) ?>"><i class="bi bi-arrow-left-right" aria-hidden="true"></i> Choose another item</a>
        </div>
        <dl class="stock-figures mb-0">
            <div><dt>On hand</dt><dd><strong><?= e(number_format($qty)) ?></strong> <?= e($item['unit']) ?> <?= status_badge(stock_status($qty, $item['level'])) ?></dd></div>
            <div><dt>Low-stock level</dt><dd><?= e(number_format($item['level'])) ?><?= $item['low_stock_level'] === null ? ' <span class="cell-note d-inline">(default)</span>' : '' ?></dd></div>
            <?php if (can('capital.view')): ?><div><dt>Capital price</dt><dd><?= e(peso($item['capital_price'])) ?></dd></div><?php endif; ?>
            <?php if (can('retail_price.view')): ?><div><dt>Retail price</dt><dd><?= e(peso($item['retail_price'])) ?></dd></div><?php endif; ?>
        </dl>
    </div>
</section>
