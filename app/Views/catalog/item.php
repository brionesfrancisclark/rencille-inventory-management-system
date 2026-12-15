<?php
/**
 * Retail page, one item (client-facing). Expects: $item (CatalogService::find: only CatalogService::RETAIL_FIELDS), $shop;
 * $staff (staff mode), $shows (RetailStockService::staffShows) and $onHand (RetailStockService::onHand of this item, empty unless $staff).
 */
use App\Services\CatalogService;

[$availLabel, $availClass] = CatalogService::AVAILABILITY[$item['availability']];
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-2">
        <li class="breadcrumb-item"><a href="<?= e(url('catalog/index.php')) ?>">Products and parts</a></li>
        <li class="breadcrumb-item active" aria-current="page"><?= e($item['name']) ?></li>
    </ol>
</nav>

<article class="card catalog-item mb-3" aria-labelledby="item-title" id="item-<?= e($item['id']) ?>">
    <div class="card-body">
        <div class="row g-4">
            <div class="col-12 col-md-5 col-lg-4">
                <div class="catalog-photo"><?= item_image($item, 'catalog-photo-img', 'catalog', 'Picture of ' . $item['name']) ?></div>
            </div>
            <div class="col-12 col-md-7 col-lg-8">
                <div class="catalog-cat"><?= e($item['category_name']) ?> › <?= e($item['subcategory_name']) ?></div>
                <h1 class="page-title" id="item-title"><?= e($item['name']) ?></h1>
                <div class="catalog-item-buy">
                    <span class="badge <?= e($availClass) ?>"><?= e($availLabel) ?></span>
                    <?php if ($item['retail_price'] !== null): ?>
                        <span class="catalog-price catalog-price-lg"><?= e(peso($item['retail_price'])) ?> <span class="cell-note d-inline">per <?= e($item['unit']) ?></span></span>
                    <?php endif; ?>
                </div>
                <?php if ($staff ?? false): ?>
                    <?= App\Core\View::partial('catalog-stock', ['id' => $item['id'], 's' => $onHand[$item['id']] ?? null, 'large' => true, 'shows' => $shows]) ?>
                <?php endif; ?>
                <dl class="detail-list mb-3">
                    <dt>Brand</dt><dd><?= $item['brand'] !== null ? e($item['brand']) : '<span class="text-body-secondary">—</span>' ?></dd>
                    <dt>Model / part no.</dt><dd><?= $item['model_number'] !== null ? e($item['model_number']) : '<span class="text-body-secondary">—</span>' ?></dd>
                    <dt>Sold per</dt><dd><?= e($item['unit']) ?></dd>
                </dl>
                <?php if ($item['description'] !== null): ?>
                    <h2 class="sub-title">Description</h2>
                    <p class="text-pre"><?= e($item['description']) ?></p>
                <?php endif; ?>
                <?php if ($item['specifications'] !== null): ?>
                    <h2 class="sub-title">Specifications</h2>
                    <p class="text-pre"><?= e($item['specifications']) ?></p>
                <?php endif; ?>
                <?php if ($item['compatibility_notes'] !== null): ?>
                    <h2 class="sub-title">Works with</h2>
                    <p class="text-pre"><?= e($item['compatibility_notes']) ?></p>
                <?php endif; ?>
                <?php if ($item['models'] !== []): ?>
                    <h2 class="sub-title">Fits these phone models</h2>
                    <ul class="catalog-models">
                        <?php foreach ($item['models'] as $m): ?><li><?= e($m) ?></li><?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>
</article>
<a class="btn btn-outline-secondary" href="<?= e(url('catalog/index.php')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> All products and parts</a>
