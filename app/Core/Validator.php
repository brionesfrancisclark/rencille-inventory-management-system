<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Server-side checks of submitted form fields (docs/PLAN.md Section 4.3). HTML5 attributes in the forms
 * are only a convenience; every rule is checked here. Errors are collected per field.
 */
final class Validator
{
    public const USERNAME_PATTERN = '/^[A-Za-z0-9._-]{3,50}$/';
    public const PASSWORD_MIN = 8;
    public const PASSWORD_MAX_BYTES = 72;   // bcrypt uses only the first 72 bytes: longer passwords are refused, not cut

    /** @var array<string, string> */
    private array $errors = [];

    public function __construct(private readonly array $input)
    {
    }

    /** One line of text: trimmed, valid UTF-8, no control characters, $min..$max characters. */
    public function text(string $field, string $label, int $min, int $max): string
    {
        $v = $this->input[$field] ?? '';
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) {
            $this->error($field, "$label is not valid text.");
            return '';
        }
        $v = trim($v);
        if (preg_match('/[\x00-\x1F\x7F]/', $v)) {
            $this->error($field, "$label must be a single line of text.");
            return $v;
        }
        $len = mb_strlen($v);
        if ($len < $min) {
            $this->error($field, $min === 1 ? "$label is required." : "$label must be at least $min characters.");
        } elseif ($len > $max) {
            $this->error($field, "$label must be at most $max characters.");
        }
        return $v;
    }

    public function username(string $field): string
    {
        $v = $this->text($field, 'Username', 3, 50);
        if (!isset($this->errors[$field]) && !preg_match(self::USERNAME_PATTERN, $v)) {
            $this->error($field, 'Username may contain only letters, digits, dots, hyphens and underscores.');
        }
        return $v;
    }

    /** A new password: not trimmed (spaces count), at least 8 characters, at most 72 bytes. */
    public function newPassword(string $field, string $label = 'Password'): string
    {
        $v = $this->input[$field] ?? '';
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8') || str_contains($v, "\0")) {
            $this->error($field, "$label is not valid text.");
            return '';
        }
        if (mb_strlen($v) < self::PASSWORD_MIN) {
            $this->error($field, "$label must be at least " . self::PASSWORD_MIN . ' characters.');
        } elseif (strlen($v) > self::PASSWORD_MAX_BYTES) {
            $this->error($field, "$label is too long (at most " . self::PASSWORD_MAX_BYTES . ' characters; fewer if it has letters like ñ or é).');
        }
        return $v;
    }

    /** A password typed to prove who you are: only required, never trimmed. */
    public function currentPassword(string $field, string $label = 'Current password'): string
    {
        $v = $this->input[$field] ?? '';
        if (!is_string($v) || $v === '') {
            $this->error($field, "$label is required.");
            return '';
        }
        return $v;
    }

    /** A whole number in $min..$max (digits only, no signs or decimals). */
    public function int(string $field, string $label, int $min, int $max): int
    {
        $v = $this->input[$field] ?? '';
        $v = is_string($v) ? trim($v) : '';
        if (!preg_match('/^\d{1,9}$/', $v) || (int) $v < $min || (int) $v > $max) {
            $this->error($field, "$label must be a whole number from $min to $max.");
            return $min;
        }
        return (int) $v;
    }

    /** Optional one-line text: null when left empty. */
    public function optionalText(string $field, string $label, int $max): ?string
    {
        $v = $this->text($field, $label, 0, $max);
        return $v === '' ? null : $v;
    }

    /**
     * Optional multi-line text (description, specifications): line endings unified to \n, tabs (common in
     * text copied from a website) turned into spaces, trailing spaces of each line and blank lines at the
     * start and end removed; null when empty. Other control characters are refused.
     */
    public function multiline(string $field, string $label, int $max): ?string
    {
        $v = $this->input[$field] ?? '';
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) {
            $this->error($field, "$label is not valid text.");
            return null;
        }
        $v = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $v);
        $v = trim(implode("\n", array_map('rtrim', explode("\n", $v))));
        if (preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $v)) {
            $this->error($field, "$label contains characters that are not allowed.");
            return null;
        }
        if (mb_strlen($v) > $max) {
            $this->error($field, "$label must be at most " . number_format($max) . ' characters.');
        }
        return $v === '' ? null : $v;
    }

    /** A peso amount (docs/PLAN.md Section 6), as a canonical DECIMAL string. */
    public function money(string $field, string $label): string
    {
        $v = Money::parse($this->input[$field] ?? '', $why);
        if ($v === null) {
            $this->error($field, "$label $why.");
            return '0.00';
        }
        return $v;
    }

    /** An optional whole number in $min..$max: null when left empty. */
    public function optionalInt(string $field, string $label, int $min, int $max): ?int
    {
        $v = $this->input[$field] ?? '';
        if (is_string($v) && trim($v) === '') {
            return null;
        }
        return $this->int($field, $label, $min, $max);
    }

    /**
     * A date typed as YYYY-MM-DD (what a date field sends): a real calendar date from 2000-01-01 up to today
     * (Asia/Manila), never in the future (docs/DATABASE.md Section 4: a CHECK cannot use today's date).
     */
    public function date(string $field, string $label): string
    {
        $v = $this->input[$field] ?? '';
        $v = is_string($v) ? trim($v) : '';
        if ($v === '') {
            $this->error($field, "$label is required.");
            return '';
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $this->error($field, "$label must be a date, like " . date('Y-m-d') . '.');
            return '';
        }
        if ($v < '2000-01-01') {
            $this->error($field, "$label cannot be before January 1, 2000.");
        } elseif ($v > date('Y-m-d')) {
            $this->error($field, "$label cannot be in the future (today is " . date('F j, Y') . ').');
        }
        return $v;
    }

    /** One of $allowed (exact string match). */
    public function choice(string $field, string $label, array $allowed): string
    {
        $v = $this->input[$field] ?? '';
        if (!is_string($v) || !in_array($v, $allowed, true)) {
            $this->error($field, "Choose a $label.");
            return (string) reset($allowed);
        }
        return $v;
    }

    /** A record chosen from a list (a positive id). */
    public function id(string $field, string $label): int
    {
        $v = $this->input[$field] ?? '';
        if (!is_string($v) || !preg_match('/^[1-9]\d{0,9}$/', trim($v))) {
            $this->error($field, "Choose a $label.");
            return 0;
        }
        return (int) trim($v);
    }

    /** True when a checkbox was ticked (value "1"). */
    public function ticked(string $field): bool
    {
        return ($this->input[$field] ?? null) === '1';
    }

    public function error(string $field, string $message): void
    {
        $this->errors[$field] ??= $message;
    }

    public function has(string $field): bool
    {
        return isset($this->errors[$field]);
    }

    public function ok(): bool
    {
        return $this->errors === [];
    }

    /** @return array<string, string> field => message */
    public function errors(): array
    {
        return $this->errors;
    }
}
