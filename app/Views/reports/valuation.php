<?php
/**
 * R1 Inventory Valuation. Expects: $r (ReportService::valuationByCategory) and what ReportPage::show passes. Each money
 * column only with its permission (update 0004): capital.view, retail_price.view, profit.view.
 */
$canCap = can('capital.view');
$canRet = can('retail_price.view');
$canPro = can('profit.view');
$cells = static function (array $v) use ($canCap, $canRet, $canPro): string {
    return '<td class="text-end d-none d-sm-table-cell print-cell">' . e(number_format($v['items'])) . '</td>'
        . '<td class="text-end">' . e(number_format($v['units'])) . '</td>'
        . ($canCap ? '<td class="text-end text-nowrap d-none d-md-table-cell print-cell">' . e(peso($v['capital'])) . '</td>' : '')
        . ($canRet ? '<td class="text-end text-nowrap d-none d-sm-table-cell print-cell">' . e(peso($v['retail'])) . '</td>' : '')
        . ($canPro ? '<td class="text-end text-nowrap' . (str_starts_with($v['profit'], '-') ? ' money-negative' : '') . '">' . e(peso($v['profit'])) . '</td>' : '');
};
$notes = static function (array $v) use ($canCap, $canRet): string {
    $parts = array_filter([
        $canCap ? 'Capital ' . e(peso($v['capital'])) : '',
        $canRet ? '<span class="d-sm-none">' . ($canCap ? ' · retail ' : 'Retail ') . e(peso($v['retail'])) . '</span>' : '',
    ], static fn ($p) => $p !== '');
    return $parts === [] ? '' : '<span class="cell-note d-md-none print-hide">' . implode('', $parts) . '</span>';
};
$note = 'Active items on hand.' . ($canPro && $canCap && $canRet ? ' Potential profit = retail value minus capital value.' : '');
?>
<?= App\Core\View::partial('report-head', ['more' => 0, 'note' => $note] + compact('title', 'path', 'fields', 'f', 'cats', 'brands', 'business', 'words', 'count')) ?>
<div class="card">
    <?php if ($r['categories'] === []): ?>
        <div class="card-body empty-state"><i class="bi bi-inbox" aria-hidden="true"></i><p>No items to value<?= $words === [] ? ' yet' : ' with these filters' ?>.</p></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle mb-0 report-table" aria-label="Inventory valuation">
                <thead><tr><th scope="col">Category</th><th scope="col" class="text-end d-none d-sm-table-cell print-cell">Items</th><th scope="col" class="text-end">Units</th>
                    <?php if ($canCap): ?><th scope="col" class="text-end d-none d-md-table-cell print-cell">Capital value</th><?php endif; ?>
                    <?php if ($canRet): ?><th scope="col" class="text-end d-none d-sm-table-cell print-cell">Retail value</th><?php endif; ?>
                    <?php if ($canPro): ?><th scope="col" class="text-end">Potential profit</th><?php endif; ?></tr></thead>
                <?php foreach ($r['categories'] as $c): ?>
                    <tbody>
                    <tr class="report-group"><th scope="rowgroup"><?= e($c['name']) ?><?= $notes($c) ?></th><?= $cells($c) ?></tr>
                    <?php foreach ($c['subs'] as $s): ?>
                        <tr><th scope="row" class="report-sub"><?= e($s['name']) ?><?= $notes($s) ?></th><?= $cells($s) ?></tr>
                    <?php endforeach; ?>
                    </tbody>
                <?php endforeach; ?>
                <tfoot><tr class="totals-row"><th scope="row">Total<?= $notes($r['total']) ?></th><?= $cells($r['total']) ?></tr></tfoot>
            </table>
        </div>
    <?php endif; ?>
</div>
