<?php
declare(strict_types=1);

namespace App\Core;

use App\Services\BackupService;
use PDO;
use PDOException;

/**
 * Installs or upgrades the database (docs/DATABASE.md Section 8). Run through tools/install-db.php.
 *
 * Order: connect as root -> check the server version -> inspect any existing database and accounts
 * (every refusal happens here, before anything is written) -> config file -> database -> accounts ->
 * their roles and default roles removed -> schema/seed or migrations (as the maintenance account, so it
 * owns the triggers) -> triggers -> daily account's rights from the allowlist -> verify.
 *
 * Exit codes: 0 ready; 1 refused or failed; 2 installed but verification found a problem.
 */
class Installer
{
    /** Tables of the schema, parents before children (also the backup/restore order). */
    public const SCHEMA_TABLES = [
        'schema_migrations', 'users', 'login_attempts', 'system_settings', 'categories', 'subcategories',
        'item_codes', 'inventory_items', 'phone_brands', 'phone_models', 'item_compatibility',
        'stock_movements', 'price_history', 'expense_categories', 'expenses', 'expense_history',
        'user_permissions', 'user_activity',
    ];
    /** The four triggers that make item codes permanent (docs/DATABASE.md Section 5.3). */
    public const TRIGGERS = ['trg_items_reserve_code', 'trg_items_code_fixed', 'trg_item_codes_no_update', 'trg_item_codes_no_delete'];
    public const CHARSET = 'utf8mb4';
    public const COLLATION = 'utf8mb4_unicode_ci';

    /** @var callable(string): void */
    private $out;
    /** @var callable(): string */
    private $askRootPassword;

    public function __construct(private readonly string $root, callable $out, callable $askRootPassword)
    {
        $this->out = $out;
        $this->askRootPassword = $askRootPassword;
    }

    public function run(): int
    {
        try {
            return $this->install();
        } catch (InstallRefused $e) {
            $this->say('');
            $this->say('REFUSED: ' . $e->getMessage());
            return 1;
        } catch (\Throwable $e) {
            $this->say('');
            $this->say('FAILED: ' . $e->getMessage());
            return 1;
        }
    }

    /** Null if the server is supported, else the reason it is refused. Only MariaDB 10.11.x is tested. */
    public static function serverProblem(string $version): ?string
    {
        if (!preg_match('/^(?:5\.5\.5-)?(\d+)\.(\d+)\.(\d+)-MariaDB/i', $version, $m)) {
            return "This database server ('$version') has not been tested with RENCILLE. Only MariaDB 10.11 "
                . '(the version included in XAMPP) is supported. MySQL, including MySQL 8, is not verified.';
        }
        if ((int) $m[1] !== 10 || (int) $m[2] !== 11) {
            return "MariaDB {$m[1]}.{$m[2]} has not been tested with RENCILLE. Only MariaDB 10.11 is supported.";
        }
        return null;
    }

    /** Available migrations: version => file, in order. */
    public function migrations(): array
    {
        $found = [];
        foreach (glob($this->root . '/database/migrations/*.sql') ?: [] as $file) {
            if (!preg_match('/^(\d{4})_[a-z0-9_]+\.sql$/', basename($file), $m)) {
                throw new \RuntimeException('Unexpected file in database/migrations: ' . basename($file));
            }
            if (isset($found[$m[1]])) {
                throw new \RuntimeException("Two migrations share version {$m[1]}.");
            }
            $found[$m[1]] = $file;
        }
        ksort($found, SORT_STRING);
        if ($found === []) {
            throw new \RuntimeException('database/migrations is empty.');
        }
        return $found;
    }

    protected function serverVersion(PDO $root): string
    {
        return (string) $root->query('SELECT VERSION()')->fetchColumn();
    }

    /** Rights granted to PUBLIC, which every account holds (see AppRights::publicGrants). */
    protected function publicGrants(PDO $root): array
    {
        return AppRights::publicGrants($root);
    }

    /**
     * Ends every role membership and clears the default role of both accounts, so no role can add rights
     * to theirs. The roles themselves and their other members are not changed.
     */
    protected function clearRoles(PDO $root, array $db): void
    {
        foreach ([$db['app_user'], $db['maint_user']] as $user) {
            $removed = AppRights::removeRoles($root, $user);
            if ($removed !== []) {
                $this->say("Roles: removed from '$user': " . implode(', ', $removed) . '. The roles themselves and their other members were not changed.');
            }
        }
    }

    private function install(): int
    {
        $test = Config::testDatabase();
        $base = Config::base($this->root);
        $this->say('RENCILLE Inventory - database setup' . ($test !== null ? " (TEST database '$test')" : ''));

        $root = $this->connectRoot((string) $base['db']['host'], (int) $base['db']['port']);
        $version = $this->serverVersion($root);
        $problem = self::serverProblem($version);
        if ($problem !== null) {
            throw new InstallRefused($problem . ' Nothing was changed.');
        }
        $this->say("Database server: $version (supported: MariaDB 10.11).");

        $names = $test !== null ? Config::forTestDatabase($base, $test)['db'] : $base['db'];
        $plan = $this->inspect($root, $names);   // every refusal happens before anything is written

        $cfg = $test !== null ? $this->ensureTestCredentials($test) : $this->ensureConfigFile();
        $db = $cfg['db'];
        if ($db['name'] !== $names['name']) {
            throw new \RuntimeException('Configuration changed while installing; run setup again.');
        }
        if ($plan['state'] === 'new') {
            $root->exec("CREATE DATABASE `{$db['name']}` CHARACTER SET " . self::CHARSET . ' COLLATE ' . self::COLLATION);
            $this->say("Created database '{$db['name']}'.");
        }
        $this->ensureAccounts($root, $db);
        $maint = Database::connect($db, 'maint');
        $this->applySchema($root, $maint, $db['name'], $plan);
        $this->ensureTriggers($root, $maint, $db);
        AppRights::grantApp($root, $db['name'], $db['app_user']);
        $this->say("Rights: '{$db['app_user']}' granted exactly the allowlist (read-only on item_codes and schema_migrations).");
        return $this->verify($root, $maint, $db);
    }

    private function connectRoot(string $host, int $port): PDO
    {
        try {
            return Database::open($host, $port, 'root', '', null);
        } catch (PDOException $e) {
            $code = preg_match('/\[(\d{4})\]/', $e->getMessage(), $m) ? (int) $m[1] : 0;
            if (in_array($code, [2002, 2003, 2005, 2006], true)) {
                throw new InstallRefused("Cannot connect to MariaDB at $host:$port. Start MySQL in the XAMPP Control Panel, then run setup again.");
            }
            if ($code !== 1045) {
                throw $e;
            }
        }
        $password = ($this->askRootPassword)();   // root has a password: ask, never store
        try {
            return Database::open($host, $port, 'root', $password, null);
        } catch (PDOException) {
            throw new InstallRefused('MariaDB did not accept that root password.');
        }
    }

    /**
     * Looks at the existing database and accounts and decides what to do. Refuses (changing nothing)
     * when the state is not one this installer can handle safely.
     */
    private function inspect(PDO $root, array $names): array
    {
        $name = $names['name'];
        foreach ([$names['app_user'], $names['maint_user']] as $user) {
            $st = $root->prepare("SELECT Host, is_role FROM mysql.user WHERE User = ? AND Host <> 'localhost' ORDER BY Host");
            $st->execute([$user]);
            $hosts = [];
            foreach ($st->fetchAll(PDO::FETCH_NUM) as [$host, $isRole]) {
                if ($isRole === 'Y') {
                    throw new InstallRefused("A database role named '$user' exists on this server, with the same name as RENCILLE's account. "
                        . 'Grants made to that name could reach the role instead of the account, or the other way round. '
                        . 'Rename or remove the role in phpMyAdmin, then run setup again. Nothing was changed.');
                }
                $hosts[] = $host;
            }
            if ($hosts !== []) {
                throw new InstallRefused("The database account '$user' also exists for host(s) " . implode(', ', $hosts)
                    . ', which could reach the database from elsewhere. Remove that account in phpMyAdmin, then run setup again. Nothing was changed.');
            }
        }
        $public = $this->publicGrants($root);
        if ($public !== []) {
            throw new InstallRefused('This database server grants rights to PUBLIC, which means to EVERY account, RENCILLE\'s included: '
                . implode('; ', $public) . '. RENCILLE\'s accounts must have no rights beyond their own, and RENCILLE never changes '
                . 'server-wide grants by itself. Remove these grants (REVOKE ... FROM PUBLIC) in phpMyAdmin, then run setup again. Nothing was changed.');
        }
        $st = $root->prepare('SELECT default_character_set_name, default_collation_name FROM information_schema.schemata WHERE schema_name = ?');
        $st->execute([$name]);
        $schema = $st->fetch(PDO::FETCH_NUM);
        if ($schema === false) {
            return ['state' => 'new'];
        }
        if ($schema[0] !== self::CHARSET || $schema[1] !== self::COLLATION) {
            throw new InstallRefused("Database '$name' exists with character set {$schema[0]} / collation {$schema[1]}; "
                . 'expected ' . self::CHARSET . ' / ' . self::COLLATION . '. Nothing was changed.');
        }
        $st = $root->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = ?');
        $st->execute([$name]);
        $tables = $st->fetchAll(PDO::FETCH_COLUMN);
        if ($tables === []) {
            return ['state' => 'empty'];
        }
        if (!in_array('schema_migrations', $tables, true)) {
            throw new InstallRefused("Database '$name' already has tables but no record of its version (schema_migrations), "
                . 'so its state is unknown. Nothing was changed.');
        }
        $applied = $root->query("SELECT version FROM `$name`.schema_migrations ORDER BY version")->fetchAll(PDO::FETCH_COLUMN);
        $available = $this->migrations();
        $latest = array_key_last($available);
        foreach ($applied as $v) {
            if (!isset($available[$v])) {
                throw new InstallRefused(strcmp($v, (string) $latest) > 0
                    ? "Database '$name' is at version $v, newer than these system files (version $latest). Use the newer system files. Nothing was changed."
                    : "Database '$name' records an unknown version $v. Nothing was changed.");
            }
        }
        $pending = array_values(array_diff(array_keys($available), $applied));
        if ($pending === []) {
            return ['state' => 'current', 'version' => end($applied)];
        }
        $items = in_array('inventory_items', $tables, true)
            ? (int) $root->query("SELECT COUNT(*) FROM `$name`.inventory_items")->fetchColumn() : 0;
        return ['state' => 'upgrade', 'pending' => $pending, 'items' => $items];
    }

    /** Normal mode: app/config.php, created from the template with two random passwords if missing. */
    private function ensureConfigFile(): array
    {
        $path = Config::configPath($this->root);
        if (!is_file($path)) {
            $template = (string) file_get_contents(Config::examplePath($this->root));
            $content = preg_replace_callback(
                "/('(?:app|maint)_password'\\s*=>\\s*)''/",
                static fn(array $m): string => $m[1] . "'" . bin2hex(random_bytes(16)) . "'",
                $template,
                -1,
                $count
            );
            if ($count !== 2) {
                throw new \RuntimeException("app/config.example.php must contain empty 'app_password' and 'maint_password' entries.");
            }
            $this->writeNewFile($path, $content);
            $this->say('Created app/config.php with two new random database passwords.');
        } else {
            $this->say('Using the existing app/config.php.');
        }
        Config::reset();
        return Config::load($this->root);
    }

    /** Test mode: the test accounts' passwords in storage/test-db/<name>.php (app/config.php untouched). */
    private function ensureTestCredentials(string $test): array
    {
        $path = Config::testCredentialsPath($this->root, $test);
        if (!is_file($path)) {
            $content = "<?php\n// Test database '$test': passwords of its own test accounts. Created by tools/install-db.php;\n"
                . "// removed together with the test database.\nreturn [\n"
                . "    'app_password' => '" . bin2hex(random_bytes(16)) . "',\n"
                . "    'maint_password' => '" . bin2hex(random_bytes(16)) . "',\n];\n";
            $this->writeNewFile($path, $content);
            $this->say("Created storage/test-db/$test.php with the test accounts' passwords.");
        }
        Config::reset();
        return Config::load($this->root);
    }

    private function writeNewFile(string $path, string $content): void
    {
        $fh = @fopen($path, 'xb');   // never overwrite an existing file
        if ($fh === false) {
            throw new \RuntimeException("Could not create $path (it may already exist).");
        }
        fwrite($fh, $content);
        fclose($fh);
    }

    /**
     * Creates both accounts for 'localhost' if missing, keeps their passwords in line with the config, removes
     * their roles and default roles, sets maint rights.
     */
    private function ensureAccounts(PDO $root, array $db): void
    {
        foreach (['app', 'maint'] as $role) {
            $user = $db[$role . '_user'];
            $password = $db[$role . '_password'];
            $st = $root->prepare("SELECT COUNT(*) FROM mysql.user WHERE User = ? AND Host = 'localhost'");
            $st->execute([$user]);
            if ((int) $st->fetchColumn() === 0) {
                $root->exec("CREATE USER '$user'@'localhost' IDENTIFIED BY " . $root->quote($password));
                $this->say("Created database account '$user'.");
            } elseif (!$this->passwordWorks($db, $role)) {
                $root->exec("ALTER USER '$user'@'localhost' IDENTIFIED BY " . $root->quote($password));
                $this->say("Updated the password of '$user' to match the configuration.");
            }
        }
        $this->clearRoles($root, $db);   // before any connection as these accounts: no role is active in them
        AppRights::grantMaint($root, $db['name'], $db['maint_user']);
    }

    private function passwordWorks(array $db, string $role): bool
    {
        try {
            Database::open($db['host'], (int) $db['port'], $db[$role . '_user'], $db[$role . '_password'], null);
            return true;
        } catch (PDOException) {
            return false;
        }
    }

    private function applySchema(PDO $root, PDO $maint, string $name, array $plan): void
    {
        $available = $this->migrations();
        if ($plan['state'] === 'new' || $plan['state'] === 'empty') {
            try {
                foreach (SqlScript::split((string) file_get_contents($this->root . '/database/schema.sql')) as $stmt) {
                    $maint->exec($stmt);
                }
                foreach (SqlScript::split((string) file_get_contents($this->root . '/database/seed.sql')) as $stmt) {
                    $maint->exec($stmt);
                }
            } catch (\Throwable $e) {
                if ($plan['state'] === 'new') {   // we created it a moment ago and it holds nothing else
                    $root->exec("DROP DATABASE `$name`");
                }
                throw $e;
            }
            $recorded = $maint->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
            if ($recorded !== array_keys($available)) {
                throw new \RuntimeException('database/schema.sql does not record every migration version; the system files are inconsistent.');
            }
            $this->say('Created ' . count(self::SCHEMA_TABLES) . ' tables, ' . count(self::TRIGGERS) . ' triggers and the starting data (version ' . array_key_last($available) . ').');
            return;
        }
        if ($plan['state'] === 'upgrade') {
            if ($plan['items'] > 0) {   // no update of real data without a backup: if it cannot be made, setup stops here
                $file = (new BackupService($maint, $this->root . '/storage/backups', $this->root))->createBeforeUpgrade();
                $this->say("Backed up the {$plan['items']} item(s) and all other data first: storage/backups/$file");
            }
            foreach ($plan['pending'] as $v) {
                foreach (SqlScript::split((string) file_get_contents($available[$v])) as $stmt) {
                    $maint->exec($stmt);
                }
                $st = $maint->prepare('SELECT COUNT(*) FROM schema_migrations WHERE version = ?');
                $st->execute([$v]);
                if ((int) $st->fetchColumn() !== 1) {
                    throw new \RuntimeException("Migration $v did not record its version.");
                }
                $this->say("Applied update $v.");
            }
            return;
        }
        $this->say("Database '$name' is up to date (version {$plan['version']}).");
    }

    /** All four triggers must exist with the maintenance account as DEFINER; (re)creates any that don't. */
    private function ensureTriggers(PDO $root, PDO $maint, array $db): void
    {
        $definer = $db['maint_user'] . '@localhost';
        $statements = SqlScript::triggers((string) file_get_contents($this->root . '/database/schema.sql'));
        $current = $this->triggerDefiners($root, $db['name']);
        $fixed = [];
        foreach (self::TRIGGERS as $t) {
            if (!isset($statements[$t])) {
                throw new \RuntimeException("database/schema.sql has no CREATE TRIGGER for $t.");
            }
            if (($current[$t] ?? null) !== $definer) {
                $maint->exec("DROP TRIGGER IF EXISTS `$t`");
                $maint->exec($statements[$t]);
                $fixed[] = $t;
            }
        }
        $this->say($fixed === []
            ? "Triggers: all 4 present, owned by '{$db['maint_user']}'."
            : "Re-created trigger(s) as '{$db['maint_user']}': " . implode(', ', $fixed) . '.');
    }

    private function triggerDefiners(PDO $root, string $name): array
    {
        $st = $root->prepare('SELECT trigger_name, definer FROM information_schema.triggers WHERE trigger_schema = ?');
        $st->execute([$name]);
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private function verify(PDO $root, PDO $maint, array $db): int
    {
        $name = $db['name'];
        $problems = [];
        $this->say('Checking the installation:');

        $applied = $maint->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
        $available = array_keys($this->migrations());
        if ($applied !== $available) {
            $problems[] = 'recorded versions (' . implode(', ', $applied) . ') differ from the migrations (' . implode(', ', $available) . ')';
        }

        $st = $root->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = ? ORDER BY table_name');
        $st->execute([$name]);
        $tables = $st->fetchAll(PDO::FETCH_COLUMN);
        $missing = array_diff(self::SCHEMA_TABLES, $tables);
        if ($missing !== []) {
            $problems[] = 'missing tables: ' . implode(', ', $missing);
        }
        $unlisted = AppRights::tablesWithoutRights($root, $name);
        if ($unlisted !== []) {
            $problems[] = 'table(s) with NO rights for the daily account, because they are not on the allowlist: ' . implode(', ', $unlisted);
        }

        $definers = $this->triggerDefiners($root, $name);
        foreach (self::TRIGGERS as $t) {
            if (($definers[$t] ?? null) !== $db['maint_user'] . '@localhost') {
                $problems[] = "trigger $t is missing or not owned by {$db['maint_user']}";
            }
        }
        $extra = array_diff(array_keys($definers), self::TRIGGERS);
        if ($extra !== []) {
            $problems[] = 'unexpected trigger(s): ' . implode(', ', $extra);
        }

        $g = AppRights::actualGrants($root, $name, $db['app_user']);
        if ($g['tables'] !== AppRights::expectedAppGrants()) {
            $problems[] = "'{$db['app_user']}' rights differ from the allowlist: " . json_encode($g['tables']);
        }
        if ($g['database_wide'] !== [] || $g['other_tables'] !== 0 || $g['global'] !== 'USAGE') {
            $problems[] = "'{$db['app_user']}' has rights beyond its table grants: " . json_encode([$g['database_wide'], $g['other_tables'], $g['global']]);
        }
        $m = AppRights::actualGrants($root, $name, $db['maint_user']);
        if ($m['database_wide'] !== AppRights::expectedMaintGrants($name) || $m['tables'] !== [] || $m['other_tables'] !== 0 || $m['global'] !== 'USAGE') {
            $problems[] = "'{$db['maint_user']}' rights are not exactly its database rights: " . json_encode($m);
        }

        // Rights that could come through roles: role memberships and default roles (read as root), what each
        // account can really use in its own session (no active role, none it could switch on, only its own
        // database visible), and rights granted to PUBLIC.
        $serverWide = AppRights::anyUserDatabases($root);
        $expectedVisible = array_merge(['information_schema', $name], $serverWide);
        foreach (['app', 'maint'] as $kind) {
            $user = $db[$kind . '_user'];
            foreach (AppRights::roleProblems($root, $user) as $p) {
                $problems[] = "'$user': $p";
            }
            try {
                $as = Database::open((string) $db['host'], (int) $db['port'], $user, (string) $db[$kind . '_password'], null);
                foreach (AppRights::sessionProblems($as, $expectedVisible) as $p) {
                    $problems[] = "'$user' in its own session: $p";
                }
            } catch (PDOException $e) {
                $problems[] = "'$user' could not log in to check its own session: " . $e->getMessage();
            }
        }
        foreach ($this->publicGrants($root) as $g) {
            $problems[] = "a right granted to PUBLIC reaches every account: $g";
        }

        // Full rights check of the daily account; its rows are rolled back and the counters put back.
        $counters = $this->autoIncrements($root, $name);
        try {
            $results = AppRights::check(Database::connect($db, 'app'), $tables);
        } catch (\Throwable $e) {
            $results = ['rights check of the daily account' => [false, $e->getMessage()]];
        } finally {
            $this->restoreAutoIncrements($root, $maint, $name, $counters);
        }
        foreach ($results as $label => [$ok, $detail]) {
            $this->say(($ok ? '  ok    ' : '  FAIL  ') . $label);
            if (!$ok) {
                $problems[] = "$label: $detail";
            }
        }

        // Server-wide grants to "any user" (User = '') reach every account, ours included. XAMPP ships
        // such grants for the 'test' databases. Not part of RENCILLE and not reaching its data: warn only.
        $anyUser = $root->query("SELECT Db FROM mysql.db WHERE User = '' ORDER BY Db")->fetchAll(PDO::FETCH_COLUMN);
        if ($anyUser !== []) {
            $this->say('');
            $this->say("WARNING: this database server's default settings let EVERY account, including '{$db['app_user']}' and '{$db['maint_user']}',");
            $this->say('         use these other database(s): ' . implode(', ', $anyUser) . '. This comes from the XAMPP defaults, not from RENCILLE,');
            $this->say("         and does not reach RENCILLE's data. README.md ('Server-wide test databases') explains how to close it.");
        }

        if ($problems !== []) {
            $this->say('');
            $this->say('PROBLEMS FOUND:');
            foreach ($problems as $p) {
                $this->say('  - ' . $p);
            }
            return 2;
        }
        $this->say('  ok    version ' . end($applied) . ', ' . count($tables) . ' tables, 4 triggers owned by ' . $db['maint_user']);
        $this->say('  ok    account rights exactly as designed');
        $this->say('  ok    no roles, no default roles, no rights granted to PUBLIC; each account sees only information_schema and ' . $name
            . ($serverWide !== [] ? ' (and the server-wide ' . implode(', ', $serverWide) . ', see the warning above)' : ''));
        $this->say('');
        $this->say("READY: database '$name' is installed and verified.");
        return 0;
    }

    public static function autoIncrements(PDO $root, string $name): array
    {
        $st = $root->prepare('SELECT table_name, auto_increment FROM information_schema.tables WHERE table_schema = ? AND auto_increment IS NOT NULL');
        $st->execute([$name]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** Puts back counters advanced by rolled-back test rows (InnoDB never lowers them below max(id)+1). */
    public static function restoreAutoIncrements(PDO $root, PDO $maint, string $name, array $before): void
    {
        foreach (self::autoIncrements($root, $name) as $table => $value) {
            if (isset($before[$table]) && $value !== $before[$table]) {
                $maint->exec("ALTER TABLE `$table` AUTO_INCREMENT = " . $before[$table]);
            }
        }
    }

    private function say(string $line): void
    {
        ($this->out)($line);
    }
}
