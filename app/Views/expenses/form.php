<?php
/**
 * Add / Edit Expense (update 0003). Works without JavaScript; expense-form.js adds a preview of a chosen receipt picture and
 * refuses a wrong file before it is sent. Expects: $mode ('create' or 'edit'), $values (field => text as typed), $errors,
 * $formError (or null), $choices (ExpenseService::choices), $expense (edit: ExpenseService::find; create: null).
 */
use App\Core\OnceToken;
use App\Services\ExpenseService;
use App\Services\ItemImageService;
use App\Services\ReceiptService;

$creating = $mode === 'create';
$action = $creating ? url('expenses/create.php') : url('expenses/edit.php?id=' . $expense['id']);
$pending = $values['receipt_pending'] !== '' ? $values['receipt_pending'] : null;
$current = $creating ? null : ($expense['receipt_file'] ?? null);
$previewSrc = $pending !== null ? ReceiptService::pendingSrc($pending) : ($current !== null ? (string) ReceiptService::src($expense) : '');
$placeholder = asset_url('img/receipt-placeholder.svg');
$maxBytes = ItemImageService::maxBytes();
$groups = ['operating' => 'Business operating expenses', 'withdrawal' => 'Owner’s personal withdrawals (not a business expense)'];
?>
<?php if ($formError !== null): ?>
    <div class="alert alert-danger" role="alert"><i class="bi bi-x-octagon" aria-hidden="true"></i> <?= e($formError) ?></div>
<?php endif; ?>

<form method="post" action="<?= e($action) ?>" enctype="multipart/form-data" novalidate data-once class="expense-form">
    <?= csrf_field() ?>
    <?php if ($creating): ?><input type="hidden" name="<?= e(OnceToken::FIELD) ?>" value="<?= e($values[OnceToken::FIELD]) ?>"><?php endif; ?>
    <div class="row g-3">
        <div class="col-12 col-xl-7">
            <section class="card mb-3" aria-labelledby="expense-title">
                <div class="card-header"><h2 class="card-title" id="expense-title"><i class="bi bi-wallet2" aria-hidden="true"></i> Expense</h2></div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label" for="title">Expense title</label>
                        <input class="form-control<?= invalid($errors, 'title') ?>" id="title" name="title" type="text" maxlength="<?= e(ExpenseService::TITLE_MAX) ?>"
                               value="<?= e($values['title']) ?>" required placeholder="e.g. Store rent for December" autocomplete="off"<?= aria_error($errors, 'title') ?>>
                        <?= field_error($errors, 'title') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="category_id">Expense category</label>
                        <select class="form-select<?= invalid($errors, 'category_id') ?>" id="category_id" name="category_id" required<?= aria_error($errors, 'category_id') ?><?= isset($errors['category_id']) ? '' : ' aria-describedby="category_id-help"' ?>>
                            <option value="">Choose…</option>
                            <?php foreach ($groups as $kind => $label): ?>
                                <?php if ($choices[$kind] !== []): ?>
                                    <optgroup label="<?= e($label) ?>">
                                        <?php foreach ($choices[$kind] as $c): ?>
                                            <option value="<?= e($c['id']) ?>"<?= (string) $c['id'] === $values['category_id'] ? ' selected' : '' ?>><?= e($c['name']) ?><?= (int) $c['is_active'] === 1 ? '' : ' (not in use)' ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text" id="category_id-help">Owner’s personal withdrawals are kept apart: they are never added to the business expenses.
                            <?php if (can('expenses.categories')): ?><a href="<?= e(url('expenses/categories.php')) ?>">Manage categories</a><?php endif; ?></div>
                        <?= field_error($errors, 'category_id') ?>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-12 col-sm-6">
                            <label class="form-label" for="amount">Amount (₱)</label>
                            <input class="form-control<?= invalid($errors, 'amount') ?>" id="amount" name="amount" type="text" inputmode="decimal" maxlength="20"
                                   value="<?= e($values['amount']) ?>" required placeholder="0.00" autocomplete="off"<?= aria_error($errors, 'amount') ?><?= isset($errors['amount']) ? '' : ' aria-describedby="amount-help"' ?>>
                            <div class="form-text" id="amount-help">In Philippine pesos, like 1500 or 1,500.50.</div>
                            <?= field_error($errors, 'amount') ?>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label" for="expense_date">Date of expense</label>
                            <input class="form-control<?= invalid($errors, 'expense_date') ?>" id="expense_date" name="expense_date" type="date" min="2000-01-01" max="<?= e(date('Y-m-d')) ?>"
                                   value="<?= e($values['expense_date']) ?>" required<?= aria_error($errors, 'expense_date') ?>>
                            <?= field_error($errors, 'expense_date') ?>
                        </div>
                    </div>
                    <fieldset class="mb-3"<?= isset($errors['payment_method']) ? ' aria-describedby="payment_method-error"' : '' ?>>
                        <legend class="form-label">Payment method</legend>
                        <div class="method-choices">
                            <?php foreach (ExpenseService::METHODS as $k => $label): ?>
                                <div class="form-check form-check-inline">
                                    <input class="form-check-input<?= invalid($errors, 'payment_method') ?>" type="radio" name="payment_method" id="method_<?= e($k) ?>" value="<?= e($k) ?>"<?= $values['payment_method'] === $k ? ' checked' : '' ?>>
                                    <label class="form-check-label" for="method_<?= e($k) ?>"><?= e($label) ?></label>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <?php if (isset($errors['payment_method'])): ?><div class="invalid-feedback d-block" id="payment_method-error"><?= e($errors['payment_method']) ?></div><?php endif; ?>
                    </fieldset>
                    <div>
                        <label class="form-label" for="remarks">Description / remarks <span class="optional">(optional)</span></label>
                        <textarea class="form-control<?= invalid($errors, 'remarks') ?>" id="remarks" name="remarks" rows="3" maxlength="<?= e(ExpenseService::REMARKS_MAX) ?>"
                                  placeholder="e.g. Paid to the landlord, reference no. 12345"<?= aria_error($errors, 'remarks') ?>><?= e($values['remarks']) ?></textarea>
                        <?= field_error($errors, 'remarks') ?>
                    </div>
                </div>
            </section>
        </div>
        <div class="col-12 col-xl-5">
            <section class="card mb-3" aria-labelledby="receipt-title">
                <div class="card-header"><h2 class="card-title" id="receipt-title"><i class="bi bi-receipt" aria-hidden="true"></i> Receipt or proof of payment <span class="optional">(optional)</span></h2></div>
                <div class="card-body" data-receipt-field data-placeholder="<?= e($placeholder) ?>" data-current-src="<?= e($previewSrc) ?>" data-max-bytes="<?= e($maxBytes) ?>">
                    <div class="receipt-preview-box mb-3">
                        <?php if ($previewSrc !== ''): ?>
                            <a href="<?= e($previewSrc) ?>" target="_blank" rel="noopener" data-receipt-link><img class="receipt-preview" src="<?= e($previewSrc) ?>" alt="The receipt picture" data-receipt-preview></a>
                        <?php else: ?>
                            <img class="receipt-preview is-placeholder" src="<?= e($placeholder) ?>" alt="" data-receipt-preview>
                        <?php endif; ?>
                    </div>
                    <label class="form-label" for="receipt_file"><?= $current !== null || $pending !== null ? 'Replace with another picture' : 'Picture of the receipt' ?></label>
                    <input class="form-control<?= invalid($errors, 'receipt_file') ?>" type="file" id="receipt_file" name="receipt_file" accept="<?= e(ItemImageService::ACCEPT) ?>"
                           data-receipt-file<?= aria_error($errors, 'receipt_file') ?><?= isset($errors['receipt_file']) ? '' : ' aria-describedby="receipt_file-help"' ?>>
                    <div class="form-text" id="receipt_file-help">
                        A photo or screenshot (for example a GCash or bank confirmation): JPG, JPEG, PNG or WEBP, up to <?= e(file_size($maxBytes)) ?>.
                        <?php if ($pending !== null): ?><strong>The picture you chose is kept</strong>: choose another file only to replace it.<?php endif; ?>
                    </div>
                    <?= field_error($errors, 'receipt_file') ?>
                    <div class="form-text image-warning" role="alert" data-receipt-warning hidden></div>
                    <?php if ($current !== null && $pending === null): ?>
                        <div class="form-check mt-2">
                            <input class="form-check-input" type="checkbox" id="receipt_remove" name="receipt_remove" value="1"<?= ($values['receipt_remove'] ?? '') === '1' ? ' checked' : '' ?>>
                            <label class="form-check-label" for="receipt_remove">Remove the current receipt</label>
                        </div>
                    <?php endif; ?>
                    <input type="hidden" name="receipt_pending" value="<?= e($values['receipt_pending']) ?>">
                </div>
            </section>
            <p class="small text-body-secondary"><i class="bi bi-info-circle" aria-hidden="true"></i>
                Expenses are kept apart from the inventory: saving one does not change any stock, capital price or profit figure.
                <?= $creating ? 'A wrong record can be edited or voided later; it is never deleted.' : 'This change is added to the expense’s change history.' ?></p>
        </div>
    </div>

    <div class="d-flex flex-wrap gap-2">
        <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> <?= $creating ? 'Save expense' : 'Save changes' ?></button>
        <a class="btn btn-outline-secondary" href="<?= e($creating ? url(can('expenses.view') ? 'expenses/index.php' : 'index.php') : url('expenses/view.php?id=' . $expense['id'])) ?>">Cancel</a>
    </div>
</form>
