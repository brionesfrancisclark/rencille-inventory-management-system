<?php
/**
 * Item page (docs/PLAN.md Section 10). Expects: $item (ItemService::find), $level (its low-stock level),
 * $levelIsDefault, $movements (the latest movements), $moveCount (all movements), $prices (the latest price rows), $priceCount
 * (all price rows), $canDelete, $justAdded, $onCatalog (is the item shown on the retail page for customers);
 * $compat (cellphone parts: links, blocker, find, found, suggest, brands; null otherwise).
 * Capital price, profit and total capital value are shown here only: this page needs a login.
 * Update 0004: money figures show only with View Capital Cost / View Retail Price / View Profit Information; each button only
 * with its permission; $movements / $prices are null without View Movement History / View Price History (tab left out).
 */
use App\Core\Money;
use App\Services\InventoryService;
use App\Services\ItemImageService;

$archived = (int) $item['is_archived'] === 1;
$qty = (int) $item['quantity'];
$status = stock_status($qty, $level, $archived);
$profit = Money::subtract((string) $item['retail_price'], (string) $item['capital_price']);
$isPhone = $item['detail_type'] === 'phone_compatibility';
$moveLabels = InventoryService::TYPES;
$sourceLabels = App\Services\PriceService::SOURCES;
$when = static fn (string $dt): string => date('M j, Y g:i A', strtotime($dt));
$imageSrc = ItemImageService::src($item);
$cap = can('capital.view');
$ret = can('retail_price.view');
$pro = can('profit.view');
?>
<div class="item-head mb-3">
    <div class="item-meta">
        <span class="code-chip"><?= e($item['item_code']) ?></span>
        <?= status_badge($status) ?>
        <span class="text-body-secondary"><?= e($item['category_name']) ?> › <?= e($item['subcategory_name']) ?></span>
    </div>
    <div class="item-actions" role="group" aria-label="Item actions">
        <?php if (!$archived): ?>
            <?php if (can('stock_in.view')): ?>
            <a class="btn btn-outline-primary btn-sm" href="<?= e(url('stock/in.php?item=' . $item['id'])) ?>"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> Stock in</a>
            <?php endif; ?>
            <?php if (!can('stock_out.view')): ?>
            <?php elseif ($qty > 0): ?>
                <a class="btn btn-outline-primary btn-sm" href="<?= e(url('stock/out.php?item=' . $item['id'])) ?>"><i class="bi bi-box-arrow-up" aria-hidden="true"></i> Stock out</a>
            <?php else: ?>
                <button type="button" class="btn btn-outline-primary btn-sm" disabled title="Nothing on hand to stock out"><i class="bi bi-box-arrow-up" aria-hidden="true"></i> Stock out</button>
            <?php endif; ?>
            <?php if (can('stock.adjust')): ?>
            <a class="btn btn-outline-primary btn-sm" href="<?= e(url('stock/adjust.php?item=' . $item['id'])) ?>"><i class="bi bi-sliders" aria-hidden="true"></i> Adjust</a>
            <?php endif; ?>
            <?php if (can('prices.change_retail')): ?>
            <a class="btn btn-outline-primary btn-sm" href="<?= e(url('items/price.php?id=' . $item['id'])) ?>"><i class="bi bi-tag" aria-hidden="true"></i> Change price</a>
            <?php endif; ?>
            <?php if (can('items.edit')): ?>
            <a class="btn btn-primary btn-sm" href="<?= e(url('items/edit.php?id=' . $item['id'])) ?>"><i class="bi bi-pencil" aria-hidden="true"></i> Edit</a>
            <?php endif; ?>
            <?php if (can('items.archive')): ?>
            <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('items/archive.php?id=' . $item['id'])) ?>"><i class="bi bi-archive" aria-hidden="true"></i> Archive</a>
            <?php endif; ?>
        <?php elseif (can('items.archive')): ?>
            <form method="post" action="<?= e(url('items/restore.php')) ?>" class="d-inline" data-once>
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= e($item['id']) ?>">
                <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Restore</button>
            </form>
        <?php endif; ?>
        <?php if ($canDelete): ?>
            <a class="btn btn-outline-danger btn-sm" href="<?= e(url('items/delete.php?id=' . $item['id'])) ?>"><i class="bi bi-trash" aria-hidden="true"></i> Delete</a>
        <?php endif; ?>
        <?php if ($onCatalog && can('retail.view')): ?>
            <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('catalog/item.php?id=' . $item['id'])) ?>" target="_blank" rel="noopener"><i class="bi bi-shop-window" aria-hidden="true"></i> Retail page<span class="visually-hidden"> (opens in a new tab)</span></a>
        <?php endif; ?>
    </div>
</div>

<?php if ($archived): ?>
    <div class="alert alert-secondary" role="status">
        <i class="bi bi-archive" aria-hidden="true"></i>
        This item was archived on <?= e($when($item['archived_at'])) ?>. It is hidden from the lists and the dashboard; its history is kept. Restore it to use it again.
    </div>
<?php endif; ?>

<section aria-label="Figures" class="row g-3 mb-3">
    <?php
    $cards = array_values(array_filter([
        ['On hand', number_format($qty) . ' ' . $item['unit'], 'bi-stack', 'Low-stock level ' . $level . ($levelIsDefault ? ' (default)' : '')],
        $cap ? ['Capital price', peso($item['capital_price']), 'bi-safe', 'Cost of one unit (puhunan)'] : null,
        $ret ? ['Retail price', peso($item['retail_price']), 'bi-tags', 'Selling price of one unit'] : null,
        $pro ? ['Profit per unit', peso($profit), 'bi-graph-up-arrow', Money::isNegative($profit) ? 'Retail is below capital' : 'Retail minus capital'] : null,
        $cap ? ['Total capital value', peso(Money::times((string) $item['capital_price'], $qty)), 'bi-cash-stack', $ret ? 'Retail value ' . peso(Money::times((string) $item['retail_price'], $qty)) : 'On hand × capital price']
            : ($ret ? ['Total retail value', peso(Money::times((string) $item['retail_price'], $qty)), 'bi-cash-stack', 'On hand × retail price'] : null),
    ]));
    ?>
    <?php foreach ($cards as $i => [$label, $value, $icon, $hint]): ?>
        <div class="col-6 col-md-4 col-xxl<?= $i === 4 ? ' col-12' : '' ?>">
            <div class="card stat-card h-100<?= $label === 'Profit per unit' && Money::isNegative($profit) ? ' stat-negative' : '' ?>">
                <div class="card-body">
                    <div class="stat-icon"><i class="bi <?= e($icon) ?>" aria-hidden="true"></i></div>
                    <div class="stat-label"><?= e($label) ?></div>
                    <div class="stat-value"><?= e($value) ?></div>
                    <div class="stat-hint"><?= e($hint) ?></div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</section>

<div class="row g-3 mb-3">
    <section class="col-12 col-xl-6" aria-labelledby="details-title">
        <div class="card h-100">
            <div class="card-header"><h2 class="card-title" id="details-title"><i class="bi bi-card-text" aria-hidden="true"></i> Details</h2></div>
            <div class="card-body">
                <div class="item-photo-row mb-3">
                    <?php if ($imageSrc !== null): ?>
                        <a class="item-photo-link" href="<?= e($imageSrc) ?>" target="_blank" rel="noopener noreferrer" title="Open the picture in a new tab"><?= item_image($item, 'item-photo-img', 'admin', 'Picture of ' . $item['name']) ?></a>
                    <?php else: ?>
                        <?= item_image($item, 'item-photo-img') ?>
                    <?php endif; ?>
                    <p class="cell-note mb-0">
                        <?php if (($item['image_file'] ?? null) !== null): ?>
                            Uploaded picture.
                        <?php elseif (($item['image_url'] ?? null) !== null): ?>
                            Picture from an image address:
                            <a href="<?= e($item['image_url']) ?>" target="_blank" rel="noopener noreferrer" class="text-break"><?= e(mb_strimwidth($item['image_url'], 0, 70, '…')) ?></a>
                            <span class="d-block">It shows only while this computer is online.</span>
                        <?php else: ?>
                            No picture yet<?= $archived || !can('items.edit') ? '.' : ' — <a href="' . e(url('items/edit.php?id=' . $item['id'])) . '#image-title">add one</a>.' ?>
                        <?php endif; ?>
                    </p>
                </div>
                <dl class="detail-list mb-0">
                    <dt>Item code</dt><dd><span class="code-chip"><?= e($item['item_code']) ?></span> <span class="text-body-secondary small">permanent</span></dd>
                    <dt>Category</dt><dd><?= e($item['category_name']) ?> › <?= e($item['subcategory_name']) ?></dd>
                    <dt>Brand</dt><dd><?= $item['brand'] !== null ? e($item['brand']) : '<span class="text-body-secondary">—</span>' ?></dd>
                    <dt>Model / part no.</dt><dd><?= $item['model_number'] !== null ? e($item['model_number']) : '<span class="text-body-secondary">—</span>' ?></dd>
                    <dt>Unit</dt><dd><?= e($item['unit']) ?></dd>
                    <dt>Added</dt><dd><?= e($when($item['created_at'])) ?></dd>
                    <dt>Last changed</dt><dd><?= e($when($item['updated_at'])) ?></dd>
                </dl>
                <?php if ($item['description'] !== null): ?>
                    <h3 class="sub-title mt-3">Description</h3>
                    <p class="text-pre mb-0"><?= e($item['description']) ?></p>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <?php if ($isPhone): ?>
        <?php
        $itemHere = url('items/view.php?id=' . $item['id']) . '#compat';
        $pairQs = static fn (int $modelId): string => 'item=' . $item['id'] . '&model=' . $modelId;
        ?>
        <section class="col-12 col-xl-6" aria-labelledby="compat-title" id="compat">
            <div class="card h-100<?= $justAdded && $compat['links'] === [] ? ' card-next-step' : '' ?>">
                <div class="card-header">
                    <h2 class="card-title" id="compat-title"><i class="bi bi-phone" aria-hidden="true"></i> Compatible phone models <span class="count-pill"><?= e(count($compat['links'])) ?></span></h2>
                </div>
                <div class="card-body">
                    <?php if ($justAdded && $compat['links'] === [] && $compat['blocker'] === null): ?>
                        <p class="next-step"><i class="bi bi-arrow-down-circle" aria-hidden="true"></i> Next step: add the phone models this part fits.</p>
                    <?php endif; ?>
                    <?php if ($compat['links'] === []): ?>
                        <p class="text-body-secondary">No phone models are registered for this part yet.</p>
                    <?php else: ?>
                        <ul class="compat-list list-unstyled" aria-label="Registered phone models">
                            <?php foreach ($compat['links'] as $l): ?>
                                <?php $pair = $l['brand_name'] . ' ' . $l['name']; ?>
                                <li class="compat-row">
                                    <div class="compat-model">
                                        <?php if (can('compat.view')): ?><a class="item-link" href="<?= e(url('compatibility/index.php?model=' . $l['model_id'])) ?>"><span class="model-brand"><?= e($l['brand_name']) ?></span> <?= e($l['name']) ?></a><?php else: ?><span class="item-link"><span class="model-brand"><?= e($l['brand_name']) ?></span> <?= e($l['name']) ?></span><?php endif; ?>
                                        <?php if ($l['other_names'] !== null): ?><span class="cell-note"><?= e($l['other_names']) ?></span><?php endif; ?>
                                        <?php if ($l['notes'] !== null): ?><span class="cell-note link-note"><i class="bi bi-chat-left-text" aria-hidden="true"></i> <?= e($l['notes']) ?></span><?php endif; ?>
                                    </div>
                                    <?php if ($compat['blocker'] === null && $compat['manage']): ?>
                                        <div class="compat-actions">
                                            <a class="btn btn-sm btn-icon" href="<?= e(url('compatibility/link.php?do=edit&' . $pairQs((int) $l['model_id']))) ?>" title="Edit the note for <?= e($pair) ?>" aria-label="Edit the note for <?= e($pair) ?>"><i class="bi bi-chat-left-text" aria-hidden="true"></i></a>
                                            <a class="btn btn-sm btn-icon" href="<?= e(url('compatibility/link.php?do=remove&' . $pairQs((int) $l['model_id']))) ?>" title="Remove <?= e($pair) ?>" aria-label="Remove <?= e($pair) ?>"><i class="bi bi-x-lg" aria-hidden="true"></i></a>
                                        </div>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>

                    <?php if ($compat['blocker'] !== null): ?>
                        <p class="small text-body-secondary mb-0"><i class="bi bi-archive" aria-hidden="true"></i> <?= e($compat['blocker']) ?></p>
                    <?php elseif ($compat['manage']): ?>
                        <?php if ($compat['suggest'] !== []): ?>
                            <div class="compat-suggest mb-3">
                                <h3 class="sub-title" id="suggest-title">Named in this part — not registered</h3>
                                <p class="small text-body-secondary mb-2">Suggestions only: the part's name or part number mentions these models, but they are <strong>not</strong> linked. Register one only after checking that the part fits.</p>
                                <ul class="list-unstyled mb-0" aria-labelledby="suggest-title">
                                    <?php foreach ($compat['suggest'] as $m): ?>
                                        <li class="suggest-row">
                                            <span><span class="model-brand"><?= e($m['brand_name']) ?></span> <?= e($m['name']) ?></span>
                                            <a class="btn btn-sm btn-outline-primary" href="<?= e(url('compatibility/link.php?do=add&' . $pairQs((int) $m['id']))) ?>" aria-label="Register <?= e($m['brand_name'] . ' ' . $m['name']) ?> as compatible"><i class="bi bi-plus-lg" aria-hidden="true"></i> Register</a>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endif; ?>
                        <?= App\Core\View::partial('compat-picker', [
                            'item' => $item, 'find' => $compat['find'], 'found' => $compat['found'], 'brands' => $compat['brands'],
                            'errors' => [], 'values' => ['notes' => '', 'brand_id' => '', 'new_brand' => '', 'name' => '', 'other_names' => '', 'new_notes' => ''],
                            'return' => $itemHere, 'searchAction' => url('items/view.php'), 'searchKey' => 'id',
                        ]) ?>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    <?php else: ?>
        <section class="col-12 col-xl-6" aria-labelledby="specs-title">
            <div class="card h-100">
                <div class="card-header"><h2 class="card-title" id="specs-title"><i class="bi bi-cpu" aria-hidden="true"></i> Specifications</h2></div>
                <div class="card-body">
                    <?php if ($item['specifications'] === null && $item['compatibility_notes'] === null): ?>
                        <p class="text-body-secondary mb-0">No specifications recorded<?= $archived || !can('items.edit') ? '.' : ' — <a href="' . e(url('items/edit.php?id=' . $item['id'])) . '">add them</a>.' ?></p>
                    <?php endif; ?>
                    <?php if ($item['specifications'] !== null): ?>
                        <p class="text-pre"><?= e($item['specifications']) ?></p>
                    <?php endif; ?>
                    <?php if ($item['compatibility_notes'] !== null): ?>
                        <h3 class="sub-title">Compatibility notes</h3>
                        <p class="text-pre mb-0"><?= e($item['compatibility_notes']) ?></p>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    <?php endif; ?>
</div>

<?php if ($movements !== null || $prices !== null): ?>
<?php $firstPane = $movements !== null ? 'moves' : 'prices'; ?>
<section class="card history-tabs" aria-label="History">
    <div class="card-header">
        <ul class="nav nav-tabs card-header-tabs js-only" role="tablist" hidden>
            <?php if ($movements !== null): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link active" id="tab-moves" data-bs-toggle="tab" data-bs-target="#pane-moves" type="button" role="tab" aria-controls="pane-moves" aria-selected="true">
                    <i class="bi bi-clock-history" aria-hidden="true"></i> Movements <span class="badge text-bg-secondary"><?= e(number_format($moveCount)) ?></span>
                </button>
            </li>
            <?php endif; ?>
            <?php if ($prices !== null): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $firstPane === 'prices' ? ' active' : '' ?>" id="tab-prices" data-bs-toggle="tab" data-bs-target="#pane-prices" type="button" role="tab" aria-controls="pane-prices" aria-selected="<?= $firstPane === 'prices' ? 'true' : 'false' ?>">
                    <i class="bi bi-graph-up-arrow" aria-hidden="true"></i> Price history <span class="badge text-bg-secondary"><?= e($priceCount) ?></span>
                </button>
            </li>
            <?php endif; ?>
        </ul>
    </div>
    <div class="tab-content">
        <?php if ($movements !== null): ?>
        <div class="tab-pane active" id="pane-moves" role="tabpanel" aria-labelledby="tab-moves" tabindex="0">
            <h2 class="card-title pane-title"><i class="bi bi-clock-history" aria-hidden="true"></i> Movements</h2>
            <?php if ($movements === []): ?>
                <div class="card-body empty-state">
                    <i class="bi bi-inbox" aria-hidden="true"></i>
                    <p>No stock movements<?= $qty === 0 ? ' — this item was added without opening stock' : '' ?>.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead><tr><th scope="col">Movement</th><th scope="col" class="text-end">Change</th><th scope="col" class="text-end d-none d-sm-table-cell">Before</th><th scope="col" class="text-end">After</th><?php if ($cap): ?><th scope="col" class="text-end d-none d-sm-table-cell">Unit cost</th><?php endif; ?><?php if ($ret): ?><th scope="col" class="text-end d-none d-lg-table-cell">Price charged</th><?php endif; ?><th scope="col" class="d-none d-md-table-cell">By</th></tr></thead>
                        <tbody>
                        <?php foreach ($movements as $m): ?>
                            <?php $chg = (int) $m['quantity_change']; ?>
                            <tr>
                                <td><?= e($moveLabels[$m['movement_type']] ?? $m['movement_type']) ?>
                                    <span class="cell-note"><?= e(mb_strtolower(InventoryService::reasonLabel($m['reason']))) ?> · <?= e(date('M j, Y', strtotime($m['movement_date']))) ?></span>
                                    <?php if ($ret && $m['unit_price'] !== null): ?><span class="cell-note d-lg-none">charged <?= e(peso($m['unit_price'])) ?></span><?php endif; ?>
                                    <?php if ($m['reference'] !== null): ?><span class="cell-note"><i class="bi bi-hash" aria-hidden="true"></i><?= e($m['reference']) ?></span><?php endif; ?>
                                    <?php if ($m['notes'] !== null): ?><span class="cell-note price-note"><i class="bi bi-chat-left-text" aria-hidden="true"></i> <?= e($m['notes']) ?></span><?php endif; ?></td>
                                <td class="text-end text-nowrap <?= $chg < 0 ? 'qty-minus' : 'qty-plus' ?>"><?= e(($chg > 0 ? '+' : Money::MINUS) . number_format(abs($chg))) ?></td>
                                <td class="text-end d-none d-sm-table-cell"><?= e(number_format((int) $m['quantity_before'])) ?></td>
                                <td class="text-end"><?= e(number_format((int) $m['quantity_after'])) ?></td>
                                <?php if ($cap): ?><td class="text-end text-nowrap d-none d-sm-table-cell"><?= e(peso($m['unit_cost'])) ?></td><?php endif; ?>
                                <?php if ($ret): ?><td class="text-end text-nowrap d-none d-lg-table-cell"><?= $m['unit_price'] === null ? '<span class="text-body-secondary">—</span>' : e(peso($m['unit_price'])) ?></td><?php endif; ?>
                                <td class="d-none d-md-table-cell"><?= e($m['user_name']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <?php if ($moveCount > 0): ?>
                <div class="card-footer small d-flex flex-wrap justify-content-between gap-2">
                    <span class="text-body-secondary"><?= $moveCount > count($movements) ? 'Latest ' . e(count($movements)) . ' of ' . e(number_format($moveCount)) . ' movements.' : e(number_format($moveCount)) . ' movement' . ($moveCount === 1 ? '' : 's') . '.' ?></span>
                    <a href="<?= e(url('stock/movements.php?item=' . $item['id'])) ?>">Full movement history of this item</a>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if ($prices !== null): ?>
        <div class="tab-pane<?= $firstPane === 'prices' ? ' active' : '' ?>" id="pane-prices" role="tabpanel" aria-labelledby="tab-prices" tabindex="0">
            <h2 class="card-title pane-title"><i class="bi bi-graph-up-arrow" aria-hidden="true"></i> Price history</h2>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th scope="col">Change</th><?php if ($cap): ?><th scope="col" class="text-end d-none d-sm-table-cell">Capital</th><?php endif; ?><?php if ($ret): ?><th scope="col" class="text-end">Retail</th><?php endif; ?><?php if ($pro): ?><th scope="col" class="text-end">Profit/unit</th><?php endif; ?><th scope="col" class="d-none d-md-table-cell">By</th></tr></thead>
                    <tbody>
                    <?php foreach ($prices as $p): ?>
                        <tr>
                            <td><?= e($sourceLabels[$p['source']] ?? $p['source']) ?><span class="cell-note"><?= e($when($p['changed_at'])) ?></span>
                                <?php if ($cap): ?><span class="cell-note d-sm-none">Capital <?= price_pair($p['old_capital_price'], $p['new_capital_price'], true) ?></span><?php endif; ?>
                                <?php if ($p['notes'] !== null): ?><span class="cell-note price-note"><i class="bi bi-chat-left-text" aria-hidden="true"></i> <?= e($p['notes']) ?></span><?php endif; ?></td>
                            <?php if ($cap): ?><td class="text-end d-none d-sm-table-cell"><?= price_pair($p['old_capital_price'], $p['new_capital_price']) ?></td><?php endif; ?>
                            <?php if ($ret): ?><td class="text-end"><?= price_pair($p['old_retail_price'], $p['new_retail_price']) ?></td><?php endif; ?>
                            <?php if ($pro): ?><td class="text-end"><?= price_pair($p['old_profit'], (string) $p['new_profit']) ?></td><?php endif; ?>
                            <td class="d-none d-md-table-cell"><?= e($p['user_name']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="card-footer small d-flex flex-wrap justify-content-between gap-2">
                <span class="text-body-secondary"><?= $priceCount > count($prices) ? 'Latest ' . e(count($prices)) . ' of ' . e(number_format($priceCount)) . ' price rows.' : e(number_format($priceCount)) . ' price row' . ($priceCount === 1 ? '' : 's') . '.' ?></span>
                <a href="<?= e(url('prices/history.php?item=' . $item['id'])) ?>">Full price history of this item</a>
            </div>
        </div>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>
