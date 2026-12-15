<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Validator;
use PDO;

/**
 * System settings (docs/PLAN.md M17), stored as rows of `system_settings` (seeded by database/seed.sql).
 * Each Settings tab is a section with its own fields and rules.
 */
final class SettingsService
{
    /** Set to '1' by tools/reset-password (D6) until the administrator chooses a new password. Not seeded: added when first used. */
    public const PASSWORD_RESET_PENDING = 'password_reset_pending';
    /**
     * The highest `login_attempts` id when the password was last set (setup, change, reset): only failed logins
     * recorded after it count towards the lock. Exact even within one second, which the times alone are not.
     * Not seeded: added when first used (like PASSWORD_RESET_PENDING).
     */
    public const LOGIN_FAILURES_AFTER_ID = 'login_failures_after_id';

    /**
     * section => field => [label, kind, min, max]; kind 'text' (characters), 'int' (value), 'bool' (a tick box: '1' or '0')
     * or 'money' (a peso amount; min and max unused).
     */
    public const SECTIONS = [
        'business' => [
            'business_name'    => ['Business name', 'text', 1, 150],
            'business_address' => ['Address', 'text', 0, 255],
            'business_contact' => ['Contact number or e-mail', 'text', 0, 100],
        ],
        'inventory' => [
            'low_stock_default' => ['Default low-stock level', 'int', 0, 99999],
        ],
        'security' => [
            'session_idle_minutes' => ['Log out after this many idle minutes', 'int', 5, 240],
        ],
        'backup' => [
            'backup_reminder_days' => ['Remind me to back up after this many days', 'int', 1, 365],
        ],
        'catalog' => [
            'catalog_enabled'     => ['Turn on the retail page for customers', 'bool', 0, 1],
            'catalog_show_prices' => ['Show retail prices on the retail page', 'bool', 0, 1],
        ],
        'expenses' => [
            'expense_monthly_budget' => ['Monthly budget for business operating expenses', 'money', 0, 0],
        ],
    ];

    public const DEFAULTS = [
        'business_name' => 'RENCILLE COMPUTER AND CELLPHONE REPAIR',
        'business_address' => '',
        'business_contact' => '',
        'low_stock_default' => '5',
        'session_idle_minutes' => '30',
        'backup_reminder_days' => '7',
        'last_backup_at' => '',
        'catalog_enabled' => '1',       // not seeded: these two defaults apply until the owner saves the Retail page tab
        'catalog_show_prices' => '1',
        'expense_monthly_budget' => '0.00',   // not seeded: 0 means no budget, so the Expenses page shows none
        self::PASSWORD_RESET_PENDING => '',
    ];

    private ?array $cache = null;

    public function __construct(private readonly PDO $db)
    {
    }

    /** Every setting, with the defaults for any row that is missing. */
    public function all(): array
    {
        if ($this->cache === null) {
            $rows = $this->db->query('SELECT setting_key, setting_value FROM system_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
            $this->cache = $rows + self::DEFAULTS;
        }
        return $this->cache;
    }

    public function get(string $key): string
    {
        return (string) ($this->all()[$key] ?? '');
    }

    public function int(string $key): int
    {
        return (int) $this->get($key);
    }

    public function set(string $key, string $value): void
    {
        $this->db->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
        $this->cache = null;
    }

    /**
     * Checks a submitted section. Returns [values, errors]; values are ready to save when errors is empty.
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    public function validate(string $section, array $input): array
    {
        if (!isset(self::SECTIONS[$section])) {
            throw new \InvalidArgumentException("Unknown settings section '$section'.");
        }
        $v = new Validator($input);
        $values = [];
        foreach (self::SECTIONS[$section] as $key => [$label, $kind, $min, $max]) {
            $values[$key] = match ($kind) {
                'int' => (string) $v->int($key, $label, $min, $max),
                'bool' => $v->ticked($key) ? '1' : '0',
                'money' => $v->money($key, $label),
                default => $v->text($key, $label, $min, $max),
            };
        }
        return [$values, $v->errors()];
    }

    /** Saves the values of one section together (all or nothing). */
    public function save(array $values): void
    {
        $this->db->beginTransaction();
        try {
            foreach ($values as $key => $value) {
                $this->set($key, $value);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
