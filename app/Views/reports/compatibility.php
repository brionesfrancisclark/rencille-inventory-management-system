<?php
/** R7 Phone Compatibility. Expects: $models (ReportService::compatibility or null), $without (partsWithoutModel or null). */
$status = static fn (array $i): string => status_badge(stock_status((int) $i['quantity'], (int) $i['level'], (int) ($i['is_archived'] ?? 0) === 1));
$last = null;
?>
<?= App\Core\View::partial('report-head', ['more' => ($models['more'] ?? 0) + ($without['more'] ?? 0), 'note' => 'Only links you registered are listed; nothing is assumed from names.'] + compact('title', 'path', 'fields', 'f', 'cats', 'brands', 'business', 'words', 'count')) ?>
<?php if ($models !== null): ?>
    <div class="card mb-3">
        <div class="card-header"><h2 class="card-title" id="models-title"><i class="bi bi-phone" aria-hidden="true"></i> Models and their registered parts</h2>
            <p class="report-sum mb-0"><?= e(number_format($models['models'])) ?> model<?= $models['models'] === 1 ? '' : 's' ?> · <?= e(number_format($models['links'])) ?> registered link<?= $models['links'] === 1 ? '' : 's' ?> · <?= e(number_format($models['empty'])) ?> without a part</p></div>
        <?php if ($models['rows'] === []): ?>
            <div class="card-body empty-state"><i class="bi bi-inbox" aria-hidden="true"></i><p>No phone models<?= $f['brand'] === null ? ' yet' : ' for this brand' ?>.</p></div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0 report-table" aria-labelledby="models-title">
                    <thead><tr><th scope="col">Model and parts</th><th scope="col" class="d-none d-md-table-cell print-cell">Subcategory</th><th scope="col" class="text-end">On hand</th><th scope="col" class="d-none d-sm-table-cell print-cell">Status</th><th scope="col" class="d-none d-lg-table-cell print-cell">Link note</th></tr></thead>
                    <tbody>
                    <?php foreach ($models['rows'] as $i): ?>
                        <?php if ($last !== $i['model_id']): $last = $i['model_id']; ?>
                            <tr class="report-group"><th scope="colgroup" colspan="5"><a class="item-link" href="<?= e(url('compatibility/index.php?model=' . $i['model_id'])) ?>"><?= e($i['brand_name'] . ' ' . $i['model_name']) ?></a><?php if ($i['other_names'] !== null): ?> <span class="cell-note d-inline"><?= e($i['other_names']) ?></span><?php endif; ?></th></tr>
                        <?php endif; ?>
                        <?php if ($i['item_id'] === null): ?>
                            <tr><td colspan="5" class="report-sub text-body-secondary">No part registered yet.</td></tr>
                        <?php else: ?>
                            <tr><td class="report-sub"><span class="item-code"><?= e($i['item_code']) ?></span> <a class="item-link" href="<?= e(url('items/view.php?id=' . $i['item_id'])) ?>"><?= e($i['name']) ?></a>
                                    <span class="cell-note d-md-none print-hide"><?= e($i['subcategory_name']) ?></span><?php if ($i['notes'] !== null): ?><span class="cell-note d-lg-none print-hide"><?= e($i['notes']) ?></span><?php endif; ?><span class="d-sm-none print-hide"><?= $status($i) ?></span></td>
                                <td class="d-none d-md-table-cell print-cell"><?= e($i['subcategory_name']) ?></td><td class="text-end text-nowrap"><?= e(number_format((int) $i['quantity'])) ?> <?= e($i['unit']) ?></td>
                                <td class="d-none d-sm-table-cell print-cell"><?= $status($i) ?></td><td class="d-none d-lg-table-cell print-cell note-cell"><?= e($i['notes'] ?? '') ?></td></tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>
<?php if ($without !== null): ?>
    <div class="card">
        <div class="card-header"><h2 class="card-title" id="without-title"><i class="bi bi-question-circle" aria-hidden="true"></i> Cellphone parts with no model registered yet</h2>
            <p class="report-sum mb-0"><?= e(number_format($without['total'])) ?> part<?= $without['total'] === 1 ? '' : 's' ?> of all brands. Open a part to link it to its models.</p></div>
        <?php if ($without['rows'] === []): ?>
            <div class="card-body empty-state"><i class="bi bi-check-circle" aria-hidden="true"></i><p>Every active cellphone part has at least one registered model.</p></div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0 report-table" aria-labelledby="without-title">
                    <thead><tr><th scope="col">Item</th><th scope="col" class="d-none d-md-table-cell print-cell">Subcategory</th><th scope="col" class="text-end">On hand</th><th scope="col" class="d-none d-sm-table-cell print-cell">Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($without['rows'] as $i): ?>
                        <tr><td><span class="item-code"><?= e($i['item_code']) ?></span> <a class="item-link" href="<?= e(url('items/view.php?id=' . $i['id'])) ?>"><?= e($i['name']) ?></a><span class="cell-note d-md-none print-hide"><?= e($i['subcategory_name']) ?></span></td>
                            <td class="d-none d-md-table-cell print-cell"><?= e($i['subcategory_name']) ?></td><td class="text-end text-nowrap"><?= e(number_format((int) $i['quantity'])) ?> <?= e($i['unit']) ?></td><td class="d-none d-sm-table-cell print-cell"><?= $status($i) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>
