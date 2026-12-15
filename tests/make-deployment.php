<?php
declare(strict_types=1);

/*
 * Builds the deployment ZIP: only what the shop's computer needs, in the folder "rencille", plus START-HERE.txt and a list
 * of all files with their SHA-256. Not in it: tests, plans, test results, screenshots, and nothing made on this computer
 * (app/config.php, backups, item pictures, logs, sessions, passwords). What goes in is a list of what is allowed, not of what is left out.
 * The same files always give the same ZIP, byte for byte.
 *
 *   php tests/make-deployment.php <new file.zip>
 */

if (PHP_SAPI !== 'cli' || $argc !== 2) {
    fwrite(STDERR, "Usage: php tests/make-deployment.php <new file.zip>\n");
    exit(1);
}
$root = dirname(__DIR__);
$zip = $argv[1];
$folders = ['alerts', 'app', 'assets', 'backup', 'catalog', 'categories', 'compatibility', 'database', 'expenses', 'items', 'prices', 'reports', 'settings', 'staff', 'stock', 'tools'];
$single = ['.htaccess', 'index.php', 'login.php', 'logout.php', 'setup.php', 'theme.php', 'docs/.htaccess', 'docs/INSTALLATION.md', 'docs/USER-GUIDE.md', 'storage/.htaccess'];
foreach (['backups', 'item-images', 'logs', 'receipts', 'sessions', 'test-db'] as $s) {
    array_push($single, "storage/$s/.htaccess", "storage/$s/.gitkeep");
}
$types = '/(^|\/)(\.htaccess|\.gitkeep|LICENSE[^\/]*)$|\.(php|css|js|svg|png|ico|woff2?|sql|bat)$|^docs\/[A-Z-]+\.md$/';

$files = $single;
foreach ($folders as $f) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$f", FilesystemIterator::SKIP_DOTS)) as $x) {
        $files[] = str_replace('\\', '/', substr($x->getPathname(), strlen($root) + 1));
    }
}
$files = array_values(array_diff($files, ['app/config.php']));
sort($files, SORT_STRING);
$content = [];
foreach ($files as $f) {
    if (!is_file("$root/$f") || !preg_match($types, $f)) {
        fwrite(STDERR, "Not a file of the system: $f\n");
        exit(1);
    }
    $content["rencille/$f"] = (string) file_get_contents("$root/$f");
}
$content['START-HERE.txt'] = str_replace("\n", "\r\n", <<<'TXT'
RENCILLE Inventory - start here
===============================

1. Copy the folder "rencille" from this ZIP to  C:\xampp\htdocs
   (the result must be  C:\xampp\htdocs\rencille ).
2. In the XAMPP Control Panel, start MySQL and Apache.
3. Double-click  C:\xampp\htdocs\rencille\tools\setup.bat
   The window must end with "Setup finished successfully."
4. Open  http://localhost/rencille  and create the administrator.

The complete instructions:  rencille\docs\INSTALLATION.md
How to use the system:      rencille\docs\USER-GUIDE.md
(Both open with Notepad.)

PACKAGE_MANIFEST.txt lists every file with its SHA-256 checksum.

TXT);
$list = '';
foreach ($content as $name => $data) {
    $list .= hash('sha256', $data) . "  $name\r\n";
}
$content['PACKAGE_MANIFEST.txt'] = 'RENCILLE Inventory - deployment package: ' . count($content) . " files, SHA-256 of each\r\n\r\n" . $list;

$fh = @fopen($zip, 'xb');   // never replaces a file
if ($fh === false) {
    fwrite(STDERR, "Cannot create $zip (it must be a new file).\n");
    exit(1);
}
$central = '';
$at = 0;
$when = (((2026 - 1980) << 9) | (12 << 5) | 14) << 16;   // one fixed date, so that the same files give the same ZIP
foreach ($content as $name => $data) {
    $packed = (string) gzdeflate($data, 9);
    $common = pack('vvvVVVVvv', 20, 0x0800, 8, $when, crc32($data), strlen($packed), strlen($data), strlen($name), 0);
    $head = "PK\x03\x04" . $common . $name;
    fwrite($fh, $head . $packed);
    $central .= "PK\x01\x02" . pack('v', 20) . $common . pack('vvvVV', 0, 0, 0, 0x20, $at) . $name;
    $at += strlen($head) + strlen($packed);
}
fwrite($fh, $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($content), count($content), strlen($central), $at, 0));
fclose($fh);
echo count($content) . ' files, ' . filesize($zip) . ' bytes, SHA-256 ' . hash_file('sha256', $zip) . "\n";
