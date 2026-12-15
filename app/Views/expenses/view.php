<?php
/**
 * Expense details (update 0003). Expects: $expense (ExpenseService::find), $changes (ExpenseService::changes).
 */
use App\Services\ExpenseService;
use App\Services\ReceiptService;

$void = (int) $expense['is_void'] === 1;
$withdrawal = $expense['kind'] === 'withdrawal';
$when = static fn (string $dt): string => date('M j, Y g:i A', (int) strtotime($dt));
$receiptSrc = ReceiptService::src($expense);
$changeIcons = ['created' => 'bi-plus-circle', 'edited' => 'bi-pencil', 'voided' => 'bi-x-circle'];
$canEdit = can('expenses.edit');   // each button only with its permission (update 0004); the pages check it again
?>
<div class="item-head mb-3">
    <div class="item-meta">
        <?= expense_kind_badge($expense['kind']) ?>
        <?php if ($void): ?><span class="badge badge-void">Voided</span><?php endif; ?>
        <span class="text-body-secondary"><?= e($expense['category_name']) ?> · <?= e(ExpenseService::day($expense['expense_date'])) ?></span>
    </div>
    <div class="item-actions" role="group" aria-label="Expense actions">
        <?php if (!$void): ?>
            <?php if ($canEdit): ?><a class="btn btn-primary btn-sm" href="<?= e(url('expenses/edit.php?id=' . $expense['id'])) ?>"><i class="bi bi-pencil" aria-hidden="true"></i> Edit</a><?php endif; ?>
            <?php if (can('expenses.void')): ?><a class="btn btn-outline-danger btn-sm" href="<?= e(url('expenses/void.php?id=' . $expense['id'])) ?>"><i class="bi bi-x-circle" aria-hidden="true"></i> Void</a><?php endif; ?>
        <?php endif; ?>
        <?php if (can('expenses.add')): ?><a class="btn btn-outline-primary btn-sm" href="<?= e(url('expenses/create.php?category=' . $expense['category_id'])) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add another in this category</a><?php endif; ?>
        <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('expenses/history.php')) ?>"><i class="bi bi-list-ul" aria-hidden="true"></i> Expense History</a>
    </div>
</div>

<?php if ($void): ?>
    <div class="alert alert-secondary" role="status">
        <i class="bi bi-x-circle" aria-hidden="true"></i>
        This expense was <strong>voided</strong> on <?= e($when((string) $expense['voided_at'])) ?><?= $expense['voided_by_name'] !== null ? ' by ' . e($expense['voided_by_name']) : '' ?>.
        <span class="d-block">Reason: <?= e((string) $expense['void_reason']) ?></span>
        <span class="d-block small">It is kept here and in the Expense History, and it is left out of every total.</span>
    </div>
<?php endif; ?>

<section aria-label="Amount" class="row g-3 mb-3">
    <div class="col-12 col-md-6 col-xl-4">
        <div class="card stat-card h-100<?= $void ? ' stat-void' : '' ?>">
            <div class="card-body">
                <div class="stat-icon"><i class="bi <?= $withdrawal ? 'bi-person' : 'bi-wallet2' ?>" aria-hidden="true"></i></div>
                <div class="stat-label"><?= $withdrawal ? 'Withdrawn by the owner' : 'Amount spent' ?></div>
                <div class="stat-value"><?php if ($void): ?><del><?= e(peso($expense['amount'])) ?></del><?php else: ?><?= e(peso($expense['amount'])) ?><?php endif; ?></div>
                <div class="stat-hint"><?= $void ? 'Voided: not counted in any total' : e(ExpenseService::KINDS[$expense['kind']]) ?></div>
            </div>
        </div>
    </div>
    <div class="col-12 col-md-6 col-xl-8 d-flex align-items-center">
        <p class="small text-body-secondary mb-0">
            <i class="bi bi-info-circle" aria-hidden="true"></i>
            <?php if ($withdrawal): ?>
                An owner’s personal withdrawal is money taken out of the business for personal use. It is counted in the cash
                outflow but <strong>never</strong> as a business operating expense.
            <?php else: ?>
                A business operating expense is a cost of running the shop. It is counted in the business expenses and in the
                cash outflow.
            <?php endif; ?>
            Expenses do not change the inventory, and they are not sales. This is the amount recorded, not the cash on hand.
        </p>
    </div>
</section>

<div class="row g-3 mb-3">
    <section class="col-12 col-xl-7" aria-labelledby="details-title">
        <div class="card h-100">
            <div class="card-header"><h2 class="card-title" id="details-title"><i class="bi bi-card-text" aria-hidden="true"></i> Details</h2></div>
            <div class="card-body">
                <dl class="detail-list mb-0">
                    <dt>Title</dt><dd><?= e($expense['title']) ?></dd>
                    <dt>Amount</dt><dd><?= e(peso($expense['amount'])) ?><?= $void ? ' <span class="badge badge-void">Voided</span>' : '' ?></dd>
                    <dt>Category</dt><dd><?= e($expense['category_name']) ?><?= (int) $expense['category_active'] === 1 ? '' : ' <span class="text-body-secondary small">(not in use)</span>' ?></dd>
                    <dt>Kind</dt><dd><?= e(ExpenseService::KINDS[$expense['kind']]) ?></dd>
                    <dt>Date of expense</dt><dd><?= e(ExpenseService::day($expense['expense_date'])) ?></dd>
                    <dt>Payment method</dt><dd><?= e(ExpenseService::METHODS[$expense['payment_method']] ?? $expense['payment_method']) ?></dd>
                    <dt>Recorded</dt><dd><?= e($when($expense['created_at'])) ?> by <?= e($expense['recorded_by']) ?></dd>
                    <dt>Last changed</dt><dd><?= e($when($expense['updated_at'])) ?></dd>
                </dl>
                <h3 class="sub-title mt-3">Description / remarks</h3>
                <?php if ($expense['remarks'] !== null): ?>
                    <p class="text-pre mb-0"><?= e($expense['remarks']) ?></p>
                <?php else: ?>
                    <p class="text-body-secondary mb-0">No remarks.</p>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <section class="col-12 col-xl-5" aria-labelledby="receipt-title">
        <div class="card h-100">
            <div class="card-header"><h2 class="card-title" id="receipt-title"><i class="bi bi-receipt" aria-hidden="true"></i> Receipt or proof of payment</h2></div>
            <div class="card-body">
                <?php if ($receiptSrc !== null): ?>
                    <div class="receipt-preview-box mb-2">
                        <a href="<?= e($receiptSrc) ?>" target="_blank" rel="noopener" title="Open the receipt in a new tab"><img class="receipt-preview" src="<?= e($receiptSrc) ?>" alt="Receipt of <?= e($expense['title']) ?>"></a>
                    </div>
                    <a class="btn btn-outline-primary btn-sm" href="<?= e($receiptSrc) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Open full size<span class="visually-hidden"> (opens in a new tab)</span></a>
                <?php else: ?>
                    <p class="text-body-secondary mb-0">No receipt picture<?= $void || !$canEdit ? '.' : ' — <a href="' . e(url('expenses/edit.php?id=' . $expense['id'])) . '#receipt-title">add one</a>.' ?></p>
                <?php endif; ?>
            </div>
        </div>
    </section>
</div>

<section class="card mb-3" aria-labelledby="changes-title">
    <div class="card-header"><h2 class="card-title" id="changes-title"><i class="bi bi-clock-history" aria-hidden="true"></i> Change history <span class="count-pill"><?= e(count($changes)) ?></span></h2></div>
    <div class="card-body">
        <?php if ($changes === []): ?>
            <p class="text-body-secondary mb-0">No changes recorded.</p>
        <?php else: ?>
            <ol class="expense-changes list-unstyled mb-0">
                <?php foreach ($changes as $c): ?>
                    <li class="expense-change">
                        <div class="expense-change-head">
                            <i class="bi <?= e($changeIcons[$c['change_type']] ?? 'bi-dot') ?>" aria-hidden="true"></i>
                            <strong><?= e(ExpenseService::CHANGES[$c['change_type']] ?? $c['change_type']) ?></strong>
                            <span class="cell-note"><?= e($when($c['changed_at'])) ?> · <?= e($c['user_name']) ?></span>
                        </div>
                        <?php if ($c['details'] !== null): ?><p class="text-pre small mb-0"><?= e($c['details']) ?></p><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </div>
</section>
