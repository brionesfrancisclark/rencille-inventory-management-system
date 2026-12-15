<?php
/**
 * Backup & Restore (docs/PLAN.md M16, Section 10): last backup, "Create backup now", the list of backup files, restore from
 * a file, the history. Expects: $last ('' or a date and time), $days (reminder), $made (the backup just made, or null),
 * $list (BackupService::all), $history (BackupService::history), $limit (largest upload, bytes). Update 0004: download,
 * upload and delete are for the administrator only; staff see Create and Restore with those permissions, and restore only
 * backups made on this computer.
 */
use App\Core\Auth;
use App\Services\BackupService;

$admin = Auth::isAdmin();
$canCreate = can('backup.create');
$canRestore = can('backup.restore');

$age = $last === '' || strtotime($last) === false ? null : (int) floor((time() - strtotime($last)) / 86400);
$late = $age === null || $age >= $days;
?>
<?php if ($made !== null): ?>
    <div class="alert alert-success d-flex gap-2 align-items-start" role="status">
        <i class="bi bi-check-circle fs-5" aria-hidden="true"></i>
        <div><strong>Backup made.</strong> Now copy it off this computer, for example to a flash drive or your phone:
            if this computer breaks, a backup on it is lost too.
            <?php if ($admin): ?><a class="btn btn-sm btn-success mt-2 d-table" href="<?= e(url('backup/download.php?file=' . $made['name'])) ?>"><i class="bi bi-download" aria-hidden="true"></i> Download it</a><?php else: ?>Ask the administrator to download it.<?php endif; ?></div>
    </div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <section class="card h-100" aria-labelledby="h-create">
            <div class="card-body d-flex flex-column align-items-start gap-2">
                <h2 class="card-title" id="h-create"><i class="bi bi-database-down" aria-hidden="true"></i> Make a backup</h2>
                <p class="mb-0">Last backup:
                    <strong class="backup-last"><?= $last === '' ? 'never' : e(when($last)) ?></strong>
                    <?php if ($late): ?><span class="badge badge-low">Time for a new one</span><?php endif; ?></p>
                <p class="text-body-secondary mb-0">One file with everything: items, stock, prices, movements, history and settings.
                    Make one at least every <?= e($days) ?> day<?= $days === 1 ? '' : 's' ?><?php if ($admin): ?> (<a href="<?= e(url('settings/index.php?tab=backup')) ?>">change</a>)<?php endif; ?>.</p>
                <?php if ($canCreate): ?>
                <form method="post" action="<?= e(url('backup/create.php')) ?>" data-once class="mt-auto pt-2">
                    <?= csrf_field() ?>
                    <button class="btn btn-primary" type="submit"><i class="bi bi-database-down" aria-hidden="true"></i> Create backup now</button>
                </form>
                <?php endif; ?>
            </div>
        </section>
    </div>
    <?php if ($admin): ?>
    <div class="col-lg-6">
        <section class="card h-100" id="restore-file" aria-labelledby="h-upload">
            <div class="card-body">
                <h2 class="card-title mb-2" id="h-upload"><i class="bi bi-upload" aria-hidden="true"></i> Restore from a file</h2>
                <p class="text-body-secondary">For a backup on a flash drive or another computer. The file is checked first; nothing is replaced until you confirm on the next page.</p>
                <form method="post" action="<?= e(url('backup/restore.php')) ?>" enctype="multipart/form-data" data-once>
                    <?= csrf_field() ?>
                    <label class="form-label" for="backup">Backup file (.sql, up to <?= e(file_size($limit)) ?>)</label>
                    <div class="d-flex flex-wrap gap-2">
                        <input class="form-control backup-file" type="file" id="backup" name="backup" accept=".sql" required>
                        <button class="btn btn-outline-primary" type="submit">Check this file</button>
                    </div>
                </form>
            </div>
        </section>
    </div>
    <?php endif; ?>
</div>

<section class="card mb-3" aria-labelledby="h-list">
    <div class="card-header"><h2 class="card-title" id="h-list"><i class="bi bi-files" aria-hidden="true"></i> Backups on this computer
        <span class="badge text-bg-secondary"><?= e(number_format(count($list))) ?></span></h2></div>
    <?php if ($list === []): ?>
        <div class="card-body empty-state">
            <i class="bi bi-database" aria-hidden="true"></i>
            <p>No backup yet.<?= $canCreate ? ' Press <strong>Create backup now</strong>.' : '' ?></p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 backup-table">
                <thead><tr>
                    <th scope="col">Date</th>
                    <th scope="col" class="d-none d-md-table-cell">Kind</th>
                    <th scope="col" class="text-end d-none d-sm-table-cell">Size</th>
                    <th scope="col" class="text-end">Actions</th>
                </tr></thead>
                <tbody>
                <?php foreach ($list as $b): $at = when($b['at']); ?>
                    <tr>
                        <td><strong><?= e($at) ?></strong>
                            <span class="cell-note d-md-none"><?= e($b['label']) ?><span class="d-sm-none"> · <?= e(file_size($b['size'])) ?></span></span>
                            <span class="cell-note backup-name"><?= e($b['name']) ?></span></td>
                        <td class="d-none d-md-table-cell"><?= e($b['label']) ?></td>
                        <td class="text-end text-nowrap d-none d-sm-table-cell"><?= e(file_size($b['size'])) ?></td>
                        <td class="text-end text-nowrap">
                            <?php if ($admin): ?><a class="btn btn-sm btn-outline-primary" href="<?= e(url('backup/download.php?file=' . $b['name'])) ?>" aria-label="Download the backup of <?= e($at) ?>" title="Download"><i class="bi bi-download" aria-hidden="true"></i><span class="d-none d-xl-inline"> Download</span></a><?php endif; ?>
                            <?php if ($admin || ($canRestore && $b['kind'] !== 'rencille-uploaded')): ?><a class="btn btn-sm btn-outline-secondary" href="<?= e(url('backup/restore.php?file=' . $b['name'])) ?>" aria-label="Restore the backup of <?= e($at) ?>" title="Restore"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i><span class="d-none d-xl-inline"> Restore</span></a><?php endif; ?>
                            <?php if ($admin): ?><a class="btn btn-sm btn-outline-danger" href="<?= e(url('backup/delete.php?file=' . $b['name'])) ?>" aria-label="Delete the backup of <?= e($at) ?>" title="Delete"><i class="bi bi-trash" aria-hidden="true"></i><span class="d-none d-xl-inline"> Delete</span></a><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="card" aria-labelledby="h-history">
    <div class="card-header"><h2 class="card-title" id="h-history"><i class="bi bi-clock-history" aria-hidden="true"></i> Backup history</h2></div>
    <?php if ($history === []): ?>
        <div class="card-body"><p class="mb-0 text-body-secondary">Nothing yet.</p></div>
    <?php else: ?>
        <ul class="list-group list-group-flush backup-history">
            <?php foreach ($history as $h): [$label, $icon] = BackupService::EVENTS[$h['event']]; ?>
                <li class="list-group-item d-flex gap-2">
                    <i class="bi <?= e($icon) ?>" aria-hidden="true"></i>
                    <div><strong><?= e($label) ?></strong> <span class="text-body-secondary"><?= e(when($h['at'])) ?></span>
                        <span class="cell-note backup-name"><?= e($h['file']) ?></span>
                        <?php if ($h['note'] !== ''): ?><span class="cell-note"><?= e($h['note']) ?></span><?php endif; ?></div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
