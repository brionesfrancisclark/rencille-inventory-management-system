<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Paginator;
use PDO;

/**
 * Low-stock and out-of-stock alerts (docs/PLAN.md M15). Computed from the items every time, never stored, so they can
 * never be out of date. Out of stock: quantity 0. Low: 0 < quantity <= the item's own low-stock level, else the
 * default level from Settings. Archived items are ignored (they always have 0 and are out of use).
 */
final class AlertService
{
    public const PER_PAGE = 25;
    public const TABS = ['out' => 'Out of stock', 'low' => 'Low stock'];

    public function __construct(private readonly PDO $db, private readonly SettingsService $settings)
    {
    }

    /** The default low-stock level (Settings), used for items without their own level. */
    public function defaultLevel(): int
    {
        return $this->settings->int('low_stock_default');
    }

    /** @return array{low: int, out: int} */
    public function counts(): array
    {
        $st = $this->db->prepare(
            'SELECT COALESCE(SUM(quantity = 0), 0) AS out_count,
                    COALESCE(SUM(quantity > 0 AND quantity <= COALESCE(low_stock_level, ?)), 0) AS low_count
               FROM inventory_items WHERE is_archived = 0'
        );
        $st->execute([$this->defaultLevel()]);
        $r = $st->fetch();
        return ['low' => (int) $r['low_count'], 'out' => (int) $r['out_count']];
    }

    /** Low plus out-of-stock items: the number on the sidebar's Alerts badge. */
    public function total(): int
    {
        $c = $this->counts();
        return $c['low'] + $c['out'];
    }

    /**
     * One tab of the Alerts page: 'out' by name; 'low' with the fewest units first. Each row with its level and
     * whether that is the default. Returns ['rows', 'pager'].
     */
    public function items(string $tab, int $page): array
    {
        $level = $this->defaultLevel();
        if ($tab === 'out') {
            $where = 'i.is_archived = 0 AND i.quantity = 0';
            $order = 'i.name, i.id';
            $params = [];
        } else {
            $where = 'i.is_archived = 0 AND i.quantity > 0 AND i.quantity <= COALESCE(i.low_stock_level, ?)';
            $order = 'i.quantity, i.name, i.id';
            $params = [$level];
        }
        $st = $this->db->prepare("SELECT COUNT(*) FROM inventory_items i WHERE $where");
        $st->execute($params);
        $pager = new Paginator((int) $st->fetchColumn(), $page, self::PER_PAGE);
        $st = $this->db->prepare(
            "SELECT i.id, i.item_code, i.name, i.unit, i.quantity, i.capital_price, i.retail_price,
                    COALESCE(i.low_stock_level, ?) AS level, i.low_stock_level IS NULL AS level_is_default,
                    s.name AS subcategory_name, c.name AS category_name
               FROM inventory_items i JOIN subcategories s ON s.id = i.subcategory_id JOIN categories c ON c.id = s.category_id
              WHERE $where ORDER BY $order LIMIT " . $pager->perPage . ' OFFSET ' . (($pager->page - 1) * $pager->perPage)
        );
        $st->execute(array_merge([$level], $params));
        return ['rows' => $st->fetchAll(), 'pager' => $pager];
    }
}
