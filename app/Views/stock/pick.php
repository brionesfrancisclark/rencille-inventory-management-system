<?php
/**
 * Choosing the item of a Stock In / Stock Out / Adjust page (docs/PLAN.md Section 10: item picker showing code, name
 * and quantity). Works without JavaScript (a search form); stock-forms.js shows the matches while typing.
 * Expects: $page ('in', 'out' or 'adjust'), $path (the page), $q (the search), $found (InventoryService::pick).
 */
$intro = [
    'in' => 'Find the item that arrived. You can also start from the item page or the Alerts page.',
    'out' => 'Find the item that leaves the shop: sold, used in a repair, defective, returned or lost.',
    'adjust' => 'Find the item whose counted quantity differs from the system.',
][$page];
?>
<form class="card filter-bar mb-3" method="get" action="<?= e(url($path)) ?>" role="search" aria-label="Find the item">
    <div class="card-body">
        <label class="form-label" for="pick-q">Item</label>
        <div class="input-group">
            <input class="form-control" id="pick-q" name="q" type="search" maxlength="100" value="<?= e($q) ?>" autocomplete="off"
                   placeholder="Code, name, brand or model no.…" aria-describedby="pick-help"
                   data-item-search data-api="<?= e(url('stock/items.php')) ?>" data-page="<?= e(url($path)) ?>" data-results="pick-results">
            <button class="btn btn-primary" type="submit"><i class="bi bi-search" aria-hidden="true"></i> Search</button>
        </div>
        <div class="form-text" id="pick-help"><?= e($intro) ?> Archived items are not listed.</div>
    </div>
</form>

<div id="pick-results" class="pick-results" aria-live="polite">
    <?php if ($q === ''): ?>
        <div class="card"><div class="card-body empty-state">
            <i class="bi bi-search" aria-hidden="true"></i>
            <p>Type a code (e.g. CP-00012), a name or a brand, then choose the item.</p>
        </div></div>
    <?php elseif ($found['rows'] === []): ?>
        <div class="card"><div class="card-body empty-state">
            <i class="bi bi-inbox" aria-hidden="true"></i>
            <p>No active item matches “<?= e($q) ?>”. Check the spelling, or search with fewer words.</p>
        </div></div>
    <?php else: ?>
        <div class="card">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 pick-table">
                    <caption class="visually-hidden">Items matching “<?= e($q) ?>”</caption>
                    <thead><tr><th scope="col">Item</th><th scope="col" class="text-end">On hand</th><th scope="col"><span class="visually-hidden">Choose</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($found['rows'] as $r): ?>
                        <?php $qty = (int) $r['quantity']; ?>
                        <tr>
                            <td>
                                <span class="item-code"><?= e($r['item_code']) ?></span><span class="item-name"><?= e($r['name']) ?></span>
                                <span class="cell-note"><?= e($r['category_name']) ?> › <?= e($r['subcategory_name']) ?></span>
                            </td>
                            <td class="text-end text-nowrap"><?= e(number_format($qty)) ?> <?= e($r['unit']) ?><span class="cell-note"><?= status_badge(stock_status($qty, (int) $r['level'])) ?></span></td>
                            <td class="text-end"><a class="btn btn-sm btn-primary" href="<?= e(url($path . '?item=' . $r['id'])) ?>" aria-label="Choose <?= e($r['item_code'] . ' ' . $r['name']) ?>">Choose</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($found['more']): ?>
                <div class="card-footer small text-body-secondary">More items match: only the first <?= e(count($found['rows'])) ?> are shown. Type more words to narrow the list.</div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
