<?php
/**
 * Settings tabs for system settings (docs/PLAN.md M17). Expects: $tab (business|inventory|security|backup|catalog|expenses),
 * $values (current or submitted values), $errors. Staff see the values without a Save button (update 0004).
 */
$readOnly = !App\Core\Auth::isAdmin();
$help = [
    'business' => 'Shown on the header of every printed report.',
    'inventory' => 'Items without their own low-stock level use this one. An item is "low" when its quantity is above 0 and at or below its level.',
    'security' => 'After this many minutes without a click, the next click asks you to log in again (5 to 240 minutes).',
    'backup' => 'The dashboard reminds you to make a backup when the last one is older than this.',
    'catalog' => 'The retail page shows customers the active items with their picture, description, specifications and availability. '
        . 'It never shows capital prices, profit, stock values or item codes. It needs no login and opens on this computer only.',
    'expenses' => 'An optional spending limit for business operating expenses per calendar month. When it is set, Expenses shows how much '
        . 'of it is left this month. Owner withdrawals do not count against it. Type 0 for no budget.',
];
?>
<?= App\Core\View::partial('settings-tabs', ['tab' => $tab]) ?>
<div class="card settings-card">
    <div class="card-body">
        <p class="text-body-secondary"><?= e($help[$tab]) ?></p>
        <?php if ($readOnly): ?>
            <p class="alert alert-info" role="note"><i class="bi bi-lock" aria-hidden="true"></i> You can see these settings, but only the administrator can change them.</p>
        <?php endif; ?>
        <form method="post" action="<?= e(url('settings/index.php?tab=' . $tab)) ?>" novalidate data-once>
            <?= csrf_field() ?>
            <input type="hidden" name="section" value="<?= e($tab) ?>">
            <fieldset<?= $readOnly ? ' disabled' : '' ?>>
            <?php foreach (App\Services\SettingsService::SECTIONS[$tab] as $key => [$label, $kind, $min, $max]): ?>
                <div class="mb-3">
                    <?php if ($kind === 'bool'): ?>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" role="switch" id="<?= e($key) ?>" name="<?= e($key) ?>" value="1"<?= ($values[$key] ?? '') === '1' ? ' checked' : '' ?>>
                            <label class="form-check-label" for="<?= e($key) ?>"><?= e($label) ?></label>
                        </div>
                    <?php elseif ($kind === 'money'): ?>
                        <label class="form-label" for="<?= e($key) ?>"><?= e($label) ?> (₱)</label>
                        <input class="form-control field-narrow<?= invalid($errors, $key) ?>" id="<?= e($key) ?>" name="<?= e($key) ?>" type="text"
                               inputmode="decimal" autocomplete="off" maxlength="20" value="<?= e($values[$key] ?? '') ?>" required<?= aria_error($errors, $key) ?>>
                        <div class="form-text">An amount in pesos, like 25000 or 25,000.00. 0 means no budget.</div>
                    <?php elseif ($kind === 'int'): ?>
                        <label class="form-label" for="<?= e($key) ?>"><?= e($label) ?></label>
                        <input class="form-control field-narrow<?= invalid($errors, $key) ?>" id="<?= e($key) ?>" name="<?= e($key) ?>" type="number"
                               inputmode="numeric" min="<?= e($min) ?>" max="<?= e($max) ?>" step="1" value="<?= e($values[$key] ?? '') ?>" required<?= aria_error($errors, $key) ?>>
                        <div class="form-text">A whole number from <?= e($min) ?> to <?= e(number_format($max)) ?>.</div>
                    <?php else: ?>
                        <label class="form-label" for="<?= e($key) ?>"><?= e($label) ?></label>
                        <input class="form-control<?= invalid($errors, $key) ?>" id="<?= e($key) ?>" name="<?= e($key) ?>" type="text"
                               maxlength="<?= e($max) ?>" value="<?= e($values[$key] ?? '') ?>"<?= $min > 0 ? ' required' : '' ?><?= aria_error($errors, $key) ?>>
                        <?php if ($min === 0): ?><div class="form-text">Optional.</div><?php endif; ?>
                    <?php endif; ?>
                    <?= field_error($errors, $key) ?>
                </div>
            <?php endforeach; ?>
            <?php if ($tab === 'catalog'): ?>
                <p class="small text-body-secondary">
                    <a href="<?= e(url('catalog/index.php')) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Open the retail page</a>
                    (in a new tab). Before you turn the screen to a customer, log out or use a browser window where you are not logged in,
                    so nobody can go from the retail page to your inventory pages.
                </p>
            <?php endif; ?>
            <?php if ($tab === 'backup'): ?>
                <p class="small text-body-secondary">
                    Last backup: <?= ($values['last_backup_at'] ?? '') === '' ? 'none yet' : e($values['last_backup_at']) ?>.
                    Backups are made on the <?php if (can('backup.view')): ?><a href="<?= e(url('backup/index.php')) ?>">Backup &amp; Restore</a><?php else: ?>Backup &amp; Restore<?php endif; ?> page.
                </p>
            <?php endif; ?>
            </fieldset>
            <?php if (!$readOnly): ?>
                <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> Save</button>
            <?php endif; ?>
        </form>
    </div>
</div>
