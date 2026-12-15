<?php
/** Retail page: turned off in Settings, or ($missing) the item is not on it (archived, deleted, wrong address). Expects: $shop, optional $missing. */
?>
<div class="card catalog-off">
    <div class="card-body empty-state">
        <i class="bi bi-shop-window" aria-hidden="true"></i>
        <?php if (!empty($missing)): ?>
            <p>This product is not available. It may no longer be sold.</p>
            <p class="mt-2"><a href="<?= e(url('catalog/index.php')) ?>">See all products and parts</a></p>
        <?php else: ?>
            <p>This page is not available right now. Please ask our staff.</p>
        <?php endif; ?>
    </div>
</div>
