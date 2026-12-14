<?php
/**
 * Add / edit a subcategory. Expects: $sub (null when adding), $values, $errors, $categories (filterChoices).
 */
use App\Services\CategoryService;

$action = $sub !== null ? url('categories/subcategory-edit.php?id=' . $sub['id']) : url('categories/subcategory-edit.php');
?>
<div class="card form-card">
    <div class="card-body">
        <form method="post" action="<?= e($action) ?>" novalidate data-once>
            <?= csrf_field() ?>
            <div class="row g-3">
                <div class="col-12">
                    <?php if ($sub !== null): ?>
                        <span class="form-label d-block" id="cat-label">Main category</span>
                        <div class="form-control-plaintext" aria-labelledby="cat-label"><?= e($sub['category_name']) ?></div>
                    <?php else: ?>
                        <label class="form-label" for="category_id">Main category</label>
                        <select class="form-select<?= invalid($errors, 'category_id') ?>" id="category_id" name="category_id" required<?= aria_error($errors, 'category_id') ?>>
                            <option value="">Choose…</option>
                            <?php foreach ($categories as $c): ?>
                                <option value="<?= e($c['id']) ?>"<?= $values['category_id'] === (string) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?><?= (int) $c['is_active'] === 1 ? '' : ' (inactive)' ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?= field_error($errors, 'category_id') ?>
                    <?php endif; ?>
                </div>
                <div class="col-12 col-md-8">
                    <label class="form-label" for="name">Name</label>
                    <input class="form-control<?= invalid($errors, 'name') ?>" id="name" name="name" type="text" maxlength="<?= CategoryService::NAME_MAX ?>"
                           value="<?= e($values['name']) ?>" required autocomplete="off"<?= aria_error($errors, 'name') ?><?= isset($errors['name']) ? '' : ' aria-describedby="name-help"' ?>>
                    <div class="form-text" id="name-help">Must be unique within its main category, e.g. "LCD / Display".</div>
                    <?= field_error($errors, 'name') ?>
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label" for="sort_order">Order</label>
                    <input class="form-control<?= invalid($errors, 'sort_order') ?>" id="sort_order" name="sort_order" type="text" inputmode="numeric"
                           value="<?= e($values['sort_order']) ?>" placeholder="0" autocomplete="off"<?= aria_error($errors, 'sort_order') ?>>
                    <?= field_error($errors, 'sort_order') ?>
                </div>
                <div class="col-12">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="is_active" name="is_active" value="1"<?= $values['is_active'] ? ' checked' : '' ?>>
                        <label class="form-check-label" for="is_active">In use <span class="cell-note">Inactive subcategories are hidden from Add Item; their items stay.</span></label>
                    </div>
                </div>
            </div>
            <div class="d-flex flex-wrap gap-2 mt-4">
                <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> <?= $sub !== null ? 'Save changes' : 'Add subcategory' ?></button>
                <a class="btn btn-outline-secondary" href="<?= e(url('categories/index.php')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
