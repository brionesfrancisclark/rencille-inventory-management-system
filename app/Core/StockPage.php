<?php
declare(strict_types=1);

namespace App\Core;

use App\Services\InventoryService;
use App\Services\ItemService;
use App\Services\SettingsService;
use PDO;

/**
 * What the Stock In, Stock Out and Adjust pages share (docs/PLAN.md M9, M10, Section 10): the item picker shown
 * until an item is chosen, finding the chosen item, and the texts that describe a saved movement.
 */
final class StockPage
{
    /** page => [title, sidebar entry, path] */
    public const PAGES = [
        'in' => ['Stock In', 'stock-in', 'stock/in.php'],
        'out' => ['Stock Out', 'stock-out', 'stock/out.php'],
        'adjust' => ['Adjust Stock', 'adjust', 'stock/adjust.php'],
    ];

    /** The picker (no item chosen yet): a search for active items by code, name, brand or model number. Then stops. */
    public static function picker(PDO $db, string $page): never
    {
        [$title, $active, $path] = self::PAGES[$page];
        if (Web::isPost()) {
            Flash::error('Choose an item first. Nothing was saved.');
            Web::redirect($path);
        }
        $q = search_text($_GET, 'q');
        $level = (new SettingsService($db))->int('low_stock_default');
        View::page('stock/pick', [
            'title' => $title, 'subtitle' => 'Choose the item', 'page' => $page, 'path' => $path, 'q' => $q,
            'found' => (new InventoryService($db))->pick($q, $level),
            'scripts' => ['js/stock-forms.js'],
            'crumbs' => [['Dashboard', 'index.php']],
        ], $active);
        exit;
    }

    /**
     * The chosen item (ItemService::find) with its low-stock level ('level'), or the "not found" page. An archived
     * item goes back to its item page with a message: it must be restored before stock can be recorded (D4).
     */
    public static function item(PDO $db, string $page, int $id): array
    {
        [$title, $active, $path] = self::PAGES[$page];
        $item = (new ItemService($db))->find($id);
        if ($item === null) {
            View::notFound('Item not found', 'This item does not exist. It may have been deleted.', 'Choose another item', $path, $active);
        }
        if ((int) $item['is_archived'] === 1) {
            Flash::warning("Archived items cannot be used for $title. Restore it first.");
            Web::redirect(self::itemOr($id, $path));
        }
        $item['level'] = $item['low_stock_level'] !== null ? (int) $item['low_stock_level'] : (new SettingsService($db))->int('low_stock_default');
        return $item;
    }

    /** "Stock in +5 pcs of CP-00012 "iPhone 11 LCD" (3 → 8)" — for a movement row with its item (InventoryService::byToken). */
    public static function describe(array $m): string
    {
        $chg = (int) $m['quantity_change'];
        return (InventoryService::TYPES[$m['movement_type']] ?? $m['movement_type']) . ' ' . ($chg > 0 ? '+' : Money::MINUS)
            . number_format(abs($chg)) . " {$m['unit']} of {$m['item_code']} \"{$m['name']}\" (" . number_format((int) $m['quantity_before'])
            . ' → ' . number_format((int) $m['quantity_after']) . ')';
    }

    /** The message for a form that was sent twice (checklist F6). */
    public static function alreadySaved(array $m): string
    {
        return 'This form had already been sent, so nothing new was saved. It was recorded once, on '
            . date('M j, Y g:i A', strtotime($m['created_at'])) . ': ' . self::describe($m) . '.';
    }

    /**
     * A form whose one-time token is already recorded (sent twice, refreshed, or sent again after Back): says so and goes
     * to the item page, before any other check. Otherwise the answer would be about the figures having changed, which they
     * did, by this very form (an adjustment's "stock changed", the last unit's "out of stock"). InventoryService still
     * decides under the item lock when two copies arrive together; this only gives the right message to a later copy.
     */
    public static function leaveIfSent(PDO $db, ?string $token): void
    {
        $m = $token === null ? null : (new InventoryService($db))->byToken($token);
        if ($m !== null) {
            Flash::info(self::alreadySaved($m));
            Web::redirect(self::itemOr((int) $m['item_id']));
        }
    }

    /**
     * The stock out reasons (code => label of $reasons) this account may record (update 0004): Sold, Lost and Used in Repair
     * each need their own permission (Permissions::STOCK_OUT_REASONS); the others need only Perform Stock Out.
     */
    public static function outReasons(array $reasons): array
    {
        return array_filter($reasons, static fn (string $label, string $code): bool
            => !isset(Permissions::STOCK_OUT_REASONS[$code]) || Auth::can(Permissions::STOCK_OUT_REASONS[$code]), ARRAY_FILTER_USE_BOTH);
    }

    /** Where to go after a stock form: the item's page, or $fallback for an account without View Items (update 0004). */
    public static function itemOr(int $itemId, string $fallback = 'index.php'): string
    {
        return Auth::can('items.view') ? 'items/view.php?id=' . $itemId : $fallback;
    }

    /** "It is now out of stock." / "It is now low on stock (...)" after a movement ("still" after a stock in), or null when the stock is fine. */
    public static function alertAfter(int $quantity, int $level, bool $still = false): ?string
    {
        return match (stock_status($quantity, $level)) {
            'out' => 'It is now out of stock.',
            'low' => 'It is ' . ($still ? 'still' : 'now') . ' low on stock (' . number_format($quantity) . ' left; low-stock level ' . number_format($level) . ').',
            default => null,
        };
    }
}
