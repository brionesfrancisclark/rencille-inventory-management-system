<?php
declare(strict_types=1);

/*
 * RENCILLE Inventory - make a backup without logging in (docs/PLAN.md M16). Usually started by tools\backup.bat on the shop
 * computer; the web server never runs it (tools/ is blocked).
 *
 * Exit codes: 0 backup made; 1 not made (not set up, database not running, a restore is running, disk full).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\NotInstalled;
use App\Services\BackupService;

$out = static function (string $line = ''): void {
    fwrite(STDOUT, $line . PHP_EOL);
};

$out('RENCILLE Inventory - backup');
$out('');
try {
    Config::get();   // not set up yet: nothing to back up
    if (!BackupService::enter()) {
        $out('A backup is being restored right now. Wait until it has finished, then try again.');
        exit(1);
    }
    $backups = BackupService::open();
    $file = $backups->path($backups->create());
} catch (NotInstalled $e) {
    $out('This computer is not set up yet. Run tools\setup.bat first.');
    exit(1);
} catch (Throwable $e) {
    $out('The backup could not be made. Is MySQL running in the XAMPP Control Panel, and is the disk not full?');
    $out('(' . $e->getMessage() . ')');
    exit(1);
}
$out('Backup made:');
$out('    ' . str_replace('/', '\\', $file));
$out('    ' . file_size((int) filesize($file)));
$out('');
$out('Copy this file to a flash drive or another computer: if this computer breaks, a backup on it is lost too.');
exit(0);
