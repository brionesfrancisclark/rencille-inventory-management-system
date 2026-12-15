<?php
/**
 * Retail page, the list (client-facing): search, main category, sort, one card per active item, pages.
 * Expects: $f (CatalogService::filters), $r (CatalogService::search: rows with only CatalogService::RETAIL_FIELDS, pager),
 * $cats, $prices (are retail prices shown), $shop; $staff (staff mode, RetailStockService::staffUser), $shows (staffShows) and $onHand
 * (RetailStockService::onHand: code and stock on hand of the listed items, empty unless $staff).
 */
use App\Services\CatalogService;

$pager = $r['pager'];
$base = array_filter(['q' => $f['q'], 'category' => $f['category'], 'sort' => $f['sort'] === 'name' ? null : $f['sort']],
    static fn ($v) => $v !== null && $v !== '');
$filtered = $f['q'] !== '' || $f['category'] !== null;
$sorts = $prices ? CatalogService::SORTS : array_intersect_key(CatalogService::SORTS, ['name' => 1]);
?>
<div class="page-head">
    <div>
        <h1 class="page-title">Products and parts</h1>
        <p class="page-subtitle"><?= e($shop['name']) ?></p>
    </div>
</div>

<form class="card filter-bar mb-3" method="get" action="<?= e(url('catalog/index.php')) ?>" role="search" aria-label="Search products and parts">
    <div class="card-body">
        <div class="row g-2 align-items-end">
            <div class="col-12 col-md-5">
                <label class="form-label" for="c-q">Search</label>
                <input class="form-control" id="c-q" name="q" type="search" maxlength="100" value="<?= e($f['q']) ?>" placeholder="Part name, brand, phone model…">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label" for="c-category">Category</label>
                <select class="form-select" id="c-category" name="category">
                    <option value="">All</option>
                    <?php foreach ($cats as $c): ?>
                        <option value="<?= e($c['id']) ?>"<?= $f['category'] === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if (count($sorts) > 1): ?>
                <div class="col-6 col-md-2">
                    <label class="form-label" for="c-sort">Sort by</label>
                    <select class="form-select" id="c-sort" name="sort">
                        <?php foreach ($sorts as $k => $label): ?>
                            <option value="<?= e($k) ?>"<?= $f['sort'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="col-12 col-md d-flex gap-2">
                <button class="btn btn-primary flex-fill" type="submit"><i class="bi bi-search" aria-hidden="true"></i> Search</button>
                <?php if ($base !== []): ?>
                    <a class="btn btn-outline-secondary flex-fill" href="<?= e(url('catalog/index.php')) ?>">Clear</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</form>

<?php if ($r['rows'] === []): ?>
    <div class="card">
        <div class="card-body empty-state">
            <i class="bi bi-search" aria-hidden="true"></i>
            <?php if ($filtered): ?>
                <p>Nothing was found<?= $f['q'] !== '' ? ' for “' . e($f['q']) . '”' : '' ?>. Try fewer or shorter words, or <a href="<?= e(url('catalog/index.php')) ?>">see all products</a>. Our staff can also help you.</p>
            <?php else: ?>
                <p>No products to show yet. Please ask our staff.</p>
            <?php endif; ?>
        </div>
    </div>
<?php else: ?>
    <p class="text-body-secondary small mb-2" role="status">
        <?= e(number_format($pager->total)) ?> product<?= $pager->total === 1 ? '' : 's' ?><?= $filtered ? ' found' : '' ?><?= $pager->pages > 1 ? ' · showing ' . e(number_format($pager->from())) . '–' . e(number_format($pager->to())) : '' ?>
    </p>
    <ul class="catalog-grid list-unstyled mb-3">
        <?php foreach ($r['rows'] as $i): ?>
            <?php [$availLabel, $availClass] = CatalogService::AVAILABILITY[$i['availability']]; ?>
            <li class="card catalog-card" id="item-<?= e($i['id']) ?>">
                <div class="catalog-card-img"><?= item_image($i, 'catalog-thumb', 'catalog') ?></div>
                <div class="card-body">
                    <div class="catalog-cat"><?= e($i['category_name']) ?> › <?= e($i['subcategory_name']) ?></div>
                    <h2 class="catalog-name"><a class="stretched-link" href="<?= e(url('catalog/item.php?id=' . $i['id'])) ?>"><?= e($i['name']) ?></a></h2>
                    <?php if ($i['brand'] !== null || $i['model_number'] !== null): ?>
                        <div class="cell-note"><?= e(implode(' · ', array_filter([$i['brand'], $i['model_number']], static fn ($x) => $x !== null))) ?></div>
                    <?php endif; ?>
                    <div class="catalog-card-foot">
                        <span class="badge <?= e($availClass) ?>"><?= e($availLabel) ?></span>
                        <?php if ($i['retail_price'] !== null): ?>
                            <span class="catalog-price"><?= e(peso($i['retail_price'])) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($staff ?? false): ?>
                        <?= App\Core\View::partial('catalog-stock', ['id' => $i['id'], 's' => $onHand[$i['id']] ?? null, 'large' => false, 'shows' => $shows]) ?>
                    <?php endif; ?>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php if ($pager->pages > 1): ?>
        <div class="d-flex justify-content-center">
            <?= App\Core\View::partial('pagination', ['pager' => $pager, 'base' => $base, 'path' => 'catalog/index.php', 'label' => 'Products']) ?>
        </div>
    <?php endif; ?>
<?php endif; ?>
