<?php
declare(strict_types=1);

namespace App\Core;

/**
 * The PHP session, protected as docs/PLAN.md Section 4.3 requires: strict mode (only IDs this server
 * made are accepted), cookie only (never in a URL), HttpOnly, SameSite=Strict, limited to this system's
 * path, kept in storage/sessions (not XAMPP's shared temp folder). The ID is renewed at login and at
 * every password change.
 */
final class Session
{
    public const NAME = 'RENCILLE_SESSION';

    /** Where session files go; storage/sessions unless test mode named the test run's folder (Web). */
    public static ?string $dir = null;

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Strict');
        ini_set('session.gc_maxlifetime', (string) (241 * 60));   // longer than the longest idle limit (240 minutes)
        ini_set('session.save_path', self::$dir ?? APP_ROOT . '/storage/sessions');
        session_name(self::NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => Web::basePath() . '/',
            'secure' => Web::isHttps(),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_cache_limiter('');   // Web sends its own Cache-Control: no-store
        session_start();
    }

    /** A new session ID with the same data; the old ID stops working at once. */
    public static function renew(): void
    {
        session_regenerate_id(true);
    }

    /** Ends the session completely (its data and file) and starts a new, empty one with a new ID and cookie. */
    public static function restart(): void
    {
        $_SESSION = [];
        session_destroy();
        session_id(session_create_id());
        session_start();
    }
}
