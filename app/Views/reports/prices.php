<?php
/** R5 Price Changes. Expects: $r (ReportService::prices) and what ReportPage::show passes. */
use App\Services\PriceService;
?>
<?= App\Core\View::partial('report-head', ['more' => $r['more'], 'note' => null] + compact('title', 'path', 'fields', 'f', 'cats', 'brands', 'business', 'words', 'count')) ?>
<div class="card">
    <?php if ($r['rows'] === []): ?>
        <div class="card-body empty-state"><i class="bi bi-inbox" aria-hidden="true"></i><p>No price changes in this period with these filters.</p></div>
    <?php else: ?>
        <div class="card-header"><p class="report-sum mb-0"><strong><?= e(number_format($r['total'])) ?></strong> price row<?= $r['total'] === 1 ? '' : 's' ?>:
            <?= e(implode(' · ', array_map(static fn ($k, $n) => mb_strtolower(PriceService::SOURCES[$k]) . ' ' . number_format($n), array_keys($r['sources']), $r['sources']))) ?></p></div>
        <div class="table-responsive">
            <table class="table align-middle mb-0 report-table" aria-label="Price changes">
                <thead><tr><th scope="col" class="d-none d-md-table-cell print-cell">Date</th><th scope="col">Item</th><th scope="col" class="text-end d-none d-sm-table-cell print-cell">Capital</th><th scope="col" class="text-end">Retail</th>
                    <th scope="col" class="text-end">Profit/unit</th><th scope="col" class="d-none d-lg-table-cell print-cell">Source and note</th></tr></thead>
                <tbody>
                <?php foreach ($r['rows'] as $p): ?>
                    <?php $when = date('M j, Y', (int) strtotime($p['changed_at'])); $source = PriceService::SOURCES[$p['source']]; ?>
                    <tr>
                        <td class="d-none d-md-table-cell print-cell text-nowrap"><?= e($when) ?></td>
                        <td><span class="item-code"><?= e($p['item_code']) ?></span> <a class="item-link" href="<?= e(url('items/view.php?id=' . $p['item_id'])) ?>"><?= e($p['name']) ?></a>
                            <?php if ((int) $p['is_archived'] === 1): ?><span class="badge badge-archived">Archived</span><?php endif; ?>
                            <span class="cell-note d-md-none print-hide"><?= e($when) ?></span>
                            <span class="cell-note d-sm-none print-hide">Capital <?= price_pair($p['old_capital_price'], $p['new_capital_price'], true) ?></span>
                            <span class="cell-note d-lg-none print-hide"><?= e($source) ?><?= $p['notes'] !== null ? ' · ' . e($p['notes']) : '' ?></span></td>
                        <td class="text-end d-none d-sm-table-cell print-cell"><?= price_pair($p['old_capital_price'], $p['new_capital_price']) ?></td>
                        <td class="text-end"><?= price_pair($p['old_retail_price'], $p['new_retail_price']) ?></td>
                        <td class="text-end"><?= price_pair($p['old_profit'], (string) $p['new_profit'], true) ?></td>
                        <td class="d-none d-lg-table-cell print-cell note-cell"><?= e($source) ?><?php if ($p['notes'] !== null): ?><span class="cell-note"><?= e($p['notes']) ?></span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
