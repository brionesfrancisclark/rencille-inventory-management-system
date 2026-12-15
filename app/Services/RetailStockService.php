<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Validator;
use PDO;

/**
 * Stock Out from the retail page (catalog/), for the administrator and staff given the permissions (update 0004).
 *
 * There is one stock quantity: inventory_items.quantity. A stock out from the retail page is saved by
 * InventoryService::stockOut, the same transaction as Stock Out in the main inventory (item row locked, quantity checked
 * again, movement and new quantity saved together, one-time form token), so the main inventory, Movement History, the
 * reports and the low-stock alerts show it at once. Nothing here keeps a quantity of its own.
 *
 * Kept apart from CatalogService on purpose: CatalogService builds what customers see and never passes on item codes or
 * quantities. The figures here (item code, quantity on hand) are read only in staff mode
 * (staffUser()), and never a capital price or profit: the retail page shows neither, not even to the owner.
 *
 * Staff mode: when the owner is logged in, the retail page shows the stock on hand and a Stock Out button on each item.
 * "Customer view" hides them in this login session (for a screen a customer can see); the login itself is unchanged.
 */
final class RetailStockService
{
    /** The reasons offered on the retail page (InventoryService::REASONS['stock_out'] codes) and how the form names them. */
    public const REASONS = ['sold' => 'Sold', 'lost' => 'Lost / Missing', 'used_in_repair' => 'Used in Repair'];
    private const CUSTOMER_VIEW = 'catalog_customer_view';
    /** The item columns this service reads (capital_price is not among them). */
    private const COLUMNS = 'i.id, i.item_code, i.name, i.brand, i.model_number, i.unit, i.quantity, i.retail_price, i.is_archived,
                    i.image_url, i.image_file, COALESCE(i.low_stock_level, ?) AS level, s.name AS subcategory_name, c.name AS category_name';
    private const FROM = 'FROM inventory_items i JOIN subcategories s ON s.id = i.subcategory_id JOIN categories c ON c.id = s.category_id';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * The logged-in account (with View Retail Page) when the retail page is in staff mode, else null (a customer, or the owner chose Customer view,
     * or must first choose a new password). In Customer view the login is not even looked at, so browsing the retail page
     * then does not keep the owner's login alive.
     */
    public static function staffUser(): ?array
    {
        if (self::customerView() || !is_int($_SESSION['uid'] ?? null)) {
            return null;
        }
        $user = Auth::user();   // update 0004: staff mode needs View Retail Page (the administrator always has it)
        return $user !== null && !Auth::mustChangePassword() && Auth::can('retail.view') ? $user : null;
    }

    /**
     * What staff mode shows this account (update 0004): 'details' (item code, on hand, status: View Retail Item Details) and
     * 'stockOut' (the Stock Out button: Perform Retail Stock Out, Perform Stock Out and at least one reason it may record).
     */
    public static function staffShows(): array
    {
        return [
            'details' => Auth::can('retail.details'),
            'stockOut' => Auth::can('retail.stock_out') && Auth::can('stock_out.perform') && \App\Core\StockPage::outReasons(self::REASONS) !== [],
        ];
    }

    /** True while the owner chose Customer view in this login session. */
    public static function customerView(): bool
    {
        return ($_SESSION[self::CUSTOMER_VIEW] ?? false) === true;
    }

    /** Customer view on (staff controls hidden) or off. */
    public static function setCustomerView(bool $on): void
    {
        if ($on) {
            $_SESSION[self::CUSTOMER_VIEW] = true;
        } else {
            unset($_SESSION[self::CUSTOMER_VIEW]);
        }
    }

    /** A login seems to be open in this browser (only to offer the way back to staff mode; it is checked when used). */
    public static function loginOpen(): bool
    {
        return is_int($_SESSION['uid'] ?? null);
    }

    /** Staff figures for items shown on a retail page: id => [item_code, quantity, unit, level]. Active items only. */
    public function onHand(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $st = $this->db->prepare('SELECT i.id, i.item_code, i.quantity, i.unit, COALESCE(i.low_stock_level, ?) AS level
                                    FROM inventory_items i WHERE i.is_archived = 0 AND i.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute(array_merge([$this->lowDefault()], $ids));
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[(int) $r['id']] = ['item_code' => $r['item_code'], 'quantity' => (int) $r['quantity'], 'unit' => $r['unit'], 'level' => (int) $r['level']];
        }
        return $out;
    }

    /** One item for the retail Stock Out form (no capital price), with its low-stock level; null if it does not exist. */
    public function item(int $id): ?array
    {
        $st = $this->db->prepare('SELECT ' . self::COLUMNS . ' ' . self::FROM . ' WHERE i.id = ?');
        $st->execute([$this->lowDefault(), $id]);
        $r = $st->fetch();
        if ($r === false) {
            return null;
        }
        $r['quantity'] = (int) $r['quantity'];
        $r['level'] = (int) $r['level'];
        return $r;
    }

    /**
     * Reads and checks the retail Stock Out form (server side): the fields of the main Stock Out form
     * (InventoryService::readStockOut: quantity, reason, price charged for Sold / Used in Repair, reference, date, notes),
     * with the reason limited to REASONS.
     */
    public static function readForm(Validator $v): array
    {
        $d = InventoryService::readStockOut($v);
        if (!$v->has('reason') && !isset(self::REASONS[$d['reason']])) {
            $v->error('reason', 'Choose Sold, Lost / Missing or Used in Repair.');
        }
        return $d;
    }

    /**
     * Only a retail page may be the page to go back to (catalog/...); anything else gives the retail list.
     */
    public static function returnTo(mixed $value): string
    {
        $back = \App\Core\Web::safeReturn($value, 'catalog/index.php');
        return str_starts_with($back, \url('catalog/')) && !str_starts_with($back, \url('catalog/stock-out.php'))
            ? $back : \url('catalog/index.php');
    }

    private function lowDefault(): int
    {
        return (new SettingsService($this->db))->int('low_stock_default');
    }
}
