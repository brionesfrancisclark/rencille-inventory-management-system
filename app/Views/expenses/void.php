<?php
/**
 * Confirmation before voiding an expense (update 0003). Works without JavaScript.
 * Expects: $expense (ExpenseService::find), $values (['reason']), $errors.
 */
use App\Services\ExpenseService;

?>
<div class="card confirm-card">
    <div class="card-body">
        <div class="confirm-item mb-3">
            <?= expense_kind_badge($expense['kind']) ?>
            <strong class="confirm-name"><?= e($expense['title']) ?></strong>
            <span class="cell-note"><?= e(peso($expense['amount'])) ?> · <?= e($expense['category_name']) ?> · <?= e(ExpenseService::day($expense['expense_date'])) ?>
                · <?= e(ExpenseService::METHODS[$expense['payment_method']] ?? $expense['payment_method']) ?></span>
        </div>
        <p>Voiding cancels this expense: it is <strong>not deleted</strong>. It stays in the Expense History, marked
            <span class="badge badge-void">Voided</span>, with the reason, the date and who voided it, and it is left out of every total
            and report. A voided expense cannot be edited or brought back; if it was voided by mistake, record it again.</p>
        <form method="post" action="<?= e(url('expenses/void.php')) ?>" novalidate data-once>
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= e($expense['id']) ?>">
            <div class="mb-3">
                <label class="form-label" for="reason">Reason for voiding</label>
                <input class="form-control<?= invalid($errors, 'reason') ?>" id="reason" name="reason" type="text" maxlength="<?= e(ExpenseService::REASON_MAX) ?>"
                       value="<?= e($values['reason']) ?>" required minlength="3" placeholder="e.g. Recorded twice; wrong amount" autocomplete="off"<?= aria_error($errors, 'reason') ?>>
                <?= field_error($errors, 'reason') ?>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button class="btn btn-danger" type="submit"><i class="bi bi-x-circle" aria-hidden="true"></i> Void this expense</button>
                <a class="btn btn-outline-secondary" href="<?= e(url('expenses/view.php?id=' . $expense['id'])) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
