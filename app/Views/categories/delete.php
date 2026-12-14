<?php
/**
 * Confirm deleting a main category or subcategory; for a used subcategory, move its items first.
 * Expects: $isCategory, $record (findCategory / findSubcategory), $subCount, $errors, $targets (choices).
 */
$items = (int) $record['items'];
$field = $isCategory ? 'category' : 'subcategory';
$name = $isCategory ? $record['name'] : $record['category_name'] . ' › ' . $record['name'];
?>
<div class="card confirm-card">
    <div class="card-body">
        <p class="confirm-item mb-3"><strong class="confirm-name"><?= e($name) ?></strong>
            <span class="cell-note"><?= e(number_format($items)) ?> item<?= $items === 1 ? '' : 's' ?> (archived ones included)<?= $isCategory ? ' · ' . e($subCount) . ' subcategor' . ($subCount === 1 ? 'y' : 'ies') : '' ?></span></p>

        <?php if ($items > 0 && $isCategory): ?>
            <div class="alert alert-warning" role="alert">
                <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
                This main category still has items. Move them out of each of its subcategories first, or deactivate the category instead (Edit → In use).
            </div>
            <a class="btn btn-outline-secondary" href="<?= e(url('categories/index.php')) ?>">Back to Categories</a>
        <?php elseif ($items > 0): ?>
            <p>This subcategory still has items, so it cannot be deleted yet. Move <strong>all <?= e(number_format($items)) ?></strong> of them
                (archived ones included) to another subcategory first. Their item codes do not change.</p>
            <form method="post" action="<?= e(url('categories/delete.php')) ?>" novalidate data-once class="move-form">
                <?= csrf_field() ?>
                <input type="hidden" name="<?= e($field) ?>" value="<?= e($record['id']) ?>">
                <input type="hidden" name="action" value="move">
                <div class="mb-3">
                    <label class="form-label" for="target_id">Move the items to</label>
                    <select class="form-select<?= invalid($errors, 'target_id') ?>" id="target_id" name="target_id" required<?= aria_error($errors, 'target_id') ?>>
                        <option value="">Choose a subcategory…</option>
                        <?php foreach ($targets as $c): ?>
                            <optgroup label="<?= e($c['name']) ?>">
                                <?php foreach ($c['subcategories'] as $s): ?>
                                    <?php if ((int) $s['id'] !== (int) $record['id']): ?>
                                        <option value="<?= e($s['id']) ?>"><?= e($s['name']) ?></option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                    <?= field_error($errors, 'target_id') ?>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-primary" type="submit"><i class="bi bi-arrow-left-right" aria-hidden="true"></i> Move all items</button>
                    <a class="btn btn-outline-secondary" href="<?= e(url('categories/index.php')) ?>">Cancel</a>
                </div>
            </form>
        <?php else: ?>
            <p><?= $isCategory
                    ? 'This main category has no items. Deleting it also deletes its ' . e($subCount) . ' empty subcategor' . ($subCount === 1 ? 'y' : 'ies') . '. This cannot be undone.'
                    : 'This subcategory has no items. Deleting it cannot be undone.' ?></p>
            <form method="post" action="<?= e(url('categories/delete.php')) ?>" class="d-flex flex-wrap gap-2" data-once>
                <?= csrf_field() ?>
                <input type="hidden" name="<?= e($field) ?>" value="<?= e($record['id']) ?>">
                <input type="hidden" name="action" value="delete">
                <button class="btn btn-danger" type="submit"><i class="bi bi-trash" aria-hidden="true"></i> Delete permanently</button>
                <a class="btn btn-outline-secondary" href="<?= e(url('categories/index.php')) ?>">Cancel</a>
            </form>
        <?php endif; ?>
    </div>
</div>
