<?php
/**
 * Page links under a list. Expects: $pager (App\Core\Paginator), $base (query parameters to keep),
 * $path (the list page, e.g. items/index.php), $label (what the list holds, for screen readers).
 * @var App\Core\Paginator $pager
 */
?>
<?php if ($pager->pages > 1): ?>
    <nav aria-label="<?= e($label) ?> pages">
        <ul class="pagination pagination-sm flex-wrap mb-0">
            <li class="page-item<?= $pager->page === 1 ? ' disabled' : '' ?>">
                <?php if ($pager->page === 1): ?>
                    <span class="page-link" aria-hidden="true"><i class="bi bi-chevron-left"></i></span>
                <?php else: ?>
                    <a class="page-link" href="<?= e(url($path) . query_with($base, ['page' => $pager->page - 1])) ?>" aria-label="Previous page"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
                <?php endif; ?>
            </li>
            <?php foreach ($pager->window() as $p): ?>
                <?php if ($p === null): ?>
                    <li class="page-item disabled"><span class="page-link" aria-hidden="true">…</span></li>
                <?php elseif ($p === $pager->page): ?>
                    <li class="page-item active" aria-current="page"><span class="page-link"><?= e($p) ?></span></li>
                <?php else: ?>
                    <li class="page-item"><a class="page-link" href="<?= e(url($path) . query_with($base, ['page' => $p])) ?>" aria-label="Page <?= e($p) ?>"><?= e($p) ?></a></li>
                <?php endif; ?>
            <?php endforeach; ?>
            <li class="page-item<?= $pager->page === $pager->pages ? ' disabled' : '' ?>">
                <?php if ($pager->page === $pager->pages): ?>
                    <span class="page-link" aria-hidden="true"><i class="bi bi-chevron-right"></i></span>
                <?php else: ?>
                    <a class="page-link" href="<?= e(url($path) . query_with($base, ['page' => $pager->page + 1])) ?>" aria-label="Next page"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
                <?php endif; ?>
            </li>
        </ul>
    </nav>
<?php endif; ?>
