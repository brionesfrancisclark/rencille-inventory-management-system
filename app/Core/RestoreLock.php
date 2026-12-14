<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Keeps every other page out while a restore replaces the tables. Each page request holds the lock shared; a restore holds
 * it alone, so it starts only when no other request is still saving something. The lock belongs to the request: Windows
 * releases it even when the program is stopped half-way.
 */
final class RestoreLock
{
    private const FILE = '/restore.lock';

    /** @var resource|null */
    private static $fh = null;

    /** For a normal page: false when a restore is running. (A missing backup folder never blocks the pages.) */
    public static function shared(string $dir): bool
    {
        self::release();
        $fh = @fopen($dir . self::FILE, 'cb');
        if ($fh === false) {
            return true;
        }
        if (!flock($fh, LOCK_SH | LOCK_NB)) {
            fclose($fh);
            return false;
        }
        self::$fh = $fh;
        return true;
    }

    /** For a restore: waits until every other request has finished, at most $seconds; false when that did not happen. */
    public static function exclusive(string $dir, int $seconds = 15): bool
    {
        self::release();
        $fh = @fopen($dir . self::FILE, 'cb');
        if ($fh === false) {
            return false;
        }
        for ($i = 0; !flock($fh, LOCK_EX | LOCK_NB); $i++) {
            if ($i >= $seconds * 10) {
                fclose($fh);
                return false;
            }
            usleep(100000);
        }
        self::$fh = $fh;
        return true;
    }

    public static function release(): void
    {
        if (self::$fh !== null) {
            fclose(self::$fh);   // also releases the lock
            self::$fh = null;
        }
    }
}
