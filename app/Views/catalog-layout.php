<?php
/**
 * Layout of the retail page for customers (catalog/): the shop's name, a search box (except on the list, which has its own),
 * the theme switch, the content and the shop's address. Black and purple like the rest of RENCILLE. For customers it has
 * no link into the administrator's pages and shows no administrator data. Expects: $content, $title, $shop (name, address,
 * contact), $theme; on the list page $f (its filters).
 * Optional, only in staff mode (RetailStockService::staffUser, update 0004: View Retail Page): $staff (true: the staff bar with Customer view
 * and a link to the dashboard), $flash (messages, e.g. after a stock out), $scripts (extra files in assets/);
 * $staffHidden (true: Customer view is on while a login is open, so only a small "Staff mode" button is shown).
 */
$theme = $theme ?? 'dark';
$staff = ($staff ?? false) === true;
$staffHidden = !$staff && ($staffHidden ?? false) === true;
$here = (string) ($_SERVER['REQUEST_URI'] ?? '');
?>
<!doctype html>
<html lang="en" data-bs-theme="<?= e($theme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?> · <?= e($shop['name']) ?></title>
    <link rel="icon" href="<?= e(asset_url('img/favicon.svg')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e(asset_url('vendor/bootstrap-5.3.9/css/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('vendor/bootstrap-icons-1.13.2/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('css/app.css')) ?>">
</head>
<body class="catalog">
<a class="visually-hidden-focusable skip-link" href="#main">Skip to the content</a>
<header class="catalog-top" data-bs-theme="dark">
    <div class="catalog-bar">
        <a class="brand-link" href="<?= e(url('catalog/index.php')) ?>">
            <img src="<?= e(asset_url('img/logo.svg')) ?>" alt="" width="38" height="38">
            <span><span class="brand-name">RENCILLE</span><span class="brand-sub">Computer &amp; Cellphone Repair</span></span>
        </a>
        <?php if (!isset($f)): ?>
            <form class="catalog-search" role="search" method="get" action="<?= e(url('catalog/index.php')) ?>" aria-label="Search products and parts">
                <i class="bi bi-search" aria-hidden="true"></i>
                <label class="visually-hidden" for="catalog-top-q">Search products and parts</label>
                <input class="form-control" id="catalog-top-q" name="q" type="search" maxlength="100" placeholder="Search parts, phone models…">
            </form>
        <?php endif; ?>
        <form method="post" action="<?= e(url('theme.php')) ?>" class="catalog-theme" data-theme-form>
            <?= csrf_field() ?>
            <input type="hidden" name="return" value="<?= e($_SERVER['REQUEST_URI'] ?? '') ?>">
            <input type="hidden" name="theme" value="<?= $theme === 'dark' ? 'light' : 'dark' ?>">
            <button type="submit" class="btn btn-icon theme-switch" title="<?= $theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode' ?>">
                <i class="bi <?= $theme === 'dark' ? 'bi-sun' : 'bi-moon-stars' ?>" aria-hidden="true"></i>
                <span class="visually-hidden"><?= $theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode' ?></span>
            </button>
        </form>
    </div>
</header>
<?php if ($staff): ?>
    <div class="catalog-staff" role="region" aria-label="Staff mode" data-bs-theme="dark">
        <div class="catalog-staff-bar">
            <p class="mb-0"><i class="bi bi-person-badge" aria-hidden="true"></i> <strong>Staff mode.</strong>
                Stock on hand and the <strong>Stock Out</strong> buttons are shown only to you, logged in<?= App\Core\Auth::isAdmin() ? ' as the owner' : ' as staff' ?>. Customers never see them.</p>
            <div class="catalog-staff-actions">
                <form method="post" action="<?= e(url('catalog/staff-mode.php')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="mode" value="customer">
                    <input type="hidden" name="return" value="<?= e($here) ?>">
                    <button class="btn btn-sm btn-outline-light" type="submit"><i class="bi bi-eye-slash" aria-hidden="true"></i> Customer view</button>
                </form>
                <a class="btn btn-sm btn-primary" href="<?= e(url('index.php')) ?>"><i class="bi bi-speedometer2" aria-hidden="true"></i> <?= can('dashboard.view') ? 'Dashboard' : 'Home' ?></a>
            </div>
        </div>
    </div>
<?php endif; ?>
<main id="main" class="catalog-main" tabindex="-1">
    <?php if (!empty($flash)): ?><?= App\Core\View::partial('flash', ['flash' => $flash]) ?><?php endif; ?>
    <?= $content ?>
</main>
<footer class="catalog-footer">
    <strong><?= e($shop['name']) ?></strong><?php if ($shop['address'] !== ''): ?> · <?= e($shop['address']) ?><?php endif; ?><?php if ($shop['contact'] !== ''): ?> · <?= e($shop['contact']) ?><?php endif; ?>
    <span class="d-block">Availability and prices can change at any time. Please ask our staff.</span>
    <?php if ($staffHidden): ?>
        <form method="post" action="<?= e(url('catalog/staff-mode.php')) ?>" class="catalog-staff-return">
            <?= csrf_field() ?>
            <input type="hidden" name="mode" value="staff">
            <input type="hidden" name="return" value="<?= e($here) ?>">
            <button class="btn btn-sm btn-link" type="submit">Staff mode</button>
        </form>
    <?php endif; ?>
</footer>
<script src="<?= e(asset_url('vendor/bootstrap-5.3.9/js/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(asset_url('js/app.js')) ?>"></script>
<?php foreach ($scripts ?? [] as $s): ?>
    <script src="<?= e(asset_url($s)) ?>"></script>
<?php endforeach; ?>
</body>
</html>
