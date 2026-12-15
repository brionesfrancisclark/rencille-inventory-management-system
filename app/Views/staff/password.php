<?php
/** Change a staff account's password (update 0004). Expects: $target, $errors. */
?>
<div class="card settings-card">
    <div class="card-body">
        <p class="text-body-secondary">Type a new password for <strong><?= e($target['full_name']) ?></strong> (username
            <?= e($target['username']) ?>). The old password is not needed and is never shown. After saving, the old password
            stops working and every open login of this account ends.</p>
        <form method="post" action="<?= e(url('staff/password.php')) ?>" novalidate data-once>
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= e($target['id']) ?>">
            <input class="visually-hidden" type="text" name="username_hint" value="<?= e($target['username']) ?>" autocomplete="username" tabindex="-1" aria-hidden="true" readonly>
            <div class="mb-3">
                <label class="form-label" for="new_password">New password</label>
                <input class="form-control<?= invalid($errors, 'new_password') ?>" id="new_password" name="new_password" type="password"
                       autocomplete="new-password" minlength="8" required<?= aria_error($errors, 'new_password') ?>>
                <div class="form-text">At least 8 characters.</div>
                <?= field_error($errors, 'new_password') ?>
            </div>
            <div class="mb-4">
                <label class="form-label" for="new_password_confirm">Confirm new password</label>
                <input class="form-control<?= invalid($errors, 'new_password_confirm') ?>" id="new_password_confirm" name="new_password_confirm" type="password"
                       autocomplete="new-password" required<?= aria_error($errors, 'new_password_confirm') ?>>
                <?= field_error($errors, 'new_password_confirm') ?>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button class="btn btn-primary" type="submit"><i class="bi bi-key" aria-hidden="true"></i> Change password</button>
                <a class="btn btn-outline-secondary" href="<?= e(url('staff/index.php')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
