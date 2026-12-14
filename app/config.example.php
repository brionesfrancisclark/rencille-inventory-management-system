<?php
declare(strict_types=1);

/*
 * RENCILLE Inventory - configuration TEMPLATE.
 *
 * tools\setup.bat copies this file to app/config.php and fills in two new random passwords.
 * Do not put passwords here: app/config.php is the real, private file (never share or commit it).
 *
 * The account names must stay <database name>_app and <database name>_maint.
 */
return [
    'db' => [
        'host'           => '127.0.0.1',
        'port'           => 3306,
        'name'           => 'rencille',
        // Daily account used by every page: table-level rights only, read-only on item_codes.
        'app_user'       => 'rencille_app',
        'app_password'   => '',
        // Maintenance account: installer, upgrades and restore only; owns the item-code triggers.
        'maint_user'     => 'rencille_maint',
        'maint_password' => '',
    ],
];
