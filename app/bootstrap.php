<?php
declare(strict_types=1);

/*
 * RENCILLE Inventory - bootstrap.
 * Every page and tool starts with: require __DIR__ . '/.../app/bootstrap.php';
 *
 * Command-line tools and tests get: Asia/Manila time, errors to the log, the class autoloader, helpers.
 * Web requests also get (App\Core\Web::start): security headers, the protected session and the CSRF
 * check of every POST request, before any page code runs. The login check is per page
 * (App\Core\Auth::requireLogin()).
 */

define('APP_ROOT', dirname(__DIR__));

// The shop's time zone, whatever php.ini says (XAMPP ships Europe/Berlin).
date_default_timezone_set('Asia/Manila');

// Errors go to storage/logs, never to the browser. Command-line tools also print them.
error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('error_log', APP_ROOT . '/storage/logs/php-errors.log');
ini_set('display_errors', PHP_SAPI === 'cli' ? 'stderr' : '0');

// App\Foo\Bar -> app/Foo/Bar.php
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $file = APP_ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once APP_ROOT . '/app/Core/helpers.php';

if (PHP_SAPI !== 'cli') {
    App\Core\Web::start();
}
