<?php
/**
 * Layout of the pages shown without a login (login, first-run setup, error pages): a centered card.
 * The theme follows the cookie (Web::theme). Expects: $content, $title; optional $theme, $flash.
 */
$theme = $theme ?? 'dark';
?>
<!doctype html>
<html lang="en" data-bs-theme="<?= e($theme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?> · RENCILLE Inventory</title>
    <link rel="icon" href="<?= e(asset_url('img/favicon.svg')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e(asset_url('vendor/bootstrap-5.3.9/css/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('vendor/bootstrap-icons-1.13.2/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('css/app.css')) ?>">
</head>
<body class="auth">
<main class="auth-wrap">
    <div class="auth-brand">
        <img src="<?= e(asset_url('img/logo.svg')) ?>" alt="" width="44" height="44">
        <div>
            <div class="brand-name">RENCILLE</div>
            <div class="brand-sub">Computer &amp; Cellphone Repair · Inventory</div>
        </div>
    </div>
    <div class="card auth-card shadow-lg">
        <div class="card-body p-4">
            <?= App\Core\View::partial('flash', ['flash' => $flash ?? []]) ?>
            <?= $content ?>
        </div>
    </div>
    <?php if (empty($noThemeToggle)): ?>
        <form method="post" action="<?= e(url('theme.php')) ?>" class="auth-theme" data-theme-form>
            <?= csrf_field() ?>
            <input type="hidden" name="return" value="<?= e($_SERVER['REQUEST_URI'] ?? '') ?>">
            <input type="hidden" name="theme" value="<?= $theme === 'dark' ? 'light' : 'dark' ?>">
            <button type="submit" class="btn btn-link btn-sm theme-switch">
                <i class="bi <?= $theme === 'dark' ? 'bi-sun' : 'bi-moon-stars' ?>" aria-hidden="true"></i>
                <?= $theme === 'dark' ? 'Light mode' : 'Dark mode' ?>
            </button>
        </form>
    <?php endif; ?>
</main>
<script src="<?= e(asset_url('vendor/bootstrap-5.3.9/js/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(asset_url('js/app.js')) ?>"></script>
</body>
</html>
