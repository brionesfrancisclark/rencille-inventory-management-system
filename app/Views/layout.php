<?php
/**
 * The main layout (docs/PLAN.md Section 10): fixed sidebar (an off-canvas menu below 992 px), top bar,
 * page title and the page's content. Expects: $content, $title, $user, $active, $alertCount, $flash, $theme;
 * optional: $crumbs (list of [label, href]), $subtitle, $actions (trusted HTML), $scripts (extra files in assets/).
 * @var string $content
 */
$theme = $theme ?? 'dark';
$actions = $actions ?? '';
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
<body class="app">
<a class="visually-hidden-focusable skip-link" href="#main">Skip to the content</a>
<div class="app-shell">
    <?= App\Core\View::partial('sidebar', ['active' => $active ?? '', 'alertCount' => $alertCount ?? 0]) ?>
    <div class="app-main">
        <?= App\Core\View::partial('topbar', ['user' => $user, 'theme' => $theme]) ?>
        <main id="main" class="app-content" tabindex="-1">
            <div class="page-head">
                <div>
                    <?php if (!empty($crumbs)): ?>
                        <nav aria-label="breadcrumb">
                            <ol class="breadcrumb mb-1">
                                <?php foreach ($crumbs as [$label, $href]): ?>
                                    <li class="breadcrumb-item"><a href="<?= e(url($href)) ?>"><?= e($label) ?></a></li>
                                <?php endforeach; ?>
                                <li class="breadcrumb-item active" aria-current="page"><?= e($title) ?></li>
                            </ol>
                        </nav>
                    <?php endif; ?>
                    <h1 class="page-title"><?= e($title) ?></h1>
                    <?php if (!empty($subtitle)): ?><p class="page-subtitle"><?= e($subtitle) ?></p><?php endif; ?>
                </div>
                <?php if ($actions !== ''): ?><div class="page-actions"><?= $actions ?></div><?php endif; ?>
            </div>
            <?= App\Core\View::partial('flash', ['flash' => $flash ?? []]) ?>
            <?= $content ?>
        </main>
        <footer class="app-footer">
            RENCILLE Inventory · <?= e(date('Y')) ?> · works offline on this computer
        </footer>
    </div>
</div>
<script src="<?= e(asset_url('vendor/bootstrap-5.3.9/js/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(asset_url('js/app.js')) ?>"></script>
<?php foreach ($scripts ?? [] as $script): ?>
<script src="<?= e(asset_url($script)) ?>"></script>
<?php endforeach; ?>
</body>
</html>
