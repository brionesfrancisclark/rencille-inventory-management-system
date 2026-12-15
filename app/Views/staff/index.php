<?php
/**
 * Staff Accounts (update 0004). Expects: $list (UserService::staff), $manageable (id => may the viewer change it),
 * $isAdmin, $meId.
 */
?>
<?php if ($isAdmin): ?>
    <div class="alert alert-info d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-shield-check fs-5" aria-hidden="true"></i>
        <div>You are the <strong>administrator</strong>: you can always do everything, and only you can give or take away
            permissions. A new staff account starts with <strong>no permission at all</strong>. Staff can never change the
            administrator account or give anyone permissions.</div>
    </div>
<?php else: ?>
    <div class="alert alert-info d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-info-circle fs-5" aria-hidden="true"></i>
        <div>You can add staff accounts and change the details, password and status of other staff accounts that have no
            permission you do not have. Only the administrator gives permissions; new accounts start with none.</div>
    </div>
<?php endif; ?>

<div class="card">
    <div class="card-header">
        <h2 class="card-title" id="staff-title"><i class="bi bi-people" aria-hidden="true"></i> <?= e(number_format(count($list))) ?> staff account<?= count($list) === 1 ? '' : 's' ?></h2>
    </div>
    <?php if ($list === []): ?>
        <div class="card-body empty-state">
            <i class="bi bi-person-plus" aria-hidden="true"></i>
            <p>No staff accounts yet — <a href="<?= e(url('staff/create.php')) ?>">add the first one</a>.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" aria-labelledby="staff-title">
                <thead><tr>
                    <th scope="col">Staff member</th>
                    <th scope="col">Status</th>
                    <th scope="col" class="text-end">Permissions</th>
                    <th scope="col" class="d-none d-md-table-cell">Last login</th>
                    <th scope="col" class="text-end"><span class="visually-hidden">Actions</span></th>
                </tr></thead>
                <tbody>
                <?php foreach ($list as $s): ?>
                    <?php $id = (int) $s['id']; $active = (int) $s['is_active'] === 1; $may = $manageable[$id] ?? false; ?>
                    <tr>
                        <td>
                            <span class="d-block fw-semibold"><?= e($s['full_name']) ?><?= $id === $meId ? ' <span class="badge text-bg-secondary">You</span>' : '' ?></span>
                            <span class="cell-note">Username: <?= e($s['username']) ?></span>
                        </td>
                        <td><?= $active ? '<span class="badge badge-ok">Active</span>' : '<span class="badge badge-archived">Inactive</span>' ?></td>
                        <td class="text-end"><?= e(number_format((int) $s['permission_count'])) ?></td>
                        <td class="d-none d-md-table-cell"><?= $s['last_login_at'] === null ? '<span class="text-body-secondary">Never</span>' : e(when($s['last_login_at'])) ?></td>
                        <td class="text-end text-nowrap">
                            <?php if ($isAdmin): ?>
                                <a class="btn btn-sm btn-outline-primary" href="<?= e(url('staff/permissions.php?id=' . $id)) ?>"><i class="bi bi-ui-checks" aria-hidden="true"></i> Permissions</a>
                            <?php endif; ?>
                            <?php if ($may): ?>
                                <a class="btn btn-sm btn-icon" href="<?= e(url('staff/edit.php?id=' . $id)) ?>" title="Edit <?= e($s['full_name']) ?>" aria-label="Edit <?= e($s['full_name']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                                <a class="btn btn-sm btn-icon" href="<?= e(url('staff/password.php?id=' . $id)) ?>" title="Change the password of <?= e($s['full_name']) ?>" aria-label="Change the password of <?= e($s['full_name']) ?>"><i class="bi bi-key" aria-hidden="true"></i></a>
                                <a class="btn btn-sm btn-icon" href="<?= e(url('staff/activity.php?id=' . $id)) ?>" title="Activity of <?= e($s['full_name']) ?>" aria-label="Activity of <?= e($s['full_name']) ?>"><i class="bi bi-clock-history" aria-hidden="true"></i></a>
                            <?php else: ?>
                                <span class="cell-note d-inline">Not yours to change</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
