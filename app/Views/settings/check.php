<?php
/** Settings -> Check data. Expects: $r (App\Services\DataCheckService::run). */
use App\Services\DataCheckService;

$items = number_format($r['items']) . ' item' . ($r['items'] === 1 ? '' : 's');
$checks = [
    ['stock', 'Stock', 'The quantity of every item equals the sum of its stock movements.'],
    ['prices', 'Prices', 'The capital and retail price of every item are the newest ones in its price history.'],
    ['codes', 'Item codes', 'The code of every item is in the permanent list of used codes.'],
];
$dataWrong = $r['stock']['total'] + $r['prices']['total'] + $r['codes']['total'] > 0;
$allGood = !$dataWrong && $r['triggers'] === [];
$badge = static fn (bool $good, string $bad): string => $good
    ? '<span class="badge badge-ok"><i class="bi bi-check2" aria-hidden="true"></i> OK</span>'
    : '<span class="badge badge-out">' . e($bad) . '</span>';
?>
<?= App\Core\View::partial('settings-tabs', ['tab' => 'check']) ?>
<?php if ($allGood): ?>
    <div class="alert alert-success settings-card" role="status"><i class="bi bi-check-circle" aria-hidden="true"></i> <strong>Everything matches.</strong> <?= e($items) ?> checked just now.</div>
<?php else: ?>
    <div class="alert alert-danger settings-card" role="alert"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <strong>Some checks found a problem.</strong>
        <?php if ($dataWrong): ?>The database was probably changed outside this system, for example in phpMyAdmin. Nothing was repaired.
            Make a backup now and keep it, then ask the person who looks after this system, or restore your last good backup.<?php endif; ?></div>
<?php endif; ?>
<div class="card settings-card">
    <div class="card-body">
        <p class="text-body-secondary">This page compares the records with their own history. It only reads: nothing is changed.</p>
        <ul class="list-group list-group-flush check-list">
            <?php foreach ($checks as [$key, $label, $rule]): $c = $r[$key]; ?>
                <li class="list-group-item px-0 bg-transparent" id="check-<?= e($key) ?>">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div><h2 class="sub-title mb-1"><?= e($label) ?></h2><p class="small text-body-secondary mb-0"><?= e($rule) ?></p></div>
                        <?= $badge($c['total'] === 0, number_format($c['total']) . ' wrong') ?>
                    </div>
                    <?php if ($c['total'] > 0): ?>
                        <ul class="small mt-2 mb-0">
                            <?php foreach ($c['rows'] as $i): ?>
                                <li><?= item_link($i['id'], $i['item_code'] . ' · ' . $i['name']) ?><?php if ($key === 'stock'): ?>:
                                    shows <?= e(number_format((int) $i['shown'])) ?>, the movements add up to <?= e(number_format((int) $i['history'])) ?>
                                <?php elseif ($key === 'prices' && can('capital.view') && can('retail_price.view')): ?>: shows capital <?= e(peso($i['capital_price'])) ?> and retail <?= e(peso($i['retail_price'])) ?>;
                                    <?= $i['new_capital_price'] === null ? 'no price history' : 'the history says ' . e(peso($i['new_capital_price'])) . ' and ' . e(peso($i['new_retail_price'])) ?>
                                <?php elseif ($key === 'prices'): ?>: <?= $i['new_capital_price'] === null ? 'no price history' : 'the prices differ from the price history' ?>
                                <?php endif; ?></li>
                            <?php endforeach; ?>
                        </ul>
                        <?php if ($c['total'] > DataCheckService::LIST_LIMIT): ?><p class="small mb-0">Only the first <?= e(DataCheckService::LIST_LIMIT) ?> are listed.</p><?php endif; ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
            <li class="list-group-item px-0 bg-transparent" id="check-triggers">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div><h2 class="sub-title mb-1">Code protection</h2><p class="small text-body-secondary mb-0">The 4 database rules that keep a used item code from ever being used again are in place.</p></div>
                    <?= $badge($r['triggers'] === [], $r['triggers'] === null ? 'Not checked' : count($r['triggers']) . ' missing') ?>
                </div>
                <?php if ($r['triggers'] !== []): ?>
                    <p class="small mt-2 mb-0"><?= $r['triggers'] === null ? 'The maintenance account could not log in.' : 'Missing or changed: ' . e(implode(', ', $r['triggers'])) . '.' ?>
                        Run <strong>tools\setup.bat</strong> in the system's folder: it puts the rules back, keeps your data, and says what is wrong if it can't.</p>
                <?php endif; ?>
            </li>
        </ul>
    </div>
</div>
