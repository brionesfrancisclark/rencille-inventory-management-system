<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\Installer;
use PDO;

/**
 * Settings -> Check data (docs/PLAN.md Section 14, docs/DATABASE.md Section 5.3): compares what the system shows with its own
 * history. It only reads and repairs nothing. Every page of this system keeps these rules by itself, so a difference means
 * that the database was changed from outside, for example in phpMyAdmin.
 *
 * The daily account cannot see triggers, so that one check asks the maintenance account, with one SELECT.
 */
final class DataCheckService
{
    /** Items listed per check; the number of all of them is shown as well. */
    public const LIST_LIMIT = 50;

    public function __construct(private readonly PDO $db)
    {
    }

    /** @return array{items: int, stock: array, prices: array, codes: array, triggers: array|null} rows with a problem (none = good) */
    public function run(): array
    {
        return [
            'items' => (int) $this->db->query('SELECT COUNT(*) FROM inventory_items')->fetchColumn(),
            'stock' => $this->stock(),
            'prices' => $this->prices(),
            'codes' => $this->codes(),
            'triggers' => $this->triggers(),
        ];
    }

    /** Items whose quantity is not the sum of their stock movements. */
    private function stock(): array
    {
        return $this->items(
            'CAST(COALESCE(m.total, 0) AS SIGNED) AS history, i.quantity AS shown',
            'LEFT JOIN (SELECT item_id, SUM(quantity_change) AS total FROM stock_movements GROUP BY item_id) m ON m.item_id = i.id
              WHERE i.quantity <> COALESCE(m.total, 0)'
        );
    }

    /** Items whose capital or retail price is not the one of their newest price-history row (or without any row). */
    private function prices(): array
    {
        return $this->items(
            'i.capital_price, i.retail_price, p.new_capital_price, p.new_retail_price',
            'LEFT JOIN (SELECT item_id, MAX(id) AS id FROM price_history GROUP BY item_id) x ON x.item_id = i.id
             LEFT JOIN price_history p ON p.id = x.id
              WHERE p.id IS NULL OR p.new_capital_price <> i.capital_price OR p.new_retail_price <> i.retail_price'
        );
    }

    /** Items whose code is not in the permanent list of used codes. */
    private function codes(): array
    {
        return $this->items('1', 'LEFT JOIN item_codes c ON c.code = i.item_code WHERE c.code IS NULL');
    }

    /** @return array{total: int, rows: list<array>} $columns and $joins are fixed text of this class, never user input */
    private function items(string $columns, string $joins): array
    {
        $rows = $this->db->query("SELECT i.id, i.item_code, i.name, COUNT(*) OVER () AS total, $columns FROM inventory_items i $joins
            ORDER BY i.item_code LIMIT " . self::LIST_LIMIT)->fetchAll();
        return ['total' => (int) ($rows[0]['total'] ?? 0), 'rows' => $rows];
    }

    /** The code rules (triggers) that are missing or not owned by the maintenance account; null = could not be read. */
    private function triggers(): ?array
    {
        try {
            $owner = Config::get()['db']['maint_user'] . '@localhost';
            $found = Database::maint()->query('SELECT trigger_name, definer FROM information_schema.triggers WHERE trigger_schema = DATABASE()')
                ->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (\PDOException $e) {
            error_log('RENCILLE: Check data could not read the triggers: ' . $e->getMessage());
            return null;
        }
        return array_values(array_filter(Installer::TRIGGERS, static fn (string $t): bool => ($found[$t] ?? null) !== $owner));
    }
}
