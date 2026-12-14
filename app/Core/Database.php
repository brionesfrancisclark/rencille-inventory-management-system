<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/**
 * Database connections (docs/DATABASE.md Sections 1 and 8).
 *
 * - app():   the daily account (rencille_app): table-level rights only, read-only on item_codes.
 * - maint(): the maintenance account (rencille_maint): structure changes; used only by the installer,
 *            upgrades and restore — never by normal pages.
 *
 * Every connection: utf8mb4, real prepared statements, exceptions, ONE statement per call
 * (MULTI_STATEMENTS off), strict SQL mode and Asia/Manila time (+08:00) for the session.
 */
final class Database
{
    public const SQL_MODE = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY';
    public const TIME_ZONE = '+08:00';

    private static ?PDO $app = null;
    private static ?PDO $maint = null;

    public static function app(): PDO
    {
        return self::$app ??= self::connect(Config::get()['db'], 'app');
    }

    public static function maint(): PDO
    {
        return self::$maint ??= self::connect(Config::get()['db'], 'maint');
    }

    /** Close cached connections (tools and tests that switch databases). */
    public static function reset(): void
    {
        self::$app = null;
        self::$maint = null;
    }

    /** Connects as the 'app' or 'maint' account described by a db config section. */
    public static function connect(array $db, string $role): PDO
    {
        if ($role !== 'app' && $role !== 'maint') {
            throw new \InvalidArgumentException("Unknown database role '$role'.");
        }
        return self::open($db['host'], (int) $db['port'], $db[$role . '_user'], $db[$role . '_password'], $db['name']);
    }

    public static function open(string $host, int $port, string $user, string $password, ?string $database): PDO
    {
        $dsn = "mysql:host=$host;port=$port;charset=utf8mb4" . ($database !== null ? ";dbname=$database" : '');
        $pdo = new PDO($dsn, $user, $password, self::options());
        self::prepareSession($pdo);
        return $pdo;
    }

    public static function options(): array
    {
        $multi = class_exists(\Pdo\Mysql::class)
            ? \Pdo\Mysql::ATTR_MULTI_STATEMENTS
            : PDO::MYSQL_ATTR_MULTI_STATEMENTS;
        return [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            $multi => false,
        ];
    }

    public static function prepareSession(PDO $pdo): void
    {
        $pdo->exec("SET SESSION sql_mode = '" . self::SQL_MODE . "'");
        $pdo->exec("SET time_zone = '" . self::TIME_ZONE . "'");
    }

    /**
     * For a duplicate-key error (1062): the name of the unique key that refused the row, e.g.
     * 'uq_items_identity' or 'PRIMARY'; null for any other error.
     */
    public static function duplicateKey(\PDOException $e): ?string
    {
        if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
            return null;
        }
        return preg_match("/for key '(?:[^'.]*\\.)?([^']+)'/", (string) ($e->errorInfo[2] ?? $e->getMessage()), $m) === 1
            ? $m[1] : '';
    }
}
