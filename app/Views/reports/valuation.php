<?php
/** R1 Inventory Valuation. Expects: $r (ReportService::valuationByCategory) and what ReportPage::show passes. */
$cells = static function (array $v): string {
    return '<td class="text-end d-none d-sm-table-cell print-cell">' . e(number_format($v['items'])) . '</td>'
        . '<td class="text-end">' . e(number_format($v['units'])) . '</td>'
        . '<td class="text-end text-nowrap d-none d-md-table-cell print-cell">' . e(peso($v['capital'])) . '</td>'
        . '<td class="text-end text-nowrap d-none d-sm-table-cell print-cell">' . e(peso($v['retail'])) . '</td>'
        . '<td class="text-end text-nowrap' . (str_starts_with($v['profit'], '-') ? ' money-negative' : '') . '">' . e(peso($v['profit'])) . '</td>';
};
$notes = static fn (array $v): string => '<span class="cell-note d-md-none print-hide">Capital ' . e(peso($v['capital'])) . '<span class="d-sm-none"> · retail ' . e(peso($v['retail'])) . '</span></span>';
?>
<?= App\Core\View::partial('report-head', ['more' => 0, 'note' => 'Active items on hand. Potential profit = retail value minus capital value.'] + compact('title', 'path', 'fields', 'f', 'cats', 'brands', 'business', 'words', 'count')) ?>
<div class="card">
    <?php if ($r['categories'] === []): ?>
        <div class="card-body empty-state"><i class="bi bi-inbox" aria-hidden="true"></i><p>No items to value<?= $words === [] ? ' yet' : ' with these filters' ?>.</p></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle mb-0 report-table" aria-label="Inventory valuation">
                <thead><tr><th scope="col">Category</th><th scope="col" class="text-end d-none d-sm-table-cell print-cell">Items</th><th scope="col" class="text-end">Units</th>
                    <th scope="col" class="text-end d-none d-md-table-cell print-cell">Capital value</th><th scope="col" class="text-end d-none d-sm-table-cell print-cell">Retail value</th>
                    <th scope="col" class="text-end">Potential profit</th></tr></thead>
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
