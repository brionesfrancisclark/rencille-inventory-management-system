<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Splits a SQL file into single statements, honouring DELIMITER lines the way phpMyAdmin and the
 * mysql client do (needed for the trigger bodies in schema.sql). Comment-only and blank lines between
 * statements are skipped. Connections run with MULTI_STATEMENTS off, so each statement is sent alone.
 */
final class SqlScript
{
    /** @return list<string> */
    public static function split(string $sql): array
    {
        $out = [];
        $buf = '';
        $delim = ';';
        foreach (preg_split('/\R/', $sql) as $line) {
            if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', $line, $m)) {
                $delim = $m[1];
                continue;
            }
            if ($buf === '' && preg_match('/^\s*(--.*)?$/', $line)) {
                continue;
            }
            $buf .= $line . "\n";
            if (str_ends_with(rtrim($line), $delim)) {
                $out[] = substr(rtrim($buf), 0, -strlen($delim));
                $buf = '';
            }
        }
        if (trim($buf) !== '') {
            throw new \RuntimeException('SQL file ends with an unterminated statement.');
        }
        return $out;
    }

    /** The CREATE TRIGGER statements of a SQL file, keyed by trigger name. */
    public static function triggers(string $sql): array
    {
        $found = [];
        foreach (self::split($sql) as $stmt) {
            if (preg_match('/^CREATE\s+TRIGGER\s+(\w+)\s/i', $stmt, $m)) {
                $found[$m[1]] = $stmt;
            }
        }
        return $found;
    }
}
