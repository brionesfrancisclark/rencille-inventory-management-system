<?php
/**
 * The confirmation pages of one part-model pair (docs/PLAN.md Section 7): Register (from a "mentioned but not
 * registered" suggestion: nothing is linked until this form is sent), Edit note, Remove. Work without JavaScript.
 * Expects: $mode ('add-confirm', 'edit' or 'remove'), $item, $model, $link (or null), $blocker, $errors, $values, $return.
 */
use App\Services\CompatibilityService as C;

$pair = $model['brand_name'] . ' ' . $model['name'];
?>
<div class="card confirm-card">
    <div class="card-body">
        <div class="link-pair mb-3">
            <div class="confirm-item">
                <span class="code-chip"><?= e($item['item_code']) ?></span>
                <strong class="confirm-name"><?= e($item['name']) ?></strong>
                <span class="cell-note"><?= e($item['category_name']) ?> › <?= e($item['subcategory_name']) ?></span>
            </div>
            <div class="link-pair-icon" aria-hidden="true"><i class="bi bi-link-45deg"></i></div>
            <div class="confirm-item">
                <i class="bi bi-phone" aria-hidden="true"></i>
                <strong class="confirm-name"><?= e($pair) ?></strong>
                <?php if ($model['other_names'] !== null): ?><span class="cell-note">Other names / model codes: <?= e($model['other_names']) ?></span><?php endif; ?>
            </div>
        </div>

        <?php if ($blocker !== null): ?>
            <div class="alert alert-warning" role="alert"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <?= e($blocker) ?></div>
            <a class="btn btn-outline-secondary" href="<?= e($return) ?>">Back</a>

        <?php elseif ($mode === 'add-confirm' && $link !== null && $errors === []): ?>
            <div class="alert alert-info" role="status"><i class="bi bi-info-circle" aria-hidden="true"></i> This part is already registered as compatible with <?= e($pair) ?>.</div>
            <a class="btn btn-outline-secondary" href="<?= e($return) ?>">Back</a>

        <?php elseif ($mode === 'add-confirm'): ?>
            <p>Register <strong><?= e($item['name']) ?></strong> as compatible with <strong><?= e($pair) ?></strong>?
                Do this only after checking that the part really fits this phone: its name mentioning the model is not proof.</p>
            <form method="post" action="<?= e(url('compatibility/link.php')) ?>" novalidate data-once>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="from" value="register">
                <input type="hidden" name="item_id" value="<?= e($item['id']) ?>">
                <input type="hidden" name="model_ids[]" value="<?= e($model['id']) ?>">
                <input type="hidden" name="return" value="<?= e($return) ?>">
                <?php if (isset($errors['model_ids'])): ?>
                    <div class="alert alert-danger" role="alert"><?= e($errors['model_ids']) ?></div>
                <?php endif; ?>
                <label class="form-label" for="notes">Note <span class="optional">(optional)</span></label>
                <input class="form-control<?= invalid($errors, 'notes') ?>" id="notes" name="notes" type="text" maxlength="<?= C::NOTE_MAX ?>"
                       value="<?= e($values['notes']) ?>" autocomplete="off" placeholder="e.g. needs frame transfer"<?= aria_error($errors, 'notes') ?>>
                <?= field_error($errors, 'notes') ?>
                <div class="d-flex flex-wrap gap-2 mt-3">
                    <button class="btn btn-primary" type="submit"><i class="bi bi-link-45deg" aria-hidden="true"></i> Register as compatible</button>
                    <a class="btn btn-outline-secondary" href="<?= e($return) ?>">Cancel</a>
                </div>
            </form>

        <?php elseif ($mode === 'edit'): ?>
            <form method="post" action="<?= e(url('compatibility/link.php')) ?>" novalidate data-once>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="item_id" value="<?= e($item['id']) ?>">
                <input type="hidden" name="model_id" value="<?= e($model['id']) ?>">
                <input type="hidden" name="return" value="<?= e($return) ?>">
                <label class="form-label" for="notes">Note <span class="optional">(optional — leave empty to clear it)</span></label>
                <input class="form-control<?= invalid($errors, 'notes') ?>" id="notes" name="notes" type="text" maxlength="<?= C::NOTE_MAX ?>"
                       value="<?= e($values['notes']) ?>" autocomplete="off" placeholder="e.g. needs frame transfer"<?= aria_error($errors, 'notes') ?>>
                <?= field_error($errors, 'notes') ?>
                <div class="form-text">Registered <?= e(date('M j, Y g:i A', strtotime($link['created_at']))) ?>.</div>
                <div class="d-flex flex-wrap gap-2 mt-3">
                    <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> Save note</button>
                    <a class="btn btn-outline-secondary" href="<?= e($return) ?>">Cancel</a>
                </div>
            </form>

        <?php else: ?>
            <p>Remove the link between this part and <strong><?= e($pair) ?></strong>? The part (with its stock and history) and the phone model are kept; only the registration that they fit together is removed.</p>
            <?php if ($link['notes'] !== null): ?><p class="small text-body-secondary">Its note: “<?= e($link['notes']) ?>”</p><?php endif; ?>
            <form method="post" action="<?= e(url('compatibility/link.php')) ?>" class="d-flex flex-wrap gap-2" data-once>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="remove">
                <input type="hidden" name="item_id" value="<?= e($item['id']) ?>">
                <input type="hidden" name="model_id" value="<?= e($model['id']) ?>">
                <input type="hidden" name="return" value="<?= e($return) ?>">
                <button class="btn btn-danger" type="submit"><i class="bi bi-x-lg" aria-hidden="true"></i> Remove link</button>
                <a class="btn btn-outline-secondary" href="<?= e($return) ?>">Cancel</a>
            </form>
        <?php endif; ?>
    </div>
</div>
