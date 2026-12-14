<?php
/**
 * Settings tabs for system settings (docs/PLAN.md M17). Expects: $tab (business|inventory|security|backup),
 * $values (current or submitted values), $errors.
 */
$help = [
    'business' => 'Shown on the header of every printed report.',
    'inventory' => 'Items without their own low-stock level use this one. An item is "low" when its quantity is above 0 and at or below its level.',
    'security' => 'After this many minutes without a click, the next click asks you to log in again (5 to 240 minutes).',
    'backup' => 'The dashboard reminds you to make a backup when the last one is older than this.',
];
?>
<?= App\Core\View::partial('settings-tabs', ['tab' => $tab]) ?>
<div class="card settings-card">
    <div class="card-body">
        <p class="text-body-secondary"><?= e($help[$tab]) ?></p>
        <form method="post" action="<?= e(url('settings/index.php?tab=' . $tab)) ?>" novalidate data-once>
            <?= csrf_field() ?>
            <input type="hidden" name="section" value="<?= e($tab) ?>">
            <?php foreach (App\Services\SettingsService::SECTIONS[$tab] as $key => [$label, $kind, $min, $max]): ?>
                <div class="mb-3">
                    <label class="form-label" for="<?= e($key) ?>"><?= e($label) ?></label>
                    <?php if ($kind === 'int'): ?>
                        <input class="form-control field-narrow<?= invalid($errors, $key) ?>" id="<?= e($key) ?>" name="<?= e($key) ?>" type="number"
                               inputmode="numeric" min="<?= e($min) ?>" max="<?= e($max) ?>" step="1" value="<?= e($values[$key] ?? '') ?>" required<?= aria_error($errors, $key) ?>>
                        <div class="form-text">A whole number from <?= e($min) ?> to <?= e(number_format($max)) ?>.</div>
                    <?php else: ?>
                        <input class="form-control<?= invalid($errors, $key) ?>" id="<?= e($key) ?>" name="<?= e($key) ?>" type="text"
                               maxlength="<?= e($max) ?>" value="<?= e($values[$key] ?? '') ?>"<?= $min > 0 ? ' required' : '' ?><?= aria_error($errors, $key) ?>>
                        <?php if ($min === 0): ?><div class="form-text">Optional.</div><?php endif; ?>
                    <?php endif; ?>
                    <?= field_error($errors, $key) ?>
                </div>
            <?php endforeach; ?>
            <?php if ($tab === 'backup'): ?>
                <p class="small text-body-secondary">
                    Last backup: <?= ($values['last_backup_at'] ?? '') === '' ? 'none yet' : e($values['last_backup_at']) ?>.
                    Backups are made on the <a href="<?= e(url('backup/index.php')) ?>">Backup &amp; Restore</a> page.
                </p>
            <?php endif; ?>
            <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> Save</button>
        </form>
    </div>
</div>
