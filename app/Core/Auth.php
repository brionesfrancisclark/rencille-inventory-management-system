<?php
declare(strict_types=1);

namespace App\Core;

use App\Services\SettingsService;
use App\Services\UserService;

/**
 * Who is logged in (docs/PLAN.md M1, Section 4.3) and what they may do (update 0004).
 *
 * A login is valid only while:
 *  - its session holds the account's id and a fingerprint of the password hash at login time; any
 *    password change or reset changes the hash, so every other login ends at its next click;
 *  - the account is active (a staff account the administrator switched off ends at its next click);
 *  - it was active within the idle limit from Settings (default 30 minutes).
 * Every page except login and first-run setup calls requireLogin(), or requirePermission() / requireAny() /
 * requireAdmin(), which also check what the account may do. The administrator may do everything; a staff account only
 * what its permissions allow (App\Core\Permissions), read fresh from the database on every request, so a change made by
 * the administrator applies at the staff member's next click. These checks run on the server for every page and every
 * form, whatever the screen shows.
 */
final class Auth
{
    private static ?array $user = null;
    private static bool $checked = false;
    /** The logged-in staff account's permissions (code => true), loaded once per request. */
    private static ?array $perms = null;

    /** The logged-in account, or null. An expired, outdated or switched-off login is ended here. */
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
        if (($user['role'] ?? '') !== 'admin' && (int) ($user['is_active'] ?? 0) !== 1) {
            self::end('This account was switched off by the administrator, so this login has ended.');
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
     * Stops with a redirect unless an account is logged in: to first-run setup when there is no
     * administrator yet, to the login page otherwise. After a password reset (D6), every page except the
     * password page sends the administrator to choose a new password first. Checks no permission: pages that
     * any logged-in account may open (own password, own account) use this alone.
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

    /** After tools\reset-password.bat: the administrator must choose a new password. Never a staff account. */
    public static function mustChangePassword(): bool
    {
        $user = self::user();
        if ($user !== null && ($user['role'] ?? '') !== 'admin') {
            return false;
        }
        return (new SettingsService(Database::app()))->get(SettingsService::PASSWORD_RESET_PENDING) === '1';
    }

    /** True when the logged-in account is the administrator. */
    public static function isAdmin(): bool
    {
        return (self::user()['role'] ?? '') === 'admin';
    }

    /**
     * May the logged-in account do this? The administrator: always. A staff account: only with the permission.
     * Nobody logged in: never. An unknown code is a programming error, never a silent "yes".
     */
    public static function can(string $code): bool
    {
        if (!Permissions::exists($code)) {
            throw new \LogicException("Unknown permission '$code'.");
        }
        $user = self::user();
        if ($user === null) {
            return false;
        }
        if (($user['role'] ?? '') === 'admin') {
            return true;
        }
        if (self::$perms === null) {
            self::$perms = array_fill_keys((new UserService(Database::app()))->permissions((int) $user['id']), true);
        }
        return isset(self::$perms[$code]);
    }

    /** True when the account has at least one of the permissions. */
    public static function canAny(string ...$codes): bool
    {
        foreach ($codes as $code) {
            if (self::can($code)) {
                return true;
            }
        }
        return false;
    }

    /** requireLogin(), then refuses the page (403) unless the account has EVERY one of $codes. */
    public static function requirePermission(string ...$codes): array
    {
        $user = self::requireLogin();
        $missing = array_values(array_filter($codes, static fn (string $c): bool => !self::can($c)));
        if ($missing !== []) {
            self::deny($missing);
        }
        return $user;
    }

    /** requireLogin(), then refuses the page (403) unless the account has AT LEAST ONE of $codes. */
    public static function requireAny(string ...$codes): array
    {
        $user = self::requireLogin();
        if (!self::canAny(...$codes)) {
            self::deny($codes, true);
        }
        return $user;
    }

    /** requireLogin(), then refuses the page (403) unless the administrator is logged in. */
    public static function requireAdmin(): array
    {
        $user = self::requireLogin();
        if (!self::isAdmin()) {
            self::deny([]);
        }
        return $user;
    }

    /**
     * Refuses the request (403) and stops: nothing was done. Recorded in the account's activity. Pages get the "Access
     * denied" page; requests that want JSON get {"error": ...}. $codes: the permissions that were needed (all of them, or
     * one of them when $any); none: only the administrator may do this, unless $text says why instead.
     */
    public static function deny(array $codes, bool $any = false, string $text = ''): never
    {
        $user = self::user();
        $names = array_map([Permissions::class, 'name'], $codes);
        $need = $text !== '' ? $text : ($names === [] ? 'Only the administrator can do this.'
            : ($any ? 'This needs one of these permissions: ' : 'This needs the permission' . (count($names) === 1 ? ' ' : 's '))
              . implode(', ', $names) . '.');
        if ($user !== null) {
            try {
                (new UserService(Database::app()))->log((int) $user['id'], null, 'denied',
                    (Web::isPost() ? 'POST ' : 'GET ') . mb_substr((string) ($_SERVER['REQUEST_URI'] ?? ''), 0, 300) . ' — ' . $need);
            } catch (\Throwable $e) {
                error_log('RENCILLE: could not record a refused request: ' . $e->getMessage());
            }
        }
        http_response_code(403);
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') || str_contains((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/api-')
            || str_ends_with((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/stock/items.php')) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'You do not have permission for this. ' . $need]);
            exit;
        }
        View::page('errors/access-denied', [
            'title' => 'Access denied', 'need' => $need, 'posted' => Web::isPost(),
        ], '');
        exit;
    }

    /** Starts a login: new session ID and CSRF token, so nothing from before the login can be reused. */
    public static function login(array $user): void
    {
        $next = $_SESSION['next'] ?? null;
        Session::renew();
        $_SESSION = [];
        Csrf::renew();
        self::$perms = null;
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
        self::$perms = null;
        self::$checked = true;
    }

    /** The page the account wanted before being sent to log in, if it is a page of this system. */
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
