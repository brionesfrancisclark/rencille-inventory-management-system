<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Peso amounts (docs/PLAN.md Section 6). Money is DECIMAL in the database; in PHP it is a canonical
 * string ("1500.50") or a whole number of centavos (150050), never a float, so no rounding can change a
 * centavo.
 */
final class Money
{
    /** U+2212 MINUS SIGN, used for negative amounts on screen: −₱50.00 (docs/PLAN.md Section 6). */
    public const MINUS = "\u{2212}";

    /**
     * "1234.5" -> "₱1,234.50"; "-50" -> "−₱50.00". More than 2 decimals are rounded half up, on the
     * digits. Accepts DECIMAL strings from the database, integers, or (only for display) floats.
     */
    public static function format(string|int|float|null $amount): string
    {
        if ($amount === null || $amount === '') {
            $amount = '0';
        }
        $s = is_float($amount) ? number_format($amount, 2, '.', '') : trim((string) $amount);
        if (!preg_match('/^([-+])?(\d+)(?:\.(\d*))?$/', $s, $m)) {
            throw new \InvalidArgumentException("Not an amount: '$s'.");
        }
        $neg = ($m[1] ?? '') === '-';
        $int = ltrim($m[2], '0');
        $int = $int === '' ? '0' : $int;
        $dec = str_pad($m[3] ?? '', 3, '0');
        $cents = substr($dec, 0, 2);
        if ($dec[2] >= '5') {   // round half up, on the digits
            $all = self::addOne($int . $cents);
            $int = substr($all, 0, -2);
            $int = $int === '' ? '0' : $int;
            $cents = substr($all, -2);
        }
        if ($int === '0' && $cents === '00') {
            $neg = false;
        }
        $grouped = strrev(implode(',', str_split(strrev($int), 3)));
        return ($neg ? self::MINUS : '') . '₱' . $grouped . '.' . $cents;
    }

    /**
     * A peso amount typed by the owner, as a canonical DECIMAL string ("1500.50"), or null with $error set
     * (a phrase that follows the field's label, e.g. "Capital price has a misplaced comma ...").
     * Accepts 1500, 1,500, 1500.5, 1,500.50 and an optional ₱ sign. Refuses a misplaced comma such as
     * 1,50 (it could be meant as ₱1.50 or ₱150), more than 2 decimals, negative amounts and amounts
     * beyond the database's limit (DECIMAL(12,2)).
     */
    public static function parse(mixed $input, ?string &$error = null): ?string
    {
        $error = null;
        if (!is_string($input)) {
            $error = 'is not a valid amount';
            return null;
        }
        $s = trim(str_replace("\u{00A0}", ' ', $input));
        $s = trim((string) preg_replace('/^(₱|PHP|P)\s*/iu', '', $s));
        if ($s === '') {
            $error = 'is required';
            return null;
        }
        if (str_starts_with($s, '-') || str_starts_with($s, self::MINUS)) {
            $error = 'cannot be negative';
            return null;
        }
        if (!preg_match('/^(\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d+))?$/', $s, $m)) {
            $error = str_contains($s, ',')
                ? 'has a misplaced comma (write 1,500.50 or 1500.50)'
                : 'must be an amount in pesos, like 1500 or 1,500.50';
            return null;
        }
        $dec = $m[2] ?? '';
        if (strlen($dec) > 2) {
            $error = 'can have at most 2 decimal places (centavos)';
            return null;
        }
        $int = ltrim(str_replace(',', '', $m[1]), '0');
        $int = $int === '' ? '0' : $int;
        if (strlen($int) > 10) {
            $error = 'is too large (at most ₱9,999,999,999.99)';
            return null;
        }
        return $int . '.' . str_pad($dec, 2, '0');
    }

    /** "1500.50" -> 150050 (whole centavos). Only for canonical amounts (database values or parse()). */
    public static function toCentavos(string $amount): int
    {
        if (!preg_match('/^(-)?(\d{1,13})(?:\.(\d{1,2}))?$/', trim($amount), $m)) {
            throw new \InvalidArgumentException("Not a canonical amount: '$amount'.");
        }
        $c = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0');
        return ($m[1] ?? '') === '-' ? -$c : $c;
    }

    /** 150050 -> "1500.50"; -5000 -> "-50.00". */
    public static function fromCentavos(int $centavos): string
    {
        $neg = $centavos < 0;
        $a = abs($centavos);
        return ($neg ? '-' : '') . intdiv($a, 100) . '.' . str_pad((string) ($a % 100), 2, '0', STR_PAD_LEFT);
    }

    /** $a - $b for canonical amounts, exactly. */
    public static function subtract(string $a, string $b): string
    {
        return self::fromCentavos(self::toCentavos($a) - self::toCentavos($b));
    }

    /** $amount × $quantity, exactly. */
    public static function times(string $amount, int $quantity): string
    {
        return self::fromCentavos(self::toCentavos($amount) * $quantity);
    }

    /** True when the amount is below zero. */
    public static function isNegative(string $amount): bool
    {
        return self::toCentavos($amount) < 0;
    }

    private static function addOne(string $digits): string
    {
        $digits = str_pad($digits, 3, '0', STR_PAD_LEFT);
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            if ($digits[$i] !== '9') {
                $digits[$i] = (string) ((int) $digits[$i] + 1);
                return $digits;
            }
            $digits[$i] = '0';
        }
        return '1' . $digits;
    }
}
