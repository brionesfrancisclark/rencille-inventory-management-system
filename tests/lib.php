<?php
declare(strict_types=1);

/*
 * Shared helpers for the automated tests.
 *
 * SAFETY RULE: tests delete ONLY what the current test run CREATED - proven, not assumed.
 * Every database, account, file or folder a test is about to create is first CLAIMED in the run's
 * registry (tests/results/runs/<run>/registry.json, named by RENCILLE_TEST_REGISTRY). A claim is
 * refused when something with that name already exists and is not registered by this run (a name
 * collision): then nothing is registered and nothing is deleted. When the run then creates the
 * resource, it records the resource's IDENTITY (a creation record, see TestRun). Cleanup removes a
 * registered resource only if its identity still equals one the run recorded; a name that merely
 * looks like a test name, or is merely listed in registry.json, is never deleted.
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\Database;

// A name collision ends any test script with exit code 3 and its explanation; nothing is deleted.
set_exception_handler(static function (Throwable $e): void {
    echo "\n", $e instanceof TestCollision ? '' : 'ERROR: ', $e->getMessage(), "\n";
    exit($e instanceof TestCollision ? 3 : 1);
});

const TEST_NAME_REGEX = '/^rencille_test(_[a-z0-9]+)*$/';

/** Every database the Phase 2 suites may create; the gate claims them all before any suite runs. */
const PLANNED_TEST_DATABASES = [
    'rencille_test', 'rencille_test_x', 'rencille_test_y', 'rencille_test_cfg', 'rencille_test_mut',
    'rencille_test_inner', 'rencille_test_decoy', 'rencille_test_acct', 'rencille_test_file', 'rencille_test_forge', 'rencille_test_own',
    'rencille_test_rx',
];
/** Extra accounts some suites create (on other hosts, or not made by the installer). */
const PLANNED_TEST_ACCOUNTS = ['rencille_test_app@%', 'rencille_test_other@%', 'rencille_test_member@localhost'];
/** Roles suite A creates (a role named like the test database's daily account included). */
const PLANNED_TEST_ROLES = ['rencille_test_role_a', 'rencille_test_role_b', 'rencille_test_role_m', 'rencille_test_role_n', 'rencille_test_app'];

final class T
{
    public static int $pass = 0;
    public static int $fail = 0;

    public static function section(string $title): void
    {
        echo "\n== $title\n";
    }

    public static function check(bool $ok, string $what, string $detail = ''): bool
    {
        $ok ? self::$pass++ : self::$fail++;
        echo ($ok ? '  ok    ' : '  FAIL  ') . $what . ($ok || $detail === '' ? '' : "\n          -- " . $detail) . "\n";
        return $ok;
    }

    public static function done(): never
    {
        echo "\nPASSED " . self::$pass . '  FAILED ' . self::$fail . "\n";
        exit(self::$fail > 0 ? 1 : 0);
    }
}

final class TestCollision extends RuntimeException
{
}

/** A registry or an entry in it cannot be trusted, or ownership of a resource cannot be proven. Nothing is removed. */
final class RegistryRefused extends RuntimeException
{
}

/**
 * The registry of resources created by one test run. Resource = [type, key]:
 *   ['database', 'rencille_test'], ['account', 'rencille_test_app@localhost'], ['role', 'rencille_test_role_x'],
 *   ['file', '<absolute path>'], ['dir', '<absolute path>'].
 *
 * A run first CLAIMS a name (refused if something with that name already exists), then CREATES the
 * resource and appends a CREATION RECORD holding the resource's identity at that moment, read from the
 * disk or the server:
 *   file, folder   its NTFS file ID (volume serial number + 64-bit file ID, which includes a reuse counter)
 *   database       the NTFS file ID of its folder in the MariaDB data directory
 *   account        a SHA-256 hash of its authentication data (plugin + password hash; the run's accounts
 *                  always get a random password)
 *   role           a SHA-256 hash of its MARKER. A role has no password, so createRole() gives each role a
 *                  privilege on a database with a random name that exists nowhere. Another role with the same
 *                  name (one that existed before, or replaced the run's own) has no such marker.
 * Creation records are written only by the code that made the resource:
 *   - createFile / createDir / createDatabase / createAccount / createRole create EXCLUSIVELY (a file opened
 *     in 'x' mode, mkdir, CREATE DATABASE, CREATE USER, CREATE ROLE - each fails if the name exists) and
 *     record what they made;
 *   - observe() runs another program (the installer) and records a resource only if it was ABSENT right
 *     before, EXISTS right after, and the program itself reports creating it.
 *
 * Being listed in registry.json is NOT enough to be deleted. Before anything is removed, for every
 * entry (one failure stops the whole operation, and nothing is removed):
 *   1. INTEGRITY: every record (header, claims, creation records, closing record) carries an HMAC-SHA256
 *      signature made with the run's own random key (registry.key, next to registry.json). A record
 *      added, changed or copied by hand - or from another run - fails the check.
 *   2. OWNERSHIP, by identity and never by a time: the resource's identity NOW must equal one the run
 *      recorded when it created it. A resource that existed before, or that replaced the run's own one,
 *      has a different identity however its times look (times have 1-second steps; a write changes the
 *      modification time; Windows "file-name tunneling" gives a file re-created within 15 s of a deletion
 *      the old file's creation time). Where the identity cannot be read reliably - not a local NTFS
 *      drive, a link or junction, an account without a password, a role without its marker, a database
 *      server on another computer - ownership is not proven, and nothing is removed.
 */
final class TestRun
{
    public const ENV = 'RENCILLE_TEST_REGISTRY';
    public const FORMAT = 3;
    /** Removal order too: databases, accounts, roles, files, folders. */
    private const TYPES = ['database', 'account', 'role', 'file', 'dir'];
    /** A role's identity marker: a privilege on a database named this + 32 random hex digits (never created). */
    public const ROLE_MARKER = 'rencille_test_mark_';

    /** @var array<string, array{0: string, 1: string}> drive letter => [file system, drive type], per process */
    private static array $drives = [];
    /** @var null|callable(string): array{0: string, 1: string} TESTS ONLY, in-process: what the drive check is told */
    private static $driveAnswerForTests = null;

    /** Creates a new, empty, signed registry (and its key) in $dir, which must not exist yet. Returns the registry path. */
    public static function create(string $dir): string
    {
        $dir = norm_path($dir);
        if (file_exists($dir)) {
            throw new RuntimeException("$dir already exists");
        }
        mkdir($dir, 0777, true);
        $key = bin2hex(random_bytes(32));
        self::writeNew("$dir/registry.key", $key);
        $run = basename($dir);
        $created = self::now();
        $data = ['format' => self::FORMAT, 'run' => $run, 'created' => $created, 'mac' => self::mac($key, ['header', $run, $created]),
            'resources' => [], 'births' => [], 'closed' => null];
        self::writeNew("$dir/registry.json", (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return "$dir/registry.json";
    }

    /** The current run's registry (from RENCILLE_TEST_REGISTRY). */
    public static function path(): string
    {
        $p = getenv(self::ENV);
        if ($p === false || $p === '' || !is_file($p)) {
            throw new RuntimeException('No test-run registry. Run the tests with tests/run-phase2.sh (it sets ' . self::ENV . ').');
        }
        return norm_path($p);
    }

    /** The registry's claims, after verifying every signature. @return list<array{type: string, key: string, claimed: string}> */
    public static function resources(string $path): array
    {
        return self::load($path)['resources'];
    }

    /** The registry's creation records, after verifying every signature. @return list<array{type: string, key: string, evidence: string}> */
    public static function creations(string $path): array
    {
        return self::load($path)['births'];
    }

    public static function isRegistered(string $path, string $type, string $key): bool
    {
        foreach (self::resources($path) as $r) {
            if ($r['type'] === $type && $r['key'] === $key) {
                return true;
            }
        }
        return false;
    }

    public static function isClosed(string $path): bool
    {
        return self::load($path)['closed'] !== null;
    }

    /**
     * Claims resources for the run, ALL OR NOTHING. Already registered = fine (idempotent). Existing but
     * not registered = name collision: nothing is registered, nothing is deleted, TestCollision is thrown.
     */
    public static function claim(?PDO $root, array $resources, ?string $path = null): void
    {
        $path ??= self::path();
        self::update($path, static function (array $data, string $key) use ($root, $resources): array {
            if ($data['closed'] !== null) {
                throw new RuntimeException('this test run is closed; start a new run to claim more names');
            }
            $have = [];
            foreach ($data['resources'] as $r) {
                $have[$r['type'] . "\0" . $r['key']] = true;
            }
            $new = [];
            $collisions = [];
            $roots = self::roots($data['resources']);
            foreach ($resources as [$type, $name]) {
                $name = self::validate($type, $name, $roots);
                $id = "$type\0$name";
                if (isset($have[$id]) || isset($new[$id])) {
                    continue;
                }
                if (self::exists($root, $type, $name)) {
                    $collisions[] = "$type $name";
                    continue;
                }
                $new[$id] = self::entry($key, $data['run'], $type, $name, self::now(), self::caller());
            }
            if ($collisions !== []) {
                throw new TestCollision("NAME COLLISION - already exists and was not created by this test run:\n  - "
                    . implode("\n  - ", $collisions)
                    . "\nNothing was registered and nothing was deleted. These may belong to someone else: rename or remove them yourself, then run the tests again.");
            }
            $data['resources'] = array_merge($data['resources'], array_values($new));
            return $data;
        });
    }

    /** Seals a finished run: afterwards it claims nothing and records nothing more (its cleanup still works). */
    public static function close(?string $path = null): void
    {
        $path ??= self::path();
        self::update($path, static function (array $data, string $key): array {
            if ($data['closed'] === null) {
                $at = self::now();
                $data['closed'] = ['at' => $at, 'mac' => self::mac($key, ['closed', $data['run'], $at])];
            }
            return $data;
        });
    }

    // ---------------------------------------------------------------------------------- creating resources
    // Each claims the name in every given registry (default: the current run), creates the resource
    // EXCLUSIVELY, and records its identity in every given registry. A name that something else took after
    // the claim is a collision: nothing is created or recorded.

    /** A NEW file with $content. */
    public static function createFile(string $file, string $content, ?array $paths = null): string
    {
        $paths = self::registries($paths);
        $key = self::claimAll(null, 'file', $file, $paths);
        self::assertTrustedFolder(dirname($key));
        $fh = @fopen($key, 'xb');   // exclusive: fails if anything exists at the path
        if ($fh === false) {
            throw self::taken('file', $key);
        }
        fwrite($fh, $content);
        $made = fstat($fh);   // the identity of exactly the file this handle created
        fclose($fh);
        self::recordCreated($paths, null, 'file', $key, $made === false ? null : 'ntfs:' . $made['dev'] . ':' . $made['ino']);
        return $key;
    }

    /** A NEW, empty folder. */
    public static function createDir(string $dir, ?array $paths = null): string
    {
        $paths = self::registries($paths);
        $key = self::claimAll(null, 'dir', $dir, $paths);
        self::assertTrustedFolder(dirname($key));
        if (!@mkdir($key)) {   // fails if anything exists at the path
            throw self::taken('dir', $key);
        }
        self::recordCreated($paths, null, 'dir', $key);
        return $key;
    }

    /** A NEW, empty database. */
    public static function createDatabase(PDO $root, string $name, string $charset = 'utf8mb4', string $collation = 'utf8mb4_unicode_ci', ?array $paths = null): string
    {
        $paths = self::registries($paths);
        $key = self::claimAll($root, 'database', $name, $paths);
        if (!preg_match('/^[a-z0-9_]+$/', $charset) || !preg_match('/^[a-z0-9_]+$/', $collation)) {
            throw new InvalidArgumentException("bad character set or collation: $charset $collation");
        }
        $problem = self::dataDirProblem($root);
        if ($problem !== null) {
            throw new RegistryRefused("refusing to create database $key: $problem, so this run could never prove that it created it. Nothing was created.");
        }
        try {
            $root->exec("CREATE DATABASE `$key` CHARACTER SET $charset COLLATE $collation");   // fails if it exists
        } catch (PDOException $e) {
            throw ($e->errorInfo[1] ?? 0) === 1007 ? self::taken('database', $key) : $e;
        }
        self::recordCreated($paths, $root, 'database', $key);
        return $key;
    }

    /** A NEW account with a random password (returned); its password hash is what identifies it. */
    public static function createAccount(PDO $root, string $account, ?array $paths = null): string
    {
        $paths = self::registries($paths);
        $key = self::claimAll($root, 'account', $account, $paths);
        $at = strrpos($key, '@');
        $password = bin2hex(random_bytes(16));
        try {
            $root->exec('CREATE USER ' . $root->quote(substr($key, 0, $at)) . '@' . $root->quote(substr($key, $at + 1))
                . ' IDENTIFIED BY ' . $root->quote($password));   // fails if it exists
        } catch (PDOException $e) {
            throw ($e->errorInfo[1] ?? 0) === 1396 ? self::taken('account', $key) : $e;
        }
        self::recordCreated($paths, $root, 'account', $key);
        return $password;
    }

    /**
     * A NEW role with no privileges except its identity MARKER: SELECT on a database named ROLE_MARKER + 32
     * random hex digits, which exists nowhere. A role has no password; the marker is what tells it apart from
     * another role with the same name. The registry keeps only the marker's hash.
     */
    public static function createRole(PDO $root, string $role, ?array $paths = null): string
    {
        $paths = self::registries($paths);
        $key = self::claimAll($root, 'role', $role, $paths);
        try {
            $root->exec("CREATE ROLE `$key`");   // fails if it exists
        } catch (PDOException $e) {
            throw ($e->errorInfo[1] ?? 0) === 1396 ? self::taken('role', $key) : $e;
        }
        $marker = self::ROLE_MARKER . bin2hex(random_bytes(16));
        try {
            $root->exec("GRANT SELECT ON `$marker`.* TO `$key`");
            self::recordCreated($paths, $root, 'role', $key, 'role:' . hash('sha256', $marker));
        } catch (Throwable $e) {
            // Not recorded: the role must not stay behind unproven. Removed again only if its one marker is the
            // one this call just generated (known only to this process), i.e. it is the role created above.
            $st = $root->prepare("SELECT Db FROM mysql.db WHERE User = ? AND Host = '' AND Db LIKE ?");
            $st->execute([$key, str_replace('_', '\\_', self::ROLE_MARKER) . '%']);
            if ($st->fetchAll(PDO::FETCH_COLUMN) === [$marker]) {
                $root->exec("DROP ROLE `$key`");
            }
            throw $e;
        }
        return $key;
    }

    /**
     * Runs $action - another program this run starts, such as the installer - and records a listed
     * resource as created by the run only if it was ABSENT right before, EXISTS right after, and
     * $reported($type, $key, $result) confirms that the program itself created it (the installer creates
     * with plain CREATE statements and exclusive file creation, which fail on an existing name, and reports
     * each creation). A listed resource that exists BEFORE the program runs must already be proven to be
     * the run's own (else the program is not run), and must keep its identity. Returns $action's result.
     */
    public static function observe(?PDO $root, array $resources, callable $action, callable $reported, ?array $paths = null): mixed
    {
        $paths = self::registries($paths);
        $list = [];
        foreach ($resources as [$type, $name]) {
            $list[] = [$type, self::claimAll($root, $type, $name, $paths)];
        }
        $before = [];
        foreach ($list as [$type, $key]) {
            if (self::exists($root, $type, $key)) {   // there before the program runs: must already be this run's
                foreach ($paths as $p) {
                    $problem = self::ownershipProblem($root, $type, $key, self::load($p));
                    if ($problem !== null) {
                        throw new RegistryRefused("REFUSING TO RUN the program: $problem. Nothing was run, recorded or deleted.");
                    }
                }
                $before["$type\0$key"] = self::identity($root, $type, $key);
            }
        }
        $result = $action();
        $problems = [];
        foreach ($list as [$type, $key]) {
            $exists = self::exists($root, $type, $key);
            if (isset($before["$type\0$key"])) {
                if ($exists && self::identityOrProblem($root, $type, $key)[0] !== $before["$type\0$key"]) {
                    $problems[] = "$type $key was replaced while the program ran; the new one is not recorded as this run's";
                }
                continue;
            }
            if (!$exists) {
                continue;
            }
            if (!$reported($type, $key, $result)) {
                $problems[] = "$type $key appeared while the program ran, but the program did not report creating it - not recorded as this run's";
                continue;
            }
            try {
                self::recordCreated($paths, $root, $type, $key);
            } catch (RuntimeException $e) {
                $problems[] = $e->getMessage();
            }
        }
        if ($problems !== []) {
            throw new RegistryRefused("CREATION NOT PROVEN:\n  - " . implode("\n  - ", $problems) . "\nNothing more was recorded and nothing was deleted.");
        }
        return $result;
    }

    /**
     * The identity of an existing resource, as its creation record holds it. Throws RegistryRefused when it
     * cannot be read reliably.
     */
    public static function identity(?PDO $root, string $type, string $key): string
    {
        [$id, $why] = self::identityOrProblem($root, $type, $key);
        if ($id === null) {
            throw new RegistryRefused("the identity of $type $key cannot be read reliably: $why");
        }
        return $id;
    }

    /**
     * TESTS ONLY: appends a correctly signed claim WITHOUT any name, path or existence check - what someone
     * holding the run's key could do. Used to prove that the path and ownership checks stand on their own.
     */
    public static function signUncheckedForTests(string $path, string $type, string $name, ?string $claimed = null): void
    {
        self::update($path, static function (array $data, string $key) use ($type, $name, $claimed): array {
            $data['resources'][] = self::entry($key, $data['run'], $type, $name, $claimed ?? self::now(), 'signed-unchecked (test)');
            return $data;
        });
    }

    /** TESTS ONLY: appends a correctly signed creation record WITHOUT any check (what a key holder could write). */
    public static function signCreationUncheckedForTests(string $path, string $type, string $name, string $evidence): void
    {
        self::update($path, static function (array $data, string $key) use ($type, $name, $evidence): array {
            $data['births'][] = self::birth($key, $data['run'], $type, $name, $evidence, 'signed-unchecked (test)');
            return $data;
        });
    }

    /**
     * TESTS ONLY, in-process: makes the drive check see $answer(letter) = [file system, drive type] instead
     * of asking Windows (null = ask Windows again). Used to prove that other drives are refused.
     */
    public static function useDriveAnswerForTests(?callable $answer): void
    {
        self::$driveAnswerForTests = $answer;
        self::$drives = [];
    }

    /**
     * Removes the given resources. Before ANYTHING is removed: the registry's signatures are verified,
     * every resource must be registered with a valid name/path, and every existing one must be proven - by
     * its identity - to be one this run created. One failure = nothing removed.
     */
    public static function release(?PDO $root, array $resources, ?string $path = null): array
    {
        $path ??= self::path();
        $data = self::load($path);
        $roots = self::roots($data['resources']);
        $entries = [];
        foreach ($data['resources'] as $r) {
            $entries[$r['type'] . "\0" . $r['key']] = $r;
        }
        $checked = [];
        foreach ($resources as [$type, $name]) {
            $name = self::validate($type, $name, $roots);
            if (!isset($entries["$type\0$name"])) {
                throw new RuntimeException("refusing to remove $type $name: it is not registered by this test run");
            }
            $checked[] = [$type, $name];
        }
        $problems = [];
        foreach ($checked as [$type, $name]) {
            if (self::exists($root, $type, $name)) {
                $problem = self::ownershipProblem($root, $type, $name, $data);
                if ($problem !== null) {
                    $problems[] = $problem;
                }
            }
        }
        if ($problems !== []) {
            throw new RegistryRefused("OWNERSHIP NOT PROVEN - refusing the whole operation:\n  - " . implode("\n  - ", $problems) . "\nNothing was removed.");
        }
        $removed = [];
        foreach (self::ordered($checked) as [$type, $name]) {
            if (self::exists($root, $type, $name)) {
                $problem = self::ownershipProblem($root, $type, $name, $data);   // again, right before removing it
                if ($problem !== null) {
                    throw new RegistryRefused("OWNERSHIP NOT PROVEN - stopped: $problem\n"
                        . ($removed === [] ? 'Nothing was removed.' : 'Removed before this: ' . implode(', ', $removed)));
                }
                self::remove($root, $type, $name, $path);
                $removed[] = "$type $name";
            }
        }
        return $removed;
    }

    /** Removes every resource registered by the run that still exists (optionally skipping some types). */
    public static function cleanup(?PDO $root, ?string $path = null, array $skipTypes = []): array
    {
        $path ??= self::path();
        $all = array_map(static fn(array $r): array => [$r['type'], $r['key']], self::resources($path));
        $all = array_values(array_filter($all, static fn(array $r): bool => !in_array($r[0], $skipTypes, true)));
        return self::release($root, $all, $path);
    }

    /** Registered resources that still exist ("type key" strings); the registry is verified first. */
    public static function remaining(?PDO $root, ?string $path = null): array
    {
        $path ??= self::path();
        $left = [];
        foreach (self::resources($path) as $r) {
            if (self::exists($root, $r['type'], $r['key'])) {
                $left[] = $r['type'] . ' ' . $r['key'];
            }
        }
        return $left;
    }

    // ---------------------------------------------------------------------------------- ownership helpers

    /** Why the existing resource [$type, $key] cannot be proven to be one this run created; null = proven. */
    private static function ownershipProblem(?PDO $root, string $type, string $key, array $data): ?string
    {
        [$now, $why] = self::identityOrProblem($root, $type, $key);
        if ($now === null) {
            return "$type $key: its identity cannot be read reliably ($why), so it cannot be proven to be this run's";
        }
        $known = [];
        foreach ($data['births'] as $b) {
            if ($b['type'] === $type && $b['key'] === $key) {
                $known[$b['evidence']] = true;
            }
        }
        if (isset($known[$now])) {
            return null;   // proven: this is a resource the run itself created
        }
        return $known === []
            ? "$type $key: this run has no record of creating it (it existed before, or something else made it)"
            : "$type $key: it is not the $type this run created (it is $now; this run recorded " . implode(', ', array_keys($known)) . ') - it was replaced, or never was this run\'s';
    }

    /**
     * [identity, null] or [null, why it cannot be read reliably]. Never uses a time: only the NTFS file ID of
     * the file, folder or database folder (on a local NTFS drive, not a link or junction), or the account's
     * authentication data.
     */
    private static function identityOrProblem(?PDO $root, string $type, string $key): array
    {
        clearstatcache();
        switch ($type) {
            case 'database':
                $problem = self::dataDirProblem(self::need($root));
                if ($problem !== null) {
                    return [null, $problem];
                }
                $folder = norm_path((string) realpath((string) self::need($root)->query('SELECT @@datadir')->fetchColumn())) . '/' . $key;
                if (!is_file("$folder/db.opt")) {
                    return [null, "its folder in the MariaDB data directory ($folder) cannot be found"];
                }
                [$id, $why] = self::identityOrProblem(null, 'dir', $folder);
                return $id === null ? [null, "its folder in the MariaDB data directory: $why"] : [$id, null];
            case 'account':
                $at = strrpos($key, '@');
                $st = self::need($root)->prepare("SELECT JSON_VALUE(Priv, '$.plugin'), JSON_VALUE(Priv, '$.authentication_string') FROM mysql.global_priv WHERE User = ? AND Host = ?");
                $st->execute([substr($key, 0, $at), substr($key, $at + 1)]);
                $row = $st->fetch(PDO::FETCH_NUM);
                if ($row === false) {
                    return [null, 'it cannot be read from mysql.global_priv'];
                }
                [$plugin, $auth] = [(string) $row[0], (string) $row[1]];
                if ((string) $auth === '') {
                    return [null, 'it has no password, so nothing tells this account apart from another one with the same name'];
                }
                return ['auth:' . hash('sha256', $plugin . "\0" . $auth), null];
            case 'role':
                $r = self::need($root);
                $st = $r->prepare("SELECT JSON_EXTRACT(Priv, '$.is_role') FROM mysql.global_priv WHERE User = ? AND Host = ''");   // JSON true
                $st->execute([$key]);
                if ($st->fetchColumn() !== 'true') {
                    return [null, 'it is not a role, or it cannot be read from mysql.global_priv'];
                }
                $st = $r->prepare("SELECT Db FROM mysql.db WHERE User = ? AND Host = '' AND Db LIKE ?");
                $st->execute([$key, str_replace('_', '\\_', self::ROLE_MARKER) . '%']);
                $marks = array_values(array_filter($st->fetchAll(PDO::FETCH_COLUMN),
                    static fn(string $db): bool => preg_match('/^' . self::ROLE_MARKER . '[0-9a-f]{32}$/', $db) === 1));
                if (count($marks) !== 1) {
                    return [null, 'it has no identity marker (a role has no password, and every role this run creates gets a privilege on a randomly named database), so nothing tells it apart from another role with the same name'];
                }
                return ['role:' . hash('sha256', $marks[0]), null];
            default:   // file, dir
                $real = realpath($key);
                if ($real === false || !self::samePath($real, $key)) {
                    return [null, 'it is a link or junction, or its path does not lead to itself'];
                }
                $st = @lstat($key);
                if ($st === false) {
                    return [null, 'it cannot be read'];
                }
                if (($st['mode'] & 0170000) !== ($type === 'file' ? 0100000 : 0040000)) {
                    return [null, 'it is not a plain ' . ($type === 'file' ? 'file' : 'folder') . ' (a link, a junction or something else)'];
                }
                if ((int) $st['ino'] === 0 || (int) $st['dev'] === 0) {
                    return [null, 'the operating system reports no file ID for it'];
                }
                $problem = self::driveProblem($key, (int) $st['dev']);
                return $problem === null ? ['ntfs:' . $st['dev'] . ':' . $st['ino'], null] : [null, $problem];
        }
    }

    /** Null if the path is on a local NTFS drive (where file IDs are unique and never reused), else why not. */
    private static function driveProblem(string $path, int $dev): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return 'file IDs are only verified on Windows with NTFS';
        }
        if (!preg_match('#^([A-Za-z]):[\\\\/]#', $path, $m)) {
            return 'it is not on a drive letter';
        }
        $letter = strtoupper($m[1]);
        $driveRoot = @stat("$letter:/");
        if ($driveRoot === false || (int) $driveRoot['dev'] !== $dev) {
            return "it is not on drive $letter: itself (another volume is mounted in its path)";
        }
        [$fs, $kind] = self::$driveAnswerForTests !== null ? (self::$driveAnswerForTests)($letter) : self::driveInfo($letter);
        if ($fs !== 'NTFS' || $kind !== 'Fixed') {
            return "drive $letter: is $fs ($kind); only a local NTFS drive gives file IDs that are never reused";
        }
        return null;
    }

    /** [file system, drive type] of a drive letter, asked from Windows once per process. */
    private static function driveInfo(string $letter): array
    {
        if (!isset(self::$drives[$letter])) {
            [$rc, $out] = run_cmd(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command',
                "\$d = [System.IO.DriveInfo]::new('$letter'); \$d.DriveFormat + '|' + \$d.DriveType"]);
            $parts = explode('|', trim($out));
            self::$drives[$letter] = $rc === 0 && count($parts) === 2 ? [$parts[0], $parts[1]] : ['unknown', 'unknown'];
        }
        return self::$drives[$letter];
    }

    /** Null if the database server's data directory can be checked from here (same computer, local NTFS drive). */
    private static function dataDirProblem(PDO $root): ?string
    {
        $host = (string) $root->query('SELECT @@hostname')->fetchColumn();
        if (strcasecmp($host, (string) gethostname()) !== 0) {
            return "the database server runs on another computer ($host), so its data directory cannot be checked here";
        }
        $dir = realpath((string) $root->query('SELECT @@datadir')->fetchColumn());
        $st = $dir === false ? false : @stat($dir);
        if ($st === false) {
            return "the database server's data directory cannot be read from here";
        }
        return self::driveProblem($dir, (int) $st['dev']);
    }

    /** Refuses to create anything in $folder when nothing created there could later be proven to be this run's. */
    private static function assertTrustedFolder(string $folder): void
    {
        $st = @stat($folder);
        $problem = $st === false ? 'it cannot be read' : self::driveProblem($folder, (int) $st['dev']);
        if ($problem !== null) {
            throw new RegistryRefused("refusing to create anything in $folder: $problem, so this run could never prove that it created it. Nothing was created.");
        }
    }

    /** Reads the identity of a resource this code has just created and appends a signed creation record to each registry. */
    private static function recordCreated(array $paths, ?PDO $root, string $type, string $key, ?string $made = null): void
    {
        $identity = self::identity($root, $type, $key);
        if ($made !== null && $made !== $identity) {
            throw new RegistryRefused("$type $key is not the one just created (it was replaced at once). Nothing was recorded.");
        }
        foreach ($paths as $path) {
            self::update($path, static function (array $data, string $k) use ($type, $key, $identity): array {
                if ($data['closed'] !== null) {
                    throw new RuntimeException('this test run is closed; it records nothing more');
                }
                $claimed = false;
                foreach ($data['resources'] as $r) {
                    $claimed = $claimed || ($r['type'] === $type && $r['key'] === $key);
                }
                if (!$claimed) {
                    throw new RuntimeException("$type $key is not claimed by this run");
                }
                $data['births'][] = self::birth($k, $data['run'], $type, $key, $identity, self::caller());
                return $data;
            });
        }
    }

    /** Claims [$type, $name] in every registry (refused on a name collision); returns its normalised key. */
    private static function claimAll(?PDO $root, string $type, string $name, array $paths): string
    {
        foreach ($paths as $p) {
            self::claim($root, [[$type, $name]], $p);
        }
        return $type === 'file' || $type === 'dir' ? self::cleanPath($name) : $name;
    }

    private static function registries(?array $paths): array
    {
        $paths = $paths === null ? [self::path()] : array_values(array_map('norm_path', $paths));
        if ($paths === []) {
            throw new InvalidArgumentException('no registry given');
        }
        return $paths;
    }

    private static function taken(string $type, string $key): TestCollision
    {
        return new TestCollision("NAME COLLISION - $type $key already exists, although this run claimed the name while it was free: something "
            . 'else made it. Nothing was created, recorded or deleted.');
    }

    // ---------------------------------------------------------------------------------- integrity helpers

    private static function now(): string
    {
        return sprintf('%.6F', microtime(true));
    }

    private static function caller(): string
    {
        return basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'php'));
    }

    private static function mac(string $key, array $parts): string
    {
        return hash_hmac('sha256', (string) json_encode($parts, JSON_UNESCAPED_SLASHES), $key);
    }

    private static function entry(string $key, string $run, string $type, string $name, string $claimed, string $by): array
    {
        return ['type' => $type, 'key' => $name, 'claimed' => $claimed, 'by' => $by, 'mac' => self::mac($key, ['entry', $run, $type, $name, $claimed])];
    }

    private static function birth(string $key, string $run, string $type, string $name, string $evidence, string $by): array
    {
        $at = self::now();
        return ['type' => $type, 'key' => $name, 'evidence' => $evidence, 'at' => $at, 'by' => $by,
            'mac' => self::mac($key, ['birth', $run, $type, $name, $evidence, $at])];
    }

    private static function keyFor(string $path): string
    {
        $file = dirname($path) . '/registry.key';
        $key = is_file($file) ? trim((string) file_get_contents($file)) : '';
        if (!preg_match('/^[0-9a-f]{64}$/', $key)) {
            throw new RegistryRefused("REGISTRY REFUSED - the run's key file is missing or damaged ($file), so no entry can be verified. Nothing was removed.");
        }
        return $key;
    }

    private static function load(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException("registry not found: $path");
        }
        return self::verify(json_decode((string) file_get_contents($path), true), $path);
    }

    /** Checks the structure and every signature; returns the data or throws RegistryRefused. */
    private static function verify(mixed $data, string $path): array
    {
        $refuse = static fn(string $why): RegistryRefused => new RegistryRefused("REGISTRY REFUSED - $why ($path). Nothing was removed.");
        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT || !is_string($data['run'] ?? null) || !is_string($data['created'] ?? null)
            || !is_string($data['mac'] ?? null) || !is_array($data['resources'] ?? null) || !is_array($data['births'] ?? null) || !array_key_exists('closed', $data)) {
            throw $refuse('not a signed test-run registry (format ' . self::FORMAT . ')' . (is_array($data) && ($data['format'] ?? null) === 2
                ? '; a format 2 registry holds no creation records, so it can never prove that its run created anything - remove its leftovers by hand' : ''));
        }
        $key = self::keyFor($path);
        if (!hash_equals(self::mac($key, ['header', $data['run'], $data['created']]), $data['mac'])) {
            throw $refuse("its header signature does not match the run's key: the registry or its key file was changed or swapped");
        }
        $seen = [];
        foreach ($data['resources'] as $i => $r) {
            $n = $i + 1;
            if (!is_array($r) || !is_string($r['type'] ?? null) || !is_string($r['key'] ?? null) || !is_string($r['claimed'] ?? null) || !is_string($r['mac'] ?? null)
                || !preg_match('/^\d+\.\d{6}$/', $r['claimed'])) {
                throw $refuse("entry #$n is incomplete or malformed");
            }
            if (!hash_equals(self::mac($key, ['entry', $data['run'], $r['type'], $r['key'], $r['claimed']]), $r['mac'])) {
                throw $refuse("entry #$n ({$r['type']} {$r['key']}) has no valid signature: it was added or changed by hand, or copied from another run");
            }
            $id = $r['type'] . "\0" . $r['key'];
            if (isset($seen[$id])) {
                throw $refuse("entry #$n ({$r['type']} {$r['key']}) is listed twice");
            }
            $seen[$id] = true;
        }
        $seenBirths = [];
        foreach ($data['births'] as $i => $b) {
            $n = $i + 1;
            if (!is_array($b) || !is_string($b['type'] ?? null) || !is_string($b['key'] ?? null) || !is_string($b['evidence'] ?? null)
                || !is_string($b['at'] ?? null) || !is_string($b['mac'] ?? null)) {
                throw $refuse("creation record #$n is incomplete or malformed");
            }
            if (!hash_equals(self::mac($key, ['birth', $data['run'], $b['type'], $b['key'], $b['evidence'], $b['at']]), $b['mac'])) {
                throw $refuse("creation record #$n ({$b['type']} {$b['key']}) has no valid signature: it was added or changed by hand, or copied from another run");
            }
            if (!isset($seen[$b['type'] . "\0" . $b['key']])) {
                throw $refuse("creation record #$n ({$b['type']} {$b['key']}) is for a name this run never claimed");
            }
            if (isset($seenBirths[$b['mac']])) {
                throw $refuse("creation record #$n ({$b['type']} {$b['key']}) is listed twice");
            }
            $seenBirths[$b['mac']] = true;
        }
        if ($data['closed'] !== null) {
            $c = $data['closed'];
            if (!is_array($c) || !is_string($c['at'] ?? null) || !is_string($c['mac'] ?? null)
                || !hash_equals(self::mac($key, ['closed', $data['run'], $c['at']]), $c['mac'])) {
                throw $refuse('its closing record has no valid signature');
            }
        }
        return $data;
    }

    /** Read-verify-modify-write under an exclusive lock (the file is read through the locked handle). */
    private static function update(string $path, callable $change): void
    {
        $fh = fopen($path, 'r+');
        if ($fh === false) {
            throw new RuntimeException("cannot open $path");
        }
        flock($fh, LOCK_EX);
        try {
            $data = self::verify(json_decode((string) stream_get_contents($fh), true), $path);
            $data = $change($data, self::keyFor($path));
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private static function writeNew(string $file, string $content): void
    {
        $fh = @fopen($file, 'xb');
        if ($fh === false) {
            throw new RuntimeException("$file already exists");
        }
        fwrite($fh, $content);
        fclose($fh);
    }

    /**
     * The project folders a test credential file or web probe may live in: this project, and project
     * copies that are temporary folders registered by the same run (suites A and D work inside such copies).
     */
    private static function roots(array $resources): array
    {
        $roots = [self::cleanPath(APP_ROOT)];
        foreach ($resources as $r) {
            if (($r['type'] ?? '') === 'dir') {
                $roots[] = self::validate('dir', (string) $r['key']);
            }
        }
        return $roots;
    }

    /**
     * An absolute, normalised path with no "." or ".." segments and none of the Windows forms that name
     * the same file differently (trailing dot/space, ":" streams, network paths). Anything else is refused.
     */
    private static function cleanPath(string $p): string
    {
        if (str_contains($p, "\0")) {
            throw new InvalidArgumentException('path contains a NUL byte');
        }
        $p = str_replace('\\', '/', $p);
        if (str_starts_with($p, '//')) {
            throw new InvalidArgumentException("network paths are not allowed: $p");
        }
        if (!preg_match('#^[A-Za-z]:/#', $p)) {
            throw new InvalidArgumentException("not an absolute path: $p");
        }
        $p = rtrim($p, '/');
        foreach (array_slice(explode('/', $p), 1) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..' || preg_match('/[<>:"|?*]|[. ]$/', $seg)) {
                throw new InvalidArgumentException("path segment '$seg' is not allowed: $p");
            }
        }
        return $p;
    }

    private static function samePath(string $a, string $b): bool
    {
        return strcasecmp(rtrim(str_replace('\\', '/', $a), '/'), rtrim(str_replace('\\', '/', $b), '/')) === 0;   // Windows paths ignore case
    }

    /**
     * Resolves links and junctions: the folder that holds $path must REALLY be <real path of $root> . $sub
     * (only the approved root is resolved, never the sub-path, so a junction at storage/ or storage/test-db
     * is caught), and an existing $path must resolve to itself (not be a link or junction to elsewhere).
     */
    private static function assertRealLocation(string $path, string $root, string $sub): void
    {
        $parent = dirname($path);
        if (file_exists($parent)) {
            $realParent = realpath($parent);
            $realRoot = realpath($root);
            if ($realParent === false || $realRoot === false || !self::samePath($realParent, $realRoot . $sub)) {
                throw new InvalidArgumentException('its folder resolves outside the approved folder (to ' . var_export($realParent, true) . "): $path");
            }
            if (file_exists($path) || is_link($path)) {
                $real = realpath($path);
                if (is_link($path) || $real === false || !self::samePath($real, $realParent . '/' . basename($path))) {
                    throw new InvalidArgumentException('it is a link or junction (to ' . var_export($real, true) . "): $path");
                }
            }
        }
    }

    /** Validates a resource and returns its normalised key. Only test-shaped names in approved places are accepted. */
    private static function validate(string $type, string $key, array $roots = []): string
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException("unknown resource type '$type'");
        }
        switch ($type) {
            case 'database':
                if (!preg_match(TEST_NAME_REGEX, $key)) {
                    throw new InvalidArgumentException("not a test database name: $key");
                }
                return $key;
            case 'account':
                $at = strrpos($key, '@');
                $user = $at === false ? '' : substr($key, 0, $at);
                $host = $at === false ? '' : substr($key, $at + 1);
                if (!preg_match(TEST_NAME_REGEX, $user) || !preg_match('/^[A-Za-z0-9.%:_-]{1,255}$/', $host)) {
                    throw new InvalidArgumentException("not a test account: $key");
                }
                return $key;
            case 'role':
                if (!preg_match(TEST_NAME_REGEX, $key)) {
                    throw new InvalidArgumentException("not a test role name: $key");
                }
                return $key;
            case 'file':
                // credential files: only <project>/storage/test-db/; the web probe: only directly in <project>/
                $key = self::cleanPath($key);
                $base = basename($key);
                if (preg_match('/^rencille_test(_[a-z0-9]+)*\.php$/', $base)) {
                    $sub = '/storage/test-db';
                } elseif ($base === 'zz-http-probe.html') {
                    $sub = '';
                } else {
                    throw new InvalidArgumentException("not a test file: $key");
                }
                foreach ($roots !== [] ? $roots : [self::cleanPath(APP_ROOT)] as $root) {
                    if (self::samePath(dirname($key), $root . $sub)) {
                        self::assertRealLocation($key, $root, $sub);
                        return $key;
                    }
                }
                throw new InvalidArgumentException("not an approved place for a test file: $key (credential files only in <project>/storage/test-db/, "
                    . 'the web probe only directly in <project>/; <project> = this project or a project copy registered by this run)');
            default:   // dir: directly inside the temp folder, named rencille-test-*
                $key = self::cleanPath($key);
                $tmp = self::cleanPath(sys_get_temp_dir());
                if (!self::samePath(dirname($key), $tmp) || !str_starts_with(basename($key), 'rencille-test-')) {
                    throw new InvalidArgumentException("not a test folder: $key (must be directly inside $tmp and named rencille-test-*)");
                }
                self::assertRealLocation($key, $tmp, '');
                return $key;
        }
    }

    private static function exists(?PDO $root, string $type, string $key): bool
    {
        switch ($type) {
            case 'database':
                $st = self::need($root)->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');
                $st->execute([$key]);
                return (int) $st->fetchColumn() > 0;
            case 'account':
                $at = strrpos($key, '@');
                $st = self::need($root)->prepare('SELECT COUNT(*) FROM mysql.user WHERE User = ? AND Host = ?');
                $st->execute([substr($key, 0, $at), substr($key, $at + 1)]);
                return (int) $st->fetchColumn() > 0;
            case 'role':   // roles are stored with an empty host
                $st = self::need($root)->prepare("SELECT COUNT(*) FROM mysql.global_priv WHERE User = ? AND Host = ''");
                $st->execute([$key]);
                return (int) $st->fetchColumn() > 0;
            default:
                return file_exists($key) || is_link($key);
        }
    }

    private static function remove(?PDO $root, string $type, string $key, string $path): void
    {
        switch ($type) {
            case 'database':
                self::need($root)->exec("DROP DATABASE IF EXISTS `$key`");
                return;
            case 'account':
                $at = strrpos($key, '@');
                $r = self::need($root);
                $r->exec('DROP USER IF EXISTS ' . $r->quote(substr($key, 0, $at)) . '@' . $r->quote(substr($key, $at + 1)));
                return;
            case 'role':   // also ends its memberships; other roles and accounts are unchanged
                self::need($root)->exec("DROP ROLE IF EXISTS `$key`");
                return;
            case 'file':
                if (is_link($key)) {   // checked again right before deleting
                    throw new RuntimeException("refusing to delete $key: it is a link");
                }
                unlink($key);
                return;
            default:
                delete_tree($key);
        }
    }

    /** Databases first, then accounts, roles, files, folders. */
    private static function ordered(array $resources): array
    {
        usort($resources, static fn(array $a, array $b): int => array_search($a[0], self::TYPES, true) <=> array_search($b[0], self::TYPES, true));
        return $resources;
    }

    private static function need(?PDO $root): PDO
    {
        return $root ?? root_pdo();
    }
}

function norm_path(string $p): string
{
    $p = str_replace('\\', '/', $p);
    return rtrim($p, '/');
}

/**
 * A password for an administrator of a TEST database. It is made with random_bytes() the first time a suite asks for it,
 * stays the same until that suite ends, and exists only in the suite's memory: there is no fixed password in any test.
 * $name keeps several passwords apart (the administrator's own, a new one, a wrong one). It has a capital letter and
 * spaces on purpose, so the suites also prove that both count.
 */
function test_password(string $name = 'owner'): string
{
    static $made = [];
    return $made[$name] ??= 'Test ' . bin2hex(random_bytes(12)) . ' pw';
}

/** Test mode is mandatory: returns the test database name or stops. */
function require_test_mode(): string
{
    $db = Config::testDatabase();
    if ($db === null) {
        fwrite(STDERR, "Set RENCILLE_DB_NAME to a rencille_test* database before running tests.\n");
        exit(1);
    }
    return $db;
}

/**
 * Root connection (XAMPP root has no password on this PC), with the app's session settings plus
 * NO_AUTO_CREATE_USER: without it, MariaDB lets a GRANT to a name that does not exist CREATE an account
 * with that name and no password (on host % when no host is given). That account would be recorded
 * nowhere, so no cleanup could prove it; with it, such a GRANT fails (1133) and creates nothing.
 */
function root_pdo(?string $db = null): PDO
{
    $b = Config::base(APP_ROOT)['db'];
    $root = Database::open((string) $b['host'], (int) $b['port'], 'root', '', $db);
    $root->exec("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',NO_AUTO_CREATE_USER')");
    return $root;
}

/** What tools/install-db.php creates for a test database: the database, its two accounts, its credential file. */
function install_resources(PDO $root, string $db, string $projectRoot = APP_ROOT): array
{
    $res = [['database', $db], ['file', Config::testCredentialsPath($projectRoot, $db)]];
    foreach (["{$db}_app", "{$db}_maint"] as $user) {
        $res[] = ['account', "$user@localhost"];
        foreach (account_hosts($root, $user) as $host) {   // same name on another host: must be ours too
            $res[] = ['account', "$user@$host"];
        }
    }
    return $res;
}

/** Claims everything the installer may create for $db (refuses on a name collision). */
function claim_install(string $db, string $projectRoot = APP_ROOT): void
{
    $root = root_pdo();
    TestRun::claim($root, install_resources($root, $db, $projectRoot));
}

/** Everything the Phase 2 suites may create under fixed names (the gate's preflight claims all of it). */
function planned_resources(PDO $root): array
{
    $res = [['file', APP_ROOT . '/zz-http-probe.html']];
    foreach (PLANNED_TEST_DATABASES as $db) {
        $res = array_merge($res, install_resources($root, $db));
    }
    foreach (PLANNED_TEST_ACCOUNTS as $acc) {
        $res[] = ['account', $acc];
    }
    foreach (PLANNED_TEST_ROLES as $role) {
        $res[] = ['role', $role];
    }
    return $res;
}

/**
 * Runs a command without a shell. $env entries override the current environment; a null value removes
 * the variable. Returns [exit code, combined stdout+stderr].
 */
function run_cmd(array $cmd, array $env = [], ?string $cwd = null): array
{
    $full = getenv();
    foreach ($env as $k => $v) {
        foreach (array_keys($full) as $existing) {   // Windows variable names are case-insensitive
            if (strcasecmp($existing, $k) === 0) {
                unset($full[$existing]);
            }
        }
        if ($v !== null) {
            $full[$k] = $v;
        }
    }
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd, $full);
    if (!is_resource($p)) {
        return [255, 'could not start ' . implode(' ', $cmd)];
    }
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($p), str_replace("\r\n", "\n", (string) $out)];
}

/**
 * Runs tools/install-db.php of a project folder; $testDb null = normal (config.php) mode. For a test
 * database, what the installer creates is recorded as created by the run(s) in $registries (default: the
 * current run) - see observed_install().
 */
function run_installer(string $projectRoot, ?string $testDb, array $env = [], ?array $registries = null): array
{
    $run = static fn(): array => run_cmd([PHP_BINARY, $projectRoot . '/tools/install-db.php'], ['RENCILLE_DB_NAME' => $testDb] + $env);
    if ($testDb === null || !preg_match(TEST_NAME_REGEX, $testDb)) {
        return $run();   // not a test name: the installer refuses before creating anything (suite A checks that)
    }
    return observed_install($testDb, $projectRoot, $run, $registries);
}

/**
 * Runs $run (the installer or setup.bat, for test database $db) through TestRun::observe(): a resource
 * counts as created by this run only if it was absent right before, exists right after, and the
 * installer's own output reports creating it. In a project copy, the credential file lives inside the
 * copy's registered folder and goes with it.
 */
function observed_install(string $db, string $projectRoot, callable $run, ?array $registries = null): array
{
    $root = root_pdo();
    $resources = install_resources($root, $db, $projectRoot);
    if (strcasecmp(norm_path($projectRoot), norm_path(APP_ROOT)) !== 0) {
        $resources = array_values(array_filter($resources, static fn(array $r): bool => $r[0] !== 'file'));
    }
    return TestRun::observe($root, $resources, $run, static fn(string $type, string $key, array $result): bool => installer_reported($type, $key, $result[1]), $registries);
}

/**
 * Whether the installer's output reports that IT created the resource. The installer creates databases
 * and accounts with plain CREATE statements and the credential file in 'x' mode - each fails on an
 * existing name - and prints one "Created ..." line per creation.
 */
function installer_reported(string $type, string $key, string $output): bool
{
    $out = "\n" . str_replace("\r\n", "\n", $output) . "\n";
    switch ($type) {
        case 'database':
            return str_contains($out, "\nCreated database '$key'.\n");
        case 'account':
            $at = strrpos($key, '@');
            return substr($key, $at + 1) === 'localhost' && str_contains($out, "\nCreated database account '" . substr($key, 0, $at) . "'.\n");
        case 'role':   // the installer never creates roles
            return false;
        default:
            return str_contains($out, "\nCreated storage/test-db/" . basename($key) . ' with ');
    }
}

/** Everything the installer could change for one database and its two accounts. */
function db_fingerprint(PDO $root, string $db): array
{
    if (!preg_match(TEST_NAME_REGEX, $db)) {
        throw new RuntimeException("refusing to fingerprint non-test database $db");
    }
    $fp = [];
    $st = $root->prepare('SELECT default_character_set_name, default_collation_name FROM information_schema.schemata WHERE schema_name = ?');
    $st->execute([$db]);
    $fp['schema'] = $st->fetch(PDO::FETCH_NUM);
    $st = $root->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = ? ORDER BY table_name');
    $st->execute([$db]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $fp["create:$t"] = $root->query("SHOW CREATE TABLE `$db`.`$t`")->fetch(PDO::FETCH_NUM)[1];   // includes AUTO_INCREMENT
        $fp["rows:$t"] = $root->query("SELECT * FROM `$db`.`$t` ORDER BY 1")->fetchAll(PDO::FETCH_NUM);
    }
    $st = $root->prepare('SELECT trigger_name, event_manipulation, action_timing, action_statement, definer, sql_mode
                          FROM information_schema.triggers WHERE trigger_schema = ? ORDER BY trigger_name');
    $st->execute([$db]);
    $fp['triggers'] = $st->fetchAll(PDO::FETCH_NUM);
    foreach (["{$db}_app", "{$db}_maint"] as $u) {
        $exists = $root->query("SELECT COUNT(*) FROM mysql.user WHERE User = '$u' AND Host = 'localhost'")->fetchColumn();
        $fp["account:$u"] = $exists ? [
            $root->query("SHOW CREATE USER '$u'@'localhost'")->fetchAll(PDO::FETCH_NUM),   // includes the password hash
            $root->query("SHOW GRANTS FOR '$u'@'localhost'")->fetchAll(PDO::FETCH_COLUMN),
        ] : null;
    }
    return $fp;
}

function fingerprint_diff(array $a, array $b): string
{
    $keys = [];
    foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
        if (($a[$k] ?? null) !== ($b[$k] ?? null)) {
            $keys[] = $k;
        }
    }
    return $keys === [] ? '' : 'differs: ' . implode(', ', $keys);
}

function db_exists(PDO $root, string $db): bool
{
    $st = $root->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');
    $st->execute([$db]);
    return (int) $st->fetchColumn() === 1;
}

function account_hosts(PDO $root, string $user): array
{
    $st = $root->prepare("SELECT Host FROM mysql.user WHERE User = ? AND COALESCE(is_role, 'N') <> 'Y' ORDER BY Host");   // accounts only, not a role of that name
    $st->execute([$user]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/** Creates a NEW temporary folder (random name), recorded as created by the run(s); refused if it somehow exists. */
function temp_copy_dir(string $label, ?array $registries = null): string
{
    return TestRun::createDir(norm_path(sys_get_temp_dir()) . '/rencille-test-' . $label . '-' . bin2hex(random_bytes(5)), $registries);
}

/** Copies a project into a registered folder created by temp_copy_dir() (removed and created anew first). */
function copy_project(string $from, string $to, bool $withTestCredentials): void
{
    $to = norm_path($to);
    if (!TestRun::isRegistered(TestRun::path(), 'dir', $to)) {
        throw new RuntimeException("refusing to copy into $to: not a folder registered by this test run");
    }
    if (file_exists($to)) {
        TestRun::release(null, [['dir', $to]]);
    }
    TestRun::createDir($to);   // a new folder, recorded as this run's again
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $item) {
        $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($from) + 1));
        if (preg_match('#^(docs|tests/results|\.git)(/|$)#', $rel) || $rel === 'app/config.php' || $rel === 'zz-http-probe.html') {
            continue;
        }
        if (!$withTestCredentials && preg_match('#^storage/test-db/rencille_test.*\.php$#', $rel)) {
            continue;
        }
        if (preg_match('#^storage/(backups|logs|sessions)/(?!\.htaccess$|\.gitkeep$)#', $rel)) {
            continue;
        }
        $target = $to . '/' . $rel;
        if ($item->isDir()) {
            @mkdir($target, 0777, true);
        } else {
            @mkdir(dirname($target), 0777, true);
            copy($item->getPathname(), $target);
        }
    }
}

/** Removes a registered temporary folder (refuses anything this run cannot prove it created). */
function remove_tree(string $dir): void
{
    TestRun::release(null, [['dir', $dir]]);
}

/**
 * Low-level folder deletion; only called by TestRun::remove() for registered, validated folders. The
 * folder must really be a folder directly inside the temp folder (not a link or junction to elsewhere).
 */
function delete_tree(string $dir): void
{
    $real = realpath($dir);
    $tmp = realpath(sys_get_temp_dir());
    if ($real === false) {
        return;
    }
    if ($tmp === false || is_link($dir) || strcasecmp(dirname($real), $tmp) !== 0 || !str_starts_with(basename($real), 'rencille-test-')
        || strcasecmp(norm_path($real), norm_path($dir)) !== 0) {
        throw new RuntimeException("refusing to delete $dir");
    }
    delete_contents($real);
    rmdir($real);
}

/**
 * Deletes a folder's contents without ever leaving it: a symbolic link or junction inside it (anything
 * that resolves somewhere else) is removed as an entry - its target and the target's contents are kept.
 */
function delete_contents(string $real): void
{
    foreach (scandir($real) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $p = $real . DIRECTORY_SEPARATOR . $name;
        $resolved = realpath($p);
        if (is_link($p) || $resolved === false || strcasecmp($resolved, $p) !== 0) {
            if (!@rmdir($p) && !@unlink($p)) {   // removes the link/junction entry only
                throw new RuntimeException("could not remove the link $p");
            }
            continue;
        }
        if (is_dir($p)) {
            delete_contents($p);
            rmdir($p);
        } else {
            unlink($p);
        }
    }
}
