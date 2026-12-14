<?php
/** Confirm deleting a backup file. Expects: $b (BackupService::find), $only (it is the last backup on this computer). */
?>
<div class="card confirm-card">
    <div class="card-body">
        <p class="confirm-item mb-3"><strong class="confirm-name"><?= e($b['label']) ?> of <?= e(when($b['at'])) ?></strong>
            <span class="cell-note backup-name"><?= e($b['name']) ?> · <?= e(file_size($b['size'])) ?></span></p>
        <?php if ($only): ?>
            <div class="alert alert-warning" role="alert"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> This is the only backup on this computer.</div>
        <?php endif; ?>
        <p>Your inventory does not change. Only this file is deleted, and this cannot be undone.</p>
        <form method="post" action="<?= e(url('backup/delete.php')) ?>" class="d-flex flex-wrap gap-2" data-once>
            <?= csrf_field() ?>
            <input type="hidden" name="file" value="<?= e($b['name']) ?>">
            <button class="btn btn-danger" type="submit"><i class="bi bi-trash" aria-hidden="true"></i> Delete this backup</button>
            <a class="btn btn-outline-secondary" href="<?= e(url('backup/index.php')) ?>">Cancel</a>
        </form>
    </div>
</div>
