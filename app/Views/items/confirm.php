<?php
/**
 * Confirmation before archiving or deleting an item (docs/PLAN.md Section 10). Works without JavaScript.
 * Expects: $mode ('archive' or 'delete'), $item, $blocker (why it is not possible, or null);
 * archive: $canDelete; delete: $canArchive.
 */
$archive = $mode === 'archive';
$qty = (int) $item['quantity'];
?>
<div class="card confirm-card">
    <div class="card-body">
        <div class="confirm-item mb-3">
            <span class="code-chip"><?= e($item['item_code']) ?></span>
            <strong class="confirm-name"><?= e($item['name']) ?></strong>
            <span class="cell-note"><?= e($item['category_name']) ?> › <?= e($item['subcategory_name']) ?> · <?= e(number_format($qty)) ?> <?= e($item['unit']) ?> on hand</span>
        </div>

        <?php if ($blocker !== null): ?>
            <div class="alert alert-warning" role="alert">
                <i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <?= e($blocker) ?>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <?php if ($archive && $qty > 0): ?>
                    <a class="btn btn-primary" href="<?= e(url('stock/out.php?item=' . $item['id'])) ?>"><i class="bi bi-box-arrow-up" aria-hidden="true"></i> Stock out</a>
                    <a class="btn btn-outline-primary" href="<?= e(url('stock/adjust.php?item=' . $item['id'])) ?>"><i class="bi bi-sliders" aria-hidden="true"></i> Adjust stock</a>
                <?php endif; ?>
                <?php if ($archive && $canDelete): ?>
                    <a class="btn btn-outline-danger" href="<?= e(url('items/delete.php?id=' . $item['id'])) ?>"><i class="bi bi-trash" aria-hidden="true"></i> Delete it instead (added by mistake)</a>
                <?php elseif (!$archive && $canArchive): ?>
                    <a class="btn btn-primary" href="<?= e(url('items/archive.php?id=' . $item['id'])) ?>"><i class="bi bi-archive" aria-hidden="true"></i> Archive it instead</a>
                <?php endif; ?>
                <a class="btn btn-outline-secondary" href="<?= e(url('items/view.php?id=' . $item['id'])) ?>">Back to the item</a>
            </div>
        <?php elseif ($archive): ?>
            <p>Archiving hides this item from the lists, the dashboard and the stock forms. Its movements and price history are kept, and you can restore it any time.</p>
            <form method="post" action="<?= e(url('items/archive.php')) ?>" class="d-flex flex-wrap gap-2" data-once>
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= e($item['id']) ?>">
                <button class="btn btn-primary" type="submit"><i class="bi bi-archive" aria-hidden="true"></i> Archive this item</button>
                <a class="btn btn-outline-secondary" href="<?= e(url('items/view.php?id=' . $item['id'])) ?>">Cancel</a>
            </form>
        <?php else: ?>
            <p>Delete only an item that was <strong>added by mistake</strong>. This permanently removes:</p>
            <ul>
                <li>the item and its details;</li>
                <?php if ($qty > 0): ?><li>its opening stock of <?= e(number_format($qty)) ?> <?= e($item['unit']) ?>;</li><?php endif; ?>
                <li>its initial price record<?= (int) $item['links'] > 0 ? ';' : '.' ?></li>
                <?php if ((int) $item['links'] > 0): ?><li>its <?= e($item['links']) ?> link(s) to phone models.</li><?php endif; ?>
            </ul>
            <p class="text-body-secondary">The code <strong><?= e($item['item_code']) ?></strong> stays reserved and is never used again.</p>
            <form method="post" action="<?= e(url('items/delete.php')) ?>" class="d-flex flex-wrap gap-2" data-once>
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= e($item['id']) ?>">
                <button class="btn btn-danger" type="submit"><i class="bi bi-trash" aria-hidden="true"></i> Delete permanently</button>
                <a class="btn btn-outline-secondary" href="<?= e(url('items/view.php?id=' . $item['id'])) ?>">Cancel</a>
            </form>
        <?php endif; ?>
    </div>
</div>
