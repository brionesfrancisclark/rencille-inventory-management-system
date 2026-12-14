<?php
/**
 * "Add compatible models" page of a part: the same tools as the item page's panel, used when JavaScript is off
 * and to show the form again with its errors. Expects: $item, $links, $blocker, $find, $found, $brands, $errors,
 * $values, $return.
 */
?>
<div class="card form-card compat-page">
    <div class="card-body">
        <div class="confirm-item mb-3">
            <span class="code-chip"><?= e($item['item_code']) ?></span>
            <strong class="confirm-name"><?= e($item['name']) ?></strong>
            <span class="cell-note"><?= e($item['category_name']) ?> › <?= e($item['subcategory_name']) ?></span>
        </div>
        <?php if ($blocker !== null): ?>
            <div class="alert alert-warning" role="alert"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <?= e($blocker) ?></div>
        <?php else: ?>
            <?php if ($errors !== []): ?>
                <div class="alert alert-danger" role="alert"><i class="bi bi-x-circle" aria-hidden="true"></i> Nothing was linked. Please check the message<?= count($errors) === 1 ? '' : 's' ?> below.</div>
            <?php endif; ?>
            <p class="small text-body-secondary">
                <?php if ($links === []): ?>No phone models are linked to this part yet.
                <?php else: ?>Already linked: <?= e(App\Services\CompatibilityService::listNames(array_map(static fn ($l) => $l['brand_name'] . ' ' . $l['name'], $links))) ?>.<?php endif; ?>
            </p>
            <?= App\Core\View::partial('compat-picker', [
                'item' => $item, 'find' => $find, 'found' => $found, 'brands' => $brands, 'errors' => $errors, 'values' => $values,
                'return' => $return, 'searchAction' => url('compatibility/link.php'), 'searchKey' => 'item',
            ]) ?>
        <?php endif; ?>
        <div class="mt-4">
            <a class="btn btn-outline-secondary" href="<?= e($return) ?>">Back</a>
        </div>
    </div>
</div>
