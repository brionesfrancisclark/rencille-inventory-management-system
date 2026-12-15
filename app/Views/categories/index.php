<?php
/**
 * Categories (docs/PLAN.md Section 10): one panel per main category (code, detail type, item count) with
 * its subcategories. Panels open and close without JavaScript (<details>).
 * Expects: $tree (CategoryService::tree). Adding, editing and deleting categories is for the administrator only, and
 * the stock value (capital) only with View Capital Cost (update 0004).
 */
use App\Core\Auth;
use App\Services\CategoryService;

$admin = Auth::isAdmin();
$canCap = can('capital.view');
?>
<p class="text-body-secondary">Each main category has a <strong>code</strong> (the start of its automatic item codes) and a
    <strong>detail type</strong>: cellphone parts are linked to phone models; the other categories keep specifications.
    <?php if ($admin): ?>A category or subcategory can be deleted only while no item uses it; move its items first, or deactivate it to hide it from Add Item.<?php else: ?>Only the administrator can add, change or delete categories.<?php endif; ?></p>

<?php if ($tree === []): ?>
    <div class="card"><div class="card-body empty-state">
        <i class="bi bi-diagram-3" aria-hidden="true"></i>
        <p>No categories yet<?php if ($admin): ?> — <a href="<?= e(url('categories/category-edit.php')) ?>">add the first one</a><?php endif; ?>.</p>
    </div></div>
<?php endif; ?>

<div class="category-list">
    <?php foreach ($tree as $i => $c): ?>
        <?php $inactive = (int) $c['is_active'] !== 1; ?>
        <details class="card category-panel mb-3"<?= $i === 0 || count($tree) <= 4 ? ' open' : '' ?>>
            <summary class="card-header category-summary">
                <span class="category-name">
                    <i class="bi bi-chevron-right summary-icon" aria-hidden="true"></i>
                    <?= e($c['name']) ?>
                    <span class="code-chip"><?= e($c['code']) ?></span>
                    <?php if ($inactive): ?><span class="badge badge-archived">Inactive</span><?php endif; ?>
                </span>
                <span class="category-facts">
                    <span><i class="bi <?= $c['detail_type'] === 'phone_compatibility' ? 'bi-phone' : 'bi-cpu' ?>" aria-hidden="true"></i> <?= e(CategoryService::DETAIL_TYPES[$c['detail_type']]) ?></span>
                    <span><?= e(number_format($c['items'])) ?> item<?= $c['items'] === 1 ? '' : 's' ?><?= $c['archived'] > 0 ? ' (' . e($c['archived']) . ' archived)' : '' ?></span>
                    <?php if ($canCap): ?><span>Stock value <?= e(peso($c['capital'])) ?></span><?php endif; ?>
                </span>
            </summary>
            <div class="card-body">
                <?php if ($c['description'] !== null): ?><p class="text-body-secondary small mb-2"><?= e($c['description']) ?></p><?php endif; ?>
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <?php if ($admin): ?>
                    <a class="btn btn-sm btn-outline-primary" href="<?= e(url('categories/subcategory-edit.php?category=' . $c['id'])) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add subcategory</a>
                    <a class="btn btn-sm btn-outline-secondary" href="<?= e(url('categories/category-edit.php?id=' . $c['id'])) ?>"><i class="bi bi-pencil" aria-hidden="true"></i> Edit <?= e($c['name']) ?></a>
                    <?php endif; ?>
                    <?php if ($admin && $c['items'] === 0): ?>
                        <a class="btn btn-sm btn-outline-danger" href="<?= e(url('categories/delete.php?category=' . $c['id'])) ?>"><i class="bi bi-trash" aria-hidden="true"></i> Delete</a>
                    <?php endif; ?>
                    <span class="small text-body-secondary align-self-center">Next automatic code: <span class="font-monospace"><?= e($c['next_code']) ?></span></span>
                </div>
                <?php if ($c['subcategories'] === []): ?>
                    <p class="text-body-secondary mb-0">No subcategories yet. Items are added to subcategories, so add one first.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr>
                                <th scope="col">Subcategory</th>
                                <th scope="col" class="text-end">Items</th>
                                <th scope="col" class="text-end d-none d-sm-table-cell">Units</th>
                                <?php if ($canCap): ?><th scope="col" class="text-end d-none d-md-table-cell">Stock value</th><?php endif; ?>
                                <th scope="col" class="text-end d-none d-md-table-cell">Order</th>
                                <th scope="col" class="text-end"><span class="visually-hidden">Actions</span></th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($c['subcategories'] as $s): ?>
                                <tr>
                                    <td>
                                        <?php if ((int) $s['items'] > 0): ?>
                                            <a href="<?= e(url('items/index.php?archived=all&subcategory=' . $s['id'])) ?>"><?= e($s['name']) ?></a>
                                        <?php else: ?>
                                            <?= e($s['name']) ?>
                                        <?php endif; ?>
                                        <?php if ((int) $s['is_active'] !== 1): ?><span class="badge badge-archived ms-1">Inactive</span><?php endif; ?>
                                    </td>
                                    <td class="text-end"><?= e(number_format((int) $s['items'])) ?></td>
                                    <td class="text-end d-none d-sm-table-cell"><?= e(number_format((int) $s['units'])) ?></td>
                                    <?php if ($canCap): ?><td class="text-end text-nowrap d-none d-md-table-cell"><?= e(peso($s['capital'])) ?></td><?php endif; ?>
                                    <td class="text-end d-none d-md-table-cell"><?= e($s['sort_order']) ?></td>
                                    <td class="text-end text-nowrap">
                                        <?php if ($admin): ?>
                                        <a class="btn btn-sm btn-icon" href="<?= e(url('categories/subcategory-edit.php?id=' . $s['id'])) ?>" title="Edit <?= e($s['name']) ?>" aria-label="Edit <?= e($s['name']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                                        <a class="btn btn-sm btn-icon" href="<?= e(url('categories/delete.php?subcategory=' . $s['id'])) ?>"
                                           title="<?= (int) $s['items'] > 0 ? 'Move items out of ' . e($s['name']) : 'Delete ' . e($s['name']) ?>"
                                           aria-label="<?= (int) $s['items'] > 0 ? 'Move items out of ' . e($s['name']) : 'Delete ' . e($s['name']) ?>">
                                            <i class="bi <?= (int) $s['items'] > 0 ? 'bi-arrow-left-right' : 'bi-trash' ?>" aria-hidden="true"></i></a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </details>
    <?php endforeach; ?>
</div>
