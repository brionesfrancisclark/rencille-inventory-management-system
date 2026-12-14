<?php
declare(strict_types=1);

namespace App\Core;

use App\Services\SettingsService;
use App\Services\UserService;

/**
 * Who is logged in (docs/PLAN.md M1, Section 4.3).
 *
 * A login is valid only while:
 *  - its session holds the administrator's id and a fingerprint of the password hash at login time; any
 *    password change or reset changes the hash, so every other login ends at its next click;
 *  - it was active within the idle limit from Settings (default 30 minutes).
 * Every page except login and first-run setup calls requireLogin().
 */
final class Auth
{
    private static ?array $user = null;
    private static bool $checked = false;

    /** The logged-in administrator, or null. An expired or outdated login is ended here. */
    public static function user(): ?array
    {
        if (self::$checked) {
            return self::$user;
        }
        self::$checked = true;
        $id = $_SESSION['uid'] ?? null;
        if (!is_int($id)) {
            return null;
        }
        $db = Database::app();
        $user = (new UserService($db))->find($id);
        if ($user === null || !hash_equals(self::fingerprint($user), (string) ($_SESSION['pwd'] ?? ''))) {
            self::end('Your password was changed, so this login has ended. Please log in again.');
            return null;
        }
        $idle = (new SettingsService($db))->int('session_idle_minutes');
        $idle = $idle >= 5 && $idle <= 240 ? $idle : 30;
        $seen = $_SESSION['seen'] ?? 0;
        if (!is_int($seen) || time() - $seen > $idle * 60) {
            self::end("You were logged out after $idle minutes without activity. Please log in again.");
            return null;
        }
        $_SESSION['seen'] = time();
        return self::$user = $user;
    }

    /**
     * Stops with a redirect unless the administrator is logged in: to first-run setup when there is no
     * administrator yet, to the login page otherwise. After a password reset (D6), every page except the
     * password page sends the administrator to choose a new password first.
     */
    public static function requireLogin(bool $passwordPage = false): array
    {
        $db = Database::app();
        if (!(new UserService($db))->exists()) {
            Web::redirect('setup.php');
        }
        $user = self::user();
        if ($user === null) {
            if (!Web::isPost()) {
                $_SESSION['next'] = (string) ($_SERVER['REQUEST_URI'] ?? '');
            }
            Web::redirect('login.php');
        }
        if (!$passwordPage && self::mustChangePassword()) {
            Flash::warning('You logged in with a temporary password. Choose your own password to continue.');
            Web::redirect('settings/password.php');
        }
        return $user;
    }

    public static function mustChangePassword(): bool
    {
        return (new SettingsService(Database::app()))->get(SettingsService::PASSWORD_RESET_PENDING) === '1';
    }

    /** Starts a login: new session ID and CSRF token, so nothing from before the login can be reused. */
    public static function login(array $user): void
    {
        $next = $_SESSION['next'] ?? null;
        Session::renew();
        $_SESSION = [];
        Csrf::renew();
        $_SESSION['uid'] = (int) $user['id'];
        $_SESSION['pwd'] = self::fingerprint($user);
        $_SESSION['seen'] = time();
        if (is_string($next)) {
            $_SESSION['next'] = $next;
        }
        self::$user = $user;
        self::$checked = true;
    }

    /** After this login changed the password: it stays logged in (with a new session ID); all others end. */
    public static function passwordChanged(array $user): void
    {
        Session::renew();
        $_SESSION['pwd'] = self::fingerprint($user);
        self::$user = $user;
    }

    public static function logout(): void
    {
        Session::restart();
        self::$user = null;
        self::$checked = true;
    }

    /** The page the administrator wanted before being sent to log in, if it is a page of this system. */
    public static function takeNext(): string
    {
        $next = $_SESSION['next'] ?? '';
        unset($_SESSION['next']);
        return Web::safeReturn($next);
    }

    public static function lockMessage(int $seconds): string
    {
        $min = max(1, (int) ceil($seconds / 60));
        return "Too many failed login attempts. Try again in $min minute" . ($min === 1 ? '' : 's') . '.';
    }

    private static function fingerprint(array $user): string
    {
        return hash('sha256', 'rencille-login|' . $user['id'] . '|' . $user['password_hash']);
    }

    private static function end(string $message): void
    {
        Session::restart();
        Flash::info($message);
    }
}
