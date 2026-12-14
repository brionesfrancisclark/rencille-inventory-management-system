<?php
declare(strict_types=1);

namespace App\Core;

/**
 * One-time tokens of the stock forms (docs/PLAN.md Section 4.1, checklist F6). Each Stock In / Stock Out / Adjust
 * form carries a new random token in a hidden field; the movement it saves stores the token, and the database
 * accepts each token only once (uq_movements_token). A double click, a refresh or the Back button sends the same
 * token again, so the movement is recorded once and the second request is told so.
 * The token is not a secret and proves nothing about who sent the form: the CSRF token does that.
 */
final class OnceToken
{
    public const FIELD = 'form_token';

    /** A new token: 32 lowercase hex characters (128 random bits). */
    public static function create(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** The token a form sent, or null when it is missing or not a token. */
    public static function read(array $input): ?string
    {
        $v = $input[self::FIELD] ?? null;
        return is_string($v) && preg_match('/^[0-9a-f]{32}$/', $v) ? $v : null;
    }
}
