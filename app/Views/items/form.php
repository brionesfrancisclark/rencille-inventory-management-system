<?php
/**
 * Add / Edit Item (docs/PLAN.md Section 10): Basic, Prices & stock, Image, Details. Works without JavaScript;
 * item-form.js adds the category filter, the field toggle by detail type, the live profit and the live
 * similar-items warning; item-image.js shows only the chosen image field and a preview of the picture.
 * Expects: $mode ('create' or 'edit'), $values (field => text as typed, with image_mode, image_url and image_pending), $errors,
 * $choices (CategoryService::choices with next codes), $duplicate (or null), $similar (list), $different
 * (tick given), $formError (or null), $lowDefault (the default low-stock level); edit only: $item.
 */
use App\Core\Money;
use App\Services\ItemImageService;
use App\Services\ItemService;

$creating = $mode === 'create';
$selSub = (int) $values['subcategory_id'];
$selCat = null;
$detail = null;
foreach ($choices as $c) {
    foreach ($c['subcategories'] as $s) {
        if ((int) $s['id'] === $selSub) {
            $selCat = $c;
            $detail = $c['detail_type'];
        }
    }
}
$hasSpecText = trim($values['specifications']) !== '' || trim($values['compatibility_notes']) !== '';
$showSpecs = $detail !== 'phone_compatibility' || $hasSpecText;
$action = $creating ? url('items/create.php') : url('items/edit.php?id=' . $item['id']);
if ($creating) {
    $capital = Money::parse($values['capital_price']);
    $retail = Money::parse($values['retail_price']);
} else {
    $capital = (string) $item['capital_price'];
    $retail = (string) $item['retail_price'];
}
$profit = $capital !== null && $retail !== null ? Money::subtract($retail, $capital) : null;
$input = static function (string $field, string $label, array $attrs = [], string $help = '') use ($values, $errors): string {
    $a = '';
    foreach ($attrs as $k => $v) {
        $a .= ' ' . $k . ($v === true ? '' : '="' . e($v) . '"');
    }
    $helpId = $help !== '' ? $field . '-help' : '';
    return '<label class="form-label" for="' . e($field) . '">' . $label . '</label>'
        . '<input class="form-control' . invalid($errors, $field) . '" id="' . e($field) . '" name="' . e($field) . '" value="' . e($values[$field]) . '"'
        . $a . aria_error($errors, $field) . ($helpId !== '' && !isset($errors[$field]) ? ' aria-describedby="' . e($helpId) . '"' : '') . '>'
        . ($help !== '' ? '<div class="form-text" id="' . e($helpId) . '">' . $help . '</div>' : '')
        . field_error($errors, $field);
};
// The Image card: what the preview shows for each choice (an address is shown only once it passes the server's check).
$imgMode = $values['image_mode'];
$pendingFile = $values['image_pending'] !== '' ? $values['image_pending'] : null;
$currentFile = $creating ? null : ($item['image_file'] ?? null);
$hasImage = !$creating && (($item['image_url'] ?? null) !== null || $currentFile !== null);
$uploadSrc = $pendingFile !== null ? ItemImageService::pendingSrc($pendingFile)
    : ($currentFile !== null ? (string) ItemImageService::src(['id' => $item['id'], 'image_file' => $currentFile]) : '');
$previewSrc = match ($imgMode) {
    'url' => ItemImageService::checkUrl($values['image_url']) ?? '',
    'upload' => $uploadSrc,
    default => '',
};
$placeholder = asset_url('img/item-placeholder.svg');
$maxBytes = ItemImageService::maxBytes();
$textarea = static function (string $field, string $label, string $help) use ($values, $errors): string {
    return '<label class="form-label" for="' . e($field) . '">' . $label . '</label>'
        . '<textarea class="form-control' . invalid($errors, $field) . '" id="' . e($field) . '" name="' . e($field) . '" rows="4" maxlength="' . ItemService::TEXT_MAX . '"'
        . aria_error($errors, $field) . (isset($errors[$field]) ? '' : ' aria-describedby="' . e($field) . '-help"') . '>' . e($values[$field]) . '</textarea>'
        . '<div class="form-text" id="' . e($field) . '-help">' . $help . '</div>'
        . field_error($errors, $field);
};
?>
<?php if ($formError !== null): ?>
    <div class="alert alert-danger" role="alert"><i class="bi bi-x-octagon" aria-hidden="true"></i> <?= e($formError) ?></div>
<?php endif; ?>
<?php if ($duplicate !== null): ?>
    <div class="alert alert-danger d-flex flex-wrap gap-2 align-items-center" role="alert" id="duplicate-alert">
        <i class="bi bi-files" aria-hidden="true"></i>
        <span class="duplicate-text"><?= e(ItemService::duplicateMessage($duplicate)) ?></span>
        <a class="alert-link" href="<?= e(url('items/view.php?id=' . $duplicate['id'])) ?>">Open <?= e($duplicate['item_code']) ?></a>
        <?php if ((int) $duplicate['is_archived'] === 1): ?>
            <form method="post" action="<?= e(url('items/restore.php')) ?>" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= e($duplicate['id']) ?>">
                <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Restore the archived item</button>
            </form>
        <?php endif; ?>
    </div>
<?php endif; ?>

<form method="post" action="<?= e($action) ?>" enctype="multipart/form-data" novalidate data-once id="item-form" class="item-form"
      data-similar-url="<?= e(url('items/api-similar.php')) ?>" data-exclude="<?= e($creating ? '' : $item['id']) ?>">
    <?= csrf_field() ?>
    <div class="row g-3">
        <div class="col-12 col-xl-7">
            <section class="card mb-3" aria-labelledby="basic-title">
                <div class="card-header"><h2 class="card-title" id="basic-title"><i class="bi bi-card-text" aria-hidden="true"></i> Basic</h2></div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-12 col-md-5">
                            <?php if ($creating): ?>
                                <?= $input('item_code', 'Item code <span class="optional">(optional)</span>', [
                                    'type' => 'text', 'maxlength' => '20', 'autocomplete' => 'off', 'autocapitalize' => 'characters',
                                    'spellcheck' => 'false', 'placeholder' => $selCat !== null ? 'Automatic: ' . $selCat['next_code'] : 'Automatic',
                                    'data-code-input' => true,
                                ], 'Leave empty for the next automatic code. Codes are permanent and never reused.') ?>
                            <?php else: ?>
                                <span class="form-label d-block" id="code-label">Item code</span>
                                <div class="form-control-plaintext code-fixed" aria-labelledby="code-label"><i class="bi bi-lock" aria-hidden="true"></i> <?= e($item['item_code']) ?></div>
                                <div class="form-text">Item codes are permanent.</div>
                            <?php endif; ?>
                        </div>
                        <div class="col-12 col-md-7">
                            <?= $input('name', 'Name', ['type' => 'text', 'maxlength' => (string) ItemService::NAME_MAX, 'required' => true, 'autocomplete' => 'off', 'data-similar-field' => true]) ?>
                        </div>
                        <div class="col-12 col-md-6 js-only" hidden>
                            <label class="form-label" for="category_pick">Main category</label>
                            <select class="form-select" id="category_pick" data-category-pick>
                                <option value="">Choose…</option>
                                <?php foreach ($choices as $c): ?>
                                    <option value="<?= e($c['id']) ?>" data-next-code="<?= e($c['next_code'] ?? '') ?>"<?= $selCat !== null && (int) $selCat['id'] === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-md-6 subcategory-col">
                            <label class="form-label" for="subcategory_id">Subcategory</label>
                            <select class="form-select<?= invalid($errors, 'subcategory_id') ?>" id="subcategory_id" name="subcategory_id" required data-similar-field<?= aria_error($errors, 'subcategory_id') ?>>
                                <option value="">Choose…</option>
                                <?php foreach ($choices as $c): ?>
                                    <optgroup label="<?= e($c['name']) ?>" data-category="<?= e($c['id']) ?>">
                                        <?php foreach ($c['subcategories'] as $s): ?>
                                            <option value="<?= e($s['id']) ?>" data-category="<?= e($c['id']) ?>" data-detail="<?= e($c['detail_type']) ?>"<?= (int) $s['id'] === $selSub ? ' selected' : '' ?>><?= e($s['name']) ?><?= (int) $s['is_active'] === 1 ? '' : ' (no longer in use)' ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php endforeach; ?>
                            </select>
                            <?= field_error($errors, 'subcategory_id') ?>
                        </div>
                        <div class="col-12 col-md-4">
                            <?= $input('brand', 'Brand <span class="optional">(optional)</span>', ['type' => 'text', 'maxlength' => (string) ItemService::BRAND_MAX, 'autocomplete' => 'off', 'data-similar-field' => true]) ?>
                        </div>
                        <div class="col-12 col-md-5">
                            <?= $input('model_number', 'Model / part no. <span class="optional">(optional)</span>', ['type' => 'text', 'maxlength' => (string) ItemService::MODEL_MAX, 'autocomplete' => 'off', 'spellcheck' => 'false', 'data-similar-field' => true]) ?>
                        </div>
                        <div class="col-12 col-md-3">
                            <?= $input('unit', 'Unit', ['type' => 'text', 'maxlength' => (string) ItemService::UNIT_MAX, 'required' => true, 'list' => 'unit-list', 'autocomplete' => 'off']) ?>
                            <datalist id="unit-list">
                                <?php foreach (ItemService::UNITS as $u): ?><option value="<?= e($u) ?>"></option><?php endforeach; ?>
                            </datalist>
                        </div>
                    </div>
                </div>
            </section>

            <section class="card mb-3" aria-labelledby="details-title">
                <div class="card-header"><h2 class="card-title" id="details-title"><i class="bi bi-journal-text" aria-hidden="true"></i> Details</h2></div>
                <div class="card-body">
                    <div class="mb-3">
                        <?= $textarea('description', 'Description <span class="optional">(optional)</span>', 'Anything worth knowing about this item. Up to 5,000 characters.') ?>
                    </div>
                    <div data-detail-section="specifications"<?= $showSpecs ? '' : ' hidden' ?>>
                        <div class="alert alert-warning py-2 small" data-spec-warning<?= $detail === 'phone_compatibility' && $hasSpecText ? '' : ' hidden' ?>>
                            <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
                            Cellphone parts do not keep specifications or compatibility notes. Clear these fields, or choose a specification subcategory.
                        </div>
                        <div class="mb-3">
                            <?= $textarea('specifications', 'Specifications <span class="optional">(optional)</span>', 'For computer, CCTV and Piso WiFi items, e.g. "DDR4 3200MHz, 8GB, CL16". One detail per line. Searchable.') ?>
                        </div>
                        <div class="mb-1">
                            <?= $textarea('compatibility_notes', 'Compatibility notes <span class="optional">(optional)</span>', 'What it works with, e.g. "Desktop DIMM; fits B450 / B550 boards". Searchable.') ?>
                        </div>
                    </div>
                    <div class="detail-note" data-detail-section="phone_compatibility"<?= $detail === 'phone_compatibility' ? '' : ' hidden' ?>>
                        <i class="bi bi-phone" aria-hidden="true"></i>
                        <span>Cellphone parts are linked to the phone models they fit on the item's page (<strong>Compatible phone models</strong>): after saving, the page offers <strong>Add compatible models</strong>.</span>
                    </div>
                </div>
            </section>
        </div>

        <div class="col-12 col-xl-5">
            <section class="card mb-3" aria-labelledby="prices-title">
                <div class="card-header"><h2 class="card-title" id="prices-title"><i class="bi bi-cash-stack" aria-hidden="true"></i> Prices &amp; stock</h2></div>
                <div class="card-body">
                    <?php if ($creating): ?>
                        <div class="row g-3">
                            <div class="col-12 col-sm-6">
                                <?= $input('capital_price', 'Capital price (₱)', ['type' => 'text', 'inputmode' => 'decimal', 'autocomplete' => 'off', 'required' => true, 'placeholder' => '0.00', 'data-money' => 'capital'], 'What one unit cost you.') ?>
                            </div>
                            <div class="col-12 col-sm-6">
                                <?= $input('retail_price', 'Retail price (₱)', ['type' => 'text', 'inputmode' => 'decimal', 'autocomplete' => 'off', 'required' => true, 'placeholder' => '0.00', 'data-money' => 'retail'], 'What you sell one unit for.') ?>
                            </div>
                        </div>
                    <?php elseif (can('capital.view') || can('retail_price.view')): ?>
                        <dl class="row mb-0 price-fixed">
                            <?php if (can('capital.view')): ?><dt class="col-6">Capital price</dt><dd class="col-6 text-end"><?= e(peso($item['capital_price'])) ?></dd><?php endif; ?>
                            <?php if (can('retail_price.view')): ?><dt class="col-6">Retail price</dt><dd class="col-6 text-end"><?= e(peso($item['retail_price'])) ?></dd><?php endif; ?>
                        </dl>
                    <?php endif; ?>
                    <?php if (can('profit.view')): ?>
                    <div class="profit-preview mt-3<?= $profit !== null && Money::isNegative($profit) ? ' is-negative' : '' ?>" data-profit-box>
                        <span class="profit-label">Estimated profit per unit</span>
                        <output id="profit-preview" class="profit-value"<?= $creating ? ' for="capital_price retail_price"' : '' ?> aria-live="polite"><?= e($profit === null ? '—' : peso($profit)) ?></output>
                        <span class="profit-warning" data-profit-warning<?= $profit !== null && Money::isNegative($profit) ? '' : ' hidden' ?>>
                            <i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Retail price is below capital: this item would be sold at a loss.
                        </span>
                    </div>
                    <?php endif; ?>
                    <?php if (!$creating && can('prices.change_retail')): ?>
                        <p class="form-text mt-2 mb-0">Prices change with <a href="<?= e(url('items/price.php?id=' . $item['id'])) ?>"><strong>Change price</strong></a>, so every change is recorded in the price history.</p>
                    <?php endif; ?>
                    <hr>
                    <div class="row g-3">
                        <?php if ($creating): ?>
                            <div class="col-12 col-sm-6">
                                <?= $input('opening_qty', 'Opening quantity', ['type' => 'text', 'inputmode' => 'numeric', 'autocomplete' => 'off', 'placeholder' => '0'], 'Units on hand now. Recorded as opening stock.') ?>
                            </div>
                        <?php else: ?>
                            <div class="col-12 col-sm-6">
                                <span class="form-label d-block" id="qty-label">On hand</span>
                                <div class="form-control-plaintext" aria-labelledby="qty-label"><?= e(number_format((int) $item['quantity'])) ?> <?= e($item['unit']) ?></div>
                                <div class="form-text">Changes only through <a href="<?= e(url('stock/in.php?item=' . $item['id'])) ?>">Stock In</a>, <a href="<?= e(url('stock/out.php?item=' . $item['id'])) ?>">Stock Out</a> or <a href="<?= e(url('stock/adjust.php?item=' . $item['id'])) ?>">Adjust Stock</a>.</div>
                            </div>
                        <?php endif; ?>
                        <div class="col-12 col-sm-6">
                            <?= $input('low_stock_level', 'Low-stock level <span class="optional">(optional)</span>', ['type' => 'text', 'inputmode' => 'numeric', 'autocomplete' => 'off', 'placeholder' => 'Default: ' . $lowDefault], 'Warn when stock falls to this. Empty = the default from Settings (' . e($lowDefault) . ').') ?>
                        </div>
                    </div>
                </div>
            </section>

            <section class="card mb-3" aria-labelledby="image-title">
                <div class="card-header"><h2 class="card-title" id="image-title"><i class="bi bi-image" aria-hidden="true"></i> Image <span class="optional">(optional)</span></h2></div>
                <div class="card-body image-field" data-image-field data-placeholder="<?= e($placeholder) ?>" data-upload-src="<?= e($uploadSrc) ?>" data-max-bytes="<?= e($maxBytes) ?>">
                    <div class="image-field-row">
                        <div class="image-preview-box">
                            <img class="image-preview<?= $previewSrc === '' ? ' is-placeholder' : '' ?>" src="<?= e($previewSrc !== '' ? $previewSrc : $placeholder) ?>"
                                 alt="Preview of the item's picture" referrerpolicy="no-referrer" data-image-preview<?= $previewSrc !== '' ? ' data-fallback="' . e($placeholder) . '"' : '' ?>>
                        </div>
                        <fieldset class="image-modes"<?= isset($errors['image_mode']) ? ' aria-describedby="image_mode-error"' : '' ?>>
                            <legend class="form-label">Picture</legend>
                            <?php foreach (ItemImageService::MODES as $k => $label): ?>
                                <div class="form-check">
                                    <input class="form-check-input<?= invalid($errors, 'image_mode') ?>" type="radio" name="image_mode" id="image_mode_<?= e($k) ?>" value="<?= e($k) ?>"<?= $imgMode === $k ? ' checked' : '' ?> data-image-mode>
                                    <label class="form-check-label" for="image_mode_<?= e($k) ?>"><?= e($k === 'none' && $hasImage ? 'No image (remove the current one)' : $label) ?></label>
                                </div>
                            <?php endforeach; ?>
                            <?php if (isset($errors['image_mode'])): ?><div class="invalid-feedback d-block" id="image_mode-error"><?= e($errors['image_mode']) ?></div><?php endif; ?>
                            <?php if (!$creating): ?>
                                <div class="form-text">Now: <?= ($item['image_url'] ?? null) !== null ? 'an image address' : ($currentFile !== null ? 'an uploaded picture' : 'no image') ?>.</div>
                            <?php endif; ?>
                        </fieldset>
                    </div>
                    <div class="mt-3" data-image-section="url">
                        <?= $input('image_url', 'Image address (URL)', [
                            'type' => 'url', 'inputmode' => 'url', 'maxlength' => (string) ItemImageService::URL_MAX, 'autocomplete' => 'off',
                            'spellcheck' => 'false', 'placeholder' => 'https://…', 'data-image-url' => true,
                        ], 'Paste the address of a picture on the internet (right-click the picture → “Copy image address”). It is loaded from there each time, so it needs the internet. To keep the picture on this computer, upload it instead.') ?>
                    </div>
                    <div class="mt-3" data-image-section="upload">
                        <label class="form-label" for="image_file">Picture from this computer</label>
                        <input class="form-control<?= invalid($errors, 'image_file') ?>" type="file" id="image_file" name="image_file" accept="<?= e(ItemImageService::ACCEPT) ?>"
                               data-image-file<?= aria_error($errors, 'image_file') ?><?= isset($errors['image_file']) ? '' : ' aria-describedby="image_file-help"' ?>>
                        <div class="form-text" id="image_file-help">
                            JPG, JPEG, PNG or WEBP, up to <?= e(file_size($maxBytes)) ?> and <?= e(number_format(ItemImageService::MAX_SIDE)) ?> × <?= e(number_format(ItemImageService::MAX_SIDE)) ?> pixels. Large pictures are made smaller when saved.
                            <?php if ($pendingFile !== null): ?>
                                <strong>The picture you chose is kept</strong>: choose another file only to replace it.
                            <?php elseif ($currentFile !== null): ?>
                                The current picture stays unless you choose another file.
                            <?php endif; ?>
                        </div>
                        <?= field_error($errors, 'image_file') ?>
                        <div class="form-text image-warning" role="alert" data-image-file-warning hidden></div>
                    </div>
                    <input type="hidden" name="image_pending" value="<?= e($values['image_pending']) ?>">
                </div>
            </section>
        </div>
    </div>

    <section class="card similar-box mb-3<?= isset($errors['different']) ? ' is-invalid-box' : '' ?>" id="similar-box" aria-labelledby="similar-title" data-similar-box<?= $similar === [] ? ' hidden' : '' ?>>
        <div class="card-body">
            <h2 class="card-title mb-2" id="similar-title"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Similar items already exist</h2>
            <p class="small text-body-secondary mb-2">Check that you are not adding the same item twice. Names may repeat when the brand, model number, subcategory or specifications differ.</p>
            <ul class="similar-list mb-3" data-similar-list aria-live="polite">
                <?php foreach ($similar as $s): ?>
                    <li>
                        <a href="<?= e(url('items/view.php?id=' . $s['id'])) ?>" target="_blank" rel="noopener"><span class="item-code d-inline"><?= e($s['item_code']) ?></span> <?= e($s['name']) ?></a>
                        <span class="cell-note"><?= e($s['category_name']) ?> › <?= e($s['subcategory_name']) ?><?= $s['brand'] !== null ? ' · ' . e($s['brand']) : '' ?><?= $s['model_number'] !== null ? ' · ' . e($s['model_number']) : '' ?> — <?= e($s['why']) ?><?= (int) $s['is_archived'] === 1 ? ' (archived)' : '' ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="form-check">
                <input class="form-check-input<?= invalid($errors, 'different') ?>" type="checkbox" id="different" name="different" value="1"<?= $different ? ' checked' : '' ?><?= aria_error($errors, 'different') ?>>
                <label class="form-check-label" for="different">This is a different item — save it anyway</label>
                <?= field_error($errors, 'different') ?>
            </div>
        </div>
    </section>

    <div class="d-flex flex-wrap gap-2">
        <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> <?= $creating ? 'Save item' : 'Save changes' ?></button>
        <a class="btn btn-outline-secondary" href="<?= e($creating ? url('items/index.php') : url('items/view.php?id=' . $item['id'])) ?>">Cancel</a>
    </div>
</form>
