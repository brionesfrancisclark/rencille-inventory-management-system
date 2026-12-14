<?php
declare(strict_types=1);

/*
 * RENCILLE Inventory - forgotten password (docs/PLAN.md D6; test A13). Usually started by
 * tools\reset-password.bat on the shop computer; the web server never runs it (tools/ is blocked).
 *
 * Sets a new random TEMPORARY password for the administrator and prints it. After logging in with it,
 * the administrator must choose a new password before any other page opens. The reset also ends every
 * open login and lifts a login lock (failed attempts before the reset no longer count).
 *
 * Exit codes: 0 reset done; 1 not done (cancelled, not set up, no administrator, database error, a restore is running).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\NotInstalled;
use App\Services\BackupService;
use App\Services\UserService;

$out = static function (string $line = ''): void {
    fwrite(STDOUT, $line . PHP_EOL);
};

$out('RENCILLE Inventory - reset the administrator password');
$out('');
try {
    $db = Database::app();
    if (!BackupService::enter()) {   // a password set now would be replaced by the backup
        $out('A backup is being restored right now. Wait until it has finished, then try again.');
        exit(1);
    }
    $users = new UserService($db);
    $admin = $users->admin();
} catch (NotInstalled $e) {
    $out('This computer is not set up yet. Run tools\setup.bat first.');
    exit(1);
} catch (PDOException $e) {
    $out('Cannot connect to the database. Start MySQL in the XAMPP Control Panel and try again.');
    $out('(' . $e->getMessage() . ')');
    exit(1);
}
if ($admin === null) {
    $out('There is no administrator account yet. Open http://localhost/rencille to create it.');
    exit(1);
}

$out("Administrator: {$admin['full_name']} (username: {$admin['username']})");
$out('This gives the account a new temporary password. The old password stops working,');
$out('and every open login ends.');
$out('');
fwrite(STDOUT, 'Type YES to continue: ');
$answer = fgets(STDIN);
if ($answer === false || trim($answer) !== 'YES') {
    $out('');
    $out('Cancelled. Nothing was changed.');
    exit(1);
}

$temp = $users->resetToTemporary((int) $admin['id']);
$out('');
$out('Done. Log in with:');
$out('');
$out("    Username:            {$admin['username']}");
$out("    Temporary password:  $temp");
$out('');
$out('After logging in you must choose your own password. Close this window afterwards;');
$out('the temporary password is not saved anywhere else.');
exit(0);
