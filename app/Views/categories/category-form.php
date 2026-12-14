<?php
/**
 * Add / edit a main category. Expects: $cat (null when adding), $values, $errors, $formError.
 */
use App\Services\CategoryService;

$locked = $cat !== null && (int) $cat['items'] > 0;
$action = $cat !== null ? url('categories/category-edit.php?id=' . $cat['id']) : url('categories/category-edit.php');
?>
<div class="card form-card">
    <div class="card-body">
        <?php if ($formError !== null): ?>
            <div class="alert alert-danger" role="alert"><i class="bi bi-x-octagon" aria-hidden="true"></i> <?= e($formError) ?></div>
        <?php endif; ?>
        <form method="post" action="<?= e($action) ?>" novalidate data-once>
            <?= csrf_field() ?>
            <div class="row g-3">
                <div class="col-12 col-md-8">
                    <label class="form-label" for="name">Name</label>
                    <input class="form-control<?= invalid($errors, 'name') ?>" id="name" name="name" type="text" maxlength="<?= CategoryService::NAME_MAX ?>"
                           value="<?= e($values['name']) ?>" required autocomplete="off"<?= aria_error($errors, 'name') ?>>
                    <?= field_error($errors, 'name') ?>
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label" for="code">Code</label>
                    <input class="form-control code-input<?= invalid($errors, 'code') ?>" id="code" name="code" type="text" maxlength="6"
                           value="<?= e($values['code']) ?>" required autocomplete="off" autocapitalize="characters" spellcheck="false"
                           <?= $locked ? 'readonly' : '' ?><?= aria_error($errors, 'code') ?><?= isset($errors['code']) ? '' : ' aria-describedby="code-help"' ?>>
                    <div class="form-text" id="code-help"><?= $locked
                            ? 'Fixed: this category has items, and their codes start with ' . e($cat['code']) . '.'
                            : '2 to 6 letters, e.g. CP. Automatic item codes start with it: CP-00001.' ?></div>
                    <?= field_error($errors, 'code') ?>
                </div>
                <div class="col-12">
                    <fieldset<?= aria_error($errors, 'detail_type') ?>>
                        <legend class="form-label fs-6">Detail type</legend>
                        <?php foreach (CategoryService::DETAIL_TYPES as $k => $label): ?>
                            <div class="form-check">
                                <input class="form-check-input<?= invalid($errors, 'detail_type') ?>" type="radio" name="detail_type" id="dt-<?= e($k) ?>" value="<?= e($k) ?>"<?= $values['detail_type'] === $k ? ' checked' : '' ?>>
                                <label class="form-check-label" for="dt-<?= e($k) ?>">
                                    <?= e($label) ?>
                                    <span class="cell-note"><?= $k === 'phone_compatibility'
                                            ? 'Items are linked to the phone models they fit (cellphone parts).'
                                            : 'Items have Specifications and Compatibility notes (computer, CCTV, Piso WiFi …).' ?></span>
                                </label>
                            </div>
                        <?php endforeach; ?>
                        <?= field_error($errors, 'detail_type') ?>
                    </fieldset>
                </div>
                <div class="col-12">
                    <label class="form-label" for="description">Description <span class="optional">(optional)</span></label>
                    <input class="form-control<?= invalid($errors, 'description') ?>" id="description" name="description" type="text"
                           maxlength="<?= CategoryService::DESCRIPTION_MAX ?>" value="<?= e($values['description']) ?>" autocomplete="off"<?= aria_error($errors, 'description') ?>>
                    <?= field_error($errors, 'description') ?>
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label" for="sort_order">Order</label>
                    <input class="form-control<?= invalid($errors, 'sort_order') ?>" id="sort_order" name="sort_order" type="text" inputmode="numeric"
                           value="<?= e($values['sort_order']) ?>" placeholder="0" autocomplete="off"<?= aria_error($errors, 'sort_order') ?><?= isset($errors['sort_order']) ? '' : ' aria-describedby="sort-help"' ?>>
                    <div class="form-text" id="sort-help">Lower numbers are listed first.</div>
                    <?= field_error($errors, 'sort_order') ?>
                </div>
                <div class="col-12">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="is_active" name="is_active" value="1"<?= $values['is_active'] ? ' checked' : '' ?>>
                        <label class="form-check-label" for="is_active">In use <span class="cell-note">Inactive categories are hidden from Add Item; their items stay.</span></label>
                    </div>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2 mt-4">
                <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> <?= $cat !== null ? 'Save changes' : 'Add main category' ?></button>
                <a class="btn btn-outline-secondary" href="<?= e(url('categories/index.php')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
