<?php
/**
 * "Add compatible models" for a cellphone part (docs/PLAN.md Section 7): find a model, tick one or more, optional
 * note, Link; or add a model that does not exist yet (existing or new brand) and link it in one save.
 * Works without JavaScript (the search is a normal GET form); compatibility.js shows the results while typing.
 * Expects: $item, $find, $found (CompatibilityService::searchModels or null), $brands, $errors, $values, $return,
 * $searchAction (URL the search form is sent to), $searchKey (its part-id field: "id" or "item").
 */
use App\Services\CompatibilityService as C;

$errors = $errors ?? [];
$newKeys = ['brand_id', 'new_brand', 'name', 'other_names', 'new_notes'];
$openNew = array_intersect_key($errors, array_flip($newKeys)) !== [] || ($found !== null && $found['rows'] === []);
$brandValue = $values['brand_id'] !== '' ? $values['brand_id'] : ($brands === [] ? 'new' : '');
$err = static fn (string $k): string => isset($errors[$k])
    ? '<div class="invalid-feedback d-block" id="' . e($k) . '-error">' . e($errors[$k]) . '</div>' : '';
?>
<div class="compat-add" id="compat-add">
    <h3 class="sub-title" id="compat-add-title">Add compatible models</h3>
    <form method="get" action="<?= e($searchAction) ?>#compat-add" class="compat-find mb-2" role="search" aria-labelledby="compat-add-title">
        <input type="hidden" name="<?= e($searchKey) ?>" value="<?= e($item['id']) ?>">
        <?php if ($searchKey === 'item'): ?><input type="hidden" name="return" value="<?= e($return) ?>"><?php endif; ?>
        <label class="form-label" for="model-find">Find a phone model</label>
        <div class="input-group">
            <input class="form-control" id="model-find" name="find" type="search" maxlength="100" value="<?= e($find) ?>" autocomplete="off"
                   placeholder="e.g. 11 or SM-A125F" aria-describedby="model-find-help"
                   data-model-search="pick" data-api="<?= e(url('compatibility/api-models.php')) ?>" data-item="<?= e($item['id']) ?>"
                   data-results="model-results" data-chosen="model-chosen">
            <button class="btn btn-outline-primary" type="submit"><i class="bi bi-search" aria-hidden="true"></i> Search</button>
        </div>
        <div class="form-text" id="model-find-help">Searches brands, model names and other names / model codes.</div>
    </form>

    <form method="post" action="<?= e(url('compatibility/link.php')) ?>" class="compat-link-form" novalidate data-once>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add">
        <input type="hidden" name="item_id" value="<?= e($item['id']) ?>">
        <input type="hidden" name="return" value="<?= e($return) ?>">
        <fieldset<?= isset($errors['model_ids']) ? ' aria-describedby="model_ids-error"' : '' ?>>
            <legend class="visually-hidden">Phone models found</legend>
            <div class="model-results" id="model-results" aria-live="polite">
                <?php if ($found !== null): ?>
                    <?php if ($found['rows'] === []): ?>
                        <p class="text-body-secondary small mb-2">No phone model matches “<?= e($find) ?>”. Add it with <strong>Model not in the list?</strong> below.</p>
                    <?php else: ?>
                        <?php foreach ($found['rows'] as $m): ?>
                            <div class="form-check model-option">
                                <input class="form-check-input" type="checkbox" name="model_ids[]" value="<?= e($m['id']) ?>" id="pick-<?= e($m['id']) ?>"<?= (int) $m['linked'] === 1 ? ' disabled' : '' ?>>
                                <label class="form-check-label" for="pick-<?= e($m['id']) ?>">
                                    <span class="model-brand"><?= e($m['brand_name']) ?></span> <?= e($m['name']) ?>
                                    <?php if ($m['other_names'] !== null): ?><span class="cell-note"><?= e($m['other_names']) ?></span><?php endif; ?>
                                    <?php if ((int) $m['linked'] === 1): ?><span class="badge badge-ok">Already linked</span><?php endif; ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                        <?php if ($found['more']): ?><p class="small text-body-secondary mb-2">More models match — type more of the name.</p><?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <div class="chosen-models" id="model-chosen" hidden></div>
            <?= $err('model_ids') ?>
        </fieldset>
        <div class="row g-2 align-items-end mt-1">
            <div class="col-12 col-sm">
                <label class="form-label" for="link-notes">Note <span class="optional">(optional)</span></label>
                <input class="form-control<?= invalid($errors, 'notes') ?>" id="link-notes" name="notes" type="text" maxlength="<?= C::NOTE_MAX ?>"
                       value="<?= e($values['notes']) ?>" autocomplete="off" placeholder="e.g. needs frame transfer"<?= isset($errors['notes']) ? ' aria-invalid="true" aria-describedby="notes-error"' : ' aria-describedby="link-notes-help"' ?>>
            </div>
            <div class="col-12 col-sm-auto d-grid">
                <button class="btn btn-primary" type="submit"><i class="bi bi-link-45deg" aria-hidden="true"></i> Link ticked models</button>
            </div>
        </div>
        <?= $err('notes') ?>
        <div class="form-text" id="link-notes-help">The note is saved with every ticked model. Tick only models you have confirmed this part fits.</div>
    </form>

    <details class="compat-new mt-3"<?= $openNew ? ' open' : '' ?>>
        <summary><i class="bi bi-plus-circle" aria-hidden="true"></i> Model not in the list? Add a new phone model</summary>
        <form method="post" action="<?= e(url('compatibility/link.php')) ?>" class="pt-2" novalidate data-once>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add-new">
            <input type="hidden" name="item_id" value="<?= e($item['id']) ?>">
            <input type="hidden" name="return" value="<?= e($return) ?>">
            <div class="row g-2">
                <div class="col-12 col-sm-6">
                    <label class="form-label" for="nm-brand">Brand</label>
                    <select class="form-select<?= invalid($errors, 'brand_id') ?>" id="nm-brand" name="brand_id" required data-new-brand-select<?= aria_error($errors, 'brand_id') ?>>
                        <?php if ($brands !== []): ?><option value="">Choose…</option><?php endif; ?>
                        <?php foreach ($brands as $b): ?>
                            <option value="<?= e($b['id']) ?>"<?= $brandValue === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['name']) ?></option>
                        <?php endforeach; ?>
                        <option value="new"<?= $brandValue === 'new' ? ' selected' : '' ?>>New brand…</option>
                    </select>
                    <?= $err('brand_id') ?>
                </div>
                <div class="col-12 col-sm-6" data-new-brand-field>
                    <label class="form-label" for="nm-new-brand">New brand name <span class="optional">(only for "New brand…")</span></label>
                    <input class="form-control<?= invalid($errors, 'new_brand') ?>" id="nm-new-brand" name="new_brand" type="text" maxlength="<?= C::BRAND_MAX ?>"
                           value="<?= e($values['new_brand']) ?>" autocomplete="off" placeholder="e.g. Apple"<?= aria_error($errors, 'new_brand') ?>>
                    <?= $err('new_brand') ?>
                </div>
                <div class="col-12 col-sm-6">
                    <label class="form-label" for="nm-name">Model name</label>
                    <input class="form-control<?= invalid($errors, 'name') ?>" id="nm-name" name="name" type="text" maxlength="<?= C::MODEL_MAX ?>"
                           value="<?= e($values['name']) ?>" required autocomplete="off" placeholder="e.g. iPhone 11"<?= aria_error($errors, 'name') ?>>
                    <?= $err('name') ?>
                </div>
                <div class="col-12 col-sm-6">
                    <label class="form-label" for="nm-other">Other names / model codes <span class="optional">(optional)</span></label>
                    <input class="form-control<?= invalid($errors, 'other_names') ?>" id="nm-other" name="other_names" type="text" maxlength="<?= C::OTHER_MAX ?>"
                           value="<?= e($values['other_names']) ?>" autocomplete="off" placeholder="e.g. A2221, A2111"<?= aria_error($errors, 'other_names') ?>>
                    <?= $err('other_names') ?>
                </div>
                <div class="col-12">
                    <label class="form-label" for="nm-notes">Note for this part <span class="optional">(optional)</span></label>
                    <input class="form-control<?= invalid($errors, 'new_notes') ?>" id="nm-notes" name="new_notes" type="text" maxlength="<?= C::NOTE_MAX ?>"
                           value="<?= e($values['new_notes']) ?>" autocomplete="off"<?= aria_error($errors, 'new_notes') ?>>
                    <?= $err('new_notes') ?>
                </div>
            </div>
            <button class="btn btn-primary mt-3" type="submit"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add model and link it</button>
        </form>
    </details>
</div>
