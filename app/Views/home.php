<?php
/**
 * Start page for a staff account without View Dashboard (update 0004): links to the pages it may use, nothing else.
 */
$links = array_filter([
    can('items.view') ? ['items/index.php', 'bi-box-seam', 'All Items', 'See the items and their details.'] : null,
    can('items.add') ? ['items/create.php', 'bi-plus-square', 'Add Item', 'Register a new item.'] : null,
    can('retail.view') ? ['catalog/index.php', 'bi-shop-window', 'Retail Page', 'The customers’ page, in staff mode.'] : null,
    can('compat.view') ? ['compatibility/index.php', 'bi-phone', 'Search by Phone Model', 'Find the parts that fit a phone.'] : null,
    can('stock_in.view') ? ['stock/in.php', 'bi-box-arrow-in-down', 'Stock In', 'Receive items into stock.'] : null,
    can('stock_out.view') ? ['stock/out.php', 'bi-box-arrow-up', 'Stock Out', 'Take items out of stock.'] : null,
    can('stock.adjust') ? ['stock/adjust.php', 'bi-sliders', 'Adjust Stock', 'Correct quantities after a count.'] : null,
    can('movements.view') ? ['stock/movements.php', 'bi-clock-history', 'Movement History', 'Every stock in, out and adjustment.'] : null,
    can('alerts.view') ? ['alerts/index.php', 'bi-exclamation-triangle', 'Alerts', 'Low and out-of-stock items.'] : null,
    can('prices.history') ? ['prices/history.php', 'bi-graph-up-arrow', 'Price History', 'Past price changes.'] : null,
    can('expenses.view') ? ['expenses/index.php', 'bi-wallet2', 'Expenses', 'Business expenses and cash outflow.'] : null,
    can('expenses.add') ? ['expenses/create.php', 'bi-plus-circle', 'Add Expense', 'Record an expense.'] : null,
    App\Core\Auth::canAny('reports.inventory', 'reports.valuation', 'reports.stock', 'reports.profit', 'prices.reports', 'expenses.reports')
        ? ['reports/index.php', 'bi-file-earmark-bar-graph', 'Reports', 'The reports you may open.'] : null,
    can('staff.manage') ? ['staff/index.php', 'bi-people', 'Staff Accounts', 'Add and look after staff accounts.'] : null,
    can('backup.view') ? ['backup/index.php', 'bi-database-down', 'Backup & Restore', 'Backups of all data.'] : null,
    can('settings.view') ? ['settings/index.php', 'bi-gear', 'Settings', 'See the settings.'] : null,
]);
?>
<?php if ($links === []): ?>
    <div class="card">
        <div class="card-body empty-state">
            <i class="bi bi-shield-lock" aria-hidden="true"></i>
            <p class="mb-0">Your account has no permissions yet. Ask the administrator to give you the permissions you need.
                You can still change your own password from the menu at the top right.</p>
        </div>
    </div>
<?php else: ?>
    <div class="row g-3">
        <?php foreach ($links as [$href, $icon, $label, $text]): ?>
            <div class="col-12 col-md-6 col-xl-4">
                <div class="card h-100 report-card">
                    <div class="card-body">
                        <h2 class="card-title"><i class="bi <?= e($icon) ?>" aria-hidden="true"></i> <a class="stretched-link" href="<?= e(url($href)) ?>"><?= e($label) ?></a></h2>
                        <p class="mb-0 text-body-secondary"><?= e($text) ?></p>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
