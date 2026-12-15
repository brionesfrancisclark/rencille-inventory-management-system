<?php
/**
 * The Settings tabs (docs/PLAN.md Section 10). Expects: $tab. The system settings and the data check only with View
 * Settings (update 0004); everybody has My account and Password.
 */
$tabs = [
    'business' => ['Business', 'bi-shop', 'settings/index.php?tab=business'],
    'inventory' => ['Inventory defaults', 'bi-box-seam', 'settings/index.php?tab=inventory'],
    'security' => ['Security', 'bi-shield-lock', 'settings/index.php?tab=security'],
    'backup' => ['Backup reminder', 'bi-database-down', 'settings/index.php?tab=backup'],
    'catalog' => ['Retail page', 'bi-shop-window', 'settings/index.php?tab=catalog'],
    'expenses' => ['Expense budget', 'bi-wallet2', 'settings/index.php?tab=expenses'],
    'check' => ['Check data', 'bi-clipboard-check', 'settings/check.php'],
    'account' => ['My account', 'bi-person', 'settings/account.php'],
    'password' => ['Password', 'bi-key', 'settings/password.php'],
];
?>
<nav class="settings-tabs mb-4" aria-label="Settings sections">
    <ul class="nav nav-pills flex-nowrap">
        <?php foreach ($tabs as $key => [$label, $icon, $href]): ?>
            <?php if (!in_array($key, ['account', 'password'], true) && !can('settings.view')) { continue; } ?>
            <li class="nav-item">
                <a class="nav-link<?= $tab === $key ? ' active' : '' ?>" href="<?= e(url($href)) ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>>
                    <i class="bi <?= e($icon) ?>" aria-hidden="true"></i> <?= e($label) ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</nav>
