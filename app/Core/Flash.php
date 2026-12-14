<?php
declare(strict_types=1);

namespace App\Core;

/** One-time messages shown on the next page (after a redirect). */
final class Flash
{
    public static function success(string $text): void
    {
        self::add('success', $text);
    }

    public static function error(string $text): void
    {
        self::add('danger', $text);
    }

    public static function warning(string $text): void
    {
        self::add('warning', $text);
    }

    public static function info(string $text): void
    {
        self::add('info', $text);
    }

    /** @return list<array{0: string, 1: string}> [type, text] pairs; they are removed from the session. */
    public static function take(): array
    {
        $m = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);
        return is_array($m) ? $m : [];
    }

    private static function add(string $type, string $text): void
    {
        $_SESSION['_flash'][] = [$type, $text];
    }
}
