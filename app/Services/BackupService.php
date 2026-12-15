<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AppRights;
use App\Core\BackupFile;
use App\Core\Config;
use App\Core\Database;
use App\Core\Installer;
use App\Core\RestoreLock;
use App\Core\SqlScript;
use PDO;

/**
 * Backup and restore (docs/PLAN.md M16; docs/DATABASE.md Sections 5.3 and 8).
 *
 * Backups are files in storage/backups, made with the daily account. A restore replaces every table, so it: checks the whole
 * file, keeps every other page out, makes a safety backup, loads the file as the maintenance account, re-creates the item-code
 * triggers from the system's own schema.sql, adds back every item code reserved since the backup, and verifies everything.
 * If anything fails, the safety backup is put back; if the program itself is stopped half-way, the next page opened does that.
 * Accounts and their rights are never changed.
 */
final class BackupService
{
    /** File name prefix => what the file is. */
    public const KINDS = [
        'rencille-backup' => 'Backup',
        'rencille-safety' => 'Safety backup',
        'rencille-uploaded' => 'Uploaded file',
        'before-upgrade' => 'Before an update',
    ];
    /** History event => [text, icon]. */
    public const EVENTS = [
        'made' => ['Backup made', 'bi-database-down'],
        'safety' => ['Safety backup made', 'bi-shield-check'],
        'uploaded' => ['File uploaded', 'bi-upload'],
        'restored' => ['Restored', 'bi-arrow-counterclockwise'],
        'failed' => ['Restore failed, nothing changed', 'bi-x-octagon'],
        'broken' => ['Restore failed', 'bi-x-octagon'],
        'put-back' => ['Interrupted restore undone', 'bi-shield-check'],
        'deleted' => ['Backup deleted', 'bi-trash'],
    ];
    public const CONFIRM_WORD = 'RESTORE';
    private const NAME = '/^(rencille-backup|rencille-safety|rencille-uploaded|before-upgrade)-(\d{8})-(\d{6})\.sql$/D';
    private const RUNNING = '/restore-running.json';
    private const HISTORY = '/history.jsonl';

    /** $app: the daily account; $root: the system files whose schema.sql and migrations apply (another folder only in tests). */
    public function __construct(private readonly PDO $app, private readonly string $dir, private readonly string $root = APP_ROOT)
    {
    }

    /** For the pages and tools: this system's backup folder (in test mode a folder of the test run, never storage/). */
    public static function open(): self
    {
        return new self(Database::app(), self::dir());
    }

    public static function dir(): string
    {
        if (Config::testDatabase() === null) {
            return APP_ROOT . '/storage/backups';
        }
        $t = (string) getenv('RENCILLE_TEST_DIR');
        if ($t === '' || !str_starts_with(basename($t), 'rencille-test-') || !is_dir($t)) {
            throw new \RuntimeException('Test mode needs RENCILLE_TEST_DIR: a rencille-test-* folder.');
        }
        if (!is_dir("$t/backups")) {
            @mkdir("$t/backups");
        }
        return "$t/backups";
    }

    /**
     * Called for every page before anything else: false while a restore is running. A restore that was cut off (power cut,
     * Apache stopped) is undone here first, so no page ever works on half-restored data.
     */
    public static function enter(): bool
    {
        $dir = self::dir();
        if (!RestoreLock::shared($dir)) {
            return false;
        }
        if (is_file($dir . self::RUNNING)) {
            if (!RestoreLock::exclusive($dir)) {
                return false;
            }
            self::open()->undoInterrupted();
            return RestoreLock::shared($dir);
        }
        return true;
    }

    // ------------------------------------------------------------------------------------------------ backups

    /** Makes a backup and returns its file name. It counts as "the last backup", also inside the backup itself. */
    public function create(): string
    {
        return $this->make('rencille-backup', static function (PDO $db): void {
            (new SettingsService($db))->set('last_backup_at', date('Y-m-d H:i:s'));   // kept only if the file is complete
        });
    }

    /** For the installer: a backup before an update of a database that holds items. */
    public function createBeforeUpgrade(): string
    {
        return $this->make('before-upgrade');
    }

    /**
     * Writes one consistent moment of every table to a new file and checks that file like any other. The file gets its name
     * only when it is complete.
     */
    private function make(string $kind, ?callable $first = null): string
    {
        $db = $this->app;
        set_time_limit(0);
        ignore_user_abort(true);
        $this->cleanParts();
        $part = $this->dir . '/new-' . bin2hex(random_bytes(6)) . '.part';
        $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        try {
            if ($first !== null) {
                $first($db);
            }
            $structure = $this->structure($db);
            BackupFile::write($db, $part, $this->version($db), array_keys($structure));
            $file = new BackupFile($part);
            $file->check($structure, $this->version($db), array_keys($this->migrations()));
            unset($file);   // closes it, so it can be renamed
            $name = $this->giveName($part, $kind);
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            @unlink($part);
            throw $e;
        }
        $this->log($kind === 'rencille-safety' ? 'safety' : 'made', $name);
        return $name;
    }

    /** Renames a finished file to <kind>-<date>-<time>.sql; a name already used in this second gets the next one. */
    private function giveName(string $part, string $kind): string
    {
        for ($t = time(), $i = 0; $i < 60; $i++) {
            $name = $kind . '-' . date('Ymd-His', $t + $i) . '.sql';
            if (!file_exists($this->dir . '/' . $name) && @rename($part, $this->dir . '/' . $name)) {
                return $name;
            }
        }
        throw new \RuntimeException('could not save the backup file in ' . $this->dir);
    }

    /** Unfinished files of backups that were cut off (older than a day, so never one being written now). */
    private function cleanParts(): void
    {
        foreach (glob($this->dir . '/new-*.part') ?: [] as $f) {
            if (time() - (int) filemtime($f) > 86400) {
                @unlink($f);
            }
        }
    }

    /** Every backup file, the newest first: ['name', 'kind', 'label', 'at' => 'Y-m-d H:i:s', 'size']. */
    public function all(): array
    {
        $list = [];
        foreach (scandir($this->dir) ?: [] as $name) {
            if (preg_match(self::NAME, $name, $m)) {
                $at = \DateTimeImmutable::createFromFormat('!YmdHis', $m[2] . $m[3]);
                $list[] = ['name' => $name, 'kind' => $m[1], 'label' => self::KINDS[$m[1]],
                    'at' => $at === false ? '' : $at->format('Y-m-d H:i:s'), 'size' => (int) filesize($this->dir . '/' . $name)];
            }
        }
        usort($list, static fn (array $a, array $b): int => [$b['at'], $b['name']] <=> [$a['at'], $a['name']]);
        return $list;
    }

    /** One backup of the list, or null: only names this system gives, never a path. */
    public function find(mixed $name): ?array
    {
        if (!is_string($name) || !preg_match(self::NAME, $name)) {
            return null;
        }
        foreach ($this->all() as $b) {
            if ($b['name'] === $name) {
                return $b;
            }
        }
        return null;
    }

    public function path(string $name): string
    {
        if (!preg_match(self::NAME, $name)) {
            throw new \InvalidArgumentException('Not a backup name.');
        }
        return $this->dir . '/' . $name;
    }

    public function delete(string $name): void
    {
        if ($this->find($name) === null) {
            throw new Refused('This backup does not exist. It may have been deleted already.');
        }
        if (!@unlink($this->path($name))) {
            throw new Refused('The file could not be deleted. Another program may be using it.');
        }
        $this->log('deleted', $name);
    }

    /** The largest file this computer's PHP accepts in the upload form, in bytes. */
    public static function uploadLimit(): int
    {
        return min(ini_parse_quantity((string) ini_get('upload_max_filesize')), ini_parse_quantity((string) ini_get('post_max_size')) ?: PHP_INT_MAX);
    }

    /** Checks an uploaded file and adds it to the list; refuses anything that could not be restored. */
    public function addUpload(string $tmp): string
    {
        set_time_limit(0);
        $this->check(new BackupFile($tmp));
        $part = $this->dir . '/new-' . bin2hex(random_bytes(6)) . '.part';
        if (!@copy($tmp, $part)) {
            @unlink($part);
            throw new \RuntimeException('could not save the uploaded file in ' . $this->dir);
        }
        $name = $this->giveName($part, 'rencille-uploaded');
        $this->log('uploaded', $name);
        return $name;
    }

    /** What a backup holds, after checking the whole file: BackupFile::check(). Throws Refused when it cannot be restored. */
    public function inspect(string $name): array
    {
        set_time_limit(0);
        return $this->check(new BackupFile($this->path($name)));
    }

    /** Checks a file against the current tables; the database itself must be up to date with the system files. */
    private function check(BackupFile $file): array
    {
        $known = array_map('strval', array_keys($this->migrations()));
        if ($this->version($this->app) !== end($known)) {
            throw new Refused('The system files and the database are not the same version. Run tools\setup.bat first.');
        }
        return $file->check($this->structure($this->app), end($known), $known);
    }

    /** The number of rows of each table now, to compare with a backup. */
    public function countsNow(): array
    {
        $n = [];
        foreach (Installer::SCHEMA_TABLES as $t) {
            $n[$t] = (int) $this->app->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
        }
        return $n;
    }

    /** The latest $limit events of the history, the newest first: ['at', 'event', 'file', 'note']. Kept outside the database, so a restore cannot change it. */
    public function history(int $limit = 20): array
    {
        $out = [];
        foreach (array_reverse(@file($this->dir . self::HISTORY, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) as $line) {
            $e = json_decode($line, true);
            if (is_array($e) && isset(self::EVENTS[$e['event'] ?? ''])) {
                $out[] = ['at' => (string) ($e['at'] ?? ''), 'event' => $e['event'], 'file' => (string) ($e['file'] ?? ''), 'note' => (string) ($e['note'] ?? '')];
                if (count($out) === $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    private function log(string $event, string $file, string $note = ''): void
    {
        $line = json_encode(['at' => date('Y-m-d H:i:s'), 'event' => $event, 'file' => $file, 'note' => $note], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        @file_put_contents($this->dir . self::HISTORY, $line . "\n", FILE_APPEND | LOCK_EX);
    }

    // ------------------------------------------------------------------------------------------------ restore

    /**
     * Replaces all data with a backup. $typed must be the word RESTORE. Refused: nothing was touched. RestoreFailed: it failed
     * after it had started, and the data from before was put back (RestoreFailed::$putBack).
     * Returns ['made' => when the backup was made, 'codes' => item codes kept although the backup did not have them, 'safety'].
     * $step is for tests only: called at every step, it can simulate a crash. $keepAccounts (a restore by a staff member,
     * update 0004): the accounts, passwords, permissions and account activity stay exactly as they are now, so a restore can
     * never give anyone back a permission, an old password or a switched-off account.
     */
    public function restore(string $name, string $typed, ?callable $step = null, bool $keepAccounts = false): array
    {
        if ($typed !== self::CONFIRM_WORD) {
            throw new Refused('Type the word RESTORE in capital letters to confirm. Nothing was changed.', 'confirm');
        }
        if ($this->find($name) === null) {
            throw new Refused('This backup does not exist. It may have been deleted already.');
        }
        set_time_limit(0);
        ignore_user_abort(true);
        if (!RestoreLock::exclusive($this->dir)) {
            throw new Refused('The restore did not start, because another page or program is still working with the data. Nothing was changed. Try again in a moment.');
        }
        $file = new BackupFile($this->path($name));   // stays open: nobody can change it any more
        $info = $this->check($file);
        $structure = $this->structure($this->app);
        $codes = $this->codes($this->app);
        $accounts = $keepAccounts ? $this->accounts($this->app) : null;
        try {
            $safety = $this->make('rencille-safety');
        } catch (\Throwable $e) {
            error_log('RENCILLE: no safety backup: ' . $e->getMessage());
            throw new Refused('The current data could not be backed up first, so nothing was restored and nothing was changed. Is the disk full?');
        }
        $maint = $this->maint();
        if (!$this->mark($safety, $name)) {
            throw new Refused('The backup folder cannot be written to, so nothing was restored and nothing was changed.');
        }
        $touched = false;
        $at = static function (string $what, int $n) use ($step, &$touched): void {
            $touched = $touched || $what === 'touched';
            if ($step !== null) {
                $step($what, $n);
            }
        };
        try {
            $file->load($maint, $at);
            $at('loaded', 0);
            $this->migrate($maint);
            $this->createTriggers($maint);
            $added = $this->mergeCodes($maint, $codes, $at);
            $this->verify($maint, $structure, $codes, $info['version'] === $this->version($maint) ? $info['rows'] : []);
            $at('verified', 0);
            if ($accounts !== null) {
                $this->keepAccounts($maint, $accounts);
                $at('accounts', 0);
            }
        } catch (\Throwable $e) {
            error_log("RENCILLE: restore of $name failed: " . $e->getMessage());
            if ($touched) {
                $this->putBack($maint, $structure, $safety, $name, $e);
            } else {
                $this->unmark();   // the first DROP TABLE did not even work: nothing to put back
                $this->log('failed', $name, self::reason($e));
            }
            throw new RestoreFailed(self::reason($e), true, $safety, $e);
        }
        $this->unmark();
        $this->log('restored', $name, $added === 0 ? '' : number_format($added) . ' newer item code' . ($added === 1 ? '' : 's') . ' kept reserved');
        return ['made' => $info['made'], 'codes' => $added, 'safety' => $safety];
    }

    /** Notes on the disk that a restore is running and which safety backup undoes it: enter() looks for this. */
    private function mark(string $safety, string $from): bool
    {
        $fh = @fopen($this->dir . self::RUNNING, 'wb');
        if ($fh === false) {
            return false;
        }
        $text = (string) json_encode(['safety' => $safety, 'from' => $from, 'at' => date('Y-m-d H:i:s')]);
        $ok = @fwrite($fh, $text) === strlen($text) && fflush($fh) && fsync($fh);   // really on the disk before any table is dropped
        fclose($fh);
        if (!$ok) {
            $this->unmark();
        }
        return $ok;
    }

    /** The data is complete again. A virus scanner may hold the file for a moment; as long as it exists, enter() puts the safety backup back. */
    private function unmark(): void
    {
        for ($i = 0; !@unlink($this->dir . self::RUNNING) && is_file($this->dir . self::RUNNING) && $i < 30; $i++) {
            usleep(100000);
        }
    }

    /** Puts the safety backup back after a failure. If even that fails, the marker file stays and enter() tries again. */
    private function putBack(PDO $maint, array $structure, string $safety, string $from, \Throwable $why): void
    {
        try {
            $this->loadSafety($maint, $structure, $safety);
        } catch (\Throwable $e) {
            error_log("RENCILLE: putting back $safety failed: " . $e->getMessage());
            $this->log('broken', $from, "The data could not be put back yet. It is in $safety.");
            throw new RestoreFailed(self::reason($why), false, $safety, $e);
        }
        $this->unmark();
        $this->log('failed', $from, self::reason($why));
    }

    /** The safety backup holds every item code of that moment, so nothing needs to be merged. */
    private function loadSafety(PDO $maint, ?array $structure, string $safety): void
    {
        $known = array_map('strval', array_keys($this->migrations()));
        $file = new BackupFile($this->path($safety));
        $info = $file->check($structure ?? array_fill_keys(Installer::SCHEMA_TABLES, null), end($known), $known);
        $file->load($maint, static function (): void {
        });
        $this->migrate($maint);   // only if the system files were updated after the interruption
        $this->createTriggers($maint);
        $this->verify($maint, $structure, [], $info['version'] === end($known) ? $info['rows'] : []);
    }

    /** A restore that was cut off half-way: put its safety backup back (called by enter() with the lock held). */
    private function undoInterrupted(): void
    {
        if (!is_file($this->dir . self::RUNNING)) {
            return;   // another request has just done it
        }
        $mark = json_decode((string) @file_get_contents($this->dir . self::RUNNING), true);
        $safety = (string) ($mark['safety'] ?? (array_values(array_filter($this->all(), static fn (array $b): bool => $b['kind'] === 'rencille-safety'))[0]['name'] ?? ''));
        set_time_limit(0);
        ignore_user_abort(true);
        try {
            $this->loadSafety($this->maint(), null, $safety);
        } catch (\Throwable $e) {
            if ($e instanceof \PDOException && in_array((int) ($e->errorInfo[1] ?? $e->getCode()), [2002, 2006, 2013], true)) {
                throw $e;   // the database is not running: the usual page for that, and the next page tries again
            }
            error_log("RENCILLE: undoing an interrupted restore with $safety failed: " . $e->getMessage());
            throw new RestoreFailed('The restore was interrupted.', false, $safety, $e);
        }
        $this->unmark();
        $this->log('put-back', (string) ($mark['from'] ?? ''), 'The data from before the restore is back.');
    }

    /** The maintenance connection, opened only for a confirmed restore (or to undo one). Never waits a day for a locked table. */
    private function maint(): PDO
    {
        $maint = Database::maint();
        $maint->exec('SET SESSION lock_wait_timeout = 20, innodb_lock_wait_timeout = 20');
        return $maint;
    }

    /** A backup of an older version is brought up to date with the same update files the installer uses. */
    private function migrate(PDO $maint): void
    {
        $have = $maint->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($this->migrations() as $version => $file) {
            if (!in_array((string) $version, $have, true)) {
                foreach (SqlScript::split((string) file_get_contents($file)) as $sql) {
                    $maint->exec($sql);
                }
            }
        }
    }

    /** The item-code triggers, always from the system's own schema.sql and owned by the maintenance account. */
    private function createTriggers(PDO $maint): void
    {
        $sql = SqlScript::triggers((string) file_get_contents($this->root . '/database/schema.sql'));
        foreach (Installer::TRIGGERS as $t) {
            $maint->exec("DROP TRIGGER IF EXISTS `$t`");
            $maint->exec($sql[$t] ?? throw new \RuntimeException("schema.sql has no trigger $t"));
        }
    }

    /** The accounts as they are now (update 0004): every row of users, user_permissions and user_activity. */
    private function accounts(PDO $db): array
    {
        return [
            'users' => $db->query('SELECT * FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'user_permissions' => $db->query('SELECT * FROM user_permissions ORDER BY user_id, permission')->fetchAll(PDO::FETCH_ASSOC),
            'user_activity' => $db->query('SELECT * FROM user_activity ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    /**
     * After a restore by a staff member: puts the accounts of before back ($a from accounts()), in one transaction. Every account
     * of before gets its row back (name, username, password, role, active or not); an account that only the backup has is
     * switched off; the permissions and the account activity are those of before. The administrator must be the same account
     * in the backup as now, or the restore fails and the data from before is put back.
     */
    private function keepAccounts(PDO $maint, array $a): void
    {
        $admins = array_values(array_filter($a['users'], static fn (array $u): bool => $u['role'] === 'admin'));
        $then = $maint->query('SELECT id, username, role FROM users')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $thenAdmin = array_keys(array_filter($then, static fn (array $u): bool => $u['role'] === 'admin'));   // int keys
        if (count($admins) !== 1 || $thenAdmin !== [(int) $admins[0]['id']]) {
            throw new \RuntimeException('the administrator account of the backup is not the administrator account of now');
        }
        $q = static fn (string $c): string => '`' . str_replace('`', '``', $c) . '`';
        $insert = static function (string $table, array $rows) use ($maint, $q): void {
            if ($rows === []) {
                return;
            }
            $cols = array_keys($rows[0]);
            $st = $maint->prepare('INSERT INTO ' . $q($table) . ' (' . implode(', ', array_map($q, $cols)) . ') VALUES ('
                . implode(', ', array_fill(0, count($cols), '?')) . ')');
            foreach ($rows as $r) {
                $st->execute(array_values($r));
            }
        };
        $maint->exec('SET FOREIGN_KEY_CHECKS=1');
        $maint->beginTransaction();
        try {
            $maint->exec('DELETE FROM user_activity');
            $maint->exec('DELETE FROM user_permissions');
            // free every username first, so two accounts never hold the same one while they are put back ("~" is never in a username)
            $maint->exec("UPDATE users SET username = CONCAT('~restore~', id)");
            $now = [];
            foreach ($a['users'] as $u) {
                $now[(string) $u['id']] = $u['username'];
                if (isset($then[$u['id']])) {
                    $cols = array_values(array_diff(array_keys($u), ['id']));
                    $st = $maint->prepare('UPDATE users SET ' . implode(', ', array_map(static fn (string $c): string => $q($c) . ' = ?', $cols)) . ' WHERE id = ?');
                    $st->execute([...array_map(static fn (string $c) => $u[$c], $cols), $u['id']]);
                } else {
                    $insert('users', [$u]);
                }
            }
            $switchOff = $maint->prepare("UPDATE users SET is_active = 0, username = ? WHERE id = ? AND role = 'staff'");
            foreach ($then as $id => $u) {
                if (!isset($now[(string) $id])) {   // only in the backup: off, and its username only if nobody has it now
                    $name = in_array($u['username'], $now, true) ? mb_substr('old-' . $id . '-' . $u['username'], 0, 50) : $u['username'];
                    $switchOff->execute([$name, $id]);
                }
            }
            $insert('user_permissions', $a['user_permissions']);
            $insert('user_activity', $a['user_activity']);
            $maint->commit();
        } catch (\Throwable $e) {
            $maint->rollBack();
            throw $e;
        }
    }

    /** Every reserved item code: code => [name of its first item, reserved at]. */
    private function codes(PDO $db): array
    {
        $codes = [];
        foreach ($db->query('SELECT code, first_item_name, reserved_at FROM item_codes') as $r) {
            $codes[$r['code']] = [$r['first_item_name'], $r['reserved_at']];
        }
        return $codes;
    }

    /** Adds back the codes reserved since the backup was made, so a code is never used for a second item (D5). */
    private function mergeCodes(PDO $maint, array $codes, callable $at): int
    {
        $missing = array_diff_key($codes, $this->codes($maint));
        $ins = $maint->prepare('INSERT INTO item_codes (code, first_item_name, reserved_at) VALUES (?, ?, ?)');
        $maint->beginTransaction();
        try {
            $i = 0;
            foreach ($missing as $code => [$name, $reserved]) {
                $at('merge', $i++);
                $ins->execute([$code, $name, $reserved]);
            }
            $maint->commit();
        } catch (\Throwable $e) {
            $maint->rollBack();
            throw $e;
        }
        return count($missing);
    }

    /**
     * The restored database must be complete and work: versions, tables built exactly as before, the row counts of the file
     * ($rows, item codes may be more), the 4 triggers, no row pointing to a missing one (the file is loaded with that check
     * off), every code of $codes still reserved, and the daily account's rights exactly as designed, tried out for real.
     * $structure null (after an interruption): the tables are compared by name only.
     */
    private function verify(PDO $maint, ?array $structure, array $codes, array $rows): void
    {
        $fail = static function (string $what): never {
            throw new \RuntimeException('check after loading: ' . $what);
        };
        $versions = $maint->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
        if ($versions !== array_map('strval', array_keys($this->migrations()))) {
            $fail('the data version is wrong');
        }
        $now = $this->structure($maint);
        if ($structure !== null && $now !== $structure) {
            $fail('a table is not built as before: ' . implode(', ', array_keys(array_diff_assoc($now, $structure))));
        }
        foreach ($rows as $t => $n) {
            $have = (int) $maint->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
            if ($t === 'item_codes' ? $have < $n : $have !== $n) {
                $fail("table $t has $have rows instead of $n");
            }
        }
        $db = (string) $maint->query('SELECT DATABASE()')->fetchColumn();
        $definer = (string) $maint->query('SELECT CURRENT_USER()')->fetchColumn();
        $st = $maint->prepare('SELECT trigger_name, definer FROM information_schema.triggers WHERE trigger_schema = ?');
        $st->execute([$db]);
        $triggers = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        $want = array_fill_keys(Installer::TRIGGERS, $definer);
        ksort($triggers);
        ksort($want);
        if ($triggers !== $want) {
            $fail('the item-code triggers are wrong');
        }
        $st = $maint->prepare('SELECT table_name, column_name, referenced_table_name, referenced_column_name FROM information_schema.key_column_usage
                                WHERE table_schema = ? AND referenced_table_name IS NOT NULL');   // every foreign key has one column
        $st->execute([$db]);
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$t, $c, $rt, $rc]) {
            if ($maint->query("SELECT 1 FROM `$t` x LEFT JOIN `$rt` y ON y.`$rc` = x.`$c` WHERE x.`$c` IS NOT NULL AND y.`$rc` IS NULL LIMIT 1")->fetchColumn() !== false) {
                $fail("a row of $t points to a missing row of $rt");
            }
        }
        $lost = array_diff_key($codes, $this->codes($maint));
        if ($lost !== []) {
            $fail('reserved item codes are missing: ' . implode(', ', array_slice(array_keys($lost), 0, 5)));
        }
        $user = explode('@', (string) $this->app->query('SELECT CURRENT_USER()')->fetchColumn())[0];
        $g = AppRights::actualGrants($this->app, $db, $user);   // read by the account itself, so it sees only its own rights
        if ($g['tables'] !== AppRights::expectedAppGrants() || $g['database_wide'] !== [] || $g['other_tables'] !== 0 || $g['global'] !== 'USAGE') {
            $fail("the rights of the database account $user are not as designed");
        }
        $counters = Installer::autoIncrements($maint, $db);
        try {
            foreach (AppRights::check($this->app, array_keys($now)) as $what => [$ok, $detail]) {
                $ok || $fail("$what: $detail");
            }
        } finally {
            Installer::restoreAutoIncrements($maint, $maint, $db, $counters);   // the tried-out rows were rolled back; so are the counters
        }
    }

    /** The current tables, parents first: name => CREATE TABLE (without counters). Refuses an incomplete database. */
    private function structure(PDO $db): array
    {
        $have = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $latest = $this->version($db) === (string) array_key_last($this->migrations());
        $out = [];
        foreach (Installer::SCHEMA_TABLES as $t) {
            if (in_array($t, $have, true)) {
                $out[$t] = BackupFile::structure($db, $t);
            } elseif ($latest) {
                throw new Refused("The database is incomplete (table $t is missing). Run tools\\setup.bat first.");
            }
        }
        return $out;
    }

    private function version(PDO $db): string
    {
        return (string) $db->query('SELECT MAX(version) FROM schema_migrations')->fetchColumn();
    }

    /** version => file */
    private function migrations(): array
    {
        return (new Installer($this->root, static function (): void {
        }, static fn (): string => ''))->migrations();
    }

    /** A short reason for the owner; the full message is in the error log. */
    private static function reason(\Throwable $e): string
    {
        return $e instanceof \PDOException
            ? 'the database refused the file\'s data (error ' . (string) ($e->errorInfo[1] ?? $e->getCode()) . ')'
            : $e->getMessage();
    }
}
