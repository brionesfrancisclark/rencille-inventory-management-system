<?php
/**
 * Access denied (update 0004): the logged-in account lacks the permission for this page or action. Shown inside the main
 * layout with status 403; nothing was done. Expects: $need (which permission was needed), $posted (a form was sent).
 */
?>
<div class="card">
    <div class="card-body empty-state">
        <i class="bi bi-shield-lock" aria-hidden="true"></i>
        <p class="mb-2"><strong>You do not have permission to <?= $posted ? 'do this' : 'open this page' ?>.</strong></p>
        <p class="mb-3"><?= e($need) ?><?= $posted ? ' Nothing was saved or changed.' : '' ?> Ask the administrator if you need it.</p>
        <a class="btn btn-outline-primary" href="<?= e(url('index.php')) ?>"><i class="bi bi-house" aria-hidden="true"></i> Back to the start page</a>
    </div>
</div>
