<?php
/**
 * Dashboard (docs/PLAN.md M2 and Section 10). Expects: $d = DashboardService::summary(), where index.php has set to null
 * every figure and list the account may not see (update 0004); those parts are left out.
 */
use App\Services\InventoryService;

$moveLabels = InventoryService::TYPES;
$sourceLabels = ['initial' => 'Initial price', 'manual' => 'Price change', 'stock_in' => 'Stock in (average cost)'];
$money = array_filter([
    ['Inventory capital', $d['capital'], 'bi-safe', 'What the stock on hand cost.'],
    ['Estimated retail value', $d['retail'], 'bi-tags', 'If all stock on hand sold at retail price.'],
    ['Estimated potential profit', $d['potential_profit'], 'bi-graph-up-arrow', 'Retail value minus capital.'],
], static fn (array $t): bool => $t[1] !== null);
$counts = [
    ['Active items', $d['items'], 'bi-box-seam', ''],
    ['Units in stock', $d['units'], 'bi-stack', ''],
    ['Low stock', $d['low'], 'bi-exclamation-triangle', 'stat-warn'],
    ['Out of stock', $d['out'], 'bi-x-octagon', 'stat-danger'],
];
$itemLink = static fn (string|int $id, string $name): string => can('items.view')
    ? '<a class="item-link" href="' . e(url('items/view.php?id=' . $id)) . '">' . e($name) . '</a>'
    : '<span class="item-link">' . e($name) . '</span>';
$quick = array_filter([
    can('items.add') ? ['btn-primary', 'items/create.php', 'bi-plus-square', 'Add item'] : null,
    can('stock_in.view') ? ['btn-outline-primary', 'stock/in.php', 'bi-box-arrow-in-down', 'Stock in'] : null,
    can('stock_out.view') ? ['btn-outline-primary', 'stock/out.php', 'bi-box-arrow-up', 'Stock out'] : null,
    can('compat.view') ? ['btn-outline-primary', 'compatibility/index.php', 'bi-phone', 'Search by phone model'] : null,
]);
?>
<?php if ($d['backup'] !== null): ?>
    <div class="alert alert-warning d-flex gap-2 align-items-start" role="status">
        <i class="bi bi-database-exclamation fs-5" aria-hidden="true"></i>
        <div>
            <strong><?= $d['backup']['days'] === null ? 'No backup has been made yet.' : 'Last backup was ' . e($d['backup']['days']) . ' days ago.' ?></strong>
            Back up at least every <?= e($d['backup']['limit']) ?> day<?= $d['backup']['limit'] === 1 ? '' : 's' ?> and copy the file off this computer.
            <a class="alert-link" href="<?= e(url('backup/index.php')) ?>">Back up now</a>
        </div>
    </div>
<?php endif; ?>

<?php if ($money !== [] || $d['parts_profit_month'] !== null): ?>
<section aria-label="Money summary" class="row g-3 mb-3">
    <?php foreach ($money as [$label, $value, $icon, $hint]): ?>
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="card stat-card h-100<?= str_starts_with($value, '-') ? ' stat-negative' : '' ?>">
                <div class="card-body">
                    <div class="stat-icon"><i class="bi <?= e($icon) ?>" aria-hidden="true"></i></div>
                    <div class="stat-label"><?= e($label) ?></div>
                    <div class="stat-value"><?= e(peso($value)) ?></div>
                    <div class="stat-hint"><?= e(str_starts_with($value, '-') ? 'Retail value is below capital: the stock on hand would sell at a loss.' : $hint) ?></div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
    <?php if ($d['parts_profit_month'] !== null): ?>
    <div class="col-12 col-sm-6 col-xl-3">
        <div class="card stat-card stat-info h-100">
            <div class="card-body">
                <div class="stat-icon"><i class="bi bi-cash-coin" aria-hidden="true"></i></div>
                <div class="stat-label">Recorded parts profit · <?= e($d['month_label']) ?></div>
                <div class="stat-value"><?= e(peso($d['parts_profit_month'])) ?></div>
                <div class="stat-hint"><i class="bi bi-info-circle" aria-hidden="true"></i> Parts only — repair labor is not included.</div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($d['items'] !== null): ?>
<section aria-label="Stock counts" class="row g-3 mb-4">
    <?php foreach ($counts as [$label, $value, $icon, $class]): ?>
        <div class="col-6 col-xl-3">
            <div class="card stat-card stat-small <?= e($class) ?> h-100">
                <div class="card-body">
                    <div class="stat-icon"><i class="bi <?= e($icon) ?>" aria-hidden="true"></i></div>
                    <div>
                        <div class="stat-label"><?= e($label) ?></div>
                        <div class="stat-value"><?= e(number_format($value)) ?></div>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</section>
<?php endif; ?>

<?php if ($quick !== []): ?>
<section aria-label="Quick actions" class="quick-actions mb-4">
    <h2 class="section-title">Quick actions</h2>
    <div class="d-flex flex-wrap gap-2">
        <?php foreach ($quick as [$class, $href, $icon, $label]): ?>
            <a class="btn <?= e($class) ?>" href="<?= e(url($href)) ?>"><i class="bi <?= e($icon) ?>" aria-hidden="true"></i> <?= e($label) ?></a>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<?php // The two lists sit side by side only on very wide screens; below that each gets the full width. ?>
<div class="row g-3">
    <?php if ($d['low_list'] !== null): ?>
    <section class="col-12 col-xxl-6" aria-labelledby="low-title">
        <div class="card h-100">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h2 class="card-title" id="low-title"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Low and out of stock</h2>
                <a class="small" href="<?= e(url('alerts/index.php')) ?>">All alerts</a>
            </div>
            <?php if ($d['low_list'] === []): ?>
                <div class="card-body empty-state">
                    <i class="bi bi-check2-circle" aria-hidden="true"></i>
                    <p><?php if ($d['items'] === 0 && can('items.add')): ?>No items yet — <a href="<?= e(url('items/create.php')) ?>">add your first item</a>.<?php else: ?>Every item has enough stock.<?php endif; ?></p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 low-table">
                        <thead><tr><th scope="col">Item</th><th scope="col" class="text-end">On hand</th><th scope="col">Status</th><th scope="col" class="text-end d-none d-sm-table-cell"><span class="visually-hidden">Action</span></th></tr></thead>
                        <tbody>
                        <?php foreach ($d['low_list'] as $r): ?>
                            <tr>
                                <td><span class="item-code"><?= e($r['item_code']) ?></span><?= $itemLink($r['id'], $r['name']) ?></td>
                                <td class="text-end text-nowrap"><?= e($r['quantity']) ?> <?= e($r['unit']) ?></td>
                                <td><?= (int) $r['quantity'] === 0
                                        ? '<span class="badge badge-out">Out of stock</span>'
                                        : '<span class="badge badge-low">Low (level ' . e($r['level']) . ')</span>' ?></td>
                                <td class="text-end d-none d-sm-table-cell"><?php if (can('stock_in.view')): ?><a class="btn btn-sm btn-icon" href="<?= e(url('stock/in.php?item=' . $r['id'])) ?>" title="Stock in <?= e($r['name']) ?>" aria-label="Stock in <?= e($r['item_code'] . ' ' . $r['name']) ?>"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i></a><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($d['movements'] !== null): ?>
    <section class="col-12 col-xxl-6" aria-labelledby="moves-title">
        <div class="card h-100">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h2 class="card-title" id="moves-title"><i class="bi bi-clock-history" aria-hidden="true"></i> Recent stock movements</h2>
                <a class="small" href="<?= e(url('stock/movements.php')) ?>">Full movement history</a>
            </div>
            <?php if ($d['movements'] === []): ?>
                <div class="card-body empty-state">
                    <i class="bi bi-inbox" aria-hidden="true"></i>
                    <p>No stock movements yet.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead><tr><th scope="col">Item</th><th scope="col">Movement</th><th scope="col" class="text-end">Change</th><th scope="col" class="text-end d-none d-sm-table-cell">After</th></tr></thead>
                        <tbody>
                        <?php foreach ($d['movements'] as $m): ?>
                            <?php $chg = (int) $m['quantity_change']; ?>
                            <tr>
                                <td><span class="item-code"><?= e($m['item_code']) ?></span><?= $itemLink($m['item_id'], $m['name']) ?></td>
                                <td>
                                    <?= e($moveLabels[$m['movement_type']] ?? $m['movement_type']) ?>
                                    <span class="cell-note"><?= e(mb_strtolower(InventoryService::reasonLabel($m['reason']))) ?> · <?= e(date('M j, Y', strtotime($m['movement_date']))) ?></span>
                                </td>
                                <td class="text-end <?= $chg < 0 ? 'qty-minus' : 'qty-plus' ?>"><?= e(($chg > 0 ? '+' : '') . $chg) ?></td>
                                <td class="text-end d-none d-sm-table-cell"><?= e($m['quantity_after']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($d['prices'] !== null): ?>
    <?php $priceCols = array_values(array_filter(['capital' => can('capital.view') ? 'Capital' : null, 'retail' => can('retail_price.view') ? 'Retail' : null])); ?>
    <?php $priceKeys = array_keys(array_filter(['capital' => can('capital.view'), 'retail' => can('retail_price.view')])); ?>
    <section class="col-12" aria-labelledby="prices-title">
        <div class="card">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h2 class="card-title" id="prices-title"><i class="bi bi-graph-up-arrow" aria-hidden="true"></i> Recent price changes</h2>
                <a class="small" href="<?= e(url('prices/history.php')) ?>">Full price history</a>
            </div>
            <?php if ($d['prices'] === []): ?>
                <div class="card-body empty-state">
                    <i class="bi bi-receipt" aria-hidden="true"></i>
                    <p>No price changes yet.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead><tr><th scope="col">Item</th><?php foreach ($priceCols as $label): ?><th scope="col" class="text-end"><?= e($label) ?></th><?php endforeach; ?></tr></thead>
                        <tbody>
                        <?php foreach ($d['prices'] as $p): ?>
                            <tr>
                                <td>
                                    <span class="item-code"><?= e($p['item_code']) ?></span><?= $itemLink($p['item_id'], $p['name']) ?>
                                    <span class="cell-note"><?= e($sourceLabels[$p['source']] ?? $p['source']) ?> · <?= e(date('M j, Y g:i A', strtotime($p['changed_at']))) ?></span>
                                </td>
                                <?php foreach ($priceKeys as $k): ?>
                                    <td class="text-end"><?= price_pair($p["old_{$k}_price"], $p["new_{$k}_price"]) ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>
</div>
