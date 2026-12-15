<?php
/**
 * R6 Recorded Parts Profit (D3). Expects: $r (ReportService::partsProfit) and what ReportPage::show passes. The cost
 * column only with View Capital Cost (update 0004); sales value and profit come with the report's own permission.
 */
$canCap = can('capital.view');
$cells = static function (array $v) use ($canCap): string {
    return '<td class="text-end">' . e(number_format($v['units'])) . '</td>'
        . '<td class="text-end text-nowrap d-none d-sm-table-cell print-cell">' . e(peso($v['sales'])) . '</td>'
        . ($canCap ? '<td class="text-end text-nowrap d-none d-sm-table-cell print-cell">' . e(peso($v['cost'])) . '</td>' : '')
        . '<td class="text-end text-nowrap' . (str_starts_with($v['profit'], '-') ? ' money-negative' : '') . '">' . e(peso($v['profit'])) . '</td>';
};
$notes = static fn (array $v): string => '<span class="cell-note d-sm-none print-hide">Sales ' . e(peso($v['sales'])) . ($canCap ? ' · cost ' . e(peso($v['cost'])) : '') . '</span>';
?>
<?= App\Core\View::partial('report-head', ['more' => $r['more'], 'note' => 'Parts only: repair labor and expenses are not included.'] + compact('title', 'path', 'fields', 'f', 'cats', 'brands', 'business', 'words', 'count')) ?>
<p class="price-hint"><i class="bi bi-info-circle" aria-hidden="true"></i> Parts only: excludes labor and expenses. Sales value = price charged<?= $canCap ? '; cost = the capital price when the part left' : '' ?>. The dates are the days the stock left.</p>
<div class="card">
    <?php if ($r['categories'] === []): ?>
        <div class="card-body empty-state"><i class="bi bi-inbox" aria-hidden="true"></i><p>No parts sold or used in repairs in this period with these filters.</p></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle mb-0 report-table" aria-label="Recorded parts profit">
                <thead><tr><th scope="col">Category and item</th><th scope="col" class="text-end">Units</th><th scope="col" class="text-end d-none d-sm-table-cell print-cell">Sales value</th>
                    <?php if ($canCap): ?><th scope="col" class="text-end d-none d-sm-table-cell print-cell">Cost</th><?php endif; ?><th scope="col" class="text-end">Parts profit</th></tr></thead>
                <?php foreach ($r['categories'] as $c): ?>
                    <tbody>
                    <tr class="report-group"><th scope="rowgroup"><?= e($c['name']) ?><?= $notes($c) ?></th><?= $cells($c) ?></tr>
                    <?php foreach ($c['items'] as $i): ?>
                        <tr><th scope="row" class="report-sub"><span class="item-code"><?= e($i['item_code']) ?></span> <?= item_link($i['item_id'], $i['name']) ?>
                            <?php if ((int) $i['is_archived'] === 1): ?><span class="badge badge-archived">Archived</span><?php endif; ?><span class="cell-note"><?= e($i['subcategory_name']) ?></span><?= $notes($i) ?></th><?= $cells($i) ?></tr>
                    <?php endforeach; ?>
                    </tbody>
                <?php endforeach; ?>
                <tfoot><tr class="totals-row"><th scope="row">Total<?= $notes($r['total']) ?></th><?= $cells($r['total']) ?></tr></tfoot>
            </table>
        </div>
    <?php endif; ?>
</div>
