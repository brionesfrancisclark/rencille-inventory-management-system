<?php
/**
 * Search by Phone Model (docs/PLAN.md Sections 7 and 10): brand + model name / other name -> models;
 * one model -> its registered parts, and separately the parts that only mention it (suggestions, never links).
 * Expects: $q, $brand (or null), $model (or null), $results (searchModels shape or null), $brands, $parts
 * (CompatibilityService::linkedParts), $suggest (CompatibilityService::unregisteredForModel). Editing models needs
 * Manage Phone Models, linking parts Manage Compatibility Links, retail prices View Retail Price (update 0004).
 */
$canModels = can('compat.models');
$canLinks = can('compat.links');
$canRet = can('retail_price.view');
$modelHref = static fn (int $id): string => url('compatibility/index.php?model=' . $id);
$here = $model !== null ? url('compatibility/index.php?model=' . $model['id']) : '';
$selectedBrand = $brand !== null ? (int) $brand['id'] : 0;
$partRow = static function (array $p, ?string $actions) use ($canRet) : string {
    $status = stock_status((int) $p['quantity'], (int) $p['level'], (int) $p['is_archived'] === 1);
    ob_start(); ?>
    <tr>
        <td>
            <div class="item-cell">
            <?= item_image($p) ?>
            <div class="item-cell-text">
            <span class="item-code"><?= e($p['item_code']) ?></span>
            <?= item_link($p['id'], $p['name']) ?>
            <?php if (($p['notes'] ?? null) !== null): ?><span class="cell-note link-note"><i class="bi bi-chat-left-text" aria-hidden="true"></i> <?= e($p['notes']) ?></span><?php endif; ?>
            <span class="cell-note d-md-none"><?= e($p['category_name']) ?> › <?= e($p['subcategory_name']) ?></span>
            <?php if ($canRet): ?><span class="cell-note d-sm-none">Retail <?= e(peso($p['retail_price'])) ?></span><?php endif; ?>
            </div>
            </div>
        </td>
        <td class="d-none d-md-table-cell"><?= e($p['category_name']) ?> <span class="cell-note">› <?= e($p['subcategory_name']) ?></span></td>
        <td class="text-end text-nowrap"><?= e(number_format((int) $p['quantity'])) ?> <?= e($p['unit']) ?><span class="d-block"><?= status_badge($status) ?></span></td>
        <?php if ($canRet): ?><td class="text-end text-nowrap d-none d-sm-table-cell"><?= e(peso($p['retail_price'])) ?></td><?php endif; ?>
        <td class="text-end text-nowrap"><?= $actions ?? '' ?></td>
    </tr>
    <?php return (string) ob_get_clean();
};
?>
<form method="get" action="<?= e(url('compatibility/index.php')) ?>" class="card filter-bar mb-3" role="search" aria-label="Search by phone model">
    <div class="card-body">
        <div class="row g-2 align-items-end">
            <div class="col-12 col-sm-5 col-lg-3">
                <label class="form-label" for="s-brand">Brand</label>
                <select class="form-select" id="s-brand" name="brand">
                    <option value="">All brands</option>
                    <?php foreach ($brands as $b): ?>
                        <option value="<?= e($b['id']) ?>"<?= $selectedBrand === (int) $b['id'] ? ' selected' : '' ?>><?= e($b['name']) ?> (<?= e(number_format((int) $b['models'])) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-sm-7 col-lg-5">
                <label class="form-label" for="s-q">Model name, other name or code</label>
                <input class="form-control" id="s-q" name="q" type="search" maxlength="100" value="<?= e($q) ?>" autocomplete="off"
                       placeholder="e.g. iPhone 11, A12 or SM-A125F" aria-describedby="s-q-help"
                       data-model-search="link" data-api="<?= e(url('compatibility/api-models.php')) ?>"
                       data-results="live-models" data-brand-select="s-brand" data-href="<?= e(url('compatibility/index.php?model=')) ?>">
            </div>
            <div class="col-12 col-lg-auto d-flex gap-2">
                <button class="btn btn-primary flex-fill" type="submit"><i class="bi bi-search" aria-hidden="true"></i> Search</button>
                <?php if ($q !== '' || $brand !== null || $model !== null): ?>
                    <a class="btn btn-outline-secondary flex-fill" href="<?= e(url('compatibility/index.php')) ?>">Clear</a>
                <?php endif; ?>
            </div>
        </div>
        <div class="form-text" id="s-q-help">Matches the brand, the model name and its other names / model codes. Choose only a brand to list all its models.</div>
        <div class="live-models" id="live-models" hidden></div>
    </div>
</form>

<?php if ($model !== null): ?>
    <?php if ($results !== null): ?>
        <p class="text-body-secondary small mb-2" role="status">One phone model matches “<?= e($q) ?>”<?= $brand !== null ? ' in ' . e($brand['name']) : '' ?>:</p>
    <?php endif; ?>
    <section class="card model-card mb-3" aria-labelledby="model-title">
        <div class="card-body">
            <div>
                <div class="sub-title">Phone model</div>
                <h2 class="model-title" id="model-title"><span class="model-brand"><?= e($model['brand_name']) ?></span> <?= e($model['name']) ?></h2>
                <?php if ($model['other_names'] !== null): ?>
                    <div class="cell-note">Other names / model codes: <?= e($model['other_names']) ?></div>
                <?php endif; ?>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <?php if ($results !== null): ?>
                    <a class="btn btn-sm btn-outline-primary" href="<?= e($modelHref((int) $model['id'])) ?>"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Open model page</a>
                <?php endif; ?>
                <?php if ($canModels): ?><a class="btn btn-sm btn-outline-secondary" href="<?= e(url('compatibility/model-edit.php?id=' . $model['id'] . '&return=' . rawurlencode($modelHref((int) $model['id'])))) ?>"><i class="bi bi-pencil" aria-hidden="true"></i> Edit model</a><?php endif; ?>
                <a class="btn btn-sm btn-outline-secondary" href="<?= e(url('compatibility/brands.php?brand=' . $model['brand_id'])) ?>"><i class="bi bi-tags" aria-hidden="true"></i> All <?= e($model['brand_name']) ?> models</a>
            </div>
        </div>
    </section>

    <section class="card mb-3" aria-labelledby="parts-title">
        <div class="card-header">
            <h2 class="card-title" id="parts-title"><i class="bi bi-link-45deg" aria-hidden="true"></i> Registered compatible parts <span class="count-pill"><?= e(count($parts)) ?></span></h2>
        </div>
        <?php if ($parts === []): ?>
            <div class="card-body empty-state">
                <i class="bi bi-phone" aria-hidden="true"></i>
                <p>No parts are registered as compatible with <?= e($model['brand_name'] . ' ' . $model['name']) ?> yet.
                    <?php if ($canLinks): ?>Open a cellphone part and use <strong>Add compatible models</strong><?= $suggest !== [] ? ', or register one of the parts below after checking it' : '' ?>.<?php endif; ?></p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 parts-table" aria-labelledby="parts-title">
                    <thead><tr>
                        <th scope="col">Part</th>
                        <th scope="col" class="d-none d-md-table-cell">Category</th>
                        <th scope="col" class="text-end">On hand</th>
                        <?php if ($canRet): ?><th scope="col" class="text-end d-none d-sm-table-cell">Retail</th><?php endif; ?>
                        <th scope="col" class="text-end"><span class="visually-hidden">Actions</span></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($parts as $p): ?>
                        <?php
                        $actions = null;
                        if ($canLinks && (int) $p['is_archived'] === 0) {
                            $qs = 'item=' . $p['id'] . '&model=' . $model['id'] . '&return=' . rawurlencode($here);
                            $actions = '<a class="btn btn-sm btn-icon" href="' . e(url('compatibility/link.php?do=edit&' . $qs)) . '" title="Edit the note of ' . e($p['name']) . '" aria-label="Edit the note of ' . e($p['name']) . '"><i class="bi bi-chat-left-text" aria-hidden="true"></i></a>'
                                . '<a class="btn btn-sm btn-icon" href="' . e(url('compatibility/link.php?do=remove&' . $qs)) . '" title="Remove the link of ' . e($p['name']) . '" aria-label="Remove the link of ' . e($p['name']) . '"><i class="bi bi-x-lg" aria-hidden="true"></i></a>';
                        }
                        echo $partRow($p, $actions);
                        ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="card card-suggest" aria-labelledby="suggest-title">
        <div class="card-header">
            <h2 class="card-title" id="suggest-title"><i class="bi bi-question-circle" aria-hidden="true"></i> Mentioned but not registered <span class="count-pill"><?= e(count($suggest)) ?></span></h2>
        </div>
        <div class="card-body pb-2">
            <p class="small text-body-secondary mb-0">These cellphone parts mention <strong><?= e($model['name']) ?></strong> (or one of its other names) in their name or part number,
                but they are <strong>not registered</strong> as compatible and are not counted above. Nothing is linked unless <?= $canLinks ? 'you check the part and press <strong>Register</strong>, then confirm' : 'someone allowed to manage compatibility links registers it' ?>.</p>
        </div>
        <?php if ($suggest === []): ?>
            <div class="card-body pt-0"><p class="text-body-secondary mb-0">No other cellphone part mentions this model.</p></div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 parts-table" aria-labelledby="suggest-title">
                    <thead><tr>
                        <th scope="col">Part</th>
                        <th scope="col" class="d-none d-md-table-cell">Category</th>
                        <th scope="col" class="text-end">On hand</th>
                        <?php if ($canRet): ?><th scope="col" class="text-end d-none d-sm-table-cell">Retail</th><?php endif; ?>
                        <th scope="col" class="text-end"><span class="visually-hidden">Register</span></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($suggest as $p): ?>
                        <?php
                        $href = url('compatibility/link.php?do=add&item=' . $p['id'] . '&model=' . $model['id'] . '&return=' . rawurlencode($here));
                        echo $partRow($p, $canLinks ? '<a class="btn btn-sm btn-outline-primary" href="' . e($href) . '" aria-label="Register ' . e($p['name']) . ' as compatible">'
                            . '<i class="bi bi-plus-lg" aria-hidden="true"></i> Register</a>' : null);
                        ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if (count($suggest) >= App\Services\CompatibilityService::SUGGEST_LIMIT): ?>
                <div class="card-footer small text-body-secondary">Only the first <?= e(App\Services\CompatibilityService::SUGGEST_LIMIT) ?> are shown.</div>
            <?php endif; ?>
        <?php endif; ?>
    </section>

<?php elseif ($results !== null): ?>
    <section class="card" aria-labelledby="results-title">
        <div class="card-header">
            <h2 class="card-title" id="results-title"><i class="bi bi-phone" aria-hidden="true"></i>
                <?php if ($q === ''): ?>
                    <?= e($brand['name']) ?>: <?= e(count($results['rows'])) ?> model<?= count($results['rows']) === 1 ? '' : 's' ?>
                <?php else: ?>
                    <?= e(count($results['rows'])) ?><?= $results['more'] ? '+' : '' ?> model<?= count($results['rows']) === 1 ? '' : 's' ?> match “<?= e($q) ?>”<?= $brand !== null ? ' in ' . e($brand['name']) : '' ?>
                <?php endif; ?>
            </h2>
        </div>
        <?php if ($results['rows'] === []): ?>
            <div class="card-body empty-state">
                <i class="bi bi-search" aria-hidden="true"></i>
                <p><?= $q === '' ? 'This brand has no models yet.' : 'No phone model matches.' ?>
                    Phone models are added in <a href="<?= e(url('compatibility/brands.php' . ($brand !== null ? '?brand=' . $brand['id'] : ''))) ?>">Brands &amp; Models</a>, or from a cellphone part's page.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" aria-labelledby="results-title">
                    <thead><tr>
                        <th scope="col">Phone model</th>
                        <th scope="col" class="d-none d-md-table-cell">Other names / model codes</th>
                        <th scope="col" class="text-end">Registered parts</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($results['rows'] as $m): ?>
                        <tr>
                            <td>
                                <a class="item-link" href="<?= e($modelHref((int) $m['id'])) ?>"><span class="model-brand"><?= e($m['brand_name']) ?></span> <?= e($m['name']) ?></a>
                                <?php if ($m['other_names'] !== null): ?><span class="cell-note d-md-none"><?= e($m['other_names']) ?></span><?php endif; ?>
                            </td>
                            <td class="d-none d-md-table-cell"><?= $m['other_names'] !== null ? e($m['other_names']) : '<span class="text-body-secondary">—</span>' ?></td>
                            <td class="text-end"><?= e(number_format((int) $m['parts'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($results['more']): ?>
                <div class="card-footer small text-body-secondary">Only the first <?= e(count($results['rows'])) ?> are shown — type more of the name.</div>
            <?php endif; ?>
        <?php endif; ?>
    </section>

<?php elseif ($brands === []): ?>
    <div class="card"><div class="card-body empty-state">
        <i class="bi bi-phone" aria-hidden="true"></i>
        <p>No phone brands or models yet. Add them in <a href="<?= e(url('compatibility/brands.php')) ?>">Brands &amp; Models</a>,
            or from a cellphone part's page with <strong>Add compatible models</strong>.</p>
    </div></div>

<?php else: ?>
    <section class="card" aria-labelledby="brands-title">
        <div class="card-header"><h2 class="card-title" id="brands-title"><i class="bi bi-tags" aria-hidden="true"></i> Brands</h2></div>
        <div class="card-body">
            <p class="small text-body-secondary">Type a model above, or choose a brand to list its models.</p>
            <div class="brand-chips">
                <?php foreach ($brands as $b): ?>
                    <a class="brand-chip" href="<?= e(url('compatibility/index.php?brand=' . $b['id'])) ?>"><?= e($b['name']) ?> <span class="count-pill"><?= e(number_format((int) $b['models'])) ?></span></a>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
<?php endif; ?>
