<?php
declare(strict_types=1);

namespace App\Core;

use App\Services\BackupService;
use App\Services\RestoreFailed;

/**
 * Web request handling shared by every page (docs/PLAN.md Section 4.3):
 * security headers, the session, the CSRF check of every POST, redirects, and the error pages.
 */
final class Web
{
    public const THEME_COOKIE = 'rencille_theme';

    /**
     * Sent with every page. No inline scripts or styles are allowed (data: only for Bootstrap's CSS icons and the item form's
     * preview of a chosen picture). Images, and only images, may also come from http(s) addresses: an item's image address
     * (ItemImageService) is shown by the browser straight from there. Scripts, styles, fonts and connections stay 'self'.
     */
    public const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: http: https:; font-src 'self'; "
        . "connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'";

    private static ?string $base = null;

    public static function start(): void
    {
        set_exception_handler([self::class, 'fail']);
        self::headers();
        self::testModeLocations();
        Config::get();   // not set up yet: the error page is shown before a session (and its file) is started
        if (!BackupService::enter()) {   // no page works while a restore replaces the tables (M16)
            header('Retry-After: 10');
            self::errorPage(503, 'errors/restoring', ['title' => 'Restore running']);
        }
        Session::start();
        if (self::isPost() && !Csrf::check()) {
            self::csrfRefused();
        }
    }

    /** The URL path of this system, e.g. "/rencille" (without a trailing slash). */
    public static function basePath(): string
    {
        if (self::$base !== null) {
            return self::$base;
        }
        $root = rtrim(str_replace('\\', '/', APP_ROOT), '/');
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
        $name = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        if (PHP_SAPI !== 'cli' && $script !== '' && stripos($script, $root . '/') === 0) {
            $rel = substr($script, strlen($root));   // e.g. /settings/index.php
            if ($rel !== '' && str_ends_with(strtolower($name), strtolower($rel))) {
                return self::$base = substr($name, 0, strlen($name) - strlen($rel));
            }
        }
        return self::$base = '/' . basename($root);
    }

    public static function isPost(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    }

    public static function isHttps(): bool
    {
        return !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
    }

    public static function clientIp(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : 'unknown';
    }

    /** Redirect to a page of this system (POST-redirect-GET uses 303) and stop. */
    public static function redirect(string $path, int $status = 303): never
    {
        header('Location: ' . (str_starts_with($path, '/') ? $path : url($path)), true, $status);
        exit;
    }

    /**
     * A return address sent by a form, accepted only when it is a path inside this system
     * (never another site, never a protocol-relative or backslash URL, never a "." or ".." step).
     * Phase 5 corrections (F-02): browsers read "%2e" as "." in a path, so "/rencille/%2e%2e/x" would leave this
     * system; percent-escapes are therefore refused in the path part (before "?" or "#"), where this system's own
     * addresses never have them. The query part keeps them (search texts). A ".." step directly before "?" or "#"
     * ("/rencille/..?x") is refused as well.
     */
    public static function safeReturn(mixed $value, string $fallback = 'index.php'): string
    {
        $base = self::basePath() . '/';
        if (is_string($value) && str_starts_with($value, $base) && strlen($value) <= 500
            && !preg_match('#//|\\\\|[\x00-\x1F\x7F]|/\.\.?(/|[?\#]|$)#', $value)
            && !str_contains(substr($value, 0, strcspn($value, '?#')), '%')) {
            return $value;
        }
        return url($fallback);
    }

    /** dark or light: the administrator's saved choice when logged in, else the cookie, else dark. */
    public static function theme(?array $user = null): string
    {
        if ($user !== null && in_array($user['theme'] ?? '', ['dark', 'light'], true)) {
            return $user['theme'];
        }
        $c = $_COOKIE[self::THEME_COOKIE] ?? '';
        return in_array($c, ['dark', 'light'], true) ? $c : 'dark';
    }

    public static function setThemeCookie(string $theme): void
    {
        setcookie(self::THEME_COOKIE, $theme, [
            'expires' => time() + 365 * 86400, 'path' => self::basePath() . '/',
            'secure' => self::isHttps(), 'httponly' => true, 'samesite' => 'Strict',
        ]);
    }

    /** Last resort for anything a page did not handle: log it, show a page without details. */
    public static function fail(\Throwable $e): void
    {
        if ($e instanceof NotInstalled) {
            self::errorPage(503, 'errors/not-installed', ['title' => 'Not set up yet']);
        }
        if ($e instanceof RestoreFailed) {   // only when the data could not be put back; the next page tries again
            self::errorPage(503, 'errors/restore-failed', ['title' => 'Restore failed', 'safety' => $e->safety]);
        }
        if ($e instanceof \PDOException && self::isConnectionError($e)) {
            error_log('RENCILLE: database not reachable: ' . $e->getMessage());
            self::errorPage(503, 'errors/database', ['title' => 'Database not running']);
        }
        if ($e instanceof \PDOException && in_array((int) ($e->errorInfo[1] ?? 0), [1054, 1146], true) && self::databaseIsOlder()) {
            // Unknown column or table: newer system files on a database that tools\setup.bat has not updated yet (e.g. update
            // 0002's picture columns, update 0003's expense tables).
            error_log('RENCILLE: the database needs an update (run tools\\setup.bat): ' . $e->getMessage());
            self::errorPage(503, 'errors/update-needed', ['title' => 'Update needed']);
        }
        error_log('RENCILLE: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine()
            . "\n" . $e->getTraceAsString());
        self::errorPage(500, 'errors/server', ['title' => 'Something went wrong']);
    }

    public static function errorPage(int $status, string $view, array $data): never
    {
        if (!headers_sent()) {
            http_response_code($status);
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        View::render($view, $data + ['theme' => self::theme(), 'noThemeToggle' => true], 'auth-layout');
        exit;
    }

    private static function csrfRefused(): never
    {
        // PHP drops a form that is larger than its limit, token included: that is not an expired form.
        $limit = ini_parse_quantity((string) ini_get('post_max_size'));
        if ($limit > 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit) {
            self::errorPage(413, 'errors/too-large', ['title' => 'File too large', 'limit' => BackupService::uploadLimit()]);
        }
        error_log('RENCILLE: refused a POST without a valid CSRF token: ' . ($_SERVER['REQUEST_URI'] ?? ''));
        self::errorPage(403, 'errors/csrf', ['title' => 'Form expired']);
    }

    /** True when the database's version is older than the newest update in database/migrations. */
    private static function databaseIsOlder(): bool
    {
        try {
            $latest = '';
            foreach (glob(APP_ROOT . '/database/migrations/*.sql') ?: [] as $file) {
                $latest = max($latest, substr(basename($file), 0, 4));
            }
            $have = (string) Database::app()->query('SELECT MAX(version) FROM schema_migrations')->fetchColumn();
            return strcmp($have, $latest) < 0;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function isConnectionError(\PDOException $e): bool
    {
        $code = (int) ($e->errorInfo[1] ?? $e->getCode());
        return in_array($code, [1045, 1049, 2002, 2003, 2005, 2006], true)
            || preg_match('/\[(1045|1049|2002|2003|2005|2006)\]/', $e->getMessage()) === 1;
    }

    private static function headers(): void
    {
        header_remove('X-Powered-By');
        header('Content-Security-Policy: ' . self::CSP);
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('Cross-Origin-Opener-Policy: same-origin');
        header('Cache-Control: no-store');   // nothing of this system is kept in the browser's cache (Back after logout)
    }

    /**
     * Test mode only (a rencille_test database, see Config): sessions and PHP errors go to the test run's own
     * temporary folder, named by RENCILLE_TEST_DIR, so a test never writes into storage/.
     */
    private static function testModeLocations(): void
    {
        if (Config::testDatabase() === null) {
            return;
        }
        $dir = (string) getenv('RENCILLE_TEST_DIR');
        if ($dir === '' || !str_starts_with(basename($dir), 'rencille-test-') || !is_dir($dir . '/sessions')) {
            throw new \RuntimeException('Test mode needs RENCILLE_TEST_DIR: a rencille-test-* folder with a sessions folder.');
        }
        ini_set('error_log', $dir . '/php-errors.log');
        Session::$dir = $dir . '/sessions';
    }
}
