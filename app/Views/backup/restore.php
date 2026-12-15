<?php
/**
 * Confirm a restore (docs/PLAN.md M16): what the backup holds compared with now, what happens, and the word RESTORE.
 * Expects: $b (BackupService::find), $info (BackupService::inspect, or null), $now (countsNow), $blocker (why it cannot be
 * restored, or null), $errors, $keepAccounts (a restore by staff keeps the accounts as they are now, update 0004).
 */
$compare = ['inventory_items' => 'Items', 'stock_movements' => 'Stock movements', 'price_history' => 'Price changes',
    'subcategories' => 'Subcategories', 'phone_models' => 'Phone models', 'item_compatibility' => 'Compatible models',
    'expenses' => 'Expenses'];   // update 0003; a backup made before it holds none
?>
<div class="card confirm-card">
    <div class="card-body">
        <p class="confirm-item mb-3"><strong class="confirm-name"><?= e($b['label']) ?> of <?= e(when($info['made'] ?? $b['at'])) ?></strong>
            <span class="cell-note backup-name"><?= e($b['name']) ?> · <?= e(file_size($b['size'])) ?></span></p>

        <?php if ($blocker !== null): ?>
            <div class="alert alert-danger" role="alert"><i class="bi bi-x-octagon" aria-hidden="true"></i> <?= e($blocker) ?></div>
            <a class="btn btn-outline-secondary" href="<?= e(url('backup/index.php')) ?>">Back to Backup &amp; Restore</a>
        <?php else: ?>
            <p class="text-body-secondary"><i class="bi bi-check-circle" aria-hidden="true"></i> This file was checked: it is complete and undamaged.</p>
            <table class="table table-sm align-middle restore-compare">
                <thead><tr><th scope="col">What</th><th scope="col" class="text-end">In this backup</th><th scope="col" class="text-end">Now</th></tr></thead>
                <tbody>
                <?php foreach ($compare as $t => $label): $then = $info['rows'][$t] ?? 0; ?>
                    <tr><th scope="row"><?= e($label) ?></th>
                        <td class="text-end"><?= e(number_format($then)) ?></td>
                        <td class="text-end"><?= $then === $now[$t] ? e(number_format($now[$t])) : '<strong>' . e(number_format($now[$t])) . '</strong>' ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <div class="alert alert-danger" role="note">
                <strong><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> This replaces ALL current data.</strong>
                <ul class="mb-0 mt-1">
                    <li>Everything entered after <?= e(when($info['made'])) ?> disappears: items, stock, prices, expenses and settings.</li>
                    <li>The current data is saved first as a safety backup, so you can go back to it.</li>
                    <li>Item codes used since then stay reserved and are never given to another item.</li>
                    <?php if ($keepAccounts): ?>
                        <li>You are logged out. The accounts, passwords and permissions stay as they are now: a restore by staff never changes them.</li>
                    <?php else: ?>
                        <li>You are logged out. The user names, passwords, staff accounts and permissions of the backup's time apply again.</li>
                    <?php endif; ?>
                </ul>
            </div>
            <p>Only restore backups that you made yourself with this system and kept in a safe place. The system checks that a backup file is
                complete and undamaged, but it cannot tell who made the file. Do not restore backup files you received from someone else.</p>
            <form method="post" action="<?= e(url('backup/restore.php')) ?>" novalidate data-once>
                <?= csrf_field() ?>
                <input type="hidden" name="file" value="<?= e($b['name']) ?>">
                <div class="mb-3">
                    <label class="form-label" for="confirm">Type <strong>RESTORE</strong> in capital letters to confirm</label>
                    <input class="form-control restore-word<?= invalid($errors, 'confirm') ?>" type="text" id="confirm" name="confirm" autocomplete="off" autocapitalize="characters" spellcheck="false" required<?= aria_error($errors, 'confirm') ?>>
                    <?= field_error($errors, 'confirm') ?>
                </div>
                <p class="cell-note mb-2">This can take a few minutes. Do not turn off this computer while it runs.</p>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-danger" type="submit"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Replace all data with this backup</button>
                    <a class="btn btn-outline-secondary" href="<?= e(url('backup/index.php')) ?>">Cancel</a>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>
