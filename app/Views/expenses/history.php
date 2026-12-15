<?php
/**
 * Expense History (update 0003): quick periods, filter bar, the filtered list's totals per kind, table, pages, print button;
 * the printout has the business name, the filters and the print date in its header. Expects: $f (ExpenseService::filters),
 * $r (ExpenseService::search), $categories (ExpenseService::categories), $business (business name).
 */
use App\Services\ExpenseService;
use App\Services\ReceiptService;

$pager = $r['pager'];
$canEdit = can('expenses.edit');
$canVoid = can('expenses.void');
$t = $r['totals'];
$defaults = ExpenseService::filters([]);
$base = array_filter($f, static fn ($v, $k) => !in_array($k, ['page', 'notice'], true) && $v !== $defaults[$k], ARRAY_FILTER_USE_BOTH);
$filtered = array_diff_key($base, ['per_page' => 1]) !== [];
[$rangeFrom, $rangeTo] = ExpenseService::range($f);
$catName = null;
foreach ($categories as $c) {
    if ($f['category'] === (int) $c['id']) {
        $catName = $c['name'];
    }
}
$summary = array_values(array_filter([
    $f['period'] !== 'all' ? ExpenseService::PERIODS[$f['period']] . ($rangeFrom !== '' || $rangeTo !== ''
        ? ' (' . ($rangeFrom !== '' ? ExpenseService::day($rangeFrom) : 'start') . ' – ' . ($rangeTo !== '' ? ExpenseService::day($rangeTo) : 'today') . ')' : '') : null,
    $f['q'] !== '' ? 'Search "' . $f['q'] . '"' : null,
    $catName !== null ? 'Category ' . $catName : ($f['category'] !== null ? 'Category #' . $f['category'] . ' (not found)' : null),
    $f['kind'] !== '' ? 'Kind: ' . ExpenseService::KINDS[$f['kind']] : null,
    $f['method'] !== '' ? 'Paid by ' . ExpenseService::METHODS[$f['method']] : null,
    $f['status'] !== 'active' ? ExpenseService::STATUSES[$f['status']] : null,
]));
$quick = ['today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'year' => 'This year', 'all' => 'All dates'];
$groups = ['operating' => 'Business operating expenses', 'withdrawal' => 'Owner’s personal withdrawals'];
?>
<div class="print-header d-none d-print-block">
    <p class="print-business"><?= e($business) ?></p>
    <p class="print-title">Expense History</p>
    <p class="print-meta">Filters: <?= e($summary === [] ? 'none (all recorded expenses)' : implode(' · ', $summary)) ?></p>
    <p class="print-meta">Business operating expenses <?= e(peso($t['operating'])) ?> · Owner’s personal withdrawals <?= e(peso($t['withdrawal'])) ?>
        · Total cash outflow <?= e(peso($t['outflow'])) ?><?= $t['voided'] > 0 ? ' · ' . e(number_format($t['voided'])) . ' voided (not counted)' : '' ?></p>
    <p class="print-meta">Printed <?= e(date('M j, Y g:i A')) ?> · <?= e(number_format($pager->total)) ?> expense<?= $pager->total === 1 ? '' : 's' ?><?= $pager->pages > 1 ? ' · page ' . e($pager->page) . ' of ' . e($pager->pages) . ' (rows ' . e(number_format($pager->from())) . '–' . e(number_format($pager->to())) . ')' : '' ?></p>
</div>

<nav class="period-links mb-3 print-hide" aria-label="Quick periods">
    <?php foreach ($quick as $k => $label): ?>
        <a class="btn btn-sm <?= $f['period'] === $k ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= e(url('expenses/history.php') . query_with($base, ['period' => $k === 'all' ? null : $k, 'from' => null, 'to' => null, 'page' => null])) ?>"<?= $f['period'] === $k ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>

<form class="card filter-bar mb-3" method="get" action="<?= e(url('expenses/history.php')) ?>" role="search" aria-label="Filter expense history">
    <div class="card-body">
        <div class="row g-2 align-items-end">
            <div class="col-12 col-lg-3 col-xxl-2">
                <label class="form-label" for="f-q">Search</label>
                <input class="form-control" id="f-q" name="q" type="search" maxlength="100" value="<?= e($f['q']) ?>" placeholder="Title, remarks…">
            </div>
            <div class="col-6 col-md-4 col-lg-2">
                <label class="form-label" for="f-period">Period</label>
                <select class="form-select" id="f-period" name="period">
                    <?php foreach (ExpenseService::PERIODS as $k => $label): ?>
                        <option value="<?= e($k) ?>"<?= $f['period'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4 col-lg-auto">
                <label class="form-label" for="f-from">From</label>
                <input class="form-control" id="f-from" name="from" type="date" min="2000-01-01" max="2099-12-31" value="<?= e($f['from']) ?>" aria-describedby="f-dates-help">
            </div>
            <div class="col-6 col-md-4 col-lg-auto">
                <label class="form-label" for="f-to">To</label>
                <input class="form-control" id="f-to" name="to" type="date" min="2000-01-01" max="2099-12-31" value="<?= e($f['to']) ?>" aria-describedby="f-dates-help">
            </div>
            <div class="col-6 col-md-4 col-lg-2">
                <label class="form-label" for="f-category">Category</label>
                <select class="form-select" id="f-category" name="category">
                    <option value="">All</option>
                    <?php foreach ($groups as $kind => $label): ?>
                        <optgroup label="<?= e($label) ?>">
                            <?php foreach ($categories as $c): ?>
                                <?php if ($c['kind'] === $kind): ?>
                                    <option value="<?= e($c['id']) ?>"<?= $f['category'] === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?><?= (int) $c['is_active'] === 1 ? '' : ' (not in use)' ?></option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4 col-lg-2">
                <label class="form-label" for="f-kind">Kind</label>
                <select class="form-select" id="f-kind" name="kind">
                    <option value="">Both</option>
                    <?php foreach (ExpenseService::KIND_SHORT as $k => $label): ?>
                        <option value="<?= e($k) ?>"<?= $f['kind'] === $k ? ' selected' : '' ?>><?= e($label) ?>s</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4 col-lg-2">
                <label class="form-label" for="f-method">Payment method</label>
                <select class="form-select" id="f-method" name="method">
                    <option value="">All</option>
                    <?php foreach (ExpenseService::METHODS as $k => $label): ?>
                        <option value="<?= e($k) ?>"<?= $f['method'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4 col-lg-2">
                <label class="form-label" for="f-status">Show</label>
                <select class="form-select" id="f-status" name="status">
                    <?php foreach (ExpenseService::STATUSES as $k => $label): ?>
                        <option value="<?= e($k) ?>"<?= $f['status'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4 col-lg-1">
                <label class="form-label" for="f-per">Per page</label>
                <select class="form-select" id="f-per" name="per_page">
                    <?php foreach (ExpenseService::PER_PAGE as $n): ?>
                        <option value="<?= e($n) ?>"<?= $f['per_page'] === $n ? ' selected' : '' ?>><?= e($n) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-4 col-lg-auto d-flex gap-2">
                <button class="btn btn-primary flex-fill" type="submit"><i class="bi bi-funnel" aria-hidden="true"></i> Apply</button>
                <?php if ($base !== []): ?>
                    <a class="btn btn-outline-secondary flex-fill" href="<?= e(url('expenses/history.php')) ?>">Clear</a>
                <?php endif; ?>
            </div>
        </div>
        <p class="form-text mb-0" id="f-dates-help">From and To are used with “Custom dates” (or “All dates”); the other periods end today.</p>
    </div>
</form>

<?php if ($f['notice'] !== null): ?>
    <div class="alert alert-warning" role="status"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <?= e($f['notice']) ?></div>
<?php endif; ?>

<section class="row g-3 mb-3 print-hide" aria-label="Totals of this list">
    <div class="col-12 col-md-4">
        <div class="card stat-card h-100"><div class="card-body">
            <div class="stat-icon"><i class="bi bi-shop" aria-hidden="true"></i></div>
            <div class="stat-label">Business operating expenses</div>
            <div class="stat-value"><?= e(peso($t['operating'])) ?></div>
            <div class="stat-hint">Rent, bills, wages and other shop costs</div>
        </div></div>
    </div>
    <div class="col-12 col-md-4">
        <div class="card stat-card stat-info h-100"><div class="card-body">
            <div class="stat-icon"><i class="bi bi-person" aria-hidden="true"></i></div>
            <div class="stat-label">Owner’s personal withdrawals</div>
            <div class="stat-value"><?= e(peso($t['withdrawal'])) ?></div>
            <div class="stat-hint">Not a business expense</div>
        </div></div>
    </div>
    <div class="col-12 col-md-4">
        <div class="card stat-card h-100"><div class="card-body">
            <div class="stat-icon"><i class="bi bi-box-arrow-right" aria-hidden="true"></i></div>
            <div class="stat-label">Total cash outflow</div>
            <div class="stat-value"><?= e(peso($t['outflow'])) ?></div>
            <div class="stat-hint">Both together<?= $t['voided'] > 0 ? ' · ' . e(number_format($t['voided'])) . ' voided not counted' : '' ?></div>
        </div></div>
    </div>
</section>

<div class="card">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h2 class="card-title" id="list-title"><i class="bi bi-receipt" aria-hidden="true"></i>
            <?= e(number_format($pager->total)) ?> expense<?= $pager->total === 1 ? '' : 's' ?><?= $filtered ? ' found' : '' ?>
        </h2>
        <?php if ($pager->total > 0): ?>
            <span class="text-body-secondary small">Showing <?= e(number_format($pager->from())) ?>–<?= e(number_format($pager->to())) ?>, newest first</span>
        <?php endif; ?>
    </div>
    <?php if ($r['rows'] === []): ?>
        <div class="card-body empty-state">
            <i class="bi bi-inbox" aria-hidden="true"></i>
            <?php if ($filtered): ?>
                <p>No expenses match these filters. <a href="<?= e(url('expenses/history.php')) ?>">Show all</a></p>
            <?php else: ?>
                <p>No expenses recorded yet<?php if (can('expenses.add')): ?> — <a href="<?= e(url('expenses/create.php')) ?>">add the first one</a><?php endif; ?>.</p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 history-table expense-table" aria-labelledby="list-title">
                <thead>
                <tr>
                    <th scope="col" class="text-nowrap">Date</th>
                    <th scope="col">Title</th>
                    <th scope="col" class="d-none d-md-table-cell print-cell">Category</th>
                    <th scope="col" class="text-end">Amount</th>
                    <th scope="col" class="d-none d-sm-table-cell print-cell">Payment method</th>
                    <th scope="col" class="d-none d-xl-table-cell print-cell">Remarks</th>
                    <th scope="col" class="text-center d-none d-sm-table-cell print-hide">Receipt</th>
                    <th scope="col" class="text-end print-hide"><span class="visually-hidden">Actions</span></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($r['rows'] as $x): ?>
                    <?php
                    $void = (int) $x['is_void'] === 1;
                    $method = ExpenseService::METHODS[$x['payment_method']] ?? $x['payment_method'];
                    $receipt = ReceiptService::src($x);
                    ?>
                    <tr<?= $void ? ' class="expense-void"' : '' ?>>
                        <td class="text-nowrap"><?= e(ExpenseService::day($x['expense_date'])) ?></td>
                        <td>
                            <a class="item-link" href="<?= e(url('expenses/view.php?id=' . $x['id'])) ?>"><?= e($x['title']) ?></a>
                            <?php if ($void): ?>
                                <span class="badge badge-void">Voided</span>
                                <span class="cell-note">Reason: <?= e((string) $x['void_reason']) ?></span>
                            <?php endif; ?>
                            <span class="cell-note d-md-none print-hide"><?= e($x['category_name']) ?> · <?= e(ExpenseService::KIND_SHORT[$x['kind']]) ?><span class="d-sm-none"> · <?= e($method) ?></span></span>
                            <?php if ($x['remarks'] !== null): ?><span class="cell-note d-xl-none print-hide"><?= e(mb_strimwidth($x['remarks'], 0, 90, '…')) ?></span><?php endif; ?>
                        </td>
                        <td class="d-none d-md-table-cell print-cell"><?= e($x['category_name']) ?><span class="d-block"><?= expense_kind_badge($x['kind']) ?></span></td>
                        <td class="text-end text-nowrap"><?php if ($void): ?><del><?= e(peso($x['amount'])) ?></del><span class="cell-note">not counted</span><?php else: ?><?= e(peso($x['amount'])) ?><?php endif; ?></td>
                        <td class="d-none d-sm-table-cell print-cell"><?= e($method) ?></td>
                        <td class="d-none d-xl-table-cell print-cell note-cell"><?= $x['remarks'] !== null ? e(mb_strimwidth($x['remarks'], 0, 140, '…')) : '<span class="text-body-secondary">—</span>' ?></td>
                        <td class="text-center d-none d-sm-table-cell print-hide">
                            <?php if ($receipt !== null): ?>
                                <a class="btn btn-sm btn-icon" href="<?= e($receipt) ?>" target="_blank" rel="noopener" title="Open the receipt of <?= e($x['title']) ?>" aria-label="Open the receipt of <?= e($x['title']) ?> (opens in a new tab)"><i class="bi bi-receipt" aria-hidden="true"></i></a>
                            <?php else: ?>
                                <span class="text-body-secondary" title="No receipt">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap print-hide">
                            <a class="btn btn-sm btn-icon" href="<?= e(url('expenses/view.php?id=' . $x['id'])) ?>" title="View <?= e($x['title']) ?>" aria-label="View <?= e($x['title']) ?>"><i class="bi bi-eye" aria-hidden="true"></i></a>
                            <?php if (!$void && $canEdit): ?>
                                <a class="btn btn-sm btn-icon" href="<?= e(url('expenses/edit.php?id=' . $x['id'])) ?>" title="Edit <?= e($x['title']) ?>" aria-label="Edit <?= e($x['title']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                            <?php endif; ?>
                            <?php if (!$void && $canVoid): ?>
                                <a class="btn btn-sm btn-icon" href="<?= e(url('expenses/void.php?id=' . $x['id'])) ?>" title="Void <?= e($x['title']) ?>" aria-label="Void <?= e($x['title']) ?>"><i class="bi bi-x-circle" aria-hidden="true"></i></a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pager->pages > 1): ?>
            <div class="card-footer d-flex justify-content-center">
                <?= App\Core\View::partial('pagination', ['pager' => $pager, 'base' => $base, 'path' => 'expenses/history.php', 'label' => 'Expense history']) ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
<p class="small text-body-secondary mt-3"><i class="bi bi-info-circle" aria-hidden="true"></i>
    These are recorded expenses, not the cash on hand: the system does not keep a cash balance. Expenses do not change the
    inventory and are not sales.</p>
