<?php
declare(strict_types=1);

namespace App\Core;

use App\Services\CategoryService;
use App\Services\InventoryService;
use App\Services\PriceService;
use App\Services\SettingsService;
use PDO;

/**
 * What the report pages share (docs/PLAN.md M14, Section 10): the list of reports, the default period, and the frame
 * with the filters on top, the Print button and the print header (D10). Reports only read.
 */
final class ReportPage
{
    /** key => [number, title, path, icon, what it shows] */
    public const REPORTS = [
        'valuation' => ['R1', 'Inventory Valuation', 'reports/valuation.php', 'bi-cash-stack', 'Items, units, capital, retail value and potential profit per category and subcategory.'],
        'stock-status' => ['R2', 'Stock Status', 'reports/stock-status.php', 'bi-clipboard-check', 'Every item with its quantity and status: in stock, low or out of stock.'],
        'reorder' => ['R3', 'Reorder List', 'reports/reorder.php', 'bi-cart-plus', 'Items that are low or out of stock, with an empty column to write how many to order.'],
        'movements' => ['R4', 'Stock Movements', 'reports/movements.php', 'bi-arrow-left-right', 'What came in and went out in a period, with the totals per type and reason.'],
        'prices' => ['R5', 'Price Changes', 'reports/prices.php', 'bi-graph-up-arrow', 'Every capital and retail price change in a period.'],
        'parts-profit' => ['R6', 'Recorded Parts Profit', 'reports/parts-profit.php', 'bi-coin', 'Sales value, cost and profit of parts sold or used in repairs. Parts only: labor and expenses are not included.'],
        'compatibility' => ['R7', 'Phone Compatibility', 'reports/compatibility.php', 'bi-phone', 'Each phone model with its registered parts, and cellphone parts with no model registered yet.'],
        'expenses' => ['R8', 'Expenses & Cash Outflow', 'reports/expenses.php', 'bi-wallet2', 'Business operating expenses by category and month by month, with the owner’s personal withdrawals kept apart. Recorded expenses, not the cash on hand.'],
    ];
    /** The permission each report needs (update 0004; the report pages check it, the Reports page lists only these). */
    public const PERMISSIONS = [
        'valuation' => 'reports.valuation', 'stock-status' => 'reports.stock', 'reorder' => 'reports.stock', 'movements' => 'reports.stock',
        'prices' => 'prices.reports', 'parts-profit' => 'reports.profit', 'compatibility' => 'reports.inventory', 'expenses' => 'expenses.reports',
    ];
    /** Stock statuses R2 and R3 can be limited to. */
    public const STATUS = ['ok' => 'In stock', 'low' => 'Low stock', 'out' => 'Out of stock'];

    /** The two parts of R7. */
    public const SHOW = ['models' => 'Models and their parts', 'without' => 'Parts without a model'];

    /** The query string with the period set to this month when the page is opened without any dates. */
    public static function withMonth(array $q): array
    {
        return isset($q['from']) || isset($q['to']) ? $q : ['from' => date('Y-m-01'), 'to' => date('Y-m-d')] + $q;
    }

    /**
     * Shows a report. $fields: the filters it has (from-to, type, reason, priced, source, category, status, brand, show); $f:
     * their values; $data: for the report's own view (app/Views/reports/<key>.php), with 'count' for the print header.
     */
    public static function show(PDO $db, string $key, array $fields, array $f, array $data): void
    {
        [, $title, $path, $icon] = self::REPORTS[$key];
        $data += ['key' => $key, 'title' => $title, 'path' => $path, 'icon' => $icon, 'fields' => $fields, 'f' => $f, 'brands' => [],
            'cats' => (new CategoryService($db))->filterChoices(), 'business' => (new SettingsService($db))->get('business_name')];
        View::page('reports/' . $key, $data + [
            'words' => self::words($fields, $f, $data['cats'], $data['brands']),
            'crumbs' => [['Dashboard', 'index.php'], ['Reports', 'reports/index.php']],
            'actions' => Auth::can('reports.print')
                ? '<button type="button" class="btn btn-outline-primary js-only" hidden data-print><i class="bi bi-printer" aria-hidden="true"></i> Print</button>' : '',
        ], 'reports');
    }

    /** The filters in words, for the print header. */
    private static function words(array $fields, array $f, array $cats, array $brands): array
    {
        $day = static fn (string $d): string => date('M j, Y', (int) strtotime($d));
        $out = [];
        foreach ($fields as $field) {
            $v = $f[$field] ?? null;
            if ($field === 'from-to') {
                $out[] = $f['from'] === '' && $f['to'] === '' ? 'All dates'
                    : 'Dates ' . ($f['from'] !== '' ? $day($f['from']) : 'start') . ' – ' . ($f['to'] !== '' ? $day($f['to']) : 'today');
            } elseif ($field === 'category') {
                foreach ($cats as $c) {
                    if ($f['category'] === (int) $c['id']) {
                        $out[] = 'Category ' . $c['name'];
                    }
                    foreach ($c['subcategories'] as $s) {
                        if ($f['subcategory'] === (int) $s['id']) {
                            $out[] = 'Subcategory ' . $c['name'] . ' › ' . $s['name'];
                        }
                    }
                }
            } elseif ($field === 'priced') {
                $out[] = in_array($f['reason'], InventoryService::PRICED, true) ? 'Only ' . mb_strtolower(InventoryService::reasonLabel($f['reason'])) : null;
            } elseif ($field === 'brand') {
                foreach ($brands as $b) {
                    $out[] = $v === (int) $b['id'] ? 'Brand ' . $b['name'] : null;
                }
            } elseif ($v !== null && $v !== '') {
                $out[] = match ($field) {
                    'type' => 'Type ' . InventoryService::TYPES[$v],
                    'reason' => 'Reason ' . InventoryService::reasonLabel($v),
                    'source' => 'Source: ' . PriceService::SOURCES[$v],
                    'status' => 'Only ' . mb_strtolower(self::STATUS[$v]),
                    'show' => self::SHOW[$v],
                };
            }
        }
        return array_values(array_filter($out));
    }
}
