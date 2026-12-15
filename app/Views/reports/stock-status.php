<?php
/** R2 Stock Status. Expects: $r (ReportService::stock) and what ReportPage::show passes. */
$n = $r['counts'];
?>
<?= App\Core\View::partial('report-head', ['more' => $r['more'], 'note' => null] + compact('title', 'path', 'fields', 'f', 'cats', 'brands', 'business', 'words', 'count')) ?>
<div class="card">
    <div class="card-header"><p class="report-sum mb-0"><strong><?= e(number_format($n['items'])) ?></strong> item<?= $n['items'] === 1 ? '' : 's' ?> · <?= e(number_format($n['units'])) ?> units
        · <?= e(number_format($n['ok'])) ?> in stock · <?= e(number_format($n['low'])) ?> low · <?= e(number_format($n['out'])) ?> out of stock</p></div>
    <?php if ($r['rows'] === []): ?>
        <div class="card-body empty-state"><i class="bi bi-inbox" aria-hidden="true"></i><p>No items<?= $words === [] ? ' yet' : ' match these filters' ?>.</p></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle mb-0 report-table" aria-label="Stock status">
                <thead><tr><th scope="col">Item</th><th scope="col" class="d-none d-md-table-cell print-cell">Category</th><th scope="col" class="text-end">On hand</th><th scope="col" class="text-end d-none d-sm-table-cell print-cell">Low level</th><th scope="col">Status</th></tr></thead>
                <tbody>
                <?php foreach ($r['rows'] as $i): ?>
                    <tr>
                        <td><div class="item-cell"><?= item_image($i, 'item-thumb item-thumb-sm') ?><div class="item-cell-text"><span class="item-code"><?= e($i['item_code']) ?></span> <a class="item-link" href="<?= e(url('items/view.php?id=' . $i['id'])) ?>"><?= e($i['name']) ?></a>
                            <?php if ($i['brand'] !== null || $i['model_number'] !== null): ?><span class="cell-note"><?= e(implode(' · ', array_filter([$i['brand'], $i['model_number']], static fn ($x) => $x !== null))) ?></span><?php endif; ?>
                            <span class="cell-note d-md-none print-hide"><?= e($i['category_name']) ?> › <?= e($i['subcategory_name']) ?></span></div></div></td>
                        <td class="d-none d-md-table-cell print-cell"><?= e($i['category_name']) ?> <span class="cell-note">› <?= e($i['subcategory_name']) ?></span></td>
                        <td class="text-end text-nowrap"><?= e(number_format((int) $i['quantity'])) ?> <?= e($i['unit']) ?></td>
                        <td class="text-end d-none d-sm-table-cell print-cell"><?= e(number_format((int) $i['level'])) ?><?= (int) $i['default_level'] === 1 ? '<span class="cell-note">default</span>' : '' ?></td>
                        <td><?= status_badge(stock_status((int) $i['quantity'], (int) $i['level'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
