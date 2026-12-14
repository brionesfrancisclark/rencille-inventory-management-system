<?php
declare(strict_types=1);

namespace App\Core;

/**
 * CSRF protection (docs/PLAN.md Section 4.3): every POST must carry the session's secret token.
 * Web::start() checks every POST request before any page code runs, so no page can forget it.
 * Requests that the browser marks as coming from another site are refused even with a token.
 */
final class Csrf
{
    public const FIELD = '_csrf';

    public static function token(): string
    {
        $t = $_SESSION['_csrf'] ?? null;
        if (!is_string($t) || strlen($t) !== 64) {
            $t = $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
        return $t;
    }

    /** A new token (after login, when the session changes hands). */
    public static function renew(): void
    {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }

    public static function check(): bool
    {
        $have = $_SESSION['_csrf'] ?? null;
        $sent = $_POST[self::FIELD] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        if (!is_string($have) || strlen($have) !== 64 || !is_string($sent) || !hash_equals($have, $sent)) {
            return false;
        }
        $site = (string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
        if ($site !== '' && $site !== 'same-origin' && $site !== 'none') {
            return false;
        }
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin !== '' && strcasecmp($origin, (Web::isHttps() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '')) !== 0) {
            return false;
        }
        return true;
    }
}
