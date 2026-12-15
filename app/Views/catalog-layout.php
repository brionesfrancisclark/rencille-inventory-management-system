<?php
/**
 * Layout of the retail page for customers (catalog/): the shop's name, a search box (except on the list, which has its own),
 * the theme switch, the content and the shop's address. Black and purple like the rest of RENCILLE. It has no link into
 * the administrator's pages and shows no administrator data. Expects: $content, $title, $shop (name, address, contact),
 * $theme; on the list page $f (its filters).
 */
$theme = $theme ?? 'dark';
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
<main id="main" class="catalog-main" tabindex="-1">
    <?= $content ?>
</main>
<footer class="catalog-footer">
    <strong><?= e($shop['name']) ?></strong><?php if ($shop['address'] !== ''): ?> · <?= e($shop['address']) ?><?php endif; ?><?php if ($shop['contact'] !== ''): ?> · <?= e($shop['contact']) ?><?php endif; ?>
    <span class="d-block">Availability and prices can change at any time. Please ask our staff.</span>
</footer>
<script src="<?= e(asset_url('vendor/bootstrap-5.3.9/js/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(asset_url('js/app.js')) ?>"></script>
</body>
</html>
