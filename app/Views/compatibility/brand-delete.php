<?php
/**
 * Confirmation before deleting a phone brand, or why it cannot be deleted (it still has models).
 * Expects: $brand, $models (CompatibilityService::modelsOfBrand).
 */
$back = url('compatibility/brands.php?brand=' . $brand['id']);
?>
<div class="card confirm-card">
    <div class="card-body">
        <div class="confirm-item mb-3">
            <i class="bi bi-tags" aria-hidden="true"></i>
            <strong class="confirm-name"><?= e($brand['name']) ?></strong>
            <span class="cell-note"><?= e(count($models)) ?> phone model<?= count($models) === 1 ? '' : 's' ?></span>
        </div>
        <?php if ($models !== []): ?>
            <div class="alert alert-warning" role="alert">
                <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
                <?= e($brand['name']) ?> cannot be deleted: it still has <?= e(count($models)) ?> phone model<?= count($models) === 1 ? '' : 's' ?>.
                A brand can be deleted only when it has no models. Delete them first, or move them to another brand (Edit model).
            </div>
            <ul class="list-unstyled confirm-list">
                <?php foreach ($models as $m): ?>
                    <li>
                        <a href="<?= e(url('compatibility/index.php?model=' . $m['id'])) ?>"><?= e($m['name']) ?></a>
                        <span class="text-body-secondary small">· <?= e(number_format((int) $m['parts'])) ?> linked part<?= (int) $m['parts'] === 1 ? '' : 's' ?></span>
                        <a class="small ms-2" href="<?= e(url('compatibility/model-edit.php?id=' . $m['id'])) ?>">Edit</a>
                        <a class="small ms-2" href="<?= e(url('compatibility/model-delete.php?id=' . $m['id'])) ?>">Delete</a>
                    </li>
                <?php endforeach; ?>
            </ul>
            <a class="btn btn-outline-secondary" href="<?= e($back) ?>">Back to Brands &amp; Models</a>
        <?php else: ?>
            <p>This brand has no models. Deleting it removes only the brand name.</p>
            <form method="post" action="<?= e(url('compatibility/brand-delete.php')) ?>" class="d-flex flex-wrap gap-2" data-once>
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= e($brand['id']) ?>">
                <button class="btn btn-danger" type="submit"><i class="bi bi-trash" aria-hidden="true"></i> Delete brand</button>
                <a class="btn btn-outline-secondary" href="<?= e($back) ?>">Cancel</a>
            </form>
        <?php endif; ?>
    </div>
</div>
