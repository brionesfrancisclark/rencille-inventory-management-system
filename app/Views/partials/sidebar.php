<?php
/**
 * Sidebar (docs/PLAN.md Section 10). Alerts shows the number of low and out-of-stock items (M15). Expects: $active (key of the current page), $alertCount.
 * Retail Page opens the customers' page (catalog/) in a new tab: it shows no capital prices or profit.
 * Update 0004: a staff account sees only the links its permissions allow ($need; a group with no link left is not shown).
 * This only keeps the menu tidy: every page checks the same permission on the server.
 */
use App\Core\Auth;

$newTab = ['catalog' => true];
$reportPerms = ['reports.inventory', 'reports.valuation', 'reports.stock', 'reports.profit', 'prices.reports', 'expenses.reports'];
$need = [   // key => at least one of these permissions; null: every account
    'dashboard' => null, 'items' => ['items.view'], 'item-add' => ['items.add'], 'categories' => ['items.view'], 'catalog' => ['retail.view'],
    'phone-search' => ['compat.view'], 'brands' => ['compat.view'],
    'stock-in' => ['stock_in.view'], 'stock-out' => ['stock_out.view'], 'adjust' => ['stock.adjust'], 'movements' => ['movements.view'], 'alerts' => ['alerts.view'],
    'price-history' => ['prices.history'],
    'expenses' => ['expenses.view'], 'expense-add' => ['expenses.add'], 'expense-history' => ['expenses.view'], 'expense-categories' => ['expenses.categories'],
    'reports' => $reportPerms, 'backup' => ['backup.view'], 'settings' => ['settings.view'], 'staff' => ['staff.manage'],
];
$groups = [
    '' => [['dashboard', Auth::can('dashboard.view') ? 'Dashboard' : 'Home', 'bi-speedometer2', 'index.php', null]],
    'Inventory' => [
        ['items', 'All Items', 'bi-box-seam', 'items/index.php', null],
        ['item-add', 'Add Item', 'bi-plus-square', 'items/create.php', null],
        ['categories', 'Categories', 'bi-diagram-3', 'categories/index.php', null],
        ['catalog', 'Retail Page', 'bi-shop-window', 'catalog/index.php', null],
    ],
    'Phone compatibility' => [
        ['phone-search', 'Search by Phone Model', 'bi-phone', 'compatibility/index.php', null],
        ['brands', 'Brands & Models', 'bi-tags', 'compatibility/brands.php', null],
    ],
    'Stock' => [
        ['stock-in', 'Stock In', 'bi-box-arrow-in-down', 'stock/in.php', null],
        ['stock-out', 'Stock Out', 'bi-box-arrow-up', 'stock/out.php', null],
        ['adjust', 'Adjust Stock', 'bi-sliders', 'stock/adjust.php', null],
        ['movements', 'Movement History', 'bi-clock-history', 'stock/movements.php', null],
        ['alerts', 'Alerts', 'bi-exclamation-triangle', 'alerts/index.php', null],
    ],
    'Prices' => [['price-history', 'Price History', 'bi-graph-up-arrow', 'prices/history.php', null]],
    'Expenses' => [   // update 0003: kept apart from the inventory
        ['expenses', 'Expenses Overview', 'bi-wallet2', 'expenses/index.php', null],
        ['expense-add', 'Add Expense', 'bi-plus-circle', 'expenses/create.php', null],
        ['expense-history', 'Expense History', 'bi-receipt', 'expenses/history.php', null],
        ['expense-categories', 'Expense Categories', 'bi-bookmarks', 'expenses/categories.php', null],
    ],
    'Reports' => [['reports', 'Reports', 'bi-file-earmark-bar-graph', 'reports/index.php', null]],
    'System' => [
        ['staff', 'Staff Accounts', 'bi-people', 'staff/index.php', null],
        ['backup', 'Backup & Restore', 'bi-database-down', 'backup/index.php', null],
        ['settings', 'Settings', 'bi-gear', 'settings/index.php', null],
    ],
];
foreach ($groups as $group => $links) {
    $groups[$group] = array_values(array_filter($links, static fn (array $l): bool => $need[$l[0]] === null || Auth::canAny(...$need[$l[0]])));
    if ($groups[$group] === []) {
        unset($groups[$group]);
    }
}
?>
<aside class="offcanvas-lg offcanvas-start app-sidebar" tabindex="-1" id="sidebar" aria-labelledby="sidebar-title" data-bs-theme="dark">
    <div class="sidebar-brand">
        <a href="<?= e(url('index.php')) ?>" class="brand-link" id="sidebar-title">
            <img src="<?= e(asset_url('img/logo.svg')) ?>" alt="" width="34" height="34">
            <span><span class="brand-name">RENCILLE</span><span class="brand-sub">Inventory</span></span>
        </a>
        <button type="button" class="btn-close d-lg-none" data-bs-dismiss="offcanvas" data-bs-target="#sidebar" aria-label="Close the menu"></button>
    </div>
    <nav class="sidebar-nav" aria-label="Main menu">
        <?php foreach ($groups as $group => $links): ?>
            <?php if ($group !== ''): ?><div class="nav-group"><?= e($group) ?></div><?php endif; ?>
            <ul class="nav flex-column">
                <?php foreach ($links as [$key, $label, $icon, $href, $phase]): ?>
                    <li class="nav-item">
                        <?php if ($href !== null): ?>
                            <a class="nav-link<?= $active === $key ? ' active' : '' ?>" href="<?= e(url($href)) ?>"<?= $active === $key ? ' aria-current="page"' : '' ?><?= isset($newTab[$key]) ? ' target="_blank" rel="noopener"' : '' ?>>
                                <i class="bi <?= e($icon) ?>" aria-hidden="true"></i><span><?= e($label) ?><?= isset($newTab[$key]) ? '<span class="visually-hidden"> (opens in a new tab)</span>' : '' ?></span>
                                <?php if (isset($newTab[$key])): ?><i class="bi bi-box-arrow-up-right nav-ext ms-auto" aria-hidden="true"></i><?php endif; ?>
                                <?php if ($key === 'alerts' && $alertCount > 0): ?>
                                    <span class="badge rounded-pill badge-alert ms-auto" title="Low or out of stock"><?= e(number_format($alertCount)) ?><span class="visually-hidden"> low or out of stock</span></span>
                                <?php endif; ?>
                            </a>
                        <?php else: ?>
                            <span class="nav-link disabled" aria-disabled="true" title="Arrives in Phase <?= e($phase) ?>">
                                <i class="bi <?= e($icon) ?>" aria-hidden="true"></i><span><?= e($label) ?></span>
                                <span class="soon ms-auto">Phase <?= e($phase) ?></span>
                            </span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endforeach; ?>
    </nav>
</aside>
