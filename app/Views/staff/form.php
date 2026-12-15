<?php
/**
 * Add / Edit staff account (update 0004). Expects: $mode (create|edit), $values (full_name, username, status), $errors,
 * $formError, $isAdmin (create only: show the permission checkboxes), $selected, $unsaved; edit: $target.
 * Passwords are never shown again: on Add they are typed twice; on Edit they are changed on their own page.
 */
$creating = $mode === 'create';
$action = $creating ? 'staff/create.php' : 'staff/edit.php';
?>
<?php if ($formError !== null): ?>
    <div class="alert alert-danger" role="alert"><i class="bi bi-exclamation-octagon" aria-hidden="true"></i> <?= e($formError) ?></div>
<?php endif; ?>
<?php if ($unsaved): ?>
    <div class="alert alert-warning" role="status"><i class="bi bi-exclamation-circle" aria-hidden="true"></i>
        Not saved yet. Type the password twice again, check the ticks, then press <strong>Add staff account</strong>.</div>
<?php endif; ?>

<form method="post" action="<?= e(url($action)) ?>" novalidate data-once>
    <?= csrf_field() ?>
    <?php if (!$creating): ?><input type="hidden" name="id" value="<?= e($target['id']) ?>"><?php endif; ?>
    <div class="row g-3">
        <div class="col-12 col-xl-5">
            <div class="card">
                <div class="card-header"><h2 class="card-title"><i class="bi bi-person-badge" aria-hidden="true"></i> Account</h2></div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label" for="full_name">Full name</label>
                        <input class="form-control<?= invalid($errors, 'full_name') ?>" id="full_name" name="full_name" type="text" maxlength="100"
                               value="<?= e($values['full_name']) ?>" autocomplete="off" required<?= aria_error($errors, 'full_name') ?>>
                        <?= field_error($errors, 'full_name') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="username">Username</label>
                        <input class="form-control<?= invalid($errors, 'username') ?>" id="username" name="username" type="text" maxlength="50"
                               value="<?= e($values['username']) ?>" autocomplete="off" autocapitalize="none" spellcheck="false" required<?= aria_error($errors, 'username') ?>>
                        <div class="form-text">3 to 50 characters: letters, digits, dots, hyphens, underscores. Used to log in; no two accounts can have the same one.</div>
                        <?= field_error($errors, 'username') ?>
                    </div>
                    <?php if ($creating): ?>
                        <div class="mb-3">
                            <label class="form-label" for="password">Password</label>
                            <input class="form-control<?= invalid($errors, 'password') ?>" id="password" name="password" type="password"
                                   autocomplete="new-password" required<?= aria_error($errors, 'password') ?>>
                            <div class="form-text">At least 8 characters. Tell it to the staff member in person; they can change it after logging in.</div>
                            <?= field_error($errors, 'password') ?>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="password_confirm">Confirm password</label>
                            <input class="form-control<?= invalid($errors, 'password_confirm') ?>" id="password_confirm" name="password_confirm" type="password"
                                   autocomplete="new-password" required<?= aria_error($errors, 'password_confirm') ?>>
                            <?= field_error($errors, 'password_confirm') ?>
                        </div>
                    <?php endif; ?>
                    <fieldset class="mb-1">
                        <legend class="form-label fs-6">Status</legend>
                        <?php foreach (['active' => ['Active', 'Can log in and use what its permissions allow.'], 'inactive' => ['Inactive', 'Cannot log in. Open logins end at their next click. Nothing recorded by the account is removed.']] as $k => [$label, $help]): ?>
                            <div class="form-check">
                                <input class="form-check-input<?= invalid($errors, 'status') ?>" type="radio" name="status" id="status-<?= e($k) ?>" value="<?= e($k) ?>"
                                       aria-describedby="status-<?= e($k) ?>-text"<?= $values['status'] === $k ? ' checked' : '' ?>>
                                <label class="form-check-label" for="status-<?= e($k) ?>"><?= e($label) ?></label>
                                <div class="form-text mt-0" id="status-<?= e($k) ?>-text"><?= e($help) ?></div>
                            </div>
                        <?php endforeach; ?>
                        <?= field_error($errors, 'status') ?>
                    </fieldset>
                </div>
            </div>
            <?php if (!$creating): ?>
                <p class="small text-body-secondary mt-3"><i class="bi bi-key" aria-hidden="true"></i>
                    To give this account a new password, use <a href="<?= e(url('staff/password.php?id=' . $target['id'])) ?>">Change password</a>.</p>
            <?php endif; ?>
        </div>
        <?php if ($creating): ?>
            <div class="col-12 col-xl-7">
                <?php if ($isAdmin): ?>
                    <h2 class="section-title">Permissions</h2>
                    <p class="text-body-secondary small">Nothing is ticked: a new account may do nothing until you tick what it needs.
                        You can change this later on the account's Permissions page.</p>
                    <?= App\Core\View::partial('permission-picker', ['selected' => $selected]) ?>
                <?php else: ?>
                    <div class="alert alert-info" role="note"><i class="bi bi-info-circle" aria-hidden="true"></i>
                        The new account starts with <strong>no permission</strong>. Only the administrator can give permissions.</div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
    <div class="form-actions sticky-actions d-flex flex-wrap gap-2 mt-3">
        <button class="btn btn-primary" type="submit" name="save" value="1"><i class="bi bi-check2" aria-hidden="true"></i> <?= $creating ? 'Add staff account' : 'Save changes' ?></button>
        <a class="btn btn-outline-secondary" href="<?= e(url('staff/index.php')) ?>">Cancel</a>
    </div>
</form>
