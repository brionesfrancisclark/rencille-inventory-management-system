<?php
/** R4 Stock Movements. Expects: $r (ReportService::movements) and what ReportPage::show passes. */
use App\Core\Money;
use App\Services\InventoryService;

$day = static fn (string $d): string => date('M j, Y', (int) strtotime($d));
$t = $r['total'];
$net = $t['units_in'] - $t['units_out'];
$sign = static fn (int $n): string => ($n > 0 ? '+' : ($n < 0 ? Money::MINUS : '')) . number_format(abs($n));
$canCap = can('capital.view');   // unit cost (update 0004)
$canRet = can('retail_price.view');   // price charged
?>
<?= App\Core\View::partial('report-head', ['more' => $r['more'], 'note' => null] + compact('title', 'path', 'fields', 'f', 'cats', 'brands', 'business', 'words', 'count')) ?>
<?php if ($r['rows'] === []): ?>
    <div class="card"><div class="card-body empty-state"><i class="bi bi-inbox" aria-hidden="true"></i><p>No stock movements in this period with these filters.</p></div></div>
<?php else: ?>
    <div class="card mb-3 report-totals">
        <div class="card-header"><h2 class="card-title" id="sum-title"><i class="bi bi-calculator" aria-hidden="true"></i> Totals</h2></div>
        <div class="table-responsive">
            <table class="table align-middle mb-0 report-table" aria-labelledby="sum-title">
                <thead><tr><th scope="col">Type and reason</th><th scope="col" class="text-end">Movements</th><th scope="col" class="text-end">Units in</th><th scope="col" class="text-end">Units out</th></tr></thead>
                <tbody>
                <?php foreach ($r['groups'] as $g): ?>
                    <tr><th scope="row"><?= e(InventoryService::TYPES[$g['type']]) ?> <span class="cell-note d-inline">· <?= e(mb_strtolower(InventoryService::reasonLabel($g['reason']))) ?></span></th>
                        <td class="text-end"><?= e(number_format($g['movements'])) ?></td><td class="text-end"><?= $g['units_in'] === 0 ? '—' : e(number_format($g['units_in'])) ?></td><td class="text-end"><?= $g['units_out'] === 0 ? '—' : e(number_format($g['units_out'])) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr class="totals-row"><th scope="row">Total <span class="cell-note d-inline">· net change <?= e($sign($net)) ?> units</span></th>
                    <td class="text-end"><?= e(number_format($t['movements'])) ?></td><td class="text-end"><?= e(number_format($t['units_in'])) ?></td><td class="text-end"><?= e(number_format($t['units_out'])) ?></td></tr></tfoot>
            </table>
        </div>
    </div>
    <div class="card">
        <div class="card-header"><h2 class="card-title" id="list-title"><i class="bi bi-arrow-left-right" aria-hidden="true"></i> Movements, by date</h2></div>
        <div class="table-responsive">
            <table class="table align-middle mb-0 report-table" aria-labelledby="list-title">
                <thead><tr><th scope="col" class="d-none d-md-table-cell print-cell">Date</th><th scope="col">Item</th><th scope="col" class="d-none d-sm-table-cell print-cell">Movement</th><th scope="col" class="text-end">Change</th>
                    <th scope="col" class="text-end d-none d-lg-table-cell print-cell">Before</th><th scope="col" class="text-end">After</th><?php if ($canCap): ?><th scope="col" class="text-end d-none d-lg-table-cell print-cell">Unit cost</th><?php endif; ?>
                    <?php if ($canRet): ?><th scope="col" class="text-end d-none d-lg-table-cell print-cell">Price charged</th><?php endif; ?><th scope="col" class="d-none d-xl-table-cell print-cell">Reference and notes</th></tr></thead>
                <tbody>
                <?php foreach ($r['rows'] as $m): ?>
                    <?php $chg = (int) $m['quantity_change']; $type = InventoryService::TYPES[$m['movement_type']]; $reason = InventoryService::reasonLabel($m['reason']); ?>
                    <tr>
                        <td class="d-none d-md-table-cell print-cell text-nowrap"><?= e($day($m['movement_date'])) ?></td>
                        <td><span class="item-code"><?= e($m['item_code']) ?></span> <?= item_link($m['item_id'], $m['name']) ?>
                            <?php if ((int) $m['is_archived'] === 1): ?><span class="badge badge-archived">Archived</span><?php endif; ?>
                            <span class="cell-note d-md-none print-hide"><?= e($day($m['movement_date'])) ?></span><span class="cell-note d-sm-none print-hide"><?= e($type) ?> · <?= e(mb_strtolower($reason)) ?></span>
                            <?php if ($m['reference'] !== null || $m['notes'] !== null): ?><span class="cell-note d-xl-none print-hide"><?= e(implode(' · ', array_filter([$m['reference'], $m['notes']], static fn ($x) => $x !== null))) ?></span><?php endif; ?></td>
                        <td class="d-none d-sm-table-cell print-cell"><?= e($type) ?><span class="cell-note"><?= e($reason) ?></span></td>
                        <td class="text-end text-nowrap <?= $chg < 0 ? 'qty-minus' : 'qty-plus' ?>"><?= e($sign($chg)) ?></td>
                        <td class="text-end d-none d-lg-table-cell print-cell"><?= e(number_format((int) $m['quantity_before'])) ?></td>
                        <td class="text-end"><?= e(number_format((int) $m['quantity_after'])) ?></td>
                        <?php if ($canCap): ?><td class="text-end text-nowrap d-none d-lg-table-cell print-cell"><?= e(peso($m['unit_cost'])) ?></td><?php endif; ?>
                        <?php if ($canRet): ?><td class="text-end text-nowrap d-none d-lg-table-cell print-cell"><?= $m['unit_price'] === null ? '—' : e(peso($m['unit_price'])) ?></td><?php endif; ?>
                        <td class="d-none d-xl-table-cell print-cell note-cell"><?= e($m['reference'] ?? '') ?><?php if ($m['notes'] !== null): ?><span class="cell-note"><?= e($m['notes']) ?></span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>
