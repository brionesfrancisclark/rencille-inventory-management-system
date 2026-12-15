<?php
/**
 * All Items (docs/PLAN.md Section 10): filter bar, table, totals of the filtered list, pages.
 * Each row shows the item's picture (or the placeholder) and its total capital value (on hand x capital price).
 * A search also says why each item matched (M13). Expects: $f (ItemService::filters), $r (ItemService::search), $cats (CategoryService::filterChoices).
 * Update 0004: capital, retail and profit columns, totals and sorts show only with View Capital Cost, View Retail Price and
 * View Profit Information; the action buttons only with their permissions.
 */
use App\Services\ItemService;

$cap = can('capital.view');
$ret = can('retail_price.view');
$pro = can('profit.view');

$pager = $r['pager'];
$defaults = ItemService::filters([]);
$base = array_filter($f, static fn ($v, $k) => $k !== 'page' && $v !== $defaults[$k], ARRAY_FILTER_USE_BOTH);
$filtered = array_diff_key($base, ['sort' => 1, 'dir' => 1, 'per_page' => 1]) !== [];
$sortLink = static function (string $key) use ($base, $f): string {
    $dir = $f['sort'] === $key && $f['dir'] === 'asc' ? 'desc' : 'asc';
    return url('items/index.php') . query_with($base, ['sort' => $key, 'dir' => $dir, 'page' => null]);
};
$sortHead = static function (string $key, string $label, string $class = '') use ($f, $sortLink): string {
    $active = $f['sort'] === $key;
    $icon = $active ? ($f['dir'] === 'asc' ? 'bi-sort-up' : 'bi-sort-down') : 'bi-arrow-down-up';
    $aria = $active ? ' aria-sort="' . ($f['dir'] === 'asc' ? 'ascending' : 'descending') . '"' : '';
    return '<th scope="col" class="' . e($class) . '"' . $aria . '><a class="sort-link" href="' . e($sortLink($key)) . '">'
        . e($label) . ' <i class="bi ' . $icon . '" aria-hidden="true"></i></a></th>';
};
?>
<form class="card filter-bar mb-3" method="get" action="<?= e(url('items/index.php')) ?>" role="search" aria-label="Filter items">
    <div class="card-body">
        <div class="row g-2 align-items-end">
            <div class="col-12 col-lg-4">
                <label class="form-label" for="f-q">Search</label>
                <input class="form-control" id="f-q" name="q" type="search" maxlength="100" value="<?= e($f['q']) ?>"
                       placeholder="Code, name, brand, phone model, specs…">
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
                <label class="form-label" for="f-status">Stock</label>
                <select class="form-select" id="f-status" name="status">
                    <?php foreach (['' => 'Any', 'ok' => 'In stock', 'low' => 'Low stock', 'out' => 'Out of stock'] as $k => $label): ?>
                        <option value="<?= e($k) ?>"<?= $f['status'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4 col-lg-2">
                <label class="form-label" for="f-archived">Show</label>
                <select class="form-select" id="f-archived" name="archived">
                    <?php foreach (['active' => 'Active items', 'archived' => 'Archived items', 'all' => 'Active and archived'] as $k => $label): ?>
                        <option value="<?= e($k) ?>"<?= $f['archived'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-sm-6 col-md-4 col-lg-3">
                <label class="form-label" for="f-sort">Sort by</label>
                <div class="input-group">
                    <select class="form-select" id="f-sort" name="sort">
                        <?php foreach (ItemService::SORTS as $k => [$label]): ?>
                            <?php if (isset(ItemService::SORT_NEEDS[$k]) && !can(ItemService::SORT_NEEDS[$k])) { continue; } ?>
                            <option value="<?= e($k) ?>"<?= $f['sort'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label class="visually-hidden" for="f-dir">Order</label>
                    <select class="form-select dir-select" id="f-dir" name="dir">
                        <option value="asc"<?= $f['dir'] === 'asc' ? ' selected' : '' ?>>A→Z, low→high</option>
                        <option value="desc"<?= $f['dir'] === 'desc' ? ' selected' : '' ?>>Z→A, high→low</option>
                    </select>
                </div>
            </div>
            <div class="col-6 col-md-4 col-lg-2">
                <label class="form-label" for="f-per">Per page</label>
                <select class="form-select" id="f-per" name="per_page">
                    <?php foreach (ItemService::PER_PAGE as $n): ?>
                        <option value="<?= e($n) ?>"<?= $f['per_page'] === $n ? ' selected' : '' ?>><?= e($n) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-sm-6 col-md-4 col-lg-auto d-flex gap-2">
                <button class="btn btn-primary flex-fill" type="submit"><i class="bi bi-funnel" aria-hidden="true"></i> Apply</button>
                <?php if ($filtered || $base !== []): ?>
                    <a class="btn btn-outline-secondary flex-fill" href="<?= e(url('items/index.php')) ?>">Clear</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</form>

<div class="card">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h2 class="card-title" id="list-title"><i class="bi bi-box-seam" aria-hidden="true"></i>
            <?= e(number_format($pager->total)) ?> item<?= $pager->total === 1 ? '' : 's' ?><?= $filtered ? ' found' : '' ?>
        </h2>
        <?php if ($pager->total > 0): ?>
            <span class="text-body-secondary small">Showing <?= e(number_format($pager->from())) ?>–<?= e(number_format($pager->to())) ?></span>
        <?php endif; ?>
    </div>
    <?php if ($r['rows'] === []): ?>
        <div class="card-body empty-state">
            <i class="bi bi-inbox" aria-hidden="true"></i>
            <?php if ($filtered): ?>
                <p>No items match these filters.
                    <?php if ($f['q'] !== ''): ?>Nothing was found for “<?= e($f['q']) ?>”: every word must be in the item or in a phone model registered for it. Try fewer or shorter words.<?php endif; ?>
                    <a href="<?= e(url('items/index.php')) ?>">Show all items</a></p>
            <?php else: ?>
                <p>No items yet<?php if (can('items.add')): ?> — <a href="<?= e(url('items/create.php')) ?>">add your first item</a><?php endif; ?>.</p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 items-table" aria-labelledby="list-title">
                <thead>
                <tr>
                    <?= $sortHead('name', 'Item') ?>
                    <th scope="col" class="d-none d-lg-table-cell">Category</th>
                    <?= $sortHead('qty', 'On hand', 'text-end') ?>
                    <?= $cap ? $sortHead('capital', 'Capital', 'text-end d-none d-md-table-cell') : '' ?>
                    <?= $cap ? $sortHead('value', 'Total capital', 'text-end d-none d-md-table-cell') : '' ?>
                    <?= $ret ? $sortHead('retail', 'Retail', 'text-end d-none d-sm-table-cell') : '' ?>
                    <?= $pro ? $sortHead('profit', 'Profit/unit', 'text-end d-none d-sm-table-cell') : '' ?>
                    <th scope="col" class="text-end d-none d-md-table-cell"><span class="visually-hidden">Actions</span></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($r['rows'] as $i): ?>
                    <?php $status = stock_status((int) $i['quantity'], (int) $i['level'], (int) $i['is_archived'] === 1); ?>
                    <tr>
                        <td>
                            <div class="item-cell">
                            <?= item_image($i) ?>
                            <div class="item-cell-text">
                            <span class="item-code"><?= e($i['item_code']) ?></span>
                            <a class="item-link" href="<?= e(url('items/view.php?id=' . $i['id'])) ?>"><?= e($i['name']) ?></a>
                            <?php if ($i['brand'] !== null || $i['model_number'] !== null): ?>
                                <span class="cell-note"><?= e(implode(' · ', array_filter([$i['brand'], $i['model_number']], static fn ($x) => $x !== null))) ?></span>
                            <?php endif; ?>
                            <span class="cell-note d-lg-none"><?= e($i['category_name']) ?> › <?= e($i['subcategory_name']) ?></span>
                            <?php if ($ret): ?><span class="cell-note d-sm-none">Retail <?= e(peso($i['retail_price'])) ?></span><?php endif; ?>
                            <?php if (isset($r['why'][(int) $i['id']])): $why = $r['why'][(int) $i['id']]; ?>
                                <?php if ($why['fields'] !== []): ?><span class="cell-note match-note"><i class="bi bi-search" aria-hidden="true"></i> Found in <?= e(implode(', ', $why['fields'])) ?></span><?php endif; ?>
                                <?php foreach ($why['quotes'] as [$label, $text]): ?><span class="cell-note match-note"><i class="bi bi-card-text" aria-hidden="true"></i> <?= e($label) ?>: “<?= e($text) ?>”</span><?php endforeach; ?>
                                <?php if ($why['models'] !== []): ?><span class="cell-note match-note"><i class="bi bi-phone" aria-hidden="true"></i> Compatible with <?= e(implode(', ', $why['models'])) ?><?= $why['more'] > 0 ? ' and ' . e($why['more']) . ' more' : '' ?> — registered</span><?php endif; ?>
                            <?php endif; ?>
                            </div>
                            </div>
                        </td>
                        <td class="d-none d-lg-table-cell"><?= e($i['category_name']) ?> <span class="cell-note">› <?= e($i['subcategory_name']) ?></span></td>
                        <td class="text-end text-nowrap">
                            <?= e(number_format((int) $i['quantity'])) ?> <?= e($i['unit']) ?>
                            <span class="d-block"><?= status_badge($status) ?></span>
                        </td>
                        <?php if ($cap): ?>
                        <td class="text-end text-nowrap d-none d-md-table-cell"><?= e(peso($i['capital_price'])) ?></td>
                        <td class="text-end text-nowrap d-none d-md-table-cell"><?= e(peso($i['stock_value'])) ?></td>
                        <?php endif; ?>
                        <?php if ($ret): ?><td class="text-end text-nowrap d-none d-sm-table-cell"><?= e(peso($i['retail_price'])) ?></td><?php endif; ?>
                        <?php if ($pro): ?><td class="text-end text-nowrap d-none d-sm-table-cell<?= str_starts_with((string) $i['profit'], '-') ? ' money-negative' : '' ?>"><?= e(peso($i['profit'])) ?></td><?php endif; ?>
                        <td class="text-end text-nowrap d-none d-md-table-cell">
                            <a class="btn btn-sm btn-icon" href="<?= e(url('items/view.php?id=' . $i['id'])) ?>" title="View <?= e($i['name']) ?>" aria-label="View <?= e($i['name']) ?>"><i class="bi bi-eye" aria-hidden="true"></i></a>
                            <?php if ((int) $i['is_archived'] === 0): ?>
                                <?php if (can('stock_in.view')): ?>
                                <a class="btn btn-sm btn-icon" href="<?= e(url('stock/in.php?item=' . $i['id'])) ?>" title="Stock in <?= e($i['name']) ?>" aria-label="Stock in <?= e($i['name']) ?>"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i></a>
                                <?php endif; ?>
                                <?php if ((int) $i['quantity'] > 0 && can('stock_out.view')): ?>
                                    <a class="btn btn-sm btn-icon" href="<?= e(url('stock/out.php?item=' . $i['id'])) ?>" title="Stock out <?= e($i['name']) ?>" aria-label="Stock out <?= e($i['name']) ?>"><i class="bi bi-box-arrow-up" aria-hidden="true"></i></a>
                                <?php endif; ?>
                                <?php if (can('items.edit')): ?>
                                <a class="btn btn-sm btn-icon" href="<?= e(url('items/edit.php?id=' . $i['id'])) ?>" title="Edit <?= e($i['name']) ?>" aria-label="Edit <?= e($i['name']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot>
                <tr class="totals-row">
                    <th scope="row">Totals of the <?= e(number_format($pager->total)) ?> listed item<?= $pager->total === 1 ? '' : 's' ?><?php if ($ret): ?><span class="cell-note d-sm-none">retail value <?= e(peso($r['totals']['retail'])) ?></span><?php endif; ?><?php if ($pro): ?><span class="cell-note d-sm-none<?= str_starts_with($r['totals']['profit'], '-') ? ' money-negative' : '' ?>">potential profit <?= e(peso($r['totals']['profit'])) ?></span><?php endif; ?></th>
                    <td class="d-none d-lg-table-cell"></td>
                    <td class="text-end text-nowrap"><?= e(number_format($r['totals']['units'])) ?> units</td>
                    <?php if ($cap): ?>
                    <td class="d-none d-md-table-cell"></td>
                    <td class="text-end text-nowrap d-none d-md-table-cell"><span class="cell-note">total capital value</span><?= e(peso($r['totals']['capital'])) ?></td>
                    <?php endif; ?>
                    <?php if ($ret): ?><td class="text-end text-nowrap d-none d-sm-table-cell"><span class="cell-note">retail value</span><?= e(peso($r['totals']['retail'])) ?></td><?php endif; ?>
                    <?php if ($pro): ?><td class="text-end text-nowrap d-none d-sm-table-cell<?= str_starts_with($r['totals']['profit'], '-') ? ' money-negative' : '' ?>"><span class="cell-note">potential profit</span><?= e(peso($r['totals']['profit'])) ?></td><?php endif; ?>
                    <td class="d-none d-md-table-cell"></td>
                </tr>
                </tfoot>
            </table>
        </div>
        <?php if ($pager->pages > 1): ?>
            <div class="card-footer d-flex justify-content-center">
                <?= App\Core\View::partial('pagination', ['pager' => $pager, 'base' => $base, 'path' => 'items/index.php', 'label' => 'Item list']) ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
