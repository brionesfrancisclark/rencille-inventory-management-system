<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use PDOException;

/**
 * The one administrator account (docs/PLAN.md M1, Section 4.3) and login throttling.
 * The database itself allows only one row in `users` (singleton column), so a second administrator
 * is impossible even if two setups run at the same moment.
 */
final class UserService
{
    /** Throttling: this many failed logins within the window lock logging in for LOCK_SECONDS. */
    public const MAX_FAILURES = 5;
    public const WINDOW_SECONDS = 15 * 60;
    public const LOCK_SECONDS = 15 * 60;

    /** A bcrypt hash of a random, discarded password (cost 12, like real ones): checked for unknown usernames. */
    private const DUMMY_HASH = '$2y$12$WLLLf4gaX1IfgEVuN4P3CuzlTfKVpEzz8HywjKspEpYQZramg1Nm6';

    public function __construct(private readonly PDO $db)
    {
    }

    public function exists(): bool
    {
        return (bool) $this->db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    public function find(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** The administrator (there is at most one), or null before first-run setup. */
    public function admin(): ?array
    {
        return $this->db->query('SELECT * FROM users ORDER BY id LIMIT 1')->fetch() ?: null;
    }

    /** First-run setup. Throws AlreadySetUp when an administrator exists (also when another setup won a race). */
    public function create(string $fullName, string $username, string $password): array
    {
        if ($this->exists()) {
            throw new AlreadySetUp();
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare('INSERT INTO users (username, full_name, password_hash, password_changed_at) VALUES (?, ?, ?, NOW())');
            $st->execute([$username, $fullName, $hash]);
            $id = (int) $this->db->lastInsertId();
            $this->markPasswordSet();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {   // duplicate singleton: another administrator exists
                throw new AlreadySetUp();
            }
            throw $e;
        }
        return $this->find($id);
    }

    /** Failed logins recorded until now no longer count towards the lock (see lockedSeconds()). Inside the caller's transaction. */
    private function markPasswordSet(): void
    {
        $last = (int) $this->db->query('SELECT COALESCE(MAX(id), 0) FROM login_attempts')->fetchColumn();
        (new SettingsService($this->db))->set(SettingsService::LOGIN_FAILURES_AFTER_ID, (string) $last);
    }

    /**
     * The administrator if $username and $password are right, else null. The same work is done for an
     * unknown username (a dummy hash is checked), so the answer time does not tell which part was wrong.
     */
    public function checkPassword(string $username, string $password): ?array
    {
        $st = $this->db->prepare('SELECT * FROM users WHERE username = ?');
        $st->execute([$username]);
        $user = $st->fetch() ?: null;
        $hash = $user['password_hash'] ?? self::DUMMY_HASH;
        $ok = password_verify($password, $hash) && $user !== null;
        if (!$ok) {
            return null;
        }
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $this->db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
            $user = $this->find((int) $user['id']);
        }
        return $user;
    }

    public function recordAttempt(string $username, string $ip, bool $succeeded): void
    {
        $this->db->prepare('INSERT INTO login_attempts (username, ip_address, succeeded) VALUES (?, ?, ?)')
            ->execute([mb_substr($username, 0, 50), substr($ip, 0, 45), $succeeded ? 1 : 0]);
    }

    /**
     * Seconds until logging in from $ip is allowed again; 0 when it is not locked.
     * Locked when the last MAX_FAILURES failed logins all fell within WINDOW_SECONDS, for LOCK_SECONDS
     * after the last of them. Failures before the last successful login, and before the last password
     * change or reset, do not count. Both are decided by the attempt's number (id), which is exact even
     * within one second; times have whole seconds only (found in Phase 4: a failure in the same second as
     * the change was not counted). Attempts made while locked are not checked and not recorded, so
     * the right password does not help while locked. Times are the database's.
     */
    public function lockedSeconds(string $ip): int
    {
        $st = $this->db->prepare(
            'SELECT TIMESTAMPDIFF(SECOND, attempted_at, NOW()) AS age
               FROM login_attempts
              WHERE ip_address = :ip AND succeeded = 0
                AND attempted_at > NOW() - INTERVAL :span SECOND
                AND id > COALESCE((SELECT MAX(id) FROM login_attempts WHERE ip_address = :ip2 AND succeeded = 1), 0)
                AND attempted_at >= COALESCE((SELECT MAX(password_changed_at) FROM users), \'1000-01-01\')
                AND id > COALESCE((SELECT CAST(setting_value AS UNSIGNED) FROM system_settings WHERE setting_key = :after), 0)
              ORDER BY id DESC
              LIMIT ' . self::MAX_FAILURES
        );
        $st->execute([':ip' => $ip, ':ip2' => $ip, ':span' => self::WINDOW_SECONDS + self::LOCK_SECONDS, ':after' => SettingsService::LOGIN_FAILURES_AFTER_ID]);
        $ages = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (count($ages) < self::MAX_FAILURES) {
            return 0;
        }
        $newest = $ages[0];
        $oldest = $ages[self::MAX_FAILURES - 1];
        if ($oldest - $newest > self::WINDOW_SECONDS) {
            return 0;
        }
        return max(0, self::LOCK_SECONDS - $newest);
    }

    public function recordLogin(int $id): void
    {
        $this->db->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$id]);
    }

    /**
     * Sets a new password and ends every other login: sessions remember a fingerprint of the password hash
     * (Auth), which no longer matches. Also clears a pending "must change the temporary password" mark.
     */
    public function changePassword(int $id, string $newPassword): array
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE users SET password_hash = ?, password_changed_at = NOW() WHERE id = ?')
                ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $id]);
            (new SettingsService($this->db))->set(SettingsService::PASSWORD_RESET_PENDING, '');
            $this->markPasswordSet();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->find($id);
    }

    /**
     * tools/reset-password.php (D6): a new random temporary password that must be changed after the next
     * login. Ends every login and lifts a login lock (earlier failures no longer count).
     */
    public function resetToTemporary(int $id): string
    {
        $temp = self::temporaryPassword();
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE users SET password_hash = ?, password_changed_at = NOW() WHERE id = ?')
                ->execute([password_hash($temp, PASSWORD_DEFAULT), $id]);
            (new SettingsService($this->db))->set(SettingsService::PASSWORD_RESET_PENDING, '1');
            $this->markPasswordSet();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $temp;
    }

    public function updateAccount(int $id, string $fullName, string $username): void
    {
        $this->db->prepare('UPDATE users SET full_name = ?, username = ? WHERE id = ?')->execute([$fullName, $username, $id]);
    }

    public function setTheme(int $id, string $theme): void
    {
        $this->db->prepare('UPDATE users SET theme = ? WHERE id = ?')->execute([$theme, $id]);
    }

    /** 12 random characters in 3 groups (e.g. "k7mq-4xpt-9hcr"), without look-alike characters (0/o, 1/l/i). */
    public static function temporaryPassword(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < 12; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)] . ($i % 4 === 3 && $i < 11 ? '-' : '');
        }
        return $out;
    }
}
