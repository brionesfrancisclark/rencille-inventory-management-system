<?php
/**
 * Activity of one staff account (update 0004). Expects: $target, $events (UserService::activity), $work
 * (UserService::recentWork, already limited to what the viewer may see), $permissionCount.
 */
use App\Services\InventoryService;
use App\Services\UserService;

$active = (int) $target['is_active'] === 1;
$priceSources = ['initial' => 'Initial price', 'manual' => 'Price change', 'stock_in' => 'Stock in (average cost)'];
$expenseChanges = ['created' => 'Expense recorded', 'edited' => 'Expense edited', 'voided' => 'Expense voided'];
?>
<div class="row g-3 mb-3">
    <?php foreach ([
        ['Status', $active ? 'Active' : 'Inactive', $active ? 'bi-person-check' : 'bi-person-slash'],
        ['Permissions', number_format($permissionCount), 'bi-ui-checks'],
        ['Last login', $target['last_login_at'] === null ? 'Never' : when($target['last_login_at']), 'bi-box-arrow-in-right'],
        ['Password set', when($target['password_changed_at']), 'bi-key'],
    ] as [$label, $value, $icon]): ?>
        <div class="col-6 col-xl-3">
            <div class="card stat-card stat-small h-100">
                <div class="card-body">
                    <div class="stat-icon"><i class="bi <?= e($icon) ?>" aria-hidden="true"></i></div>
                    <div><div class="stat-label"><?= e($label) ?></div><div class="stat-value stat-text"><?= e($value) ?></div></div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<div class="row g-3">
    <section class="col-12 col-xxl-6" aria-labelledby="events-title">
        <div class="card h-100">
            <div class="card-header"><h2 class="card-title" id="events-title"><i class="bi bi-shield-check" aria-hidden="true"></i> Account events</h2></div>
            <?php if ($events === []): ?>
                <div class="card-body empty-state"><i class="bi bi-inbox" aria-hidden="true"></i><p>Nothing recorded yet.</p></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th scope="col">When</th><th scope="col">Event</th><th scope="col" class="d-none d-md-table-cell">By</th></tr></thead>
                        <tbody>
                        <?php foreach ($events as $a): ?>
                            <tr>
                                <td class="text-nowrap"><?= e(when($a['created_at'])) ?></td>
                                <td>
                                    <span class="<?= $a['action'] === 'denied' ? 'text-danger-emphasis' : '' ?>"><?= e(UserService::ACTIONS[$a['action']] ?? $a['action']) ?></span>
                                    <?php if ($a['details'] !== null && $a['details'] !== ''): ?><span class="cell-note"><?= e($a['details']) ?></span><?php endif; ?>
                                </td>
                                <td class="d-none d-md-table-cell"><?= e($a['actor_name'] ?? ($a['action'] === 'login' || $a['action'] === 'denied' ? '—' : 'System')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
    <section class="col-12 col-xxl-6" aria-labelledby="work-title">
        <div class="card h-100">
            <div class="card-header"><h2 class="card-title" id="work-title"><i class="bi bi-clock-history" aria-hidden="true"></i> Recorded work</h2></div>
            <?php if ($work === []): ?>
                <div class="card-body empty-state"><i class="bi bi-inbox" aria-hidden="true"></i><p>No stock movements, price changes or expenses recorded by this account<?= can('movements.view') && can('prices.history') && can('expenses.view') ? '' : ' that you may see' ?>.</p></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th scope="col">When</th><th scope="col">What</th><th scope="col" class="text-end">Quantity</th></tr></thead>
                        <tbody>
                        <?php foreach ($work as $w): ?>
                            <tr>
                                <td class="text-nowrap"><?= e(when($w['at'])) ?></td>
                                <td>
                                    <?php if ($w['kind'] === 'movement'): ?>
                                        <?= e(InventoryService::TYPES[$w['what']] ?? $w['what']) ?> · <?= e(mb_strtolower(InventoryService::reasonLabel((string) $w['reason']))) ?>
                                    <?php elseif ($w['kind'] === 'price'): ?>
                                        <?= e($priceSources[$w['what']] ?? $w['what']) ?>
                                    <?php else: ?>
                                        <?= e($expenseChanges[$w['what']] ?? $w['what']) ?>
                                    <?php endif; ?>
                                    <span class="cell-note"><?= $w['item_code'] !== null ? e($w['item_code']) . ' · ' : '' ?><?= e($w['name']) ?></span>
                                </td>
                                <td class="text-end"><?= $w['qty'] === null ? '' : e(((int) $w['qty'] > 0 ? '+' : '') . (int) $w['qty']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
</div>
