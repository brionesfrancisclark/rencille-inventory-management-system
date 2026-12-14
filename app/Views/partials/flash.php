<?php
/**
 * One-time messages (green success, red error, ...) with a close button. Visible without JavaScript;
 * app.js hides success messages after a few seconds. Expects: $flash = list of [type, text].
 */
$icons = ['success' => 'bi-check-circle', 'danger' => 'bi-x-octagon', 'warning' => 'bi-exclamation-triangle', 'info' => 'bi-info-circle'];
?>
<?php if (!empty($flash)): ?>
    <div class="flash-stack" aria-live="polite">
        <?php foreach ($flash as [$type, $text]): ?>
            <?php $type = isset($icons[$type]) ? $type : 'info'; ?>
            <div class="alert alert-<?= e($type) ?> alert-dismissible fade show" role="<?= $type === 'danger' ? 'alert' : 'status' ?>"<?= $type === 'success' ? ' data-autohide' : '' ?>>
                <i class="bi <?= e($icons[$type]) ?>" aria-hidden="true"></i>
                <span><?= e($text) ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
