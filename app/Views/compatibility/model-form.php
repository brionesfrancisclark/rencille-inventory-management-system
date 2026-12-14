<?php
/**
 * Add / edit a phone model. Expects: $model (null when adding), $values, $errors, $brands, $return (or null).
 */
use App\Services\CompatibilityService as C;

$action = $model !== null ? url('compatibility/model-edit.php?id=' . $model['id']) : url('compatibility/model-edit.php');
$back = $return ?? ($model !== null ? url('compatibility/brands.php?brand=' . $model['brand_id'])
    : url('compatibility/brands.php' . ($values['brand_id'] !== '' && $values['brand_id'] !== '0' ? '?brand=' . rawurlencode($values['brand_id']) : '')));
?>
<div class="card form-card">
    <div class="card-body">
        <?php if ($brands === []): ?>
            <p class="mb-3">Add a brand first: every phone model belongs to a brand.</p>
            <a class="btn btn-primary" href="<?= e(url('compatibility/brand-edit.php')) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add brand</a>
        <?php else: ?>
        <form method="post" action="<?= e($action) ?>" novalidate data-once>
            <?= csrf_field() ?>
            <?php if ($return !== null): ?><input type="hidden" name="return" value="<?= e($return) ?>"><?php endif; ?>
            <div class="row g-3">
                <div class="col-12 col-md-5">
                    <label class="form-label" for="brand_id">Brand</label>
                    <select class="form-select<?= invalid($errors, 'brand_id') ?>" id="brand_id" name="brand_id" required<?= aria_error($errors, 'brand_id') ?>>
                        <option value="">Choose…</option>
                        <?php foreach ($brands as $b): ?>
                            <option value="<?= e($b['id']) ?>"<?= $values['brand_id'] === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= field_error($errors, 'brand_id') ?>
                </div>
                <div class="col-12 col-md-7">
                    <label class="form-label" for="name">Model name</label>
                    <input class="form-control<?= invalid($errors, 'name') ?>" id="name" name="name" type="text" maxlength="<?= C::MODEL_MAX ?>"
                           value="<?= e($values['name']) ?>" required autocomplete="off" placeholder="e.g. Galaxy A12"<?= aria_error($errors, 'name') ?><?= isset($errors['name']) ? '' : ' aria-describedby="name-help"' ?>>
                    <div class="form-text" id="name-help">Unique within the brand. Without the brand name: "iPhone 11", not "Apple iPhone 11".</div>
                    <?= field_error($errors, 'name') ?>
                </div>
                <div class="col-12">
                    <label class="form-label" for="other_names">Other names / model codes <span class="optional">(optional)</span></label>
                    <input class="form-control<?= invalid($errors, 'other_names') ?>" id="other_names" name="other_names" type="text" maxlength="<?= C::OTHER_MAX ?>"
                           value="<?= e($values['other_names']) ?>" autocomplete="off" placeholder="e.g. SM-A125F, A125"<?= aria_error($errors, 'other_names') ?><?= isset($errors['other_names']) ? '' : ' aria-describedby="other-help"' ?>>
                    <div class="form-text" id="other-help">Separate with commas. Searchable: typing any of them finds this model.</div>
                    <?= field_error($errors, 'other_names') ?>
                </div>
            </div>
            <?php if ($model !== null && (int) $model['parts'] > 0): ?>
                <p class="small text-body-secondary mt-3 mb-0">Linked to <?= e($model['parts']) ?> part<?= (int) $model['parts'] === 1 ? '' : 's' ?>; the links stay when the name or brand changes.</p>
            <?php endif; ?>
            <div class="d-flex flex-wrap gap-2 mt-4">
                <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> <?= $model !== null ? 'Save changes' : 'Add model' ?></button>
                <a class="btn btn-outline-secondary" href="<?= e($back) ?>">Cancel</a>
            </div>
        </form>
        <?php endif; ?>
    </div>
</div>
