<?php
/**
 * The permission checkboxes, grouped by category, each with its name AND its description (update 0004). For the
 * administrator only (Add staff account, Permissions). Select all / Deselect all per category: staff-permissions.js
 * ticks the boxes at once; without JavaScript the same buttons send the form back with the boxes ticked, nothing saved.
 * Expects: $selected (the ticked codes).
 */
use App\Core\Permissions;

$on = array_fill_keys($selected, true);
?>
<div class="perm-groups">
    <?php foreach (Permissions::CATALOGUE as $cat => [$title, $icon, $list]): ?>
        <?php $n = count(array_intersect_key($list, $on)); ?>
        <section class="card perm-group mb-3" role="group" aria-labelledby="perm-cat-<?= e($cat) ?>" data-perm-group>
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h3 class="card-title" id="perm-cat-<?= e($cat) ?>"><i class="bi <?= e($icon) ?>" aria-hidden="true"></i> <?= e($title) ?>
                    <span class="count-pill" data-perm-count><?= e($n) ?> of <?= e(count($list)) ?></span></h3>
                <div class="d-flex gap-2">
                    <button class="btn btn-sm btn-outline-secondary" type="submit" name="bulk" value="<?= e($cat) ?>:all" formnovalidate data-perm-all>
                        <i class="bi bi-check2-all" aria-hidden="true"></i> Select all<span class="visually-hidden"> in <?= e($title) ?></span></button>
                    <button class="btn btn-sm btn-outline-secondary" type="submit" name="bulk" value="<?= e($cat) ?>:none" formnovalidate data-perm-none>
                        <i class="bi bi-x-lg" aria-hidden="true"></i> Deselect all<span class="visually-hidden"> in <?= e($title) ?></span></button>
                </div>
            </div>
            <div class="card-body">
                <?php foreach ($list as $code => [$name, $text]): ?>
                    <?php $id = 'perm-' . str_replace(['.', '_'], '-', $code); ?>
                    <div class="form-check perm-item">
                        <input class="form-check-input" type="checkbox" name="perm[]" value="<?= e($code) ?>" id="<?= e($id) ?>" aria-describedby="<?= e($id) ?>-text"<?= isset($on[$code]) ? ' checked' : '' ?>>
                        <label class="form-check-label perm-name" for="<?= e($id) ?>"><?= e($name) ?></label>
                        <div class="form-text perm-text" id="<?= e($id) ?>-text"><?= e($text) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
</div>
