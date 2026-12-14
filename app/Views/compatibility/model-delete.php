<?php
/**
 * Confirmation before deleting a phone model. When parts are linked to it they are all listed first (archived
 * ones too); the form sends the list that was shown, so a link added meanwhile stops the delete.
 * Expects: $model (CompatibilityService::findModel), $parts (CompatibilityService::linkedParts).
 */
$back = url('compatibility/brands.php?brand=' . $model['brand_id']);
$n = count($parts);
?>
<div class="card confirm-card">
    <div class="card-body">
        <div class="confirm-item mb-3">
            <i class="bi bi-phone" aria-hidden="true"></i>
            <strong class="confirm-name"><?= e($model['brand_name']) ?> <?= e($model['name']) ?></strong>
            <?php if ($model['other_names'] !== null): ?><span class="cell-note">Other names / model codes: <?= e($model['other_names']) ?></span><?php endif; ?>
        </div>
        <?php if ($n === 0): ?>
            <p>No parts are linked to this model. Deleting it removes only the model.</p>
        <?php else: ?>
            <div class="alert alert-warning" role="alert">
                <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
                <?= e($n) ?> part<?= $n === 1 ? ' is' : 's are' ?> registered as compatible with this model. Deleting the model also removes
                <?= $n === 1 ? 'this link' : 'these ' . e($n) . ' links' ?>. The parts themselves, their stock and history are kept.
            </div>
            <h2 class="sub-title" id="linked-title">Linked parts</h2>
            <ul class="list-unstyled confirm-list" aria-labelledby="linked-title">
                <?php foreach ($parts as $p): ?>
                    <li>
                        <span class="item-code"><?= e($p['item_code']) ?></span>
                        <a href="<?= e(url('items/view.php?id=' . $p['id'])) ?>"><?= e($p['name']) ?></a>
                        <?php if ((int) $p['is_archived'] === 1): ?><span class="badge badge-archived">Archived</span><?php endif; ?>
                        <span class="text-body-secondary small">· <?= e($p['category_name']) ?> › <?= e($p['subcategory_name']) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <form method="post" action="<?= e(url('compatibility/model-delete.php')) ?>" class="d-flex flex-wrap gap-2" data-once>
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= e($model['id']) ?>">
            <input type="hidden" name="seen" value="<?= e(implode(',', array_map(static fn ($p) => (int) $p['id'], $parts))) ?>">
            <button class="btn btn-danger" type="submit"><i class="bi bi-trash" aria-hidden="true"></i>
                <?= $n === 0 ? 'Delete model' : 'Delete model and its ' . e($n) . ' link' . ($n === 1 ? '' : 's') ?></button>
            <a class="btn btn-outline-secondary" href="<?= e($back) ?>">Cancel</a>
        </form>
    </div>
</div>
