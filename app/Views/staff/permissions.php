<?php
/**
 * Permissions of one staff account (update 0004; administrator only). Expects: $target, $selected, $unsaved, $total.
 */
?>
<?php if ($unsaved): ?>
    <div class="alert alert-warning" role="status"><i class="bi bi-exclamation-circle" aria-hidden="true"></i>
        Not saved yet. Check the ticks below, then press <strong>Save permissions</strong>.</div>
<?php endif; ?>
<?php if ((int) $target['is_active'] !== 1): ?>
    <div class="alert alert-secondary" role="note"><i class="bi bi-person-slash" aria-hidden="true"></i>
        This account is switched off: it cannot log in, whatever is ticked here.</div>
<?php endif; ?>
<p class="text-body-secondary">Tick only what <?= e($target['full_name']) ?> needs. Every permission is checked by the server on
    every page and every form, not only hidden from the menu. Changes apply from their next click. Of <?= e($total) ?> permissions,
    <strong><?= e(count($selected)) ?></strong> <?= count($selected) === 1 ? 'is' : 'are' ?> ticked.</p>

<form method="post" action="<?= e(url('staff/permissions.php')) ?>" novalidate data-once>
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= e($target['id']) ?>">
    <?= App\Core\View::partial('permission-picker', ['selected' => $selected]) ?>
    <div class="form-actions sticky-actions d-flex flex-wrap gap-2">
        <button class="btn btn-primary" type="submit" name="save" value="1"><i class="bi bi-check2" aria-hidden="true"></i> Save permissions</button>
        <a class="btn btn-outline-secondary" href="<?= e(url('staff/index.php')) ?>">Cancel</a>
    </div>
</form>
