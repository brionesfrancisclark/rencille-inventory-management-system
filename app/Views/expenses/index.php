<?php
/**
 * Expenses overview (update 0003). Figures are shown as text in tiles and tables; the category shares have a bar each, in
 * the one brand colour (a single series, so no legend). Withdrawals are always shown on their own, never inside the
 * business expenses. Expects: $s (ExpenseService::summary), $period ('month' or 'year', of the breakdown), $breakdown
 * (ExpenseService::byCategory), $latest (ExpenseService::latest).
 */
use App\Core\Money;
use App\Services\ExpenseService;

$budget = $s['budget'];
$canAdd = can('expenses.add');
$over = $budget !== null && Money::isNegative($budget['left']);
$used = $budget !== null && Money::toCentavos($budget['amount']) > 0
    ? (int) round(Money::toCentavos($s['month']['operating']) * 100 / Money::toCentavos($budget['amount'])) : 0;
$periodLabel = $period === 'year' ? 'this year (' . date('Y') . ')' : 'this month (' . date('F Y') . ')';
$tiles = [
    ['Business expenses today', $s['today'], 'bi-calendar-day', 'expenses/history.php?period=today&kind=operating'],
    ['Business expenses this month', $s['month'], 'bi-calendar-month', 'expenses/history.php?period=month&kind=operating'],
    ['Business expenses this year', $s['year'], 'bi-calendar3', 'expenses/history.php?period=year&kind=operating'],
];
$rows = [
    ['operating', 'Business operating expenses', 'bi-shop', 'kind=operating&'],
    ['withdrawal', 'Owner’s personal withdrawals', 'bi-person', 'kind=withdrawal&'],
    ['outflow', 'Total cash outflow (both)', 'bi-box-arrow-right', ''],
];
$periods = ['today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'year' => 'This year'];
?>
<div class="alert alert-info cash-note" role="note">
    <i class="bi bi-info-circle" aria-hidden="true"></i>
    <strong>Recorded expenses, not the cash on hand.</strong> These totals add up the expenses typed in here. The system
    keeps no cash balance, so it does not subtract them from your sales or from any cash figure. Expenses never change the
    inventory, the capital prices or the parts profit, and they are not sales.
</div>

<section aria-label="Business operating expenses" class="row g-3 mb-3">
    <?php foreach ($tiles as [$label, $fig, $icon, $href]): ?>
        <div class="col-12 col-sm-6 col-xl-3">
            <a class="card stat-card stat-link h-100" href="<?= e(url($href)) ?>">
                <div class="card-body">
                    <div class="stat-icon"><i class="bi <?= e($icon) ?>" aria-hidden="true"></i></div>
                    <div class="stat-label"><?= e($label) ?></div>
                    <div class="stat-value"><?= e(peso($fig['operating'])) ?></div>
                    <div class="stat-hint">Owner withdrawals, kept apart: <?= e(peso($fig['withdrawal'])) ?></div>
                </div>
            </a>
        </div>
    <?php endforeach; ?>
    <div class="col-12 col-sm-6 col-xl-3">
        <?php if ($budget !== null): ?>
            <div class="card stat-card h-100<?= $over ? ' stat-danger' : ($used >= 80 ? ' stat-warn' : '') ?>">
                <div class="card-body">
                    <div class="stat-icon"><i class="bi bi-piggy-bank" aria-hidden="true"></i></div>
                    <div class="stat-label"><?= $over ? 'Over this month’s budget by' : 'Budget left this month' ?></div>
                    <div class="stat-value<?= $over ? ' money-negative' : '' ?>"><?= e(peso($over ? Money::fromCentavos(-Money::toCentavos($budget['left'])) : $budget['left'])) ?></div>
                    <progress class="share-bar budget-bar<?= $over ? ' is-over' : '' ?>" max="100" value="<?= e(min(100, $used)) ?>" aria-label="Budget used: <?= e($used) ?>%"><?= e($used) ?>%</progress>
                    <div class="stat-hint"><?= e($used) ?>% of the <?= e(peso($budget['amount'])) ?> budget used. Withdrawals are not counted.</div>
                </div>
            </div>
        <?php else: ?>
            <a class="card stat-card stat-info stat-link h-100" href="<?= e(url('expenses/history.php?period=year&kind=withdrawal')) ?>">
                <div class="card-body">
                    <div class="stat-icon"><i class="bi bi-person" aria-hidden="true"></i></div>
                    <div class="stat-label">Owner withdrawals this year</div>
                    <div class="stat-value"><?= e(peso($s['year']['withdrawal'])) ?></div>
                    <div class="stat-hint">Not a business expense. No monthly budget is set
                        (<span class="text-nowrap">Settings › Expense budget</span>).</div>
                </div>
            </a>
        <?php endif; ?>
    </div>
</section>

<section class="card mb-3" aria-labelledby="totals-title">
    <div class="card-header"><h2 class="card-title" id="totals-title"><i class="bi bi-table" aria-hidden="true"></i> Totals by period</h2></div>
    <div class="table-responsive">
        <table class="table align-middle mb-0 report-table" aria-labelledby="totals-title">
            <thead><tr>
                <th scope="col">Kind</th>
                <?php foreach ($periods as $p => $label): ?><th scope="col" class="text-end"><?= e($label) ?></th><?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as [$k, $label, $icon, $qs]): ?>
                <tr<?= $k === 'outflow' ? ' class="report-sum"' : '' ?>>
                    <th scope="row"><i class="bi <?= e($icon) ?> text-body-secondary" aria-hidden="true"></i> <?= e($label) ?></th>
                    <?php foreach ($periods as $p => $plabel): ?>
                        <td class="text-end text-nowrap"><a class="table-amount" href="<?= e(url('expenses/history.php?' . $qs . 'period=' . $p)) ?>"><?= e(peso($s[$p][$k])) ?></a></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer small text-body-secondary">The week starts on Monday. Voided expenses are not counted.</div>
</section>

<div class="row g-3 mb-3">
    <section class="col-12 col-xl-7" aria-labelledby="breakdown-title">
        <div class="card h-100">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h2 class="card-title" id="breakdown-title"><i class="bi bi-pie-chart" aria-hidden="true"></i> By category, <?= e($periodLabel) ?></h2>
                <nav class="btn-group btn-group-sm" aria-label="Period of the breakdown">
                    <a class="btn <?= $period === 'month' ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= e(url('expenses/index.php')) ?>"<?= $period === 'month' ? ' aria-current="page"' : '' ?>>This month</a>
                    <a class="btn <?= $period === 'year' ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= e(url('expenses/index.php?period=year')) ?>"<?= $period === 'year' ? ' aria-current="page"' : '' ?>>This year</a>
                </nav>
            </div>
            <div class="card-body">
                <h3 class="sub-title">Business operating expenses</h3>
                <?php if ($breakdown['operating'] === []): ?>
                    <p class="text-body-secondary">No business expenses recorded <?= e($periodLabel) ?>.</p>
                <?php else: ?>
                    <div class="table-responsive mb-3">
                        <table class="table table-sm align-middle mb-0 category-share-table">
                            <thead><tr>
                                <th scope="col">Category</th>
                                <th scope="col" class="text-end">Amount</th>
                                <th scope="col" class="share-col">Share</th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($breakdown['operating'] as $c): ?>
                                <tr>
                                    <td><a href="<?= e(url('expenses/history.php?period=' . $period . '&category=' . $c['id'])) ?>"><?= e($c['name']) ?></a>
                                        <span class="cell-note"><?= e(number_format((int) $c['entries'])) ?> expense<?= (int) $c['entries'] === 1 ? '' : 's' ?></span></td>
                                    <td class="text-end text-nowrap"><?= e(peso($c['total'])) ?></td>
                                    <td class="share-col"><span class="share-cell"><progress class="share-bar" max="100" value="<?= e($c['share']) ?>" aria-hidden="true"></progress><span class="share-pct"><?= e($c['share']) ?>%</span></span></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
                <h3 class="sub-title">Owner’s personal withdrawals <span class="optional">(not a business expense)</span></h3>
                <?php if ($breakdown['withdrawal'] === []): ?>
                    <p class="text-body-secondary mb-0">No withdrawals recorded <?= e($periodLabel) ?>.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th scope="col">Category</th><th scope="col" class="text-end">Entries</th><th scope="col" class="text-end">Amount</th></tr></thead>
                            <tbody>
                            <?php foreach ($breakdown['withdrawal'] as $c): ?>
                                <tr>
                                    <td><a href="<?= e(url('expenses/history.php?period=' . $period . '&category=' . $c['id'])) ?>"><?= e($c['name']) ?></a></td>
                                    <td class="text-end"><?= e(number_format((int) $c['entries'])) ?></td>
                                    <td class="text-end text-nowrap"><?= e(peso($c['total'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <section class="col-12 col-xl-5" aria-labelledby="latest-title">
        <div class="card h-100">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h2 class="card-title" id="latest-title"><i class="bi bi-clock-history" aria-hidden="true"></i> Latest expenses</h2>
                <a class="small" href="<?= e(url('expenses/history.php')) ?>">Expense History</a>
            </div>
            <?php if ($latest === []): ?>
                <div class="card-body empty-state">
                    <i class="bi bi-wallet2" aria-hidden="true"></i>
                    <p>No expenses recorded yet<?php if ($canAdd): ?> — <a href="<?= e(url('expenses/create.php')) ?>">add the first one</a><?php endif; ?>.</p>
                </div>
            <?php else: ?>
                <ul class="list-group list-group-flush latest-expenses">
                    <?php foreach ($latest as $x): ?>
                        <li class="list-group-item d-flex justify-content-between align-items-start gap-2">
                            <div>
                                <a class="item-link" href="<?= e(url('expenses/view.php?id=' . $x['id'])) ?>"><?= e($x['title']) ?></a>
                                <?php if ($x['receipt_file'] !== null): ?><i class="bi bi-receipt text-body-secondary" title="Has a receipt" aria-label="Has a receipt"></i><?php endif; ?>
                                <span class="cell-note"><?= e(ExpenseService::day($x['expense_date'])) ?> · <?= e($x['category_name']) ?> · <?= e(ExpenseService::METHODS[$x['payment_method']] ?? $x['payment_method']) ?></span>
                            </div>
                            <div class="text-end text-nowrap">
                                <?= e(peso($x['amount'])) ?>
                                <span class="d-block"><?= expense_kind_badge($x['kind']) ?></span>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </section>
</div>

<nav class="d-flex flex-wrap gap-2" aria-label="More about expenses">
    <a class="btn btn-outline-primary" href="<?= e(url('expenses/history.php')) ?>"><i class="bi bi-receipt" aria-hidden="true"></i> Expense History</a>
    <?php if (can('expenses.reports')): ?><a class="btn btn-outline-primary" href="<?= e(url('reports/expenses.php')) ?>"><i class="bi bi-bar-chart" aria-hidden="true"></i> Expenses report</a><?php endif; ?>
    <?php if (can('expenses.categories')): ?><a class="btn btn-outline-secondary" href="<?= e(url('expenses/categories.php')) ?>"><i class="bi bi-bookmarks" aria-hidden="true"></i> Expense categories</a><?php endif; ?>
    <?php if (App\Core\Auth::isAdmin()): ?><a class="btn btn-outline-secondary" href="<?= e(url('settings/index.php?tab=expenses')) ?>"><i class="bi bi-piggy-bank" aria-hidden="true"></i> Monthly budget</a><?php endif; ?>
</nav>
