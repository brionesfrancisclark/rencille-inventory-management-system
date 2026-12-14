<?php
declare(strict_types=1);

namespace App\Core;

use App\Services\Refused;
use PDO;

/**
 * The format of a backup file (docs/DATABASE.md Section 8, "Restore procedure"): writing, checking and loading it.
 *
 *   -- RENCILLE-IMS-BACKUP v1 schema=0001
 *   -- Made: 2026-12-14 10:15:00
 *   SET FOREIGN_KEY_CHECKS=0;
 *   DROP TABLE IF EXISTS `price_history`;  (every table, children first)
 *   CREATE TABLE `users` (...) ...;        (every table, parents first, each followed by its rows)
 *   INSERT INTO `users` (`id`, ...) VALUES (...), (...);
 *   SET FOREIGN_KEY_CHECKS=1;
 *   -- RENCILLE-IMS-BACKUP-END sha256=<checksum of everything above>
 *
 * One statement per line. Triggers are never in a backup. The checksum finds damage; it does not prove who made the
 * file, so check() does not rely on it: only these statements, for this system's own tables, with plain values.
 */
final class BackupFile
{
    private const HEADER = '-- RENCILLE-IMS-BACKUP v1 schema=';
    private const END = '-- RENCILLE-IMS-BACKUP-END sha256=';
    /** Rows are grouped into INSERTs of about this many bytes; XAMPP's MariaDB accepts 1 MB per statement. */
    private const BATCH = 200000;
    private const LINE_MAX = 1000000;

    /** @var resource */
    private $fh;

    /** Opens a backup for reading. While it is open, no other program can change it (Windows enforces the lock). */
    public function __construct(string $path)
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false || !flock($fh, LOCK_SH | LOCK_NB)) {
            throw new Refused('The backup file could not be opened. It may have been deleted, or another program is using it.');
        }
        $this->fh = $fh;
    }

    /** A table's CREATE TABLE statement on one line, as the database shows it; without its counter for comparing. */
    public static function structure(PDO $db, string $table, bool $withCounter = false): string
    {
        $sql = (string) preg_replace('/\s*\R\s*/', ' ', (string) $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1]);
        return $withCounter ? $sql : self::withoutCounter($sql);
    }

    private static function withoutCounter(string $create): string
    {
        return (string) preg_replace('/\) ENGINE=InnoDB AUTO_INCREMENT=\d+ DEFAULT/', ') ENGINE=InnoDB DEFAULT', $create);
    }

    /** Writes $tables (parents first) as $db sees them now to a new file. The caller provides the snapshot (a transaction). */
    public static function write(PDO $db, string $path, string $version, array $tables): void
    {
        $fh = @fopen($path, 'xb');
        if ($fh === false) {
            throw new \RuntimeException("could not create $path");
        }
        $hash = hash_init('sha256');
        $put = static function (string $line) use ($fh, $hash): void {
            hash_update($hash, $line . "\n");
            if (@fwrite($fh, $line . "\n") !== strlen($line) + 1) {
                throw new \RuntimeException('could not write the whole file (is the disk full?)');
            }
        };
        try {
            $put(self::HEADER . $version);
            $put('-- Made: ' . date('Y-m-d H:i:s'));
            $put('SET FOREIGN_KEY_CHECKS=0;');
            foreach (array_reverse($tables) as $t) {
                $put("DROP TABLE IF EXISTS `$t`;");
            }
            foreach ($tables as $t) {
                $put(self::structure($db, $t, true) . ';');
                $head = $batch = '';
                $st = $db->query("SELECT * FROM `$t`");
                while (($row = $st->fetch(PDO::FETCH_ASSOC)) !== false) {
                    $head = $head !== '' ? $head : "INSERT INTO `$t` (`" . implode('`, `', array_keys($row)) . '`) VALUES ';
                    $batch .= ($batch === '' ? '' : ', ')
                        . '(' . implode(', ', array_map(static fn ($v): string => $v === null ? 'NULL' : $db->quote((string) $v), $row)) . ')';
                    if (strlen($batch) >= self::BATCH) {
                        $put($head . $batch . ';');
                        $batch = '';
                    }
                }
                if ($batch !== '') {
                    $put($head . $batch . ';');
                }
            }
            $put('SET FOREIGN_KEY_CHECKS=1;');
            $put(self::END . hash_final(hash_copy($hash)));
            if (!fflush($fh) || !fsync($fh)) {
                throw new \RuntimeException('could not finish the file (is the disk full?)');
            }
        } finally {
            fclose($fh);
        }
    }

    /**
     * Checks the whole file before anything is touched; throws Refused with the reason for the owner.
     * $structure: the current tables, [name => structure()], parents first; $current: the system's version; $known: every
     * version this system knows. A backup of the current version must hold exactly these tables with exactly this structure
     * (null values instead of structures: only the table names are compared, for the safety backup of an interrupted restore).
     * Returns ['version', 'made' => 'Y-m-d H:i:s', 'size' => bytes, 'rows' => [table => number of rows]].
     */
    public function check(array $structure, string $current, array $known): array
    {
        rewind($this->fh);
        $first = (string) fgets($this->fh, self::LINE_MAX);
        if (!preg_match('/^' . preg_quote(self::HEADER, '/') . '(\d{4})\n$/D', $first, $m)) {
            throw new Refused('This is not a RENCILLE backup file.');
        }
        $version = $m[1];
        if (strcmp($version, $current) > 0) {
            throw new Refused("This backup was made with a newer version of the system (data version $version; this system has $current). "
                . 'Install the newer system files first.');
        }
        if (!in_array($version, $known, true)) {
            throw new Refused("This backup has an unknown data version ($version).");
        }
        $second = (string) fgets($this->fh, self::LINE_MAX);
        $made = preg_match('/^-- Made: (\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\n$/D', $second, $m) ? $m[1] : null;
        $hash = hash_init('sha256');
        hash_update($hash, $first . $second);

        $problem = $made === null ? 'line 2 does not say when it was made' : null;
        $names = array_keys($structure);
        $dropped = $rows = [];
        $table = $sum = null;
        $step = 0;   // 0 start, 1 DROPs, 2 CREATEs and INSERTs, 3 after the last statement
        while (($line = fgets($this->fh, self::LINE_MAX)) !== false) {
            if (preg_match('/^' . preg_quote(self::END, '/') . '([0-9a-f]{64})\n?$/D', $line, $m)) {
                $sum = $m[1];
                break;
            }
            hash_update($hash, $line);
            if ($problem !== null) {
                continue;   // only the checksum still matters: it tells damage from an edited file
            }
            $problem = 'a statement that is not allowed: ' . mb_strimwidth(mb_scrub(trim($line)), 0, 60, '…');
            if ($line === "SET FOREIGN_KEY_CHECKS=0;\n" && $step === 0) {
                $step = 1;
                $problem = null;
            } elseif ($step === 1 && preg_match('/^DROP TABLE IF EXISTS `(\w+)`;\n$/D', $line, $m) && in_array($m[1], $names, true) && !in_array($m[1], $dropped, true)) {
                $dropped[] = $m[1];
                $problem = null;
            } elseif (($step === 1 || $step === 2) && preg_match('/^CREATE TABLE `(\w+)` \(/', $line, $m) && in_array($m[1], $dropped, true) && !isset($rows[$m[1]])) {
                $step = 2;
                $table = $m[1];
                $rows[$table] = 0;
                $problem = $version === $current
                    ? (self::withoutCounter(substr($line, 0, -2)) . substr($line, -2) === $structure[$table] . ";\n" || $structure[$table] === null ? null : "table $table is not built like this system's own table")
                    : (preg_match('/\) ENGINE=InnoDB (AUTO_INCREMENT=\d+ )?DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n$/D', $line) ? null : $problem);
            } elseif ($step === 2 && str_starts_with($line, "INSERT INTO `$table` (")) {
                $n = self::countRows($line);
                $problem = $n === null ? "a line of table $table holds something other than plain values" : null;
                $rows[$table] += (int) $n;
            } elseif ($line === "SET FOREIGN_KEY_CHECKS=1;\n" && $step === 2) {
                $step = 3;
                $problem = null;
            }
        }
        if ($sum === null || fgetc($this->fh) !== false) {
            throw new Refused('This backup file is incomplete: its end is missing or something was added after it. It may have been cut short while copying.');
        }
        if (!hash_equals($sum, hash_final($hash))) {
            throw new Refused('This backup file is damaged or was changed: its checksum does not match its content.');
        }
        if ($problem === null && ($step !== 3 || count($dropped) !== count($rows) || ($version === $current && count($rows) !== count($names)))) {
            $problem = 'some tables are missing';
        }
        if ($problem !== null) {
            throw new Refused("This file cannot be restored: $problem.");
        }
        return ['version' => $version, 'made' => $made, 'size' => (int) fstat($this->fh)['size'], 'rows' => $rows];
    }

    /** The number of rows of an INSERT line whose values are only NULL and quoted text; null for anything else. */
    private static function countRows(string $line): ?int
    {
        if (!preg_match('/^INSERT INTO `\w+` \((`\w+`(?:, `\w+`)*+)\) VALUES /', $line, $m)) {
            return null;
        }
        $value = "(?:NULL|'(?:[^'\\\\]++|\\\\.)*+')";
        $row = '/\G\(' . $value . '(?:, ' . $value . '){' . substr_count($m[1], ',') . '}\)(, (?=\()|;\n\z)/s';
        $at = strlen($m[0]);
        $n = 0;
        while (preg_match($row, $line, $r, 0, $at) === 1) {
            $at += strlen($r[0]);
            $n++;
        }
        return $at === strlen($line) ? $n : null;
    }

    /**
     * Runs the file's statements, one per call, as the maintenance account. Only after check().
     * $step is called before each statement ('line', number) and after the first one that changed something ('touched', 0).
     */
    public function load(PDO $maint, callable $step): void
    {
        rewind($this->fh);
        $i = 0;
        $touched = false;
        try {
            while (($line = fgets($this->fh, self::LINE_MAX)) !== false) {
                if (str_starts_with($line, '--')) {
                    continue;
                }
                $step('line', $i++);
                $insert = str_starts_with($line, 'INSERT');
                if ($insert !== $maint->inTransaction()) {   // a table's rows are saved together
                    $insert ? $maint->beginTransaction() : $maint->commit();
                }
                $maint->exec(rtrim($line, ";\n"));
                if (!$touched && str_starts_with($line, 'DROP')) {
                    $touched = true;
                    $step('touched', 0);
                }
            }
        } finally {
            if ($maint->inTransaction()) {
                $maint->rollBack();
            }
            $maint->exec('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    public function __destruct()
    {
        if (isset($this->fh)) {
            fclose($this->fh);
        }
    }
}
