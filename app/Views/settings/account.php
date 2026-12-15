<?php
/** My account: full name and username (M17). Expects: $values (full_name, username), $errors, $readOnly (staff). */
?>
<?= App\Core\View::partial('settings-tabs', ['tab' => 'account']) ?>
<div class="card settings-card">
    <div class="card-body">
        <?php if ($readOnly): ?>
            <p class="text-body-secondary">Your name is shown in the top bar. Only the administrator can change your name or username;
                you can change your own password on the <a href="<?= e(url('settings/password.php')) ?>">Password</a> tab.</p>
            <dl class="row mb-0">
                <dt class="col-sm-4">Full name</dt><dd class="col-sm-8"><?= e($values['full_name']) ?></dd>
                <dt class="col-sm-4">Username</dt><dd class="col-sm-8"><?= e($values['username']) ?></dd>
                <dt class="col-sm-4">Account type</dt><dd class="col-sm-8 mb-0">Staff</dd>
            </dl>
        <?php else: ?>
        <p class="text-body-secondary">Your name is shown in the top bar. Type your current password to save a change.</p>
        <form method="post" action="<?= e(url('settings/account.php')) ?>" novalidate data-once>
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label" for="full_name">Full name</label>
                <input class="form-control<?= invalid($errors, 'full_name') ?>" id="full_name" name="full_name" type="text" maxlength="100"
                       value="<?= e($values['full_name']) ?>" autocomplete="name" required<?= aria_error($errors, 'full_name') ?>>
                <?= field_error($errors, 'full_name') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="username">Username</label>
                <input class="form-control<?= invalid($errors, 'username') ?>" id="username" name="username" type="text" maxlength="50"
                       value="<?= e($values['username']) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required<?= aria_error($errors, 'username') ?>>
                <div class="form-text">3 to 50 characters: letters, digits, dots, hyphens, underscores. You log in with it.</div>
                <?= field_error($errors, 'username') ?>
            </div>
            <div class="mb-4">
                <label class="form-label" for="current_password">Current password</label>
                <input class="form-control<?= invalid($errors, 'current_password') ?>" id="current_password" name="current_password" type="password"
                       autocomplete="current-password" required<?= aria_error($errors, 'current_password') ?>>
                <?= field_error($errors, 'current_password') ?>
            </div>
            <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> Save</button>
        </form>
        <?php endif; ?>
    </div>
</div>
