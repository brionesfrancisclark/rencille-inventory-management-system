<?php
/** First-run setup card (FR-01). Expects: $errors, $old (full_name, username). */
?>
<h1 class="h4 mb-1">Welcome — first-time setup</h1>
<p class="text-body-secondary mb-4">Create the administrator account. This page closes itself once the account exists.</p>
<?php if ($errors !== []): ?>
    <div class="alert alert-danger" role="alert">Please correct the fields marked below.</div>
<?php endif; ?>
<form method="post" action="<?= e(url('setup.php')) ?>" novalidate data-once>
    <?= csrf_field() ?>
    <div class="mb-3">
        <label class="form-label" for="full_name">Your full name</label>
        <input class="form-control<?= invalid($errors, 'full_name') ?>" id="full_name" name="full_name" type="text" value="<?= e($old['full_name']) ?>"
               maxlength="100" autocomplete="name" required autofocus<?= aria_error($errors, 'full_name') ?>>
        <?= field_error($errors, 'full_name') ?>
    </div>
    <div class="mb-3">
        <label class="form-label" for="username">Username</label>
        <input class="form-control<?= invalid($errors, 'username') ?>" id="username" name="username" type="text" value="<?= e($old['username']) ?>"
               maxlength="50" autocomplete="username" autocapitalize="none" spellcheck="false" required<?= aria_error($errors, 'username') ?>>
        <div class="form-text">3 to 50 characters: letters, digits, dots, hyphens, underscores.</div>
        <?= field_error($errors, 'username') ?>
    </div>
    <div class="mb-3">
        <label class="form-label" for="password">Password</label>
        <input class="form-control<?= invalid($errors, 'password') ?>" id="password" name="password" type="password"
               autocomplete="new-password" minlength="8" required<?= aria_error($errors, 'password') ?>>
        <div class="form-text">At least 8 characters.</div>
        <?= field_error($errors, 'password') ?>
    </div>
    <div class="mb-4">
        <label class="form-label" for="password_confirm">Type the password again</label>
        <input class="form-control<?= invalid($errors, 'password_confirm') ?>" id="password_confirm" name="password_confirm" type="password"
               autocomplete="new-password" required<?= aria_error($errors, 'password_confirm') ?>>
        <?= field_error($errors, 'password_confirm') ?>
    </div>
    <button class="btn btn-primary btn-lg w-100" type="submit"><i class="bi bi-person-check" aria-hidden="true"></i> Create administrator</button>
</form>
