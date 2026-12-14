<?php
/** A record that does not exist (404). Expects: $text, $backLabel, $backHref. */
?>
<div class="card">
    <div class="card-body empty-state">
        <i class="bi bi-search" aria-hidden="true"></i>
        <p class="mb-3"><?= e($text) ?></p>
        <a class="btn btn-outline-primary" href="<?= e(url($backHref)) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> <?= e($backLabel) ?></a>
    </div>
</div>
