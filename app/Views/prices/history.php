<?php
/**
 * Price History (docs/PLAN.md M12, Section 10): filter bar, table, pages, print button; the printout has the business
 * name, the filters and the print date in its header (D10). Expects: $f (PriceService::filters), $r
 * (PriceService::history), $forItem (the item the list is limited to, or null), $cats (CategoryService::filterChoices),
 * $business (business name).
 */
use App\Services\PriceService;

$pager = $r['pager'];
$defaults = PriceService::filters([]);
$base = array_filter($f, static fn ($v, $k) => !in_array($k, ['page', 'notice'], true) && $v !== $defaults[$k], ARRAY_FILTER_USE_BOTH);
$filtered = array_diff_key($base, ['per_page' => 1]) !== [];
$when = static fn (string $dt): string => date('M j, Y g:i A', strtotime($dt));
$day = static fn (string $d): string => date('M j, Y', strtotime($d));
// each money column only with its permission (capital.view, retail_price.view, profit.view)
$canItems = can('items.view');
$canCap = can('capital.view');
$canRet = can('retail_price.view');
$canPro = can('profit.view');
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
    $f['source'] !== '' ? 'Source: ' . PriceService::SOURCES[$f['source']] : null,
    $f['from'] !== '' || $f['to'] !== '' ? 'Dates ' . ($f['from'] !== '' ? $day($f['from']) : 'start') . ' – ' . ($f['to'] !== '' ? $day($f['to']) : 'today') : null,
]));
?>
<div class="print-header d-none d-print-block">
    <p class="print-business"><?= e($business) ?></p>
    <p class="print-title">Price History</p>
    <p class="print-meta">Filters: <?= e($summary === [] ? 'none (all price changes)' : implode(' · ', $summary)) ?></p>
    <p class="print-meta">Printed <?= e(date('M j, Y g:i A')) ?> · <?= e(number_format($pager->total)) ?> row<?= $pager->total === 1 ? '' : 's' ?><?= $pager->pages > 1 ? ' · page ' . e($pager->page) . ' of ' . e($pager->pages) . ' (rows ' . e(number_format($pager->from())) . '–' . e(number_format($pager->to())) . ')' : '' ?></p>
</div>

<form class="card filter-bar mb-3" method="get" action="<?= e(url('prices/history.php')) ?>" role="search" aria-label="Filter price history">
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
                <a class="ms-1" href="<?= e(url('prices/history.php') . query_with($base, ['item' => null])) ?>">Show all items</a>
            </p>
        <?php endif; ?>
        <div class="row g-2 align-items-end">
            <div class="col-12 col-lg-3">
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
            <div class="col-12 col-md-4 col-lg-2">
                <label class="form-label" for="f-source">Source</label>
                <select class="form-select" id="f-source" name="source">
                    <option value="">All</option>
                    <?php foreach (PriceService::SOURCES as $k => $label): ?>
                        <option value="<?= e($k) ?>"<?= $f['source'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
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
                    <?php foreach (PriceService::PER_PAGE as $n): ?>
                        <option value="<?= e($n) ?>"<?= $f['per_page'] === $n ? ' selected' : '' ?>><?= e($n) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4 col-lg-auto d-flex gap-2">
                <button class="btn btn-primary flex-fill" type="submit"><i class="bi bi-funnel" aria-hidden="true"></i> Apply</button>
                <?php if ($base !== []): ?>
                    <a class="btn btn-outline-secondary flex-fill" href="<?= e(url('prices/history.php')) ?>">Clear</a>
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
        <h2 class="card-title" id="list-title"><i class="bi bi-graph-up-arrow" aria-hidden="true"></i>
            <?= e(number_format($pager->total)) ?> price row<?= $pager->total === 1 ? '' : 's' ?><?= $filtered ? ' found' : '' ?>
        </h2>
        <?php if ($pager->total > 0): ?>
            <span class="text-body-secondary small">Showing <?= e(number_format($pager->from())) ?>–<?= e(number_format($pager->to())) ?>, newest first</span>
        <?php endif; ?>
    </div>
    <?php if ($r['rows'] === []): ?>
        <div class="card-body empty-state">
            <i class="bi bi-inbox" aria-hidden="true"></i>
            <?php if ($filtered): ?>
                <p>No price changes match these filters. <a href="<?= e(url('prices/history.php')) ?>">Show all</a></p>
            <?php else: ?>
                <p>No prices recorded yet — every item's first prices appear here when it is added.</p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 history-table" aria-labelledby="list-title">
                <thead>
                <tr>
                    <th scope="col" class="d-none d-lg-table-cell print-cell">Date</th>
                    <th scope="col">Item</th>
                    <?php if ($canCap): ?><th scope="col" class="text-end d-none d-sm-table-cell print-cell">Capital</th><?php endif; ?>
                    <?php if ($canRet): ?><th scope="col" class="text-end">Retail</th><?php endif; ?>
                    <?php if ($canPro): ?><th scope="col" class="text-end">Profit/unit</th><?php endif; ?>
                    <th scope="col" class="d-none d-md-table-cell print-cell">Source and note</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($r['rows'] as $p): ?>
                    <?php $source = PriceService::SOURCES[$p['source']] ?? $p['source']; ?>
                    <tr>
                        <td class="d-none d-lg-table-cell print-cell text-nowrap"><?= e($when($p['changed_at'])) ?><span class="cell-note">by <?= e($p['user_name']) ?></span></td>
                        <td>
                            <span class="item-code"><?= e($p['item_code']) ?></span>
                            <?php if ($canItems): ?><a class="item-link" href="<?= e(url('items/view.php?id=' . $p['item_id'])) ?>"><?= e($p['name']) ?></a><?php else: ?><span class="item-link"><?= e($p['name']) ?></span><?php endif; ?>
                            <?php if ((int) $p['is_archived'] === 1): ?><span class="badge badge-archived">Archived</span><?php endif; ?>
                            <span class="cell-note"><?= e($p['category_name']) ?> › <?= e($p['subcategory_name']) ?></span>
                            <span class="cell-note d-lg-none print-hide"><?= e($when($p['changed_at'])) ?> · by <?= e($p['user_name']) ?></span>
                            <?php if ($canCap): ?><span class="cell-note d-sm-none print-hide">Capital <?= price_pair($p['old_capital_price'], $p['new_capital_price'], false, true) ?></span><?php endif; ?>
                            <span class="cell-note d-md-none print-hide"><?= e($source) ?><?= $p['notes'] !== null ? ' · ' . e($p['notes']) : '' ?></span>
                        </td>
                        <?php if ($canCap): ?><td class="text-end d-none d-sm-table-cell print-cell"><?= price_pair($p['old_capital_price'], $p['new_capital_price']) ?></td><?php endif; ?>
                        <?php if ($canRet): ?><td class="text-end"><?= price_pair($p['old_retail_price'], $p['new_retail_price']) ?></td><?php endif; ?>
                        <?php if ($canPro): ?><td class="text-end"><?= price_pair($p['old_profit'], (string) $p['new_profit'], true) ?></td><?php endif; ?>
                        <td class="d-none d-md-table-cell print-cell note-cell">
                            <span class="source-label source-<?= e($p['source']) ?>"><?= e($source) ?></span>
                            <?php if ($p['notes'] !== null): ?><span class="cell-note"><?= e($p['notes']) ?></span><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pager->pages > 1): ?>
            <div class="card-footer d-flex justify-content-center">
                <?= App\Core\View::partial('pagination', ['pager' => $pager, 'base' => $base, 'path' => 'prices/history.php', 'label' => 'Price history']) ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
