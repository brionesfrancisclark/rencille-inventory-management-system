<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Read-only figures for reports (docs/PLAN.md M8, M14): the inventory valuation of Section 6 and the printable reports
 * R1-R7. Reports select their rows with the conditions of the list pages (ItemService, InventoryService, PriceService), so
 * a report and its page always agree. All money sums are exact DECIMAL arithmetic in the database. A report lists at most
 * ROW_LIMIT rows ('more' = how many are left out); its totals always cover every row.
 */
final class ReportService
{
    /** The items the dashboard values: every active (not archived) item. */
    public const ACTIVE_ITEMS = 'FROM inventory_items i WHERE i.is_archived = 0';
    /** The most rows one report lists and prints. */
    public const ROW_LIMIT = 5000;

    /** The valuation columns (Section 6), for items aliased "i". */
    private const VALUES = 'COUNT(*) AS items, COALESCE(SUM(i.quantity), 0) AS units,
                    COALESCE(SUM(i.quantity * i.capital_price), 0) AS capital,
                    COALESCE(SUM(i.quantity * i.retail_price), 0) AS retail,
                    COALESCE(SUM(i.quantity * (i.retail_price - i.capital_price)), 0) AS profit';
    /** The recorded parts profit columns (D3), for stock-outs aliased "m" (quantity_change is negative there). */
    private const PARTS = 'COALESCE(SUM(-m.quantity_change), 0) AS units,
                    COALESCE(SUM(-m.quantity_change * m.unit_price), 0) AS sales,
                    COALESCE(SUM(-m.quantity_change * m.unit_cost), 0) AS cost,
                    COALESCE(SUM(-m.quantity_change * (m.unit_price - m.unit_cost)), 0) AS profit';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Inventory valuation (docs/PLAN.md Section 6) of a set of items:
     *   items                number of items
     *   units                Σ quantity
     *   capital              total inventory capital         Σ (capital × quantity)
     *   retail               estimated retail value          Σ (retail × quantity)
     *   profit               estimated potential profit      Σ ((retail − capital) × quantity)
     * All sums are exact DECIMAL arithmetic in the database (never floating point); amounts come back as strings
     * such as "13900.45" and can be negative for the profit. $from is the FROM/WHERE part of the query, with the
     * items aliased "i" (default: all active items, as on the dashboard); the item list passes its filtered list.
     *
     * @return array{items: int, units: int, capital: string, retail: string, profit: string}
     */
    public function valuation(string $from = self::ACTIVE_ITEMS, array $params = []): array
    {
        $st = $this->db->prepare(
            'SELECT ' . self::VALUES . " $from"
        );
        $st->execute($params);
        return self::values($st->fetch());
    }

    /** @return array{items: int, units: int, capital: string, retail: string, profit: string} */
    private static function values(array $r): array
    {
        return [
            'items' => (int) $r['items'],
            'units' => (int) $r['units'],
            'capital' => self::amount((string) $r['capital']),
            'retail' => self::amount((string) $r['retail']),
            'profit' => self::amount((string) $r['profit']),
        ];
    }

    /**
     * R1: the valuation per main category and subcategory (only those with items, in the owner's category order) and the
     * grand total, which is valuation() itself. $f: ItemService::filters.
     * Returns ['categories' => [[name, values..., 'subs' => [[name, values...]]]], 'total'].
     */
    public function valuationByCategory(array $f, int $lowDefault): array
    {
        [$from, $params] = ItemService::conditions($f, $lowDefault);
        $cats = [];
        $st = $this->db->prepare('SELECT c.id, c.name, ' . self::VALUES . " $from GROUP BY c.id, c.name, c.sort_order ORDER BY c.sort_order, c.name, c.id");
        $st->execute($params);
        foreach ($st as $r) {
            $cats[(int) $r['id']] = ['name' => $r['name']] + self::values($r) + ['subs' => []];
        }
        $st = $this->db->prepare('SELECT s.category_id, s.name, ' . self::VALUES . " $from GROUP BY s.id, s.category_id, s.name, s.sort_order ORDER BY s.sort_order, s.name, s.id");
        $st->execute($params);
        foreach ($st as $r) {
            $cats[(int) $r['category_id']]['subs'][] = ['name' => $r['name']] + self::values($r);
        }
        return ['categories' => array_values($cats), 'total' => $this->valuation($from, $params)];
    }

    /**
     * R2 and R3: items with their quantity, level and status, by category, subcategory and name; R3 ($f['status'] 'alert',
     * 'out' or 'low') lists the out-of-stock ones first. Returns ['rows', 'more', 'counts' => items, units, ok, low, out].
     */
    public function stock(array $f, int $lowDefault, bool $emptyFirst = false): array
    {
        [$from, $params] = ItemService::conditions($f, $lowDefault);
        $st = $this->db->prepare(
            'SELECT COUNT(*) AS items, COALESCE(SUM(i.quantity), 0) AS units, COALESCE(SUM(i.quantity = 0), 0) AS out_count,
                    COALESCE(SUM(i.quantity > 0 AND i.quantity <= COALESCE(i.low_stock_level, ?)), 0) AS low_count ' . $from
        );
        $st->execute(array_merge([$lowDefault], $params));
        $c = array_map('intval', $st->fetch());
        $st = $this->db->prepare(
            "SELECT i.id, i.item_code, i.name, i.brand, i.model_number, i.unit, i.quantity, COALESCE(i.low_stock_level, ?) AS level,
                    i.low_stock_level IS NULL AS default_level, i.image_url, i.image_file, s.name AS subcategory_name, c.name AS category_name
             $from ORDER BY " . ($emptyFirst ? 'i.quantity > 0, ' : '') . 'c.sort_order, c.name, s.sort_order, s.name, i.name, i.id LIMIT ' . self::ROW_LIMIT
        );
        $st->execute(array_merge([$lowDefault], $params));
        $rows = $st->fetchAll();
        return ['rows' => $rows, 'more' => $c['items'] - count($rows), 'counts' => [
            'items' => $c['items'], 'units' => $c['units'], 'out' => $c['out_count'], 'low' => $c['low_count'],
            'ok' => $c['items'] - $c['out_count'] - $c['low_count']]];
    }

    /**
     * R4: the stock movements of a period, by the day the stock moved, and the units in and out per type and reason.
     * $f: InventoryService::filters. Returns ['rows', 'more', 'groups' => [[type, reason, movements, in, out]], 'total'].
     */
    public function movements(array $f): array
    {
        [$from, $params] = InventoryService::conditions($f);
        $st = $this->db->prepare(
            "SELECT m.movement_type AS type, m.reason, COUNT(*) AS movements, SUM(GREATEST(m.quantity_change, 0)) AS units_in,
                    SUM(GREATEST(-m.quantity_change, 0)) AS units_out
             $from GROUP BY m.movement_type, m.reason ORDER BY m.movement_type, m.reason"
        );
        $st->execute($params);
        $groups = [];
        $total = ['movements' => 0, 'units_in' => 0, 'units_out' => 0];
        foreach ($st as $r) {
            $g = ['type' => $r['type'], 'reason' => $r['reason'], 'movements' => (int) $r['movements'], 'units_in' => (int) $r['units_in'], 'units_out' => (int) $r['units_out']];
            $groups[] = $g;
            foreach ($total as $k => $v) {
                $total[$k] = $v + $g[$k];
            }
        }
        $st = $this->db->prepare(
            "SELECT m.id, m.item_id, m.movement_type, m.reason, m.quantity_change, m.quantity_before, m.quantity_after, m.unit_cost, m.unit_price,
                    m.reference, m.notes, m.movement_date, i.item_code, i.name, i.unit, i.is_archived
               FROM (SELECT m.id AS mid $from ORDER BY m.movement_date, m.id LIMIT " . self::ROW_LIMIT . ') x
               JOIN stock_movements m ON m.id = x.mid JOIN inventory_items i ON i.id = m.item_id
              ORDER BY m.movement_date, m.id'
        );
        $st->execute($params);
        $rows = $st->fetchAll();
        return ['rows' => $rows, 'more' => $total['movements'] - count($rows), 'groups' => $groups, 'total' => $total];
    }

    /**
     * R5: the price changes of a period, oldest first, and their number per source. $f: PriceService::filters.
     * Returns ['rows', 'more', 'sources' => [source => number], 'total'].
     */
    public function prices(array $f): array
    {
        [$from, $params] = PriceService::conditions($f);
        $st = $this->db->prepare("SELECT p.source, COUNT(*) AS n $from GROUP BY p.source ORDER BY p.source");
        $st->execute($params);
        $sources = array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
        $st = $this->db->prepare(
            "SELECT p.id, p.item_id, p.source, p.old_capital_price, p.new_capital_price, p.old_retail_price, p.new_retail_price,
                    p.old_retail_price - p.old_capital_price AS old_profit, p.new_retail_price - p.new_capital_price AS new_profit,
                    p.notes, p.changed_at, i.item_code, i.name, i.is_archived
               FROM (SELECT p.id AS pid $from ORDER BY p.changed_at, p.id LIMIT " . self::ROW_LIMIT . ') x
               JOIN price_history p ON p.id = x.pid JOIN inventory_items i ON i.id = p.item_id
              ORDER BY p.changed_at, p.id'
        );
        $st->execute($params);
        $rows = $st->fetchAll();
        $total = array_sum($sources);
        return ['rows' => $rows, 'more' => $total - count($rows), 'sources' => $sources, 'total' => $total];
    }

    /**
     * R6: recorded parts profit (D3) of a period: units, sales value (price charged), cost (capital when it left) and profit
     * of the parts sold or used in repairs, per item, per category and in total. Parts only: labor and expenses are not
     * recorded. $f: InventoryService::filters (dates, category, subcategory, reason sold or used_in_repair).
     * Returns ['categories' => [[name, units, sales, cost, profit, 'items' => rows]], 'total', 'more', 'count'].
     */
    public function partsProfit(array $f): array
    {
        $reasons = in_array($f['reason'], InventoryService::PRICED, true) ? [$f['reason']] : InventoryService::PRICED;
        $where = ["m.movement_type = 'stock_out'", "m.reason IN ('" . implode("', '", $reasons) . "')"];   // constants, not user text
        $params = [];
        foreach ([['from', 'm.movement_date >= ?'], ['to', 'm.movement_date <= ?'], ['category', 's.category_id = ?'], ['subcategory', 'i.subcategory_id = ?']] as [$k, $sql]) {
            if ($f[$k] !== '' && $f[$k] !== null) {
                $where[] = $sql;
                $params[] = $f[$k];
            }
        }
        $from = 'FROM stock_movements m JOIN inventory_items i ON i.id = m.item_id JOIN subcategories s ON s.id = i.subcategory_id WHERE ' . implode(' AND ', $where);
        $sums = static fn (array $r): array => ['units' => (int) $r['units'], 'sales' => self::amount((string) $r['sales']),
            'cost' => self::amount((string) $r['cost']), 'profit' => self::amount((string) $r['profit'])];

        // One pass over the period's sales gives every item, each category's subtotal (item_id NULL) and the total (both NULL).
        // STRAIGHT_JOIN, twice: first the sales, then their items; left to itself MariaDB reads the sales item by item
        // (5 to 15 s with 40,000 sales, Phase 8 suite N5).
        $st = $this->db->prepare('SELECT STRAIGHT_JOIN x.*, c.name AS category_name, i.item_code, i.name, i.unit, i.is_archived, s.name AS subcategory_name
               FROM (SELECT STRAIGHT_JOIN s.category_id, m.item_id, ' . self::PARTS . " $from GROUP BY s.category_id, m.item_id WITH ROLLUP) x
               LEFT JOIN categories c ON c.id = x.category_id LEFT JOIN inventory_items i ON i.id = x.item_id LEFT JOIN subcategories s ON s.id = i.subcategory_id
              ORDER BY c.sort_order, c.name, c.id, i.name, i.id");
        $st->execute($params);
        $total = ['units' => 0, 'sales' => '0.00', 'cost' => '0.00', 'profit' => '0.00'];
        $cats = [];
        $count = $listed = 0;
        foreach ($st as $r) {   // a category's subtotal sorts before its items (no name)
            if ($r['category_id'] === null) {
                $total = $sums($r);
            } elseif ($r['item_id'] === null) {
                $cats[(int) $r['category_id']] = ['name' => $r['category_name']] + $sums($r) + ['items' => []];
            } else {
                $count++;
                if ($listed < self::ROW_LIMIT) {
                    $cats[(int) $r['category_id']]['items'][] = $sums($r) + $r;
                    $listed++;
                }
            }
        }
        return ['categories' => array_values($cats), 'total' => $total, 'more' => $count - $listed, 'count' => $count];
    }

    /**
     * R7: each phone model (of one brand, or all) with the parts registered for it, archived ones too (marked), as on the
     * model's page; a model without parts has one row with item_id null.
     * Returns ['rows', 'more', 'models', 'empty' => models without parts, 'links'].
     */
    public function compatibility(?int $brandId, int $lowDefault): array
    {
        // The models with their number of parts first; then only the parts of the models that are listed.
        $st = $this->db->prepare('SELECT m.id AS model_id, b.name AS brand_name, m.name AS model_name, m.other_names,
                    (SELECT COUNT(*) FROM item_compatibility l WHERE l.phone_model_id = m.id) AS n
               FROM phone_models m JOIN phone_brands b ON b.id = m.brand_id' . ($brandId === null ? '' : ' WHERE m.brand_id = ?') . '
              ORDER BY b.name, m.name, m.id');
        $st->execute($brandId === null ? [] : [$brandId]);
        $c = ['models' => 0, 'links' => 0, 'empty' => 0];
        $listed = [];
        $size = 0;
        foreach ($st as $m) {
            $n = (int) $m['n'];
            $c['models']++;
            $c['links'] += $n;
            $c['empty'] += $n === 0 ? 1 : 0;
            if ($size < self::ROW_LIMIT) {
                $listed[(int) $m['model_id']] = $m;
                $size += max(1, $n);
            }
        }
        $parts = [];
        if ($listed !== []) {
            $st = $this->db->prepare(
                'SELECT l.phone_model_id, l.notes, i.id AS item_id, i.item_code, i.name, i.unit, i.quantity, i.is_archived,
                        COALESCE(i.low_stock_level, ?) AS level, s.name AS subcategory_name
                   FROM item_compatibility l JOIN inventory_items i ON i.id = l.item_id JOIN subcategories s ON s.id = i.subcategory_id
                  WHERE l.phone_model_id IN (' . implode(',', array_keys($listed)) . ') ORDER BY i.is_archived, i.name, i.id'
            );
            $st->execute([$lowDefault]);
            foreach ($st as $r) {
                $parts[(int) $r['phone_model_id']][] = $r;
            }
        }
        $rows = [];
        foreach ($listed as $id => $m) {
            foreach ($parts[$id] ?? [['item_id' => null]] as $r) {
                $rows[] = $m + $r;
            }
        }
        $rows = array_slice($rows, 0, self::ROW_LIMIT);
        return ['rows' => $rows, 'more' => $c['links'] + $c['empty'] - count($rows), 'models' => $c['models'], 'empty' => $c['empty'], 'links' => $c['links']];
    }

    /** R7: active cellphone parts with no phone model registered yet. Returns ['rows', 'more', 'total']. */
    public function partsWithoutModel(int $lowDefault): array
    {
        $from = "FROM inventory_items i JOIN subcategories s ON s.id = i.subcategory_id JOIN categories c ON c.id = s.category_id
                 WHERE c.detail_type = 'phone_compatibility' AND i.is_archived = 0
                   AND NOT EXISTS (SELECT 1 FROM item_compatibility l WHERE l.item_id = i.id)";
        $total = (int) $this->db->query("SELECT COUNT(*) $from")->fetchColumn();
        $st = $this->db->prepare("SELECT i.id, i.item_code, i.name, i.unit, i.quantity, COALESCE(i.low_stock_level, ?) AS level, s.name AS subcategory_name,
                    c.name AS category_name $from ORDER BY s.sort_order, s.name, i.name, i.id LIMIT " . self::ROW_LIMIT);
        $st->execute([$lowDefault]);
        $rows = $st->fetchAll();
        return ['rows' => $rows, 'more' => $total - count($rows), 'total' => $total];
    }

    /** A DECIMAL sum as a canonical amount with two decimals ("0" for an empty set becomes "0.00"). */
    private static function amount(string $v): string
    {
        if (!preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $v, $m)) {
            throw new \UnexpectedValueException("Not an amount from the database: '$v'.");
        }
        $dec = $m[3] ?? '';
        if (strlen(rtrim(substr($dec, 2), '0')) > 0) {
            throw new \UnexpectedValueException("More than 2 decimals from the database: '$v'.");
        }
        $int = ltrim($m[2], '0');
        $out = ($int === '' ? '0' : $int) . '.' . substr(str_pad($dec, 2, '0'), 0, 2);
        return $m[1] === '-' && $out !== '0.00' ? '-' . $out : $out;
    }
}
