<?php
/**
 * Brands & Models (docs/PLAN.md Section 10): brands on the left (with add), the chosen brand's models on the right
 * (name, other names, linked parts; add, edit, delete). Expects: $brands (CompatibilityService::brands), $brand
 * (the chosen one or null), $models (all its models), $shown (after the filter), $mq (model filter text).
 */
use App\Services\CompatibilityService as C;

$canModels = can('compat.models');   // add, rename and delete need Manage Phone Models (update 0004)
$brandHref = static fn (int $id): string => url('compatibility/brands.php?brand=' . $id);
?>
<div class="row g-3">
    <section class="col-12 col-lg-4" aria-labelledby="brands-title">
        <div class="card h-100">
            <div class="card-header"><h2 class="card-title" id="brands-title"><i class="bi bi-tags" aria-hidden="true"></i> Brands <span class="count-pill"><?= e(count($brands)) ?></span></h2></div>
            <div class="card-body">
                <?php if ($canModels): ?>
                <form method="post" action="<?= e(url('compatibility/brand-edit.php')) ?>" class="mb-3" novalidate data-once>
                    <?= csrf_field() ?>
                    <label class="form-label" for="new-brand">Add a brand</label>
                    <div class="input-group">
                        <input class="form-control" id="new-brand" name="name" type="text" maxlength="<?= C::BRAND_MAX ?>" required autocomplete="off" placeholder="e.g. Samsung">
                        <button class="btn btn-primary" type="submit"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add</button>
                    </div>
                </form>
                <?php endif; ?>
                <?php if ($brands === []): ?>
                    <p class="text-body-secondary mb-0">No brands yet.<?= $canModels ? ' Add the brands of the phones you repair, e.g. Apple, Samsung, Xiaomi.' : '' ?></p>
                <?php else: ?>
                    <nav aria-label="Brands">
                        <div class="list-group brand-list">
                            <?php foreach ($brands as $b): ?>
                                <?php $on = $brand !== null && (int) $brand['id'] === (int) $b['id']; ?>
                                <a class="list-group-item list-group-item-action<?= $on ? ' active' : '' ?>" href="<?= e($brandHref((int) $b['id'])) ?>"<?= $on ? ' aria-current="true"' : '' ?>>
                                    <span class="brand-list-name"><?= e($b['name']) ?></span>
                                    <span class="count-pill" title="Models"><?= e(number_format((int) $b['models'])) ?><span class="visually-hidden"> model<?= (int) $b['models'] === 1 ? '' : 's' ?></span></span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </nav>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <section class="col-12 col-lg-8" aria-labelledby="models-title">
        <div class="card h-100">
            <?php if ($brand === null): ?>
                <div class="card-header"><h2 class="card-title" id="models-title"><i class="bi bi-phone" aria-hidden="true"></i> Models</h2></div>
                <div class="card-body empty-state">
                    <i class="bi bi-phone" aria-hidden="true"></i>
                    <p><?= $canModels ? 'Add a brand first; its' : 'Choose a brand; its' ?> phone models are listed here.</p>
                </div>
            <?php else: ?>
                <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h2 class="card-title" id="models-title"><i class="bi bi-phone" aria-hidden="true"></i> <?= e($brand['name']) ?> models <span class="count-pill"><?= e(count($models)) ?></span></h2>
                    <?php if ($canModels): ?>
                    <div class="d-flex flex-wrap gap-2">
                        <a class="btn btn-sm btn-outline-secondary" href="<?= e(url('compatibility/brand-edit.php?id=' . $brand['id'])) ?>"><i class="bi bi-pencil" aria-hidden="true"></i> Rename<span class="visually-hidden"> <?= e($brand['name']) ?></span></a>
                        <a class="btn btn-sm btn-outline-danger" href="<?= e(url('compatibility/brand-delete.php?id=' . $brand['id'])) ?>"><i class="bi bi-trash" aria-hidden="true"></i> Delete<span class="visually-hidden"> <?= e($brand['name']) ?></span></a>
                    </div>
                    <?php endif; ?>
                </div>
                <?php if ($canModels): ?>
                <div class="card-body">
                    <form method="post" action="<?= e(url('compatibility/model-edit.php')) ?>" class="add-model-form" novalidate data-once>
                        <?= csrf_field() ?>
                        <input type="hidden" name="brand_id" value="<?= e($brand['id']) ?>">
                        <div class="row g-2 align-items-end">
                            <div class="col-12 col-md-5">
                                <label class="form-label" for="am-name">New <?= e($brand['name']) ?> model</label>
                                <input class="form-control" id="am-name" name="name" type="text" maxlength="<?= C::MODEL_MAX ?>" required autocomplete="off" placeholder="e.g. Galaxy A12">
                            </div>
                            <div class="col-12 col-md-5">
                                <label class="form-label" for="am-other">Other names / model codes <span class="optional">(optional)</span></label>
                                <input class="form-control" id="am-other" name="other_names" type="text" maxlength="<?= C::OTHER_MAX ?>" autocomplete="off" placeholder="e.g. SM-A125F, A125" aria-describedby="am-other-help">
                            </div>
                            <div class="col-12 col-md-2 d-grid">
                                <button class="btn btn-primary" type="submit"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add</button>
                            </div>
                        </div>
                        <div class="form-text" id="am-other-help">Separate other names with commas. They are searchable, e.g. typing SM-A125F finds Galaxy A12.</div>
                    </form>
                </div>
                <?php endif; ?>
                <?php if (count($models) > 8 || $mq !== ''): ?>
                    <form method="get" action="<?= e(url('compatibility/brands.php')) ?>" class="px-3 pb-3" role="search" aria-label="Filter models">
                        <input type="hidden" name="brand" value="<?= e($brand['id']) ?>">
                        <label class="visually-hidden" for="mq">Filter <?= e($brand['name']) ?> models</label>
                        <div class="input-group input-group-sm">
                            <input class="form-control" id="mq" name="mq" type="search" maxlength="100" value="<?= e($mq) ?>" placeholder="Filter <?= e($brand['name']) ?> models">
                            <button class="btn btn-outline-primary" type="submit"><i class="bi bi-funnel" aria-hidden="true"></i> Filter</button>
                            <?php if ($mq !== ''): ?><a class="btn btn-outline-secondary" href="<?= e($brandHref((int) $brand['id'])) ?>">Clear</a><?php endif; ?>
                        </div>
                    </form>
                <?php endif; ?>
                <?php if ($models === []): ?>
                    <div class="card-body pt-0 empty-state">
                        <i class="bi bi-phone" aria-hidden="true"></i>
                        <p>No <?= e($brand['name']) ?> models yet.<?= $canModels ? ' Add one above, or from a cellphone part\'s page.' : '' ?></p>
                    </div>
                <?php elseif ($shown === []): ?>
                    <div class="card-body pt-0"><p class="text-body-secondary mb-0">No <?= e($brand['name']) ?> model matches “<?= e($mq) ?>”.</p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 models-table" aria-labelledby="models-title">
                            <thead><tr>
                                <th scope="col">Model</th>
                                <th scope="col" class="d-none d-md-table-cell">Other names / model codes</th>
                                <th scope="col" class="text-end">Linked parts</th>
                                <th scope="col" class="text-end"><span class="visually-hidden">Actions</span></th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($shown as $m): ?>
                                <tr>
                                    <td>
                                        <a class="item-link" href="<?= e(url('compatibility/index.php?model=' . $m['id'])) ?>"><?= e($m['name']) ?></a>
                                        <?php if ($m['other_names'] !== null): ?><span class="cell-note d-md-none"><?= e($m['other_names']) ?></span><?php endif; ?>
                                    </td>
                                    <td class="d-none d-md-table-cell"><?= $m['other_names'] !== null ? e($m['other_names']) : '<span class="text-body-secondary">—</span>' ?></td>
                                    <td class="text-end"><?= e(number_format((int) $m['parts'])) ?></td>
                                    <td class="text-end text-nowrap">
                                        <?php if ($canModels): ?>
                                        <a class="btn btn-sm btn-icon" href="<?= e(url('compatibility/model-edit.php?id=' . $m['id'])) ?>" title="Edit <?= e($m['name']) ?>" aria-label="Edit <?= e($m['name']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                                        <a class="btn btn-sm btn-icon" href="<?= e(url('compatibility/model-delete.php?id=' . $m['id'])) ?>" title="Delete <?= e($m['name']) ?>" aria-label="Delete <?= e($m['name']) ?>"><i class="bi bi-trash" aria-hidden="true"></i></a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
</div>
