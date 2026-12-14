<?php
declare(strict_types=1);

/*
 * RENCILLE Inventory - install or upgrade the database (docs/DATABASE.md Section 8).
 * Usually started by tools\setup.bat. Safe to run again: a second run changes nothing.
 *
 * Exit codes: 0 ready; 1 refused or failed; 2 installed but verification found a problem.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

$installer = new App\Core\Installer(
    APP_ROOT,
    static function (string $line): void {
        fwrite(STDOUT, $line . PHP_EOL);
    },
    static function (): string {
        fwrite(STDOUT, 'MariaDB root password (it is not saved; typing is visible): ');
        $line = fgets(STDIN);
        return $line === false ? '' : rtrim($line, "\r\n");
    }
);
exit($installer->run());
