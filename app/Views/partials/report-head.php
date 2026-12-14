<?php
/**
 * The top of every report (docs/PLAN.md M14, D10): the print header (business name, title, filters in words, print date),
 * the filter form and notices. Expects: $title, $path, $fields, $f, $cats, $brands, $business, $words, $count, $more
 * (rows left out, see ReportService::ROW_LIMIT) and $note (or null: a line printed under the title).
 */
use App\Core\ReportPage;
use App\Services\InventoryService;
use App\Services\PriceService;
use App\Services\ReportService;

$select = static function (string $name, string $label, array $choices, ?string $value, string $any = 'All') : string {
    $h = '<div class="col-6 col-md-4 col-lg-auto"><label class="form-label" for="f-' . e($name) . '">' . e($label) . '</label>'
        . '<select class="form-select" id="f-' . e($name) . '" name="' . e($name) . '"><option value="">' . e($any) . '</option>';
    foreach ($choices as $k => $text) {
        $h .= '<option value="' . e($k) . '"' . ((string) $k === (string) $value ? ' selected' : '') . '>' . e($text) . '</option>';
    }
    return $h . '</select></div>';
};
$reasons = [];
foreach (InventoryService::REASONS as $list) {
    $reasons += $list;
}
?>
<div class="print-header d-none d-print-block">
    <p class="print-business"><?= e($business) ?></p>
    <p class="print-title"><?= e($title) ?></p>
    <?php if ($note !== null): ?><p class="print-meta"><?= e($note) ?></p><?php endif; ?>
    <p class="print-meta">Filters: <?= e($words === [] ? 'none' : implode(' · ', $words)) ?></p>
    <p class="print-meta">Printed <?= e(date('M j, Y g:i A')) ?> · <?= e($count) ?></p>
</div>

<form class="card filter-bar mb-3" method="get" action="<?= e(url($path)) ?>" aria-label="Filter the report">
    <div class="card-body">
        <div class="row g-2 align-items-end">
            <?php foreach ($fields as $field): ?>
                <?php if ($field === 'from-to'): ?>
                    <?php foreach (['from' => 'From', 'to' => 'To'] as $k => $label): ?>
                        <div class="col-6 col-md-4 col-lg-auto">
                            <label class="form-label" for="f-<?= e($k) ?>"><?= e($label) ?></label>
                            <input class="form-control" id="f-<?= e($k) ?>" name="<?= e($k) ?>" type="date" min="2000-01-01" max="2099-12-31" value="<?= e($f[$k]) ?>">
                        </div>
                    <?php endforeach; ?>
                <?php elseif ($field === 'category'): ?>
                    <div class="col-6 col-md-4 col-lg-2">
                        <label class="form-label" for="f-category">Category</label>
                        <select class="form-select" id="f-category" name="category" data-filter-category>
                            <option value="">All</option>
                            <?php foreach ($cats as $c): ?>
                                <option value="<?= e($c['id']) ?>"<?= $f['category'] === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?><?= (int) $c['is_active'] === 1 ? '' : ' (inactive)' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-4 col-lg-2">
                        <label class="form-label" for="f-subcategory">Subcategory</label>
                        <select class="form-select" id="f-subcategory" name="subcategory" data-filter-subcategory>
                            <option value="">All</option>
                            <?php foreach ($cats as $c): ?>
                                <optgroup label="<?= e($c['name']) ?>" data-category="<?= e($c['id']) ?>">
                                    <?php foreach ($c['subcategories'] as $s): ?>
                                        <option value="<?= e($s['id']) ?>"<?= $f['subcategory'] === (int) $s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?><?= (int) $s['is_active'] === 1 ? '' : ' (inactive)' ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php else: ?>
                    <?= match ($field) {
                        'type' => $select('type', 'Type', InventoryService::TYPES, $f['type']),
                        'reason' => $select('reason', 'Reason', $reasons, $f['reason']),
                        'priced' => $select('reason', 'Reason', array_intersect_key($reasons, array_flip(InventoryService::PRICED)), $f['reason'], 'Sold and used in repair'),
                        'source' => $select('source', 'Source', PriceService::SOURCES, $f['source']),
                        'status' => $path === 'reports/reorder.php'
                            ? $select('status', 'Stock', array_diff_key(ReportPage::STATUS, ['ok' => 1]), $f['status'], 'Low and out of stock')
                            : $select('status', 'Stock', ReportPage::STATUS, $f['status'], 'Any'),
                        'brand' => $select('brand', 'Brand', array_column($brands, 'name', 'id'), $f['brand'] === null ? '' : (string) $f['brand']),
                        'show' => $select('show', 'Show', ReportPage::SHOW, $f['show'], 'Everything'),
                    } ?>
                <?php endif; ?>
            <?php endforeach; ?>
            <div class="col-12 col-sm-6 col-md-4 col-lg-auto d-flex gap-2">
                <button class="btn btn-primary flex-fill" type="submit"><i class="bi bi-funnel" aria-hidden="true"></i> Apply</button>
                <a class="btn btn-outline-secondary flex-fill" href="<?= e(url($path)) ?>">Clear</a>
            </div>
        </div>
        <?php if (in_array('from-to', $fields, true)): ?>
            <p class="form-text mb-0 mt-2">Opens with this month. Empty both dates for all dates.</p>
        <?php endif; ?>
    </div>
</form>
<?php if (($f['notice'] ?? null) !== null): ?>
    <div class="alert alert-warning" role="status"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <?= e($f['notice']) ?></div>
<?php endif; ?>
<?php if ($more > 0): ?>
    <div class="alert alert-warning report-more" role="status"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
        Only the first <?= e(number_format(ReportService::ROW_LIMIT)) ?> rows are listed and printed; <?= e(number_format($more)) ?> more are left out.
        The totals cover all of them. Use the filters to see every row.</div>
<?php endif; ?>
