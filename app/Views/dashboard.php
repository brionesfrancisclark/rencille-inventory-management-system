<?php
/**
 * Dashboard (docs/PLAN.md M2 and Section 10). Expects: $d = DashboardService::summary().
 */
use App\Services\InventoryService;

$moveLabels = InventoryService::TYPES;
$sourceLabels = ['initial' => 'Initial price', 'manual' => 'Price change', 'stock_in' => 'Stock in (average cost)'];
$money = [
    ['Inventory capital', $d['capital'], 'bi-safe', 'What the stock on hand cost.'],
    ['Estimated retail value', $d['retail'], 'bi-tags', 'If all stock on hand sold at retail price.'],
    ['Estimated potential profit', $d['potential_profit'], 'bi-graph-up-arrow', 'Retail value minus capital.'],
];
$counts = [
    ['Active items', $d['items'], 'bi-box-seam', ''],
    ['Units in stock', $d['units'], 'bi-stack', ''],
    ['Low stock', $d['low'], 'bi-exclamation-triangle', 'stat-warn'],
    ['Out of stock', $d['out'], 'bi-x-octagon', 'stat-danger'],
];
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
</section>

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

<section aria-label="Quick actions" class="quick-actions mb-4">
    <h2 class="section-title">Quick actions</h2>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-primary" href="<?= e(url('items/create.php')) ?>"><i class="bi bi-plus-square" aria-hidden="true"></i> Add item</a>
        <a class="btn btn-outline-primary" href="<?= e(url('stock/in.php')) ?>"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> Stock in</a>
        <a class="btn btn-outline-primary" href="<?= e(url('stock/out.php')) ?>"><i class="bi bi-box-arrow-up" aria-hidden="true"></i> Stock out</a>
        <a class="btn btn-outline-primary" href="<?= e(url('compatibility/index.php')) ?>"><i class="bi bi-phone" aria-hidden="true"></i> Search by phone model</a>
    </div>
</section>

<?php // The two lists sit side by side only on very wide screens; below that each gets the full width. ?>
<div class="row g-3">
    <section class="col-12 col-xxl-6" aria-labelledby="low-title">
        <div class="card h-100">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h2 class="card-title" id="low-title"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Low and out of stock</h2>
                <a class="small" href="<?= e(url('alerts/index.php')) ?>">All alerts</a>
            </div>
            <?php if ($d['low_list'] === []): ?>
                <div class="card-body empty-state">
                    <i class="bi bi-check2-circle" aria-hidden="true"></i>
                    <p><?php if ($d['items'] === 0): ?>No items yet — <a href="<?= e(url('items/create.php')) ?>">add your first item</a>.<?php else: ?>Every item has enough stock.<?php endif; ?></p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 low-table">
                        <thead><tr><th scope="col">Item</th><th scope="col" class="text-end">On hand</th><th scope="col">Status</th><th scope="col" class="text-end d-none d-sm-table-cell"><span class="visually-hidden">Action</span></th></tr></thead>
                        <tbody>
                        <?php foreach ($d['low_list'] as $r): ?>
                            <tr>
                                <td><span class="item-code"><?= e($r['item_code']) ?></span><a class="item-link" href="<?= e(url('items/view.php?id=' . $r['id'])) ?>"><?= e($r['name']) ?></a></td>
                                <td class="text-end text-nowrap"><?= e($r['quantity']) ?> <?= e($r['unit']) ?></td>
                                <td><?= (int) $r['quantity'] === 0
                                        ? '<span class="badge badge-out">Out of stock</span>'
                                        : '<span class="badge badge-low">Low (level ' . e($r['level']) . ')</span>' ?></td>
                                <td class="text-end d-none d-sm-table-cell"><a class="btn btn-sm btn-icon" href="<?= e(url('stock/in.php?item=' . $r['id'])) ?>" title="Stock in <?= e($r['name']) ?>" aria-label="Stock in <?= e($r['item_code'] . ' ' . $r['name']) ?>"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i></a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>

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
                                <td><span class="item-code"><?= e($m['item_code']) ?></span><a class="item-link" href="<?= e(url('items/view.php?id=' . $m['item_id'])) ?>"><?= e($m['name']) ?></a></td>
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
                        <thead><tr><th scope="col">Item</th><th scope="col" class="text-end">Capital</th><th scope="col" class="text-end">Retail</th></tr></thead>
                        <tbody>
                        <?php foreach ($d['prices'] as $p): ?>
                            <tr>
                                <td>
                                    <span class="item-code"><?= e($p['item_code']) ?></span><a class="item-link" href="<?= e(url('items/view.php?id=' . $p['item_id'])) ?>"><?= e($p['name']) ?></a>
                                    <span class="cell-note"><?= e($sourceLabels[$p['source']] ?? $p['source']) ?> · <?= e(date('M j, Y g:i A', strtotime($p['changed_at']))) ?></span>
                                </td>
                                <?php foreach (['capital', 'retail'] as $k): ?>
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
</div>
