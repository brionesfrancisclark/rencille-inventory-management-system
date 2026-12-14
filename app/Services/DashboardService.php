<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Read-only figures for the dashboard (docs/PLAN.md M2) and the sidebar's alert badge. The money totals come from
 * ReportService::valuation (Section 6, Phase 6); the low / out-of-stock counts from AlertService (M15, Phase 7).
 * All sums are done by the database in DECIMAL, never in floating point. Archived items are ignored.
 * Stock status (M15): out of stock = quantity 0; low = 0 < quantity <= the item's level, else the default.
 */
final class DashboardService
{
    public function __construct(private readonly PDO $db, private readonly SettingsService $settings)
    {
    }

    public function summary(): array
    {
        $level = $this->settings->int('low_stock_default');
        $t = (new ReportService($this->db))->valuation();   // Section 6 totals of the active items (Phase 6)
        $counts = (new AlertService($this->db, $this->settings))->counts();

        $month = date('Y-m-01');
        $st = $this->db->prepare(
            "SELECT COALESCE(SUM(-quantity_change), 0) AS units,
                    COALESCE(SUM(-quantity_change * unit_price), 0) AS sales,
                    COALESCE(SUM(-quantity_change * unit_cost), 0) AS cost
               FROM stock_movements
              WHERE movement_type = 'stock_out' AND reason IN ('sold', 'used_in_repair')
                AND movement_date >= ? AND movement_date <= CURDATE()"
        );
        $st->execute([$month]);
        $p = $st->fetch();

        $low = $this->db->prepare(
            'SELECT i.id, i.item_code, i.name, i.quantity, i.unit, COALESCE(i.low_stock_level, :lvl) AS level
               FROM inventory_items i
              WHERE i.is_archived = 0 AND i.quantity <= COALESCE(i.low_stock_level, :lvl2)
              ORDER BY i.quantity, i.name, i.id
              LIMIT 10'
        );
        $low->execute([':lvl' => $level, ':lvl2' => $level]);

        // The newest 10 movements first, then their items. Written as a plain join (Phase 3), the plan depended on MariaDB's
        // table statistics: reading the movements newest first took 0.2 ms; reading the items first and sorting the whole
        // movement history about 450 ms with 100,000 movements (Phase 7, suite J15; Phase 4 measured the dashboard at
        // 439 ms). This form has only the first plan: the derived table, with its LIMIT, is read first. Same rows, same order.
        $moves = $this->db->query(
            'SELECT m.id, m.movement_type, m.reason, m.quantity_change, m.quantity_after, m.movement_date, m.created_at,
                    i.id AS item_id, i.item_code, i.name
               FROM (SELECT id, item_id, movement_type, reason, quantity_change, quantity_after, movement_date, created_at
                       FROM stock_movements ORDER BY id DESC LIMIT 10) m
               JOIN inventory_items i ON i.id = m.item_id
              ORDER BY m.id DESC'
        )->fetchAll();

        // The newest 5 price rows first, then their items. Written as a plain join, MariaDB read the items first and
        // sorted the whole price history (413 ms with 100,000 price rows; Phase 6, suite H14). Same rows, same order.
        $prices = $this->db->query(
            'SELECT p.id, p.source, p.old_capital_price, p.new_capital_price, p.old_retail_price, p.new_retail_price,
                    p.changed_at, i.id AS item_id, i.item_code, i.name
               FROM (SELECT id, item_id, source, old_capital_price, new_capital_price, old_retail_price, new_retail_price, changed_at
                       FROM price_history ORDER BY id DESC LIMIT 5) p
               JOIN inventory_items i ON i.id = p.item_id
              ORDER BY p.id DESC'
        )->fetchAll();

        return [
            'items' => $t['items'],
            'units' => $t['units'],
            'capital' => $t['capital'],
            'retail' => $t['retail'],
            'potential_profit' => $t['profit'],
            'parts_profit_month' => $this->subtract((string) $p['sales'], (string) $p['cost']),
            'parts_units_month' => (int) $p['units'],
            'month_label' => date('F Y'),
            'low' => $counts['low'],
            'out' => $counts['out'],
            'low_level_default' => $level,
            'low_list' => $low->fetchAll(),
            'movements' => $moves,
            'prices' => $prices,
            'backup' => $this->backupReminder(),
        ];
    }

    /** Low plus out-of-stock items: the number on the sidebar's Alerts badge (AlertService, M15). */
    public function alertCount(): int
    {
        return (new AlertService($this->db, $this->settings))->total();
    }

    /** null when a backup is recent enough; else [days since the last backup or null if none, reminder days]. */
    private function backupReminder(): ?array
    {
        $days = max(1, $this->settings->int('backup_reminder_days'));
        $last = $this->settings->get('last_backup_at');
        if ($last === '') {
            return ['days' => null, 'limit' => $days];
        }
        $ts = strtotime($last);
        if ($ts === false) {
            return ['days' => null, 'limit' => $days];
        }
        $since = intdiv(time() - $ts, 86400);
        return $since >= $days ? ['days' => $since, 'limit' => $days] : null;
    }

    /** $a - $b for DECIMAL strings, computed by the database (exact). */
    private function subtract(string $a, string $b): string
    {
        $st = $this->db->prepare('SELECT CAST(? AS DECIMAL(20,2)) - CAST(? AS DECIMAL(20,2))');
        $st->execute([$a, $b]);
        return (string) $st->fetchColumn();
    }
}
