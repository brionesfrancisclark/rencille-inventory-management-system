<?php
/**
 * Add / rename a phone brand. Expects: $brand (null when adding), $values, $errors.
 */
use App\Services\CompatibilityService as C;

$action = $brand !== null ? url('compatibility/brand-edit.php?id=' . $brand['id']) : url('compatibility/brand-edit.php');
$back = $brand !== null ? url('compatibility/brands.php?brand=' . $brand['id']) : url('compatibility/brands.php');
?>
<div class="card form-card">
    <div class="card-body">
        <form method="post" action="<?= e($action) ?>" novalidate data-once>
            <?= csrf_field() ?>
            <label class="form-label" for="name">Brand name</label>
            <input class="form-control<?= invalid($errors, 'name') ?>" id="name" name="name" type="text" maxlength="<?= C::BRAND_MAX ?>"
                   value="<?= e($values['name']) ?>" required autocomplete="off"<?= aria_error($errors, 'name') ?><?= isset($errors['name']) ? '' : ' aria-describedby="name-help"' ?>>
            <div class="form-text" id="name-help">Each brand is entered once, e.g. "Apple", "Samsung". At most <?= C::BRAND_MAX ?> characters.</div>
            <?= field_error($errors, 'name') ?>
            <?php if ($brand !== null && (int) $brand['models'] > 0): ?>
                <p class="small text-body-secondary mt-2 mb-0">The new name is shown for its <?= e($brand['models']) ?> model<?= (int) $brand['models'] === 1 ? '' : 's' ?> and their links at once.</p>
            <?php endif; ?>
            <div class="d-flex flex-wrap gap-2 mt-4">
                <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> <?= $brand !== null ? 'Save name' : 'Add brand' ?></button>
                <a class="btn btn-outline-secondary" href="<?= e($back) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
