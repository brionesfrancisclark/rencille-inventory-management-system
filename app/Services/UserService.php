<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Permissions;
use PDO;
use PDOException;

/**
 * The accounts (docs/PLAN.md M1, Section 4.3) and login throttling.
 * The one administrator (role 'admin') may do everything. Since update 0004 the administrator can add staff accounts
 * (role 'staff'), each with its own permissions (App\Core\Permissions) and an active switch, and the account events are
 * kept in user_activity. The database itself allows only one administrator (the singleton column is 1 only for it, and
 * unique), so a second administrator is impossible even if two setups run at the same moment, and no staff account can
 * ever become one: staff rows are written only with role 'staff'.
 */
final class UserService
{
    /** user_activity actions and how they read. */
    public const ACTIONS = [
        'login' => 'Logged in', 'created' => 'Account created', 'details' => 'Details changed', 'permissions' => 'Permissions changed',
        'password_reset' => 'Password set by another account', 'password_changed' => 'Own password changed',
        'activated' => 'Account switched on', 'deactivated' => 'Account switched off', 'denied' => 'Refused: no permission',
    ];

    /** Throttling: this many failed logins within the window lock logging in for LOCK_SECONDS. */
    public const MAX_FAILURES = 5;
    public const WINDOW_SECONDS = 15 * 60;
    public const LOCK_SECONDS = 15 * 60;

    /** A bcrypt hash of a random, discarded password (cost 12, like real ones): checked for unknown usernames. */
    private const DUMMY_HASH = '$2y$12$WLLLf4gaX1IfgEVuN4P3CuzlTfKVpEzz8HywjKspEpYQZramg1Nm6';

    public function __construct(private readonly PDO $db)
    {
    }

    /** True once first-run setup has made the administrator. */
    public function exists(): bool
    {
        return (bool) $this->db->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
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
        return $this->db->query("SELECT * FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetch() ?: null;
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
            $st = $this->db->prepare("INSERT INTO users (role, singleton, username, full_name, password_hash, password_changed_at) VALUES ('admin', 1, ?, ?, ?, NOW())");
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
     * The account if $username and $password are right, else null. The same work is done for an
     * unknown username (a dummy hash is checked), so the answer time does not tell which part was wrong.
     * A switched-off staff account is returned too: the login page refuses it (after the password was right).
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
     * after the last of them. Failures before a later successful login with the same username (see below), and
     * before the administrator's last password change or reset, do not count. Both are decided by the attempt's number (id), which is exact even
     * within one second; times have whole seconds only (found in Phase 4: a failure in the same second as
     * the change was not counted). Attempts made while locked are not checked and not recorded, so
     * the right password does not help while locked. Times are the database's.
     */
    public function lockedSeconds(string $ip): int
    {
        // Update 0004 (staff accounts): a successful login clears only the failures typed with the SAME username (or with a
        // username no account has, i.e. typing mistakes). Otherwise a staff member could guess at the administrator's
        // password and clear the count again and again by logging in with their own account.
        $st = $this->db->prepare(
            'SELECT TIMESTAMPDIFF(SECOND, f.attempted_at, NOW()) AS age
               FROM login_attempts f
              WHERE f.ip_address = :ip AND f.succeeded = 0
                AND f.attempted_at > NOW() - INTERVAL :span SECOND
                AND NOT EXISTS (SELECT 1 FROM login_attempts s
                                 WHERE s.ip_address = :ip2 AND s.succeeded = 1 AND s.id > f.id
                                   AND (s.username = f.username OR NOT EXISTS (SELECT 1 FROM users u WHERE u.username = f.username)))
                AND f.attempted_at >= COALESCE((SELECT MAX(password_changed_at) FROM users WHERE role = \'admin\'), \'1000-01-01\')
                AND f.id > COALESCE((SELECT CAST(setting_value AS UNSIGNED) FROM system_settings WHERE setting_key = :after), 0)
              ORDER BY f.id DESC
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
     * An account changes its OWN password (settings/password.php). Ends every other login of that account: sessions
     * remember a fingerprint of the password hash (Auth), which no longer matches. For the administrator it also clears a
     * pending "must change the temporary password" mark and lifts a login lock, as before update 0004; a staff account's
     * change does neither (the lock and the mark belong to the administrator).
     */
    public function changePassword(int $id, string $newPassword): array
    {
        $isAdmin = ($this->find($id)['role'] ?? '') === 'admin';
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE users SET password_hash = ?, password_changed_at = NOW() WHERE id = ?')
                ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $id]);
            if ($isAdmin) {
                (new SettingsService($this->db))->set(SettingsService::PASSWORD_RESET_PENDING, '');
                $this->markPasswordSet();
            }
            $this->log($id, $id, 'password_changed', null);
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
            $this->log($id, null, 'password_reset', 'Temporary password from tools\\reset-password.bat');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $temp;
    }

    /** My account: an account changes its own full name and username. Refused when the username is taken. */
    public function updateAccount(int $id, string $fullName, string $username): void
    {
        $old = $this->find($id);
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE users SET full_name = ?, username = ? WHERE id = ?')->execute([$fullName, $username, $id]);
            $changes = $old === null ? [] : self::differences($old, ['full_name' => $fullName, 'username' => $username]);
            if ($changes !== []) {
                $this->log($id, $id, 'details', implode('; ', $changes));
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw self::takenUsername($e);
        }
    }

    public function setTheme(int $id, string $theme): void
    {
        $this->db->prepare('UPDATE users SET theme = ? WHERE id = ?')->execute([$theme, $id]);
    }

    // ------------------------------------------------------------------------------------------- staff accounts (0004)

    /** Every staff account, active ones first, with the number of permissions it has. Never the administrator. */
    public function staff(): array
    {
        return $this->db->query(
            "SELECT u.id, u.username, u.full_name, u.is_active, u.last_login_at, u.created_at, u.password_changed_at,
                    (SELECT COUNT(*) FROM user_permissions p WHERE p.user_id = u.id) AS permission_count
               FROM users u
              WHERE u.role = 'staff'
              ORDER BY u.is_active DESC, u.full_name, u.id"
        )->fetchAll();
    }

    /** A staff account, or null (also for the administrator's id: it is never handled as staff). */
    public function findStaff(int $id): ?array
    {
        $st = $this->db->prepare("SELECT * FROM users WHERE id = ? AND role = 'staff'");
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /**
     * Adds a staff account. It has no permission at all until the administrator gives some. Always role 'staff' (and
     * singleton NULL): nothing here can make an administrator. Refused (field 'username') when the username is taken.
     */
    public function createStaff(string $fullName, string $username, string $password, bool $active, int $actorId): array
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare("INSERT INTO users (role, singleton, is_active, username, full_name, password_hash, password_changed_at)
                                VALUES ('staff', NULL, ?, ?, ?, ?, NOW())")
                ->execute([$active ? 1 : 0, $username, $fullName, password_hash($password, PASSWORD_DEFAULT)]);
            $id = (int) $this->db->lastInsertId();
            $this->log($id, $actorId, 'created', "Username $username" . ($active ? '' : '; switched off'));
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw self::takenUsername($e);
        }
        return $this->find($id);
    }

    /**
     * Changes a staff account's full name, username and active status. Switching an account off ends its open logins at
     * their next click (Auth checks is_active on every page). Only rows with role 'staff' are ever changed.
     */
    public function updateStaff(int $id, string $fullName, string $username, bool $active, int $actorId): void
    {
        $old = $this->findStaff($id);
        if ($old === null) {
            throw new Refused('This staff account does not exist.');
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare("UPDATE users SET full_name = ?, username = ?, is_active = ? WHERE id = ? AND role = 'staff'")
                ->execute([$fullName, $username, $active ? 1 : 0, $id]);
            $changes = self::differences($old, ['full_name' => $fullName, 'username' => $username]);
            if ($changes !== []) {
                $this->log($id, $actorId, 'details', implode('; ', $changes));
            }
            if ((int) $old['is_active'] !== ($active ? 1 : 0)) {
                $this->log($id, $actorId, $active ? 'activated' : 'deactivated', null);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw self::takenUsername($e);
        }
    }

    /**
     * Another account sets a staff account's password (Staff Management, "Change password"). The old password is never
     * read or shown; only its hash is replaced. Every open login of that staff account ends at its next click (the
     * password fingerprint in its session no longer matches). The administrator's login lock is not touched.
     */
    public function setStaffPassword(int $id, string $newPassword, int $actorId): void
    {
        if ($this->findStaff($id) === null) {
            throw new Refused('This staff account does not exist.');
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare("UPDATE users SET password_hash = ?, password_changed_at = NOW() WHERE id = ? AND role = 'staff'")
                ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $id]);
            $this->log($id, $actorId, 'password_reset', null);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** The permission codes of an account (known codes only, catalogue order). The administrator has none: it needs none. */
    public function permissions(int $id): array
    {
        $st = $this->db->prepare("SELECT p.permission FROM user_permissions p JOIN users u ON u.id = p.user_id WHERE p.user_id = ? AND u.role = 'staff'");
        $st->execute([$id]);
        return Permissions::clean($st->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Replaces a staff account's permissions with $codes (unknown codes are dropped). For the administrator's Permissions
     * page only: the caller must have checked that the one acting is the administrator. Returns [added, removed].
     */
    public function setPermissions(int $id, array $codes, int $actorId): array
    {
        $codes = Permissions::clean($codes);
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare("SELECT id FROM users WHERE id = ? AND role = 'staff' FOR UPDATE");
            $st->execute([$id]);
            if ($st->fetchColumn() === false) {
                throw new Refused('This staff account does not exist.');
            }
            $before = $this->permissions($id);
            $added = array_values(array_diff($codes, $before));
            $removed = array_values(array_diff($before, $codes));
            if ($removed !== []) {
                $del = $this->db->prepare('DELETE FROM user_permissions WHERE user_id = ? AND permission = ?');
                foreach ($removed as $code) {
                    $del->execute([$id, $code]);
                }
            }
            if ($added !== []) {
                $ins = $this->db->prepare('INSERT INTO user_permissions (user_id, permission, granted_by) VALUES (?, ?, ?)');
                foreach ($added as $code) {
                    $ins->execute([$id, $code, $actorId]);
                }
            }
            // Codes no longer in the catalogue are removed too, so the table holds only what the page shows.
            $known = array_keys(Permissions::all());
            $st = $this->db->prepare('SELECT permission FROM user_permissions WHERE user_id = ?');
            $st->execute([$id]);
            foreach (array_diff($st->fetchAll(PDO::FETCH_COLUMN), $known) as $old) {
                $this->db->prepare('DELETE FROM user_permissions WHERE user_id = ? AND permission = ?')->execute([$id, $old]);
            }
            if ($added !== [] || $removed !== []) {
                $name = static fn (array $list): string => implode(', ', array_map([Permissions::class, 'name'], $list));
                $this->log($id, $actorId, 'permissions', trim(($added !== [] ? 'Given: ' . $name($added) . '. ' : '')
                    . ($removed !== [] ? 'Taken away: ' . $name($removed) . '.' : '')));
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return [$added, $removed];
    }

    /** Records an account event (user_activity). $actorId null: the system itself. */
    public function log(int $userId, ?int $actorId, string $action, ?string $details): void
    {
        if (!isset(self::ACTIONS[$action])) {
            throw new \InvalidArgumentException("Unknown account event '$action'.");
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $ip = is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
        $this->db->prepare('INSERT INTO user_activity (user_id, actor_id, action, details, ip_address) VALUES (?, ?, ?, ?, ?)')
            ->execute([$userId, $actorId, $action, $details === null ? null : mb_substr($details, 0, 2000), $ip]);
    }

    /** The newest account events of one account, with the name of who did each. */
    public function activity(int $userId, int $limit = 50): array
    {
        $st = $this->db->prepare(
            'SELECT a.*, x.full_name AS actor_name
               FROM user_activity a LEFT JOIN users x ON x.id = a.actor_id
              WHERE a.user_id = ?
              ORDER BY a.id DESC
              LIMIT ' . max(1, min(500, $limit))
        );
        $st->execute([$userId]);
        return $st->fetchAll();
    }

    /**
     * What one account recorded in the inventory, the prices and the expenses (newest first): the staff activity page.
     * Only facts the records already hold; quantities, no money.
     */
    public function recentWork(int $userId, int $limit = 30): array
    {
        $limit = max(1, min(200, $limit));
        $st = $this->db->prepare(
            "(SELECT 'movement' AS kind, m.created_at AS at, i.item_code, i.name, m.movement_type AS what, m.reason, m.quantity_change AS qty, m.item_id AS ref
                FROM stock_movements m JOIN inventory_items i ON i.id = m.item_id WHERE m.user_id = ?)
             UNION ALL
             (SELECT 'price', p.changed_at, i.item_code, i.name, p.source, NULL, NULL, p.item_id
                FROM price_history p JOIN inventory_items i ON i.id = p.item_id WHERE p.user_id = ?)
             UNION ALL
             (SELECT 'expense', h.changed_at, NULL, e.title, h.change_type, NULL, NULL, h.expense_id
                FROM expense_history h JOIN expenses e ON e.id = h.expense_id WHERE h.user_id = ?)
             ORDER BY at DESC
             LIMIT $limit"
        );
        $st->execute([$userId, $userId, $userId]);
        return $st->fetchAll();
    }

    /** "Full name: A → B" lines for what changed. */
    private static function differences(array $old, array $new): array
    {
        $labels = ['full_name' => 'Full name', 'username' => 'Username'];
        $out = [];
        foreach ($new as $k => $v) {
            if ((string) $old[$k] !== $v) {
                $out[] = $labels[$k] . ': ' . $old[$k] . ' → ' . $v;
            }
        }
        return $out;
    }

    /** A duplicate username (1062 on uq_users_username) as a Refused for the username field; anything else unchanged. */
    private static function takenUsername(\Throwable $e): \Throwable
    {
        if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062 && str_contains((string) ($e->errorInfo[2] ?? ''), 'uq_users_username')) {
            return new Refused('This username is already used by another account. Choose another one.', 'username');
        }
        return $e;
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
