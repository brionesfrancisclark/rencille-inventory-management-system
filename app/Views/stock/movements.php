<?php
/**
 * Movement History (docs/PLAN.md M11, Section 10): filter bar, table, pages, print button; the printout has the business
 * name, the filters and the print date in its header (D10). Each row shows the stock before → after it. Expects: $f
 * (InventoryService::filters), $r (InventoryService::history), $forItem (the item the list is limited to, or null),
 * $cats (CategoryService::filterChoices), $business (business name).
 */
use App\Core\Money;
use App\Services\InventoryService;

$pager = $r['pager'];
$defaults = InventoryService::filters([]);
$base = array_filter($f, static fn ($v, $k) => !in_array($k, ['page', 'notice'], true) && $v !== $defaults[$k], ARRAY_FILTER_USE_BOTH);
$filtered = array_diff_key($base, ['per_page' => 1]) !== [];
$when = static fn (string $dt): string => date('M j, Y g:i A', strtotime($dt));
$day = static fn (string $d): string => date('M j, Y', strtotime($d));
$canItems = can('items.view');
$canCap = can('capital.view');
$canRet = can('retail_price.view');
$catName = null;
$subName = null;
foreach ($cats as $c) {
    if ($f['category'] === (int) $c['id']) {
        $catName = $c['name'];
    }
    foreach ($c['subcategories'] as $s) {
        if ($f['subcategory'] === (int) $s['id']) {
            $subName = $c['name'] . ' › ' . $s['name'];
        }
    }
}
$summary = array_values(array_filter([
    $forItem !== null ? 'Item ' . $forItem['item_code'] . ' ' . $forItem['name'] : ($f['item'] !== null ? 'Item #' . $f['item'] . ' (not found)' : null),
    $f['q'] !== '' ? 'Search "' . $f['q'] . '"' : null,
    $catName !== null ? 'Category ' . $catName : null,
    $subName !== null ? 'Subcategory ' . $subName : null,
    $f['type'] !== '' ? 'Type: ' . InventoryService::TYPES[$f['type']] : null,
    $f['reason'] !== '' ? 'Reason: ' . InventoryService::reasonLabel($f['reason']) : null,
    $f['from'] !== '' || $f['to'] !== '' ? 'Dates ' . ($f['from'] !== '' ? $day($f['from']) : 'start') . ' – ' . ($f['to'] !== '' ? $day($f['to']) : 'today') : null,
]));
// The reason filter: each type's own reasons, then "Other" (used by Stock in, Stock out and Adjustment).
$reasonGroups = [];
foreach (InventoryService::REASONS as $type => $reasons) {
    $reasonGroups[InventoryService::TYPES[$type]] = array_diff_key($reasons, ['other' => 1]);
}
$reasonGroups['Any type'] = ['other' => 'Other'];
$signed = static fn (int $c): string => ($c > 0 ? '+' : Money::MINUS) . number_format(abs($c));
?>
<div class="print-header d-none d-print-block">
    <p class="print-business"><?= e($business) ?></p>
    <p class="print-title">Movement History</p>
    <p class="print-meta">Filters: <?= e($summary === [] ? 'none (all stock movements)' : implode(' · ', $summary)) ?></p>
    <p class="print-meta">Printed <?= e(date('M j, Y g:i A')) ?> · <?= e(number_format($pager->total)) ?> movement<?= $pager->total === 1 ? '' : 's' ?><?= $pager->pages > 1 ? ' · page ' . e($pager->page) . ' of ' . e($pager->pages) . ' (rows ' . e(number_format($pager->from())) . '–' . e(number_format($pager->to())) . ')' : '' ?></p>
</div>

<form class="card filter-bar mb-3" method="get" action="<?= e(url('stock/movements.php')) ?>" role="search" aria-label="Filter movement history">
    <div class="card-body">
        <?php if ($f['item'] !== null): ?>
            <input type="hidden" name="item" value="<?= e($f['item']) ?>">
            <p class="filter-chip mb-2">
                <i class="bi bi-funnel" aria-hidden="true"></i>
                <?php if ($forItem !== null): ?>
                    Only <span class="code-chip"><?= e($forItem['item_code']) ?></span> <?php if ($canItems): ?><a class="item-link" href="<?= e(url('items/view.php?id=' . $forItem['id'])) ?>"><?= e($forItem['name']) ?></a><?php else: ?><span class="item-link"><?= e($forItem['name']) ?></span><?php endif; ?>
                <?php else: ?>
                    Only item #<?= e($f['item']) ?> — this item does not exist (any more).
                <?php endif; ?>
                <a class="ms-1" href="<?= e(url('stock/movements.php') . query_with($base, ['item' => null])) ?>">Show all items</a>
            </p>
        <?php endif; ?>
        <div class="row g-2 align-items-end">
            <div class="col-12 col-lg-3 col-xxl-2">
                <label class="form-label" for="f-q">Item</label>
                <input class="form-control" id="f-q" name="q" type="search" maxlength="100" value="<?= e($f['q']) ?>" placeholder="Code or name…">
            </div>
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
            <div class="col-6 col-md-4 col-lg-2">
                <label class="form-label" for="f-type">Type</label>
                <select class="form-select" id="f-type" name="type">
                    <option value="">All</option>
                    <?php foreach (InventoryService::TYPES as $k => $label): ?>
                        <option value="<?= e($k) ?>"<?= $f['type'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4 col-lg-3 col-xxl-2">
                <label class="form-label" for="f-reason">Reason</label>
                <select class="form-select" id="f-reason" name="reason">
                    <option value="">All</option>
                    <?php foreach ($reasonGroups as $group => $reasons): ?>
                        <optgroup label="<?= e($group) ?>">
                            <?php foreach ($reasons as $k => $label): ?>
                                <option value="<?= e($k) ?>"<?= $f['reason'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4 col-lg-auto">
                <label class="form-label" for="f-from">From</label>
                <input class="form-control" id="f-from" name="from" type="date" min="2000-01-01" max="2099-12-31" value="<?= e($f['from']) ?>">
            </div>
            <div class="col-6 col-md-4 col-lg-auto">
                <label class="form-label" for="f-to">To</label>
                <input class="form-control" id="f-to" name="to" type="date" min="2000-01-01" max="2099-12-31" value="<?= e($f['to']) ?>">
            </div>
            <div class="col-6 col-md-4 col-lg-1">
                <label class="form-label" for="f-per">Per page</label>
                <select class="form-select" id="f-per" name="per_page">
                    <?php foreach (InventoryService::PER_PAGE as $n): ?>
                        <option value="<?= e($n) ?>"<?= $f['per_page'] === $n ? ' selected' : '' ?>><?= e($n) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4 col-lg-auto d-flex gap-2">
                <button class="btn btn-primary flex-fill" type="submit"><i class="bi bi-funnel" aria-hidden="true"></i> Apply</button>
                <?php if ($base !== []): ?>
                    <a class="btn btn-outline-secondary flex-fill" href="<?= e(url('stock/movements.php')) ?>">Clear</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</form>

<?php if ($f['notice'] !== null): ?>
    <div class="alert alert-warning" role="status"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <?= e($f['notice']) ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h2 class="card-title" id="list-title"><i class="bi bi-clock-history" aria-hidden="true"></i>
            <?= e(number_format($pager->total)) ?> movement<?= $pager->total === 1 ? '' : 's' ?><?= $filtered ? ' found' : '' ?>
        </h2>
        <?php if ($pager->total > 0): ?>
            <span class="text-body-secondary small">Showing <?= e(number_format($pager->from())) ?>–<?= e(number_format($pager->to())) ?>, latest recorded first</span>
        <?php endif; ?>
    </div>
    <?php if ($r['rows'] === []): ?>
        <div class="card-body empty-state">
            <i class="bi bi-inbox" aria-hidden="true"></i>
            <?php if ($filtered): ?>
                <p>No stock movements match these filters. <a href="<?= e(url('stock/movements.php')) ?>">Show all</a></p>
            <?php else: ?>
                <p>No stock movements yet — opening stock, stock in, stock out and adjustments appear here.</p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 history-table movement-table" aria-labelledby="list-title">
                <thead>
                <tr>
                    <th scope="col" class="d-none d-lg-table-cell print-cell">Date</th>
                    <th scope="col">Item</th>
                    <th scope="col" class="d-none d-md-table-cell print-cell">Movement</th>
                    <th scope="col" class="text-end">Change</th>
                    <th scope="col" class="text-end d-none d-sm-table-cell print-cell">Before</th>
                    <th scope="col" class="text-end">After</th>
                    <?php if ($canCap): ?><th scope="col" class="text-end d-none d-xl-table-cell print-cell">Unit cost</th><?php endif; ?>
                    <?php if ($canRet): ?><th scope="col" class="text-end d-none d-xl-table-cell print-cell">Price charged</th><?php endif; ?>
                    <th scope="col" class="d-none d-xxl-table-cell print-cell">Reference and notes</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($r['rows'] as $m): ?>
                    <?php
                    $chg = (int) $m['quantity_change'];
                    $type = InventoryService::TYPES[$m['movement_type']] ?? $m['movement_type'];
                    $reason = InventoryService::reasonLabel($m['reason']);
                    // under the item while their columns are hidden: amounts below 1200 px, reference and notes below 1400 px
                    // money only with the matching permission (capital.view, retail_price.view)
                    $amounts = implode(' · ', array_filter([
                        $canCap ? 'cost ' . peso($m['unit_cost']) : '',
                        $canRet && $m['unit_price'] !== null ? 'charged ' . peso($m['unit_price']) : '',
                    ], static fn ($v) => $v !== ''));
                    $texts = implode(' · ', array_filter([$m['reference'], $m['notes']], static fn ($v) => $v !== null));
                    ?>
                    <tr>
                        <td class="d-none d-lg-table-cell print-cell text-nowrap"><?= e($day($m['movement_date'])) ?>
                            <span class="cell-note">recorded <?= e($when($m['created_at'])) ?></span><span class="cell-note">by <?= e($m['user_name']) ?></span></td>
                        <td>
                            <span class="item-code"><?= e($m['item_code']) ?></span>
                            <?php if ($canItems): ?><a class="item-link" href="<?= e(url('items/view.php?id=' . $m['item_id'])) ?>"><?= e($m['name']) ?></a><?php else: ?><span class="item-link"><?= e($m['name']) ?></span><?php endif; ?>
                            <?php if ((int) $m['is_archived'] === 1): ?><span class="badge badge-archived">Archived</span><?php endif; ?>
                            <span class="cell-note"><?= e($m['category_name']) ?> › <?= e($m['subcategory_name']) ?></span>
                            <span class="cell-note d-lg-none print-hide"><?= e($day($m['movement_date'])) ?> · by <?= e($m['user_name']) ?></span>
                            <span class="cell-note d-md-none print-hide"><strong><?= e($type) ?></strong> · <?= e(mb_strtolower($reason)) ?><span class="d-sm-none"> · before <?= e(number_format((int) $m['quantity_before'])) ?></span></span>
                            <?php if ($amounts !== ''): ?><span class="cell-note d-xl-none print-hide movement-extra"><?= e($amounts) ?></span><?php endif; ?>
                            <?php if ($texts !== ''): ?><span class="cell-note d-xxl-none print-hide movement-extra"><?= e($texts) ?></span><?php endif; ?>
                        </td>
                        <td class="d-none d-md-table-cell print-cell"><span class="source-label"><?= e($type) ?></span><span class="cell-note"><?= e($reason) ?></span></td>
                        <td class="text-end text-nowrap <?= $chg < 0 ? 'qty-minus' : 'qty-plus' ?>"><?= e($signed($chg)) ?></td>
                        <td class="text-end d-none d-sm-table-cell print-cell"><?= e(number_format((int) $m['quantity_before'])) ?></td>
                        <td class="text-end"><strong><?= e(number_format((int) $m['quantity_after'])) ?></strong><span class="cell-note"><?= e($m['unit']) ?></span></td>
                        <?php if ($canCap): ?><td class="text-end text-nowrap d-none d-xl-table-cell print-cell"><?= e(peso($m['unit_cost'])) ?></td><?php endif; ?>
                        <?php if ($canRet): ?><td class="text-end text-nowrap d-none d-xl-table-cell print-cell"><?= $m['unit_price'] === null ? '<span class="text-body-secondary">—</span>' : e(peso($m['unit_price'])) ?></td><?php endif; ?>
                        <td class="d-none d-xxl-table-cell print-cell note-cell">
                            <?php if ($m['reference'] === null && $m['notes'] === null): ?><span class="text-body-secondary">—</span><?php endif; ?>
                            <?php if ($m['reference'] !== null): ?><span class="d-block"><i class="bi bi-hash" aria-hidden="true"></i><?= e($m['reference']) ?></span><?php endif; ?>
                            <?php if ($m['notes'] !== null): ?><span class="cell-note"><?= e($m['notes']) ?></span><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pager->pages > 1): ?>
            <div class="card-footer d-flex justify-content-center">
                <?= App\Core\View::partial('pagination', ['pager' => $pager, 'base' => $base, 'path' => 'stock/movements.php', 'label' => 'Movement history']) ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
