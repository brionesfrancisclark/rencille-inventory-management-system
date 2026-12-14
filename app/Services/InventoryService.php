<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Money;
use App\Core\Paginator;
use App\Core\Validator;
use PDO;

/**
 * Stock quantities and their history (docs/PLAN.md M9-M11, Section 4.1 "one gatekeeper for stock"). The ONLY code
 * that changes an item's quantity: every change locks the item row (SELECT ... FOR UPDATE), checks the rule, writes
 * its stock_movements row and updates the quantity, in one transaction. Movements are only ever added, never changed
 * or removed (an opening movement goes only when its item is deleted under decision D4).
 * Phase 4: the opening stock of a new item. Phase 7: Stock In (with the weighted-average capital of D2, written by
 * PriceService in the same transaction), Stock Out (with the price charged of D3), Adjust, and the movement history.
 */
final class InventoryService
{
    public const NOTE_MAX = 255;
    public const REFERENCE_MAX = 100;
    public const PER_PAGE = [25, 50, 100];
    /** Rows of the item picker on the stock pages. */
    public const PICK_LIMIT = 20;

    /** Movement types and how the pages name them. */
    public const TYPES = ['opening' => 'Opening stock', 'stock_in' => 'Stock in', 'stock_out' => 'Stock out', 'adjustment' => 'Adjustment'];

    /** The reasons each type allows (the database's ck_movements_reason) and their names. */
    public const REASONS = [
        'opening' => ['initial_stock' => 'Initial stock'],
        'stock_in' => ['purchase' => 'Purchase', 'customer_return' => 'Customer return', 'other' => 'Other'],
        'stock_out' => ['sold' => 'Sold', 'used_in_repair' => 'Used in repair', 'defective' => 'Defective',
                        'returned_to_supplier' => 'Returned to supplier', 'lost' => 'Lost', 'other' => 'Other'],
        'adjustment' => ['physical_count' => 'Physical count', 'correction' => 'Correction', 'damaged' => 'Damaged', 'other' => 'Other'],
    ];

    /** Stock-out reasons that record the price charged (D3, ck_movements_price_needed). */
    public const PRICED = ['sold', 'used_in_repair'];

    public function __construct(private readonly PDO $db)
    {
    }

    /** The name of a reason ("Used in repair"), whatever its type. */
    public static function reasonLabel(string $reason): string
    {
        foreach (self::REASONS as $reasons) {
            if (isset($reasons[$reason])) {
                return $reasons[$reason];
            }
        }
        return $reason;
    }

    // ---- the forms (M9, M10) ----------------------------------------------------------------------------------

    /** The Stock In form: quantity, cost per unit of this batch, reason, supplier / reference, date, notes. */
    public static function readStockIn(Validator $v): array
    {
        $reason = $v->choice('reason', 'reason', array_keys(self::REASONS['stock_in']));
        return [
            'quantity' => $v->int('quantity', 'Quantity', 1, ItemService::QTY_MAX),
            'unit_cost' => $v->money('unit_cost', 'Cost per unit'),
            'reason' => $reason,
            'reference' => $v->optionalText('reference', 'Supplier / reference', self::REFERENCE_MAX),
            'movement_date' => $v->date('movement_date', 'Date'),
            'notes' => self::notes($v, !$v->has('reason') && $reason === 'other', 'Notes are required when the reason is Other: say where the stock came from.'),
        ];
    }

    /**
     * The Stock Out form: quantity, reason, the price charged per unit (only for Sold / Used in repair, D3; ignored
     * and not saved for the other reasons), reference (e.g. job order no.), date, notes.
     */
    public static function readStockOut(Validator $v): array
    {
        $reason = $v->choice('reason', 'reason', array_keys(self::REASONS['stock_out']));
        $priced = !$v->has('reason') && in_array($reason, self::PRICED, true);
        return [
            'quantity' => $v->int('quantity', 'Quantity', 1, ItemService::QTY_MAX),
            'reason' => $reason,
            'unit_price' => $priced ? $v->money('unit_price', 'Price charged per unit') : null,
            'reference' => $v->optionalText('reference', 'Reference', self::REFERENCE_MAX),
            'movement_date' => $v->date('movement_date', 'Date'),
            'notes' => self::notes($v, !$v->has('reason') && $reason === 'other', 'Notes are required when the reason is Other: say where the stock went.'),
        ];
    }

    /**
     * The Adjust form (M10): the counted quantity, reason, notes (always required), and the quantity the form showed
     * when it was opened (hidden field seen_quantity; adjust() refuses if the stock changed meanwhile). Dated today.
     */
    public static function readAdjust(Validator $v): array
    {
        return [
            'counted' => $v->int('counted', 'Counted quantity', 0, ItemService::QTY_MAX),
            'reason' => $v->choice('reason', 'reason', array_keys(self::REASONS['adjustment'])),
            'notes' => self::notes($v, true, 'Notes are required for an adjustment: say why the stock differs.'),
            'seen_quantity' => $v->int('seen_quantity', 'The quantity shown', 0, 999999999),
        ];
    }

    private static function notes(Validator $v, bool $required, string $message): ?string
    {
        $n = $v->optionalText('notes', 'Notes', self::NOTE_MAX);
        if ($required && $n === null && !$v->has('notes')) {
            $v->error('notes', $message);
        }
        return $n;
    }

    // ---- writing ----------------------------------------------------------------------------------------------

    /**
     * The opening stock of a just-created item (quantity still 0): one 'opening' movement with reason
     * initial_stock, valued at the item's capital price, dated today, and the item's quantity set to match.
     * Nothing is written for an opening quantity of 0 (B2). Returns the movement id, or null.
     */
    public function recordOpening(int $itemId, int $quantity, string $unitCost, int $userId): ?int
    {
        $this->requireTransaction();
        if ($quantity < 0) {
            throw new \InvalidArgumentException('An opening quantity cannot be negative.');
        }
        if ($quantity === 0) {
            return null;
        }
        $st = $this->db->prepare(
            "INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after,
                                          unit_cost, movement_date, user_id)
             VALUES (?, 'opening', 'initial_stock', ?, 0, ?, ?, CURDATE(), ?)"
        );
        $st->execute([$itemId, $quantity, $quantity, $unitCost, $userId]);
        $movementId = (int) $this->db->lastInsertId();
        $up = $this->db->prepare('UPDATE inventory_items SET quantity = ? WHERE id = ? AND quantity = 0');
        $up->execute([$quantity, $itemId]);
        if ($up->rowCount() !== 1) {
            throw new \LogicException("Opening stock for item $itemId: the item was not new (quantity not 0).");
        }
        return $movementId;
    }

    /**
     * Stock In (M9, D2): adds the quantity and records the batch's cost per unit. The capital price becomes the
     * weighted average of the stock on hand and the batch (PriceService::weightedAverage); when that differs from
     * the old capital, PriceService writes the change and its 'stock_in' price row, linked to this movement, in the
     * same transaction. The same cost as now (or an average that rounds to it) changes no price (checklist F1).
     * $d comes from readStockIn(). The stock on hand can be at most ItemService::QTY_MAX.
     *
     * @return array{duplicate: bool, item: array, movement: ?array, movement_id?: int, before?: int, after?: int,
     *               old_capital?: string, new_capital?: string, price_history_id?: ?int}
     */
    public function stockIn(int $itemId, array $d, string $token, int $userId): array
    {
        return $this->write($itemId, $token, function (array $item) use ($itemId, $d, $token, $userId): array {
            $before = (int) $item['quantity'];
            $after = $before + $d['quantity'];
            if ($after > ItemService::QTY_MAX) {
                throw new Refused('The stock on hand can be at most ' . number_format(ItemService::QTY_MAX) . " {$item['unit']}: it is "
                    . number_format($before) . ' now, so at most ' . number_format(ItemService::QTY_MAX - $before) . ' more can be added. Nothing was saved.',
                    'quantity');
            }
            $oldC = (string) $item['capital_price'];
            $newC = PriceService::weightedAverage($before, $oldC, $d['quantity'], $d['unit_cost']);
            $movementId = $this->insert($itemId, 'stock_in', $d['reason'], $d['quantity'], $before, $after, $d['unit_cost'], null,
                $d['reference'], $d['notes'], $d['movement_date'], $token, $userId);
            $this->setQuantity($itemId, $before, $after);
            $priceId = null;
            if (Money::toCentavos($newC) !== Money::toCentavos($oldC)) {
                $note = $before === 0
                    ? 'Average cost: none on hand, so the cost of this batch (' . number_format($d['quantity']) . ' at ' . Money::format($d['unit_cost']) . ')'
                    : 'Average cost: ' . number_format($before) . ' on hand at ' . Money::format($oldC) . ' + ' . number_format($d['quantity'])
                        . ' new at ' . Money::format($d['unit_cost']) . ' = ' . number_format($after) . ' at ' . Money::format($newC);
                $priceId = (new PriceService($this->db))->recordStockIn($itemId, $oldC, $newC, (string) $item['retail_price'], $movementId, $note, $userId);
            }
            return ['movement_id' => $movementId, 'before' => $before, 'after' => $after, 'old_capital' => $oldC, 'new_capital' => $newC,
                    'price_history_id' => $priceId];
        });
    }

    /**
     * Stock Out (M9, D3): removes at most the quantity on hand (checked with the item row locked, so two stock-outs of
     * the last unit cannot both succeed: checklist F5). The movement keeps the capital price of the moment as its cost,
     * and for Sold / Used in repair the price charged per unit. $d comes from readStockOut().
     *
     * @return array{duplicate: bool, item: array, movement: ?array, movement_id?: int, before?: int, after?: int,
     *               unit_cost?: string, unit_price?: ?string, profit?: ?string}
     */
    public function stockOut(int $itemId, array $d, string $token, int $userId): array
    {
        return $this->write($itemId, $token, function (array $item) use ($itemId, $d, $token, $userId): array {
            $before = (int) $item['quantity'];
            if ($before === 0) {
                throw new Refused('This item is out of stock (0 ' . $item['unit'] . ' on hand): there is nothing to stock out. Nothing was saved.',
                    'quantity', ['quantity' => 0]);
            }
            if ($d['quantity'] > $before) {
                throw new Refused('Only ' . number_format($before) . " {$item['unit']} on hand: you cannot stock out " . number_format($d['quantity'])
                    . '. Nothing was saved.', 'quantity', ['quantity' => $before]);
            }
            $priced = in_array($d['reason'], self::PRICED, true);
            $price = $priced ? $d['unit_price'] : null;
            if ($priced && $price === null) {
                throw new \InvalidArgumentException('Stock out: the price charged is required for ' . $d['reason'] . '.');
            }
            $after = $before - $d['quantity'];
            $cost = (string) $item['capital_price'];
            $movementId = $this->insert($itemId, 'stock_out', $d['reason'], -$d['quantity'], $before, $after, $cost, $price,
                $d['reference'], $d['notes'], $d['movement_date'], $token, $userId);
            $this->setQuantity($itemId, $before, $after);
            return ['movement_id' => $movementId, 'before' => $before, 'after' => $after, 'unit_cost' => $cost, 'unit_price' => $price,
                    'profit' => $price === null ? null : Money::times(Money::subtract($price, $cost), $d['quantity'])];
        });
    }

    /**
     * Adjust (M10): sets the quantity to the counted one and records the difference, valued at the capital price,
     * dated today. Refused when the stock changed after the form was opened ($d['seen_quantity'], checklist F8) or
     * when the count equals the stock on hand. $d comes from readAdjust().
     *
     * @return array{duplicate: bool, item: array, movement: ?array, movement_id?: int, before?: int, after?: int, change?: int}
     */
    public function adjust(int $itemId, array $d, string $token, int $userId): array
    {
        return $this->write($itemId, $token, function (array $item) use ($itemId, $d, $token, $userId): array {
            $before = (int) $item['quantity'];
            if ($before !== $d['seen_quantity']) {
                throw new Refused('The stock of this item changed after this form was opened: it is now ' . number_format($before)
                    . " {$item['unit']}, not " . number_format($d['seen_quantity']) . '. Nothing was saved. Check your count against the new figure and save again.',
                    '', ['stale' => true, 'quantity' => $before]);
            }
            if ($d['counted'] === $before) {
                throw new Refused('No change: the counted quantity is the same as the stock on hand (' . number_format($before)
                    . " {$item['unit']}). There is nothing to adjust.", 'counted', ['nothing' => true]);
            }
            $change = $d['counted'] - $before;
            $movementId = $this->insert($itemId, 'adjustment', $d['reason'], $change, $before, $d['counted'], (string) $item['capital_price'],
                null, null, $d['notes'], date('Y-m-d'), $token, $userId);
            $this->setQuantity($itemId, $before, $d['counted']);
            return ['movement_id' => $movementId, 'before' => $before, 'after' => $d['counted'], 'change' => $change];
        });
    }

    /**
     * The frame of every stock form's save: one transaction; the item row locked first; a form token that was already
     * used means the form was sent twice, so nothing is written and the earlier movement is returned ('duplicate');
     * archived items are refused (D4: they always have 0 and stay out of use until restored).
     */
    private function write(int $itemId, string $token, \Closure $body): array
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            throw new \InvalidArgumentException('A stock movement needs a one-time form token.');
        }
        $item = null;
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare(
                'SELECT id, item_code, name, unit, quantity, capital_price, retail_price, low_stock_level, is_archived
                   FROM inventory_items WHERE id = ? FOR UPDATE'
            );
            $st->execute([$itemId]);
            $item = $st->fetch();
            if ($item === false) {
                throw new Refused('This item no longer exists. It may have been deleted. Nothing was saved.');
            }
            $done = $this->byToken($token);
            if ($done !== null) {
                $this->db->commit();   // nothing was written
                return ['duplicate' => true, 'item' => $item, 'movement' => $done];
            }
            if ((int) $item['is_archived'] === 1) {
                throw new Refused('This item is archived. Restore it before recording stock for it. Nothing was saved.');
            }
            $result = $body($item);
            $this->db->commit();
        } catch (\PDOException $e) {
            $this->db->rollBack();
            // The same token saved by another request in the meantime (only possible with an altered form): recorded once.
            if (($e->errorInfo[1] ?? null) === 1062 && str_contains($e->getMessage(), 'uq_movements_token')) {
                $done = $this->byToken($token);
                if ($done !== null) {
                    return ['duplicate' => true, 'item' => is_array($item) ? $item : [], 'movement' => $done];
                }
            }
            throw $e;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['duplicate' => false, 'item' => $item, 'movement' => null] + $result;
    }

    private function insert(int $itemId, string $type, string $reason, int $change, int $before, int $after, string $unitCost,
                            ?string $unitPrice, ?string $reference, ?string $notes, string $date, string $token, int $userId): int
    {
        $this->db->prepare(
            'INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after,
                                          unit_cost, unit_price, reference, notes, movement_date, form_token, user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$itemId, $type, $reason, $change, $before, $after, $unitCost, $unitPrice, $reference, $notes, $date, $token, $userId]);
        return (int) $this->db->lastInsertId();
    }

    private function setQuantity(int $itemId, int $before, int $after): void
    {
        $up = $this->db->prepare('UPDATE inventory_items SET quantity = ? WHERE id = ? AND quantity = ?');
        $up->execute([$after, $itemId, $before]);
        if ($up->rowCount() !== 1) {
            throw new \LogicException("Stock of item $itemId: the quantity was not $before.");
        }
    }

    /** Removes the opening movement of an item that is being deleted (D4). Only inside the delete's transaction. */
    public function removeOpening(int $itemId): int
    {
        $this->requireTransaction();
        $st = $this->db->prepare("DELETE FROM stock_movements WHERE item_id = ? AND movement_type = 'opening'");
        $st->execute([$itemId]);
        return $st->rowCount();
    }

    // ---- reading ----------------------------------------------------------------------------------------------

    /** The movement saved with a form token, with its item, or null. */
    public function byToken(string $token): ?array
    {
        $st = $this->db->prepare(
            'SELECT m.id, m.item_id, m.movement_type, m.reason, m.quantity_change, m.quantity_before, m.quantity_after, m.created_at,
                    i.item_code, i.name, i.unit
               FROM stock_movements m JOIN inventory_items i ON i.id = m.item_id
              WHERE m.form_token = ?'
        );
        $st->execute([$token]);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }

    /** Number of movements of an item other than its opening stock (any of them means the item has history). */
    public function historyCount(int $itemId): int
    {
        $st = $this->db->prepare("SELECT COUNT(*) FROM stock_movements WHERE item_id = ? AND movement_type <> 'opening'");
        $st->execute([$itemId]);
        return (int) $st->fetchColumn();
    }

    /** Number of movements of an item (its opening stock included). */
    public function countForItem(int $itemId): int
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM stock_movements WHERE item_id = ?');
        $st->execute([$itemId]);
        return (int) $st->fetchColumn();
    }

    /** The latest movements of an item, newest first. */
    public function recentForItem(int $itemId, int $limit = 20): array
    {
        $st = $this->db->prepare(
            'SELECT m.id, m.movement_type, m.reason, m.quantity_change, m.quantity_before, m.quantity_after, m.unit_cost,
                    m.unit_price, m.reference, m.notes, m.movement_date, m.created_at, u.full_name AS user_name
               FROM stock_movements m JOIN users u ON u.id = m.user_id
              WHERE m.item_id = ? ORDER BY m.id DESC LIMIT ' . max(1, min(100, $limit))
        );
        $st->execute([$itemId]);
        return $st->fetchAll();
    }

    /**
     * The item picker of the stock pages (Section 10): active items whose code, name, brand or model number contain
     * every word typed, an exact code first, then by name; at most PICK_LIMIT. Returns ['rows', 'more' => bool].
     */
    public function pick(string $q, int $lowDefault): array
    {
        $words = array_slice(preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 8);
        if ($words === []) {
            return ['rows' => [], 'more' => false];
        }
        $where = ['i.is_archived = 0'];
        $params = [];
        foreach ($words as $word) {
            $like = '%' . addcslashes($word, '%_\\') . '%';
            $where[] = '(i.item_code LIKE ? OR i.name LIKE ? OR i.brand LIKE ? OR i.model_number LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }
        $st = $this->db->prepare(
            'SELECT i.id, i.item_code, i.name, i.brand, i.model_number, i.unit, i.quantity, i.capital_price, i.retail_price,
                    COALESCE(i.low_stock_level, ?) AS level, s.name AS subcategory_name, c.name AS category_name
               FROM inventory_items i JOIN subcategories s ON s.id = i.subcategory_id JOIN categories c ON c.id = s.category_id
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY i.item_code = ? DESC, i.name, i.id LIMIT ' . (self::PICK_LIMIT + 1)
        );
        $st->execute(array_merge([$lowDefault], $params, [trim($q)]));
        $rows = $st->fetchAll();
        return ['rows' => array_slice($rows, 0, self::PICK_LIMIT), 'more' => count($rows) > self::PICK_LIMIT];
    }

    /**
     * The Movement History filters (M11) from the query string, cleaned: anything unknown or invalid falls back to
     * the default, and 'notice' says what was ignored or adjusted (null when nothing was).
     */
    public static function filters(array $q): array
    {
        $s = static fn ($k) => is_string($q[$k] ?? null) ? trim($q[$k]) : '';
        $int = static fn ($k) => preg_match('/^[1-9]\d{0,9}$/', $s($k)) ? (int) $s($k) : null;
        $notice = [];
        $date = static function (string $k, string $label) use ($s, &$notice): string {
            $v = $s($k);
            if ($v === '') {
                return '';
            }
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && (int) $m[1] >= 2000 && (int) $m[1] <= 2099
                && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return $v;
            }
            $notice[] = "The $label date was not a valid date and was ignored.";
            return '';
        };
        $from = $date('from', 'From');
        $to = $date('to', 'To');
        if ($from !== '' && $to !== '' && $from > $to) {
            [$from, $to] = [$to, $from];
            $notice[] = 'The From date was after the To date, so the two were swapped.';
        }
        $type = isset(self::TYPES[$s('type')]) ? $s('type') : '';
        $reason = $s('reason');
        $known = false;
        foreach (self::REASONS as $reasons) {
            $known = $known || isset($reasons[$reason]);
        }
        if (!$known) {
            $reason = '';
        } elseif ($type !== '' && !isset(self::REASONS[$type][$reason])) {
            $notice[] = 'The reason "' . self::reasonLabel($reason) . '" is not used by ' . self::TYPES[$type] . ' movements, so it was ignored.';
            $reason = '';
        }
        $per = (int) $s('per_page');
        return [
            'q' => search_text($q, 'q'),
            'item' => $int('item'),
            'category' => $int('category'),
            'subcategory' => $int('subcategory'),
            'type' => $type,
            'reason' => $reason,
            'from' => $from,
            'to' => $to,
            'per_page' => in_array($per, self::PER_PAGE, true) ? $per : self::PER_PAGE[0],
            'page' => $int('page') ?? 1,
            'notice' => $notice === [] ? null : implode(' ', $notice),
        ];
    }

    /**
     * The FROM/WHERE part of the Movement History filters and its parameters; also used by the printable report (M14), so both
     * always select the same rows.
     */
    public static function conditions(array $f): array
    {
        $where = [];
        $params = [];
        $needItems = false;
        if ($f['item'] !== null) {
            $where[] = 'm.item_id = ?';
            $params[] = $f['item'];
        }
        foreach (array_slice(preg_split('/\s+/u', $f['q'], -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 8) as $word) {
            $like = '%' . addcslashes($word, '%_\\') . '%';
            $where[] = '(i.item_code LIKE ? OR i.name LIKE ?)';
            array_push($params, $like, $like);
            $needItems = true;
        }
        if ($f['category'] !== null) {
            $where[] = 's.category_id = ?';
            $params[] = $f['category'];
            $needItems = true;
        }
        if ($f['subcategory'] !== null) {
            $where[] = 'i.subcategory_id = ?';
            $params[] = $f['subcategory'];
            $needItems = true;
        }
        if ($f['type'] !== '') {
            $where[] = 'm.movement_type = ?';
            $params[] = $f['type'];
        }
        if ($f['reason'] !== '') {
            $where[] = 'm.reason = ?';
            $params[] = $f['reason'];
        }
        if ($f['from'] !== '') {
            $where[] = 'm.movement_date >= ?';
            $params[] = $f['from'];
        }
        if ($f['to'] !== '') {
            $where[] = 'm.movement_date <= ?';
            $params[] = $f['to'];
        }
        // STRAIGHT_JOIN = the movements are read in their own order, then their items. The other way round (item by item) the
        // database jumps around in 100,000 movements: 5 seconds instead of 0.3 with XAMPP's small cache (Phase 10).
        $from = 'FROM stock_movements m'
            . ($needItems ? ' STRAIGHT_JOIN inventory_items i ON i.id = m.item_id STRAIGHT_JOIN subcategories s ON s.id = i.subcategory_id' : '')
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where));
        return [$from, $params];
    }

    /**
     * The Movement History list (M11): every movement matching the filters, the latest recorded first, one page;
     * each with its item, category and who recorded it. The date filters use the movement's date (the day the stock
     * moved). Search words must each appear in the item code or name. Returns ['rows', 'pager'].
     */
    public function history(array $f): array
    {
        [$from, $params] = self::conditions($f);
        $st = $this->db->prepare("SELECT COUNT(*) $from");
        $st->execute($params);
        $pager = new Paginator((int) $st->fetchColumn(), $f['page'], $f['per_page']);

        // The page's ids first, then their details: later pages stay as fast as the first.
        $st = $this->db->prepare("SELECT m.id $from ORDER BY m.id DESC LIMIT " . $pager->perPage . ' OFFSET ' . (($pager->page - 1) * $pager->perPage));
        $st->execute($params);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $rows = [];
        if ($ids !== []) {
            $rows = $this->db->query(
                'SELECT m.id, m.item_id, m.movement_type, m.reason, m.quantity_change, m.quantity_before, m.quantity_after,
                        m.unit_cost, m.unit_price, m.reference, m.notes, m.movement_date, m.created_at, u.full_name AS user_name,
                        i.item_code, i.name, i.unit, i.is_archived, s.name AS subcategory_name, c.name AS category_name
                   FROM stock_movements m JOIN inventory_items i ON i.id = m.item_id JOIN subcategories s ON s.id = i.subcategory_id
                   JOIN categories c ON c.id = s.category_id JOIN users u ON u.id = m.user_id
                  WHERE m.id IN (' . implode(',', $ids) . ') ORDER BY m.id DESC'
            )->fetchAll();
        }
        return ['rows' => $rows, 'pager' => $pager];
    }

    private function requireTransaction(): void
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('Stock changes must be written inside a transaction.');
        }
    }
}
