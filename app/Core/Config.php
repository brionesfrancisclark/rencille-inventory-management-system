<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Loads the configuration (docs/DATABASE.md Section 8).
 *
 * Normal mode: app/config.php, created by tools/install-db.php.
 * Test mode:   when the RENCILLE_DB_NAME environment variable is set. It must be "rencille_test" or
 *              "rencille_test_<letters/digits>", so it can never point at the real database or at any
 *              other system's database. A test database always uses its own accounts (<name>_app,
 *              <name>_maint) whose passwords live in storage/test-db/<name>.php; app/config.php is
 *              never read for passwords or changed in test mode.
 */
final class Config
{
    public const TEST_DB_PATTERN = '/^rencille_test(_[a-z0-9]{1,12})?$/';
    /** Database names this system may use at all (real or test). */
    public const DB_NAME_PATTERN = '/^rencille(_[a-z0-9]{1,20})*$/';

    private static ?array $cache = null;

    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    public static function configPath(string $root): string
    {
        return $root . '/app/config.php';
    }

    public static function examplePath(string $root): string
    {
        return $root . '/app/config.example.php';
    }

    public static function testCredentialsPath(string $root, string $db): string
    {
        return $root . '/storage/test-db/' . $db . '.php';
    }

    /** The test database named by RENCILLE_DB_NAME, or null in normal mode. Refuses any other name. */
    public static function testDatabase(): ?string
    {
        $name = getenv('RENCILLE_DB_NAME');
        if ($name === false || $name === '') {
            return null;
        }
        if (!preg_match(self::TEST_DB_PATTERN, $name)) {
            throw new \RuntimeException(
                "RENCILLE_DB_NAME must be 'rencille_test' or 'rencille_test_<letters/digits>' (got '$name')."
            );
        }
        return $name;
    }

    /** Settings available before installation: app/config.php if present, else the template (host, port). */
    public static function base(string $root): array
    {
        $path = is_file(self::configPath($root)) ? self::configPath($root) : self::examplePath($root);
        return self::validate(self::read($path), false);
    }

    /** The configuration the app and tools use (cached). */
    public static function get(): array
    {
        return self::$cache ??= self::load(self::root());
    }

    /** Forget the cached configuration (tools and tests that switch databases). */
    public static function reset(): void
    {
        self::$cache = null;
    }

    public static function load(string $root): array
    {
        $test = self::testDatabase();
        if ($test === null) {
            $path = self::configPath($root);
            if (!is_file($path)) {
                throw new NotInstalled('This computer is not set up yet: app/config.php is missing. Run tools\\setup.bat.');
            }
            return self::validate(self::read($path), true);
        }
        $cred = self::testCredentialsPath($root, $test);
        if (!is_file($cred)) {
            throw new NotInstalled("Test database '$test' is not installed (no $cred).");
        }
        $c = self::read($cred);
        $cfg = self::forTestDatabase(self::base($root), $test);
        $cfg['db']['app_password'] = (string) ($c['app_password'] ?? '');
        $cfg['db']['maint_password'] = (string) ($c['maint_password'] ?? '');
        return self::validate($cfg, true);
    }

    /** Applies the test database name and its own account names to a configuration. */
    public static function forTestDatabase(array $cfg, string $test): array
    {
        $cfg['db']['name'] = $test;
        $cfg['db']['app_user'] = $test . '_app';
        $cfg['db']['maint_user'] = $test . '_maint';
        $cfg['db']['app_password'] = '';
        $cfg['db']['maint_password'] = '';
        return $cfg;
    }

    private static function read(string $path): array
    {
        $data = require $path;
        if (!is_array($data)) {
            throw new \RuntimeException("$path must return an array.");
        }
        return $data;
    }

    /**
     * Checks the database settings. Account names must be exactly <name>_app and <name>_maint, so a
     * mistaken config can never make the installer revoke or re-grant another system's accounts.
     */
    private static function validate(array $cfg, bool $needPasswords): array
    {
        $db = $cfg['db'] ?? null;
        if (!is_array($db)) {
            throw new \RuntimeException("Configuration has no 'db' section.");
        }
        foreach (['host', 'port', 'name', 'app_user', 'app_password', 'maint_user', 'maint_password'] as $k) {
            if (!array_key_exists($k, $db)) {
                throw new \RuntimeException("Configuration is missing db.$k.");
            }
        }
        $db['port'] = (int) $db['port'];
        if (!preg_match(self::DB_NAME_PATTERN, (string) $db['name']) || strlen((string) $db['name']) > 40) {
            throw new \RuntimeException("Database name '{$db['name']}' is not allowed (must start with 'rencille').");
        }
        if ($db['app_user'] !== $db['name'] . '_app' || $db['maint_user'] !== $db['name'] . '_maint') {
            throw new \RuntimeException("Account names must be '{$db['name']}_app' and '{$db['name']}_maint'.");
        }
        if ($needPasswords) {
            foreach (['app_password', 'maint_password'] as $k) {
                if (!preg_match('/^[0-9a-f]{32}$/', (string) $db[$k])) {
                    throw new \RuntimeException("db.$k must be the 32-character password made by the installer.");
                }
            }
        }
        $cfg['db'] = $db;
        return $cfg;
    }
}
