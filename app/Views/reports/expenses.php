<?php
/**
 * R8 Expenses & Cash Outflow. Expects: $r (from, to: the dates covered; totals: ExpenseService::totals; categories:
 * ExpenseService::byCategory; months: ExpenseService::byMonth) and what ReportPage::show passes. Amounts are text; the
 * category shares have one bar each in the brand colour (one series, no legend). Withdrawals are never mixed into the
 * business expenses.
 */
use App\Core\Money;
use App\Services\ExpenseService;

$t = $r['totals'];
$day = static fn (string $d): string => ExpenseService::day($d);
$monthName = static fn (string $ym): string => date('F Y', (int) strtotime($ym . '-01'));
$change = static function (?string $c): string {
    if ($c === null) {
        return '<span class="text-body-secondary">—</span>';
    }
    $n = Money::toCentavos($c);
    return $n === 0 ? '<span class="text-body-secondary">no change</span>' : e(($n > 0 ? '+' : '') . peso($c));
};
$quick = [
    'This month' => [date('Y-m-01'), date('Y-m-d')],
    'Last month' => [date('Y-m-01', (int) strtotime('first day of last month')), date('Y-m-t', (int) strtotime('first day of last month'))],
    'This year' => [date('Y-01-01'), date('Y-m-d')],
    'Last year' => [(date('Y') - 1) . '-01-01', (date('Y') - 1) . '-12-31'],
];
$sumMonths = ['operating' => 0, 'withdrawal' => 0, 'outflow' => 0, 'entries' => 0];
foreach ($r['months'] as $m) {
    foreach (['operating', 'withdrawal', 'outflow'] as $k) {
        $sumMonths[$k] += Money::toCentavos($m[$k]);
    }
    $sumMonths['entries'] += $m['entries'];
}
$monthsCut = count($r['months']) >= ExpenseService::MONTHS_MAX && substr($r['from'], 0, 7) < $r['months'][0]['month'];
?>
<?= App\Core\View::partial('report-head', [
    'more' => 0,
    'note' => 'Recorded expenses ' . $day($r['from']) . ' – ' . $day($r['to']) . '. Not the cash on hand. Owner’s personal withdrawals are shown apart from the business operating expenses.',
] + compact('title', 'path', 'fields', 'f', 'cats', 'brands', 'business', 'words', 'count')) ?>

<nav class="period-links mb-3 print-hide" aria-label="Quick periods">
    <?php foreach ($quick as $label => [$a, $b]): ?>
        <?php $on = $f['from'] === $a && $f['to'] === $b; ?>
        <a class="btn btn-sm <?= $on ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= e(url('reports/expenses.php?from=' . $a . '&to=' . $b)) ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
    <?php $all = $f['from'] === '' && $f['to'] === ''; ?>
    <a class="btn btn-sm <?= $all ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= e(url('reports/expenses.php?from=&to=')) ?>"<?= $all ? ' aria-current="page"' : '' ?>>All dates</a>
</nav>

<p class="small text-body-secondary"><i class="bi bi-info-circle" aria-hidden="true"></i>
    <?= e($day($r['from'])) ?> – <?= e($day($r['to'])) ?>. These are the expenses recorded in the system, not the cash on hand:
    the system keeps no cash balance, and sales are not counted here. Voided expenses are left out.</p>

<div class="card mb-3 report-totals">
    <div class="card-header"><h2 class="card-title" id="sum-title"><i class="bi bi-calculator" aria-hidden="true"></i> Totals for the period</h2></div>
    <div class="table-responsive">
        <table class="table align-middle mb-0 report-table" aria-labelledby="sum-title">
            <thead><tr><th scope="col">Kind</th><th scope="col" class="text-end">Amount</th></tr></thead>
            <tbody>
                <tr><th scope="row"><i class="bi bi-shop text-body-secondary" aria-hidden="true"></i> Business operating expenses</th><td class="text-end text-nowrap"><?= e(peso($t['operating'])) ?></td></tr>
                <tr><th scope="row"><i class="bi bi-person text-body-secondary" aria-hidden="true"></i> Owner’s personal withdrawals <span class="cell-note d-inline">· not a business expense</span></th><td class="text-end text-nowrap"><?= e(peso($t['withdrawal'])) ?></td></tr>
            </tbody>
            <tfoot><tr class="totals-row"><th scope="row">Total cash outflow <span class="cell-note d-inline">· <?= e(number_format($t['entries'])) ?> expense<?= $t['entries'] === 1 ? '' : 's' ?><?= $t['voided'] > 0 ? ', ' . e(number_format($t['voided'])) . ' voided not counted' : '' ?></span></th>
                <td class="text-end text-nowrap"><?= e(peso($t['outflow'])) ?></td></tr></tfoot>
        </table>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header"><h2 class="card-title" id="cat-title"><i class="bi bi-sort-down" aria-hidden="true"></i> Business operating expenses by category, highest first</h2></div>
    <?php if ($r['categories']['operating'] === []): ?>
        <div class="card-body empty-state"><i class="bi bi-inbox" aria-hidden="true"></i><p>No business operating expenses in this period.</p></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle mb-0 report-table category-share-table" aria-labelledby="cat-title">
                <thead><tr><th scope="col" class="text-end">#</th><th scope="col">Category</th><th scope="col" class="text-end">Expenses</th><th scope="col" class="text-end">Amount</th><th scope="col" class="share-col">Share</th></tr></thead>
                <tbody>
                <?php foreach ($r['categories']['operating'] as $i => $c): ?>
                    <tr>
                        <td class="text-end text-body-secondary"><?= e($i + 1) ?></td>
                        <th scope="row"><?= e($c['name']) ?></th>
                        <td class="text-end"><?= e(number_format((int) $c['entries'])) ?></td>
                        <td class="text-end text-nowrap"><?= e(peso($c['total'])) ?></td>
                        <td class="share-col"><span class="share-cell"><progress class="share-bar" max="100" value="<?= e($c['share']) ?>" aria-hidden="true"></progress><span class="share-pct"><?= e($c['share']) ?>%</span></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr class="totals-row"><td></td><th scope="row">Total business operating expenses</th><td></td><td class="text-end text-nowrap"><?= e(peso($t['operating'])) ?></td><td class="share-col">100%</td></tr></tfoot>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card mb-3">
    <div class="card-header"><h2 class="card-title" id="wd-title"><i class="bi bi-person" aria-hidden="true"></i> Owner’s personal withdrawals <span class="optional">(kept apart, not a business expense)</span></h2></div>
    <?php if ($r['categories']['withdrawal'] === []): ?>
        <div class="card-body"><p class="text-body-secondary mb-0">No owner’s personal withdrawals in this period.</p></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle mb-0 report-table" aria-labelledby="wd-title">
                <thead><tr><th scope="col">Category</th><th scope="col" class="text-end">Withdrawals</th><th scope="col" class="text-end">Amount</th></tr></thead>
                <tbody>
                <?php foreach ($r['categories']['withdrawal'] as $c): ?>
                    <tr><th scope="row"><?= e($c['name']) ?></th><td class="text-end"><?= e(number_format((int) $c['entries'])) ?></td><td class="text-end text-nowrap"><?= e(peso($c['total'])) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr class="totals-row"><th scope="row">Total owner’s personal withdrawals</th><td></td><td class="text-end text-nowrap"><?= e(peso($t['withdrawal'])) ?></td></tr></tfoot>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <div class="card-header"><h2 class="card-title" id="month-title"><i class="bi bi-calendar3" aria-hidden="true"></i> Month by month</h2></div>
    <?php if ($monthsCut): ?>
        <div class="card-body pb-0"><p class="small text-body-secondary mb-0">Only the latest <?= e(ExpenseService::MONTHS_MAX) ?> months are listed; the totals above cover the whole period.</p></div>
    <?php endif; ?>
    <div class="table-responsive">
        <table class="table align-middle mb-0 report-table" aria-labelledby="month-title">
            <thead><tr>
                <th scope="col">Month</th>
                <th scope="col" class="text-end">Business expenses</th>
                <th scope="col" class="text-end">Change from the month before</th>
                <th scope="col" class="text-end">Owner withdrawals</th>
                <th scope="col" class="text-end">Total cash outflow</th>
                <th scope="col" class="text-end d-none d-sm-table-cell print-cell">Expenses</th>
            </tr></thead>
            <tbody>
            <?php foreach ($r['months'] as $m): ?>
                <tr>
                    <th scope="row" class="text-nowrap"><?= e($monthName($m['month'])) ?></th>
                    <td class="text-end text-nowrap"><?= e(peso($m['operating'])) ?></td>
                    <td class="text-end text-nowrap"><?= $change($m['change']) ?></td>
                    <td class="text-end text-nowrap"><?= e(peso($m['withdrawal'])) ?></td>
                    <td class="text-end text-nowrap"><?= e(peso($m['outflow'])) ?></td>
                    <td class="text-end d-none d-sm-table-cell print-cell"><?= e(number_format($m['entries'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <?php if (count($r['months']) > 1): ?>
                <tfoot><tr class="totals-row"><th scope="row">Total</th>
                    <td class="text-end text-nowrap"><?= e(peso(Money::fromCentavos($sumMonths['operating']))) ?></td><td></td>
                    <td class="text-end text-nowrap"><?= e(peso(Money::fromCentavos($sumMonths['withdrawal']))) ?></td>
                    <td class="text-end text-nowrap"><?= e(peso(Money::fromCentavos($sumMonths['outflow']))) ?></td>
                    <td class="text-end d-none d-sm-table-cell print-cell"><?= e(number_format($sumMonths['entries'])) ?></td></tr></tfoot>
            <?php endif; ?>
        </table>
    </div>
    <div class="card-footer small text-body-secondary">“Change” compares each month’s business operating expenses with the month before (a plus sign: more was spent). Months of a period that starts or ends mid-month are partial.</div>
</div>
