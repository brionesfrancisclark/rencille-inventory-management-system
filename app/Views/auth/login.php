<?php
/** Login card. Expects: $error (string|null), $username. */
?>
<h1 class="h4 mb-1">Log in</h1>
<p class="text-body-secondary mb-4">Administrator access for this computer only.</p>
<?php if ($error !== null): ?>
    <div class="alert alert-danger d-flex gap-2" role="alert" id="login-error">
        <i class="bi bi-x-octagon" aria-hidden="true"></i><span><?= e($error) ?></span>
    </div>
<?php endif; ?>
<form method="post" action="<?= e(url('login.php')) ?>" novalidate data-once>
    <?= csrf_field() ?>
    <div class="mb-3">
        <label class="form-label" for="username">Username</label>
        <input class="form-control form-control-lg" id="username" name="username" type="text" value="<?= e($username) ?>"
               autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="50" required autofocus>
    </div>
    <div class="mb-4">
        <label class="form-label" for="password">Password</label>
        <div class="input-group">
            <input class="form-control form-control-lg" id="password" name="password" type="password" autocomplete="current-password" required>
            <button class="btn btn-outline-secondary" type="button" data-show-password="password" aria-label="Show password" title="Show password">
                <i class="bi bi-eye" aria-hidden="true"></i>
            </button>
        </div>
    </div>
    <button class="btn btn-primary btn-lg w-100" type="submit"><i class="bi bi-box-arrow-in-right" aria-hidden="true"></i> Log in</button>
</form>
<p class="small text-body-secondary mt-4 mb-0">
    Forgot your password? On this computer, run <code>tools\reset-password.bat</code> in the RENCILLE folder.
</p>
