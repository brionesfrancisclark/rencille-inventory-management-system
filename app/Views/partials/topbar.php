<?php
/**
 * Top bar: menu button (narrow screens), item search (opens All Items with the words, M13), theme switch and the account menu. Expects: $user, $theme.
 * Update 0004: the search shows only with View Items, Settings only with View Settings; the menu says whether this is the
 * administrator or a staff account.
 */
?>
<header class="app-topbar">
    <button class="btn btn-icon d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#sidebar" aria-controls="sidebar" aria-label="Open the menu">
        <i class="bi bi-list" aria-hidden="true"></i>
    </button>
    <?php if (can('items.view')): ?>
    <form class="topbar-search" role="search" method="get" action="<?= e(url('items/index.php')) ?>" aria-label="Search items">
        <i class="bi bi-search" aria-hidden="true"></i>
        <label class="visually-hidden" for="topbar-q">Search items</label>
        <input class="form-control" id="topbar-q" name="q" type="search" maxlength="100" placeholder="Search items by code, name, brand, model…">
    </form>
    <?php else: ?>
    <div class="topbar-search" aria-hidden="true"></div>
    <?php endif; ?>
    <div class="topbar-right">
        <form method="post" action="<?= e(url('theme.php')) ?>" data-theme-form>
            <?= csrf_field() ?>
            <input type="hidden" name="return" value="<?= e($_SERVER['REQUEST_URI'] ?? '') ?>">
            <input type="hidden" name="theme" value="<?= $theme === 'dark' ? 'light' : 'dark' ?>">
            <button type="submit" class="btn btn-icon theme-switch" title="<?= $theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode' ?>">
                <i class="bi <?= $theme === 'dark' ? 'bi-sun' : 'bi-moon-stars' ?>" aria-hidden="true"></i>
                <span class="visually-hidden"><?= $theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode' ?></span>
            </button>
        </form>
        <div class="dropdown">
            <button class="btn btn-user dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                <span class="avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($user['full_name'], 0, 1))) ?></span>
                <span class="user-name d-none d-sm-inline"><?= e($user['full_name']) ?></span>
            </button>
            <ul class="dropdown-menu dropdown-menu-end">
                <li><h6 class="dropdown-header">Signed in as <?= e($user['username']) ?> · <?= ($user['role'] ?? '') === 'admin' ? 'Administrator' : 'Staff' ?></h6></li>
                <li><a class="dropdown-item" href="<?= e(url('settings/account.php')) ?>"><i class="bi bi-person" aria-hidden="true"></i> My account</a></li>
                <li><a class="dropdown-item" href="<?= e(url('settings/password.php')) ?>"><i class="bi bi-key" aria-hidden="true"></i> Change password</a></li>
                <?php if (can('settings.view')): ?>
                <li><a class="dropdown-item" href="<?= e(url('settings/index.php')) ?>"><i class="bi bi-gear" aria-hidden="true"></i> Settings</a></li>
                <?php endif; ?>
                <li><hr class="dropdown-divider"></li>
                <li>
                    <form method="post" action="<?= e(url('logout.php')) ?>">
                        <?= csrf_field() ?>
                        <button type="submit" class="dropdown-item"><i class="bi bi-box-arrow-right" aria-hidden="true"></i> Log out</button>
                    </form>
                </li>
            </ul>
        </div>
    </div>
</header>
