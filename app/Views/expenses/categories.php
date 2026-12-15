<?php
/**
 * Expense categories (update 0003). Works without JavaScript (renaming and deleting open with <details>).
 * Expects: $categories (ExpenseService::categories), $values (the add form: name, kind), $errors.
 */
use App\Services\ExpenseService;

$groups = [
    'operating' => ['Business operating expenses', 'bi-shop', 'Costs of running the shop. They are counted in the business expenses (and in the monthly budget, if one is set).'],
    'withdrawal' => ['Owner’s personal withdrawals', 'bi-person', 'Money the owner takes out for personal use. Counted in the cash outflow, never as a business expense.'],
];
$byKind = ['operating' => [], 'withdrawal' => []];
foreach ($categories as $c) {
    $byKind[$c['kind']][] = $c;
}
?>
<p class="text-body-secondary">Every category has a <strong>kind</strong>, chosen when it is added and never changed afterwards, so
    earlier totals keep their meaning: a <strong>business operating expense</strong> or an <strong>owner’s personal withdrawal</strong>.
    A category can be renamed or switched off (hidden from Add Expense); it can be deleted only while no expense uses it.</p>

<div class="row g-3">
    <div class="col-12 col-xl-8">
        <?php foreach ($groups as $kind => [$label, $icon, $help]): ?>
            <section class="card mb-3" aria-labelledby="kind-<?= e($kind) ?>">
                <div class="card-header">
                    <h2 class="card-title" id="kind-<?= e($kind) ?>"><i class="bi <?= e($icon) ?>" aria-hidden="true"></i> <?= e($label) ?> <span class="count-pill"><?= e(count($byKind[$kind])) ?></span></h2>
                </div>
                <div class="card-body">
                    <p class="small text-body-secondary"><?= e($help) ?></p>
                    <?php if ($byKind[$kind] === []): ?>
                        <p class="text-body-secondary mb-0">No categories of this kind.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead><tr>
                                    <th scope="col">Category</th>
                                    <th scope="col" class="text-end">Expenses</th>
                                    <th scope="col">In use</th>
                                    <th scope="col" class="text-end"><span class="visually-hidden">Actions</span></th>
                                </tr></thead>
                                <tbody>
                                <?php foreach ($byKind[$kind] as $c): ?>
                                    <?php $active = (int) $c['is_active'] === 1; $n = (int) $c['entries']; ?>
                                    <tr>
                                        <td>
                                            <?php if ($n > 0): ?>
                                                <a href="<?= e(url('expenses/history.php?status=all&category=' . $c['id'])) ?>"><?= e($c['name']) ?></a>
                                            <?php else: ?>
                                                <?= e($c['name']) ?>
                                            <?php endif; ?>
                                            <?php if (!$active): ?><span class="badge badge-archived ms-1">Not in use</span><?php endif; ?>
                                        </td>
                                        <td class="text-end"><?= e(number_format($n)) ?></td>
                                        <td>
                                            <form method="post" action="<?= e(url('expenses/categories.php')) ?>" data-once>
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="do" value="active">
                                                <input type="hidden" name="id" value="<?= e($c['id']) ?>">
                                                <input type="hidden" name="active" value="<?= $active ? '0' : '1' ?>">
                                                <button class="btn btn-sm <?= $active ? 'btn-outline-secondary' : 'btn-outline-primary' ?>" type="submit"
                                                        aria-label="<?= e(($active ? 'Switch off ' : 'Use again ') . $c['name']) ?>">
                                                    <i class="bi <?= $active ? 'bi-toggle-on' : 'bi-toggle-off' ?>" aria-hidden="true"></i> <?= $active ? 'In use' : 'Not in use' ?>
                                                </button>
                                            </form>
                                        </td>
                                        <td class="text-end">
                                            <div class="category-tools">
                                                <details class="inline-edit">
                                                    <summary class="btn btn-sm btn-icon" title="Rename <?= e($c['name']) ?>" aria-label="Rename <?= e($c['name']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></summary>
                                                    <form method="post" action="<?= e(url('expenses/categories.php')) ?>" class="inline-edit-form" data-once>
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="do" value="rename">
                                                        <input type="hidden" name="id" value="<?= e($c['id']) ?>">
                                                        <label class="visually-hidden" for="rename-<?= e($c['id']) ?>">New name of <?= e($c['name']) ?></label>
                                                        <input class="form-control form-control-sm" id="rename-<?= e($c['id']) ?>" name="name" type="text" required maxlength="<?= e(ExpenseService::NAME_MAX) ?>" value="<?= e($c['name']) ?>">
                                                        <button class="btn btn-sm btn-primary" type="submit">Rename</button>
                                                    </form>
                                                </details>
                                                <?php if ($n === 0): ?>
                                                    <details class="inline-edit">
                                                        <summary class="btn btn-sm btn-icon" title="Delete <?= e($c['name']) ?>" aria-label="Delete <?= e($c['name']) ?>"><i class="bi bi-trash" aria-hidden="true"></i></summary>
                                                        <form method="post" action="<?= e(url('expenses/categories.php')) ?>" class="inline-edit-form" data-once>
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="do" value="delete">
                                                            <input type="hidden" name="id" value="<?= e($c['id']) ?>">
                                                            <span class="small">Delete “<?= e($c['name']) ?>”? It has no expenses.</span>
                                                            <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                                        </form>
                                                    </details>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </div>

    <div class="col-12 col-xl-4">
        <section class="card mb-3" aria-labelledby="add-title">
            <div class="card-header"><h2 class="card-title" id="add-title"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add a category</h2></div>
            <div class="card-body">
                <form method="post" action="<?= e(url('expenses/categories.php')) ?>" novalidate data-once>
                    <?= csrf_field() ?>
                    <input type="hidden" name="do" value="add">
                    <div class="mb-3">
                        <label class="form-label" for="name">Category name</label>
                        <input class="form-control<?= invalid($errors, 'name') ?>" id="name" name="name" type="text" required maxlength="<?= e(ExpenseService::NAME_MAX) ?>"
                               value="<?= e($values['name']) ?>" placeholder="e.g. Permits and licenses" autocomplete="off"<?= aria_error($errors, 'name') ?>>
                        <?= field_error($errors, 'name') ?>
                    </div>
                    <fieldset class="mb-3"<?= isset($errors['kind']) ? ' aria-describedby="kind-error"' : '' ?>>
                        <legend class="form-label">Kind <span class="optional">(cannot be changed later)</span></legend>
                        <?php foreach (ExpenseService::KINDS as $k => $label): ?>
                            <div class="form-check">
                                <input class="form-check-input<?= invalid($errors, 'kind') ?>" type="radio" name="kind" id="kind_<?= e($k) ?>" value="<?= e($k) ?>"<?= $values['kind'] === $k ? ' checked' : '' ?>>
                                <label class="form-check-label" for="kind_<?= e($k) ?>"><?= e($label) ?></label>
                            </div>
                        <?php endforeach; ?>
                        <?php if (isset($errors['kind'])): ?><div class="invalid-feedback d-block" id="kind-error"><?= e($errors['kind']) ?></div><?php endif; ?>
                    </fieldset>
                    <button class="btn btn-primary" type="submit"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add category</button>
                </form>
            </div>
        </section>
    </div>
</div>
