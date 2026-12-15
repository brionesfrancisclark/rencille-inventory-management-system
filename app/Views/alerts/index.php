<?php
/**
 * Alerts (docs/PLAN.md M15, Section 10): two tabs (links, so they work without JavaScript), Out of stock and Low stock;
 * each row with a "Stock in" button. Expects: $tab ('out' or 'low'), $counts (AlertService::counts), $level (the default
 * low-stock level), $r (AlertService::items).
 */
use App\Services\AlertService;

$pager = $r['pager'];
?>
<p class="text-body-secondary">
    <i class="bi bi-info-circle" aria-hidden="true"></i>
    <strong>Out of stock</strong>: quantity 0. <strong>Low stock</strong>: at or below the item's low-stock level, or the default level
    (<?= e(number_format($level)) ?>, in <a href="<?= e(url('settings/index.php?tab=inventory')) ?>">Settings</a>) when the item has none.
    Archived items are not listed.
</p>

<section class="card" aria-label="Alerts">
    <div class="card-header">
        <ul class="nav nav-tabs card-header-tabs alert-tabs">
            <?php foreach (AlertService::TABS as $k => $label): ?>
                <li class="nav-item">
                    <a class="nav-link<?= $tab === $k ? ' active' : '' ?>" href="<?= e(url('alerts/index.php?tab=' . $k)) ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?>>
                        <i class="bi <?= $k === 'out' ? 'bi-x-octagon' : 'bi-exclamation-triangle' ?>" aria-hidden="true"></i> <?= e($label) ?>
                        <span class="badge <?= $k === 'out' ? 'badge-out' : 'badge-low' ?>"><?= e(number_format($counts[$k])) ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
    <h2 class="visually-hidden"><?= e(AlertService::TABS[$tab]) ?></h2>
    <?php if ($r['rows'] === []): ?>
        <div class="card-body empty-state">
            <i class="bi bi-check2-circle" aria-hidden="true"></i>
            <p><?= $tab === 'out' ? 'No item is out of stock.' : 'No item is low on stock.' ?></p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                <tr>
                    <th scope="col">Item</th>
                    <th scope="col" class="text-end">On hand</th>
                    <th scope="col" class="text-end d-none d-sm-table-cell">Level</th>
                    <?php if (can('capital.view')): ?><th scope="col" class="text-end d-none d-md-table-cell">Capital</th><?php endif; ?>
                    <th scope="col" class="text-end"><span class="visually-hidden">Action</span></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($r['rows'] as $i): ?>
                    <tr>
                        <td>
                            <span class="item-code"><?= e($i['item_code']) ?></span><?php if (can('items.view')): ?><a class="item-link" href="<?= e(url('items/view.php?id=' . $i['id'])) ?>"><?= e($i['name']) ?></a><?php else: ?><span class="item-link"><?= e($i['name']) ?></span><?php endif; ?>
                            <span class="cell-note"><?= e($i['category_name']) ?> › <?= e($i['subcategory_name']) ?></span>
                            <span class="cell-note d-sm-none">Level <?= e(number_format((int) $i['level'])) ?><?= (int) $i['level_is_default'] === 1 ? ' (default)' : '' ?></span>
                        </td>
                        <td class="text-end text-nowrap"><strong><?= e(number_format((int) $i['quantity'])) ?></strong> <?= e($i['unit']) ?>
                            <span class="cell-note"><?= $tab === 'out' ? '<span class="badge badge-out">Out of stock</span>' : '<span class="badge badge-low">Low stock</span>' ?></span></td>
                        <td class="text-end d-none d-sm-table-cell"><?= e(number_format((int) $i['level'])) ?><?= (int) $i['level_is_default'] === 1 ? '<span class="cell-note">default</span>' : '' ?></td>
                        <?php if (can('capital.view')): ?><td class="text-end text-nowrap d-none d-md-table-cell"><?= e(peso($i['capital_price'])) ?></td><?php endif; ?>
                        <td class="text-end">
                            <?php if (can('stock_in.view')): ?>
                            <a class="btn btn-sm btn-primary text-nowrap" href="<?= e(url('stock/in.php?item=' . $i['id'])) ?>" aria-label="Stock in <?= e($i['item_code'] . ' ' . $i['name']) ?>">
                                <i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> Stock in</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pager->pages > 1): ?>
            <div class="card-footer d-flex justify-content-center">
                <?= App\Core\View::partial('pagination', ['pager' => $pager, 'base' => ['tab' => $tab], 'path' => 'alerts/index.php', 'label' => AlertService::TABS[$tab]]) ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>
