<?php
/** Change password (M1, M17). Expects: $errors, $mustChange (after tools\reset-password.bat). */
?>
<?php if (!$mustChange): ?><?= App\Core\View::partial('settings-tabs', ['tab' => 'password']) ?><?php endif; ?>
<div class="card settings-card">
    <div class="card-body">
        <?php if ($mustChange): ?>
            <div class="alert alert-warning" role="status">
                <i class="bi bi-key" aria-hidden="true"></i>
                You logged in with a temporary password from <code>reset-password.bat</code>. Choose your own password now;
                the rest of the system opens after that.
            </div>
        <?php else: ?>
            <p class="text-body-secondary">After the change, every other open login of this account ends.</p>
        <?php endif; ?>
        <form method="post" action="<?= e(url('settings/password.php')) ?>" novalidate data-once>
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label" for="current_password"><?= $mustChange ? 'Temporary password' : 'Current password' ?></label>
                <input class="form-control<?= invalid($errors, 'current_password') ?>" id="current_password" name="current_password" type="password"
                       autocomplete="current-password" required<?= aria_error($errors, 'current_password') ?>>
                <?= field_error($errors, 'current_password') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="new_password">New password</label>
                <input class="form-control<?= invalid($errors, 'new_password') ?>" id="new_password" name="new_password" type="password"
                       autocomplete="new-password" minlength="8" required<?= aria_error($errors, 'new_password') ?>>
                <div class="form-text">At least 8 characters.</div>
                <?= field_error($errors, 'new_password') ?>
            </div>
            <div class="mb-4">
                <label class="form-label" for="new_password_confirm">Type the new password again</label>
                <input class="form-control<?= invalid($errors, 'new_password_confirm') ?>" id="new_password_confirm" name="new_password_confirm" type="password"
                       autocomplete="new-password" required<?= aria_error($errors, 'new_password_confirm') ?>>
                <?= field_error($errors, 'new_password_confirm') ?>
            </div>
            <button class="btn btn-primary" type="submit"><i class="bi bi-key" aria-hidden="true"></i> Change password</button>
        </form>
    </div>
</div>
