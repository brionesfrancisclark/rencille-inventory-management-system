<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Money;
use App\Core\Paginator;
use App\Core\Validator;
use PDO;

/**
 * Capital and retail prices and their history (docs/PLAN.md M7, M12, Section 6). The ONLY code that changes an
 * item's prices (Section 4.1, "one gatekeeper for prices"): every change is written to price_history in the same
 * transaction. History rows are only ever added, never changed or removed (an item's rows go only when the item
 * itself is deleted under decision D4, which needs it to have no price change). Item edits never change prices.
 * Stock In (Phase 7) records its weighted-average capital here too, as source 'stock_in' (D2, recordStockIn).
 */
final class PriceService
{
    public const NOTE_MAX = 255;
    public const PER_PAGE = [25, 50, 100];
    /** History sources and how they are named on the pages. */
    public const SOURCES = ['initial' => 'Initial price', 'manual' => 'Price change', 'stock_in' => 'Stock in (average cost)'];

    public function __construct(private readonly PDO $db)
    {
    }

    // ---- writing --------------------------------------------------------------------------------------------

    /** The 'initial' history row of a just-created item (no old prices). Inside the create transaction. */
    public function recordInitial(int $itemId, string $capital, string $retail, int $userId): int
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('The initial price must be written inside the item\'s create transaction.');
        }
        $st = $this->db->prepare(
            "INSERT INTO price_history (item_id, new_capital_price, new_retail_price, source, user_id)
             VALUES (?, ?, ?, 'initial', ?)"
        );
        $st->execute([$itemId, $capital, $retail, $userId]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * The capital price after a Stock In (D2, Section 6): the weighted average of the stock on hand and the new
     * batch, (qty_before × capital + qty_in × batch_cost) ÷ (qty_before + qty_in), rounded half up to the centavo;
     * the batch cost itself when nothing was on hand. Exact: whole centavos, never floating point. The stock on
     * hand is at most ItemService::QTY_MAX units, so every product fits in a 64-bit integer.
     */
    public static function weightedAverage(int $qtyBefore, string $capital, int $qtyIn, string $batchCost): string
    {
        if ($qtyBefore < 0 || $qtyIn < 1 || $qtyBefore + $qtyIn > ItemService::QTY_MAX) {
            throw new \InvalidArgumentException("Weighted average: quantities $qtyBefore + $qtyIn are out of range.");
        }
        if ($qtyBefore === 0) {
            return Money::fromCentavos(Money::toCentavos($batchCost));
        }
        $total = $qtyBefore * Money::toCentavos($capital) + $qtyIn * Money::toCentavos($batchCost);
        $units = $qtyBefore + $qtyIn;
        return Money::fromCentavos(intdiv(2 * $total + $units, 2 * $units));   // half up: floor(total / units + 1/2)
    }

    /**
     * The capital change of a Stock In (D2): sets the item's capital price to $newCapital and writes the 'stock_in'
     * history row linked to its movement, capital only (the retail price stays). Called by InventoryService::stockIn
     * inside its transaction, with the item row locked, and only when the average differs from the old capital.
     */
    public function recordStockIn(int $itemId, string $oldCapital, string $newCapital, string $retail, int $movementId,
                                  string $note, int $userId): int
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('A stock-in price change must be written inside the stock-in transaction.');
        }
        if (self::same($oldCapital, $newCapital)) {
            throw new \LogicException('A stock-in price row needs a changed capital price.');
        }
        $up = $this->db->prepare('UPDATE inventory_items SET capital_price = ? WHERE id = ? AND capital_price = ?');
        $up->execute([$newCapital, $itemId, $oldCapital]);
        if ($up->rowCount() !== 1) {
            throw new \LogicException("Stock-in price of item $itemId: the capital price was not $oldCapital.");
        }
        $this->db->prepare(
            "INSERT INTO price_history (item_id, old_capital_price, new_capital_price, old_retail_price, new_retail_price,
                                        source, stock_movement_id, notes, user_id)
             VALUES (?, ?, ?, ?, ?, 'stock_in', ?, ?, ?)"
        )->execute([$itemId, $oldCapital, $newCapital, $retail, $retail, $movementId, mb_substr($note, 0, self::NOTE_MAX), $userId]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * The Change price form (M7): the new prices, an optional note, and the prices the form showed when it was
     * opened (hidden fields seen_capital / seen_retail; they let change() notice that the prices changed meanwhile).
     */
    public static function readForm(Validator $v): array
    {
        return [
            'capital' => $v->money('capital_price', 'New capital price'),
            'retail' => $v->money('retail_price', 'New retail price'),
            'note' => $v->optionalText('note', 'Note', self::NOTE_MAX),
            'seen_capital' => $v->money('seen_capital', 'The price shown'),
            'seen_retail' => $v->money('seen_retail', 'The price shown'),
        ];
    }

    /**
     * Changes an item's capital and/or retail price (M7) and records the change (source 'manual') in ONE
     * transaction, with the item row locked so two changes can never overwrite each other unnoticed.
     * Refused (nothing written) when: the item no longer exists; it is archived; its prices are no longer the ones
     * the form showed ($d['seen_capital'], $d['seen_retail']); or nothing changed (checklist E5).
     * A retail price below the capital price is allowed (Section 6): the result says so ('loss' => true).
     * $d comes from readForm(): canonical amounts and a note or null.
     *
     * @return array{item: array, history_id: int, old_capital: string, old_retail: string, new_capital: string,
     *               new_retail: string, old_profit: string, new_profit: string, loss: bool}
     */
    public function change(int $itemId, array $d, int $userId): array
    {
        foreach (['capital', 'retail', 'seen_capital', 'seen_retail'] as $k) {
            if (!is_string($d[$k] ?? null) || Money::parse($d[$k]) !== $d[$k]) {
                throw new \InvalidArgumentException("Price change: '$k' is not a canonical amount.");
            }
        }
        $note = $d['note'] ?? null;
        if ($note !== null && (!is_string($note) || trim($note) === '' || mb_strlen($note) > self::NOTE_MAX)) {
            throw new \InvalidArgumentException('Price change: the note must be null or 1-' . self::NOTE_MAX . ' characters.');
        }
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare(
                'SELECT id, item_code, name, unit, quantity, capital_price, retail_price, is_archived
                   FROM inventory_items WHERE id = ? FOR UPDATE'
            );
            $st->execute([$itemId]);
            $item = $st->fetch();
            if ($item === false) {
                throw new Refused('This item no longer exists. It may have been deleted.');
            }
            if ((int) $item['is_archived'] === 1) {
                throw new Refused('This item is archived. Restore it before changing its prices.');
            }
            $oldC = (string) $item['capital_price'];
            $oldR = (string) $item['retail_price'];
            if (!self::same($oldC, $d['seen_capital']) || !self::same($oldR, $d['seen_retail'])) {
                throw new Refused('The prices of this item were changed after this form was opened: they are now capital '
                    . Money::format($oldC) . ' and retail ' . Money::format($oldR) . '. Nothing was saved. Check the new '
                    . 'prices below and save again.', '', ['stale' => true, 'capital' => $oldC, 'retail' => $oldR]);
            }
            if (self::same($oldC, $d['capital']) && self::same($oldR, $d['retail'])) {
                throw new Refused('Nothing changed: the new prices are the same as the current ones. Change at least one '
                    . 'price, or cancel.', '', ['nothing' => true]);
            }
            $this->db->prepare('UPDATE inventory_items SET capital_price = ?, retail_price = ? WHERE id = ?')
                ->execute([$d['capital'], $d['retail'], $itemId]);
            $this->db->prepare(
                "INSERT INTO price_history (item_id, old_capital_price, new_capital_price, old_retail_price, new_retail_price,
                                            source, notes, user_id)
                 VALUES (?, ?, ?, ?, ?, 'manual', ?, ?)"
            )->execute([$itemId, $oldC, $d['capital'], $oldR, $d['retail'], $note, $userId]);
            $historyId = (int) $this->db->lastInsertId();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $newProfit = Money::subtract($d['retail'], $d['capital']);
        return [
            'item' => $item, 'history_id' => $historyId,
            'old_capital' => $oldC, 'old_retail' => $oldR,
            'new_capital' => $d['capital'], 'new_retail' => $d['retail'],
            'old_profit' => Money::subtract($oldR, $oldC), 'new_profit' => $newProfit,
            'loss' => Money::isNegative($newProfit),
        ];
    }

    /** Equal amounts, whatever their spelling ("1200", "1200.00"). */
    private static function same(string $a, string $b): bool
    {
        return Money::toCentavos($a) === Money::toCentavos($b);
    }

    // ---- reading --------------------------------------------------------------------------------------------

    /** Number of price changes of an item after its initial row. */
    public function changeCount(int $itemId): int
    {
        $st = $this->db->prepare("SELECT COUNT(*) FROM price_history WHERE item_id = ? AND source <> 'initial'");
        $st->execute([$itemId]);
        return (int) $st->fetchColumn();
    }

    /** Number of history rows of an item (its initial row included). */
    public function countForItem(int $itemId): int
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM price_history WHERE item_id = ?');
        $st->execute([$itemId]);
        return (int) $st->fetchColumn();
    }

    /** The latest price rows of an item, newest first, with the profit per unit before and after each change. */
    public function recentForItem(int $itemId, int $limit = 20): array
    {
        $st = $this->db->prepare(
            'SELECT p.id, p.source, p.old_capital_price, p.new_capital_price, p.old_retail_price, p.new_retail_price,
                    p.old_retail_price - p.old_capital_price AS old_profit, p.new_retail_price - p.new_capital_price AS new_profit,
                    p.notes, p.changed_at, u.full_name AS user_name
               FROM price_history p JOIN users u ON u.id = p.user_id
              WHERE p.item_id = ? ORDER BY p.changed_at DESC, p.id DESC LIMIT ' . max(1, min(100, $limit))
        );
        $st->execute([$itemId]);
        return $st->fetchAll();
    }

    /**
     * The Price History filters (M12) from the query string, cleaned: anything unknown or invalid falls back to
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
        $per = (int) $s('per_page');
        return [
            'q' => search_text($q, 'q'),
            'item' => $int('item'),
            'category' => $int('category'),
            'subcategory' => $int('subcategory'),
            'source' => isset(self::SOURCES[$s('source')]) ? $s('source') : '',
            'from' => $from,
            'to' => $to,
            'per_page' => in_array($per, self::PER_PAGE, true) ? $per : self::PER_PAGE[0],
            'page' => $int('page') ?? 1,
            'notice' => $notice === [] ? null : implode(' ', $notice),
        ];
    }

    /**
     * The FROM/WHERE part of the Price History filters and its parameters; also used by the printable report (M14), so both
     * always select the same rows.
     */
    public static function conditions(array $f): array
    {
        $where = [];
        $params = [];
        $needItems = false;
        if ($f['item'] !== null) {
            $where[] = 'p.item_id = ?';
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
        if ($f['source'] !== '') {
            $where[] = 'p.source = ?';
            $params[] = $f['source'];
        }
        if ($f['from'] !== '') {
            $where[] = 'p.changed_at >= ?';
            $params[] = $f['from'] . ' 00:00:00';
        }
        if ($f['to'] !== '') {
            $where[] = 'p.changed_at < DATE_ADD(?, INTERVAL 1 DAY)';
            $params[] = $f['to'];
        }
        // Only the joins a filter needs: counting 100,000 rows stays fast. The source is not indexed: with a source filter
        // (and no item), walking the date index would look up every row of the date range one by one to read its source
        // (1.3 s for 70,000 rows when few match); reading the table in order instead takes a fraction of that.
        // STRAIGHT_JOIN for the same reason as in InventoryService::conditions (Phase 10): 50,000 price changes, 6 s -> 0.2 s.
        $from = 'FROM price_history p' . ($f['source'] !== '' && $f['item'] === null ? ' IGNORE INDEX (ix_prices_time)' : '')
            . ($needItems ? ' STRAIGHT_JOIN inventory_items i ON i.id = p.item_id STRAIGHT_JOIN subcategories s ON s.id = i.subcategory_id' : '')
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where));
        return [$from, $params];
    }

    /**
     * The Price History list (M12): every price row matching the filters, newest first, one page; each row with
     * its item, category, who recorded it, and the profit per unit before and after (null before an initial
     * price). Search words must each appear in the item code or name. Returns ['rows', 'pager'].
     */
    public function history(array $f): array
    {
        [$from, $params] = self::conditions($f);
        $st = $this->db->prepare("SELECT COUNT(*) $from");
        $st->execute($params);
        $pager = new Paginator((int) $st->fetchColumn(), $f['page'], $f['per_page']);

        // The page's ids first (an index walk), then their details: later pages stay as fast as the first.
        $st = $this->db->prepare("SELECT p.id $from ORDER BY p.changed_at DESC, p.id DESC LIMIT "
            . $pager->perPage . ' OFFSET ' . (($pager->page - 1) * $pager->perPage));
        $st->execute($params);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $rows = [];
        if ($ids !== []) {
            $rows = $this->db->query(
                'SELECT p.id, p.item_id, p.source, p.old_capital_price, p.new_capital_price, p.old_retail_price, p.new_retail_price,
                        p.old_retail_price - p.old_capital_price AS old_profit, p.new_retail_price - p.new_capital_price AS new_profit,
                        p.notes, p.changed_at, u.full_name AS user_name,
                        i.item_code, i.name, i.unit, i.is_archived, s.name AS subcategory_name, c.name AS category_name
                   FROM price_history p JOIN inventory_items i ON i.id = p.item_id JOIN subcategories s ON s.id = i.subcategory_id
                   JOIN categories c ON c.id = s.category_id JOIN users u ON u.id = p.user_id
                  WHERE p.id IN (' . implode(',', $ids) . ') ORDER BY p.changed_at DESC, p.id DESC'
            )->fetchAll();
        }
        return ['rows' => $rows, 'pager' => $pager];
    }

    /** The item a history list is limited to (code and name), or null. */
    public function itemLabel(int $itemId): ?array
    {
        $st = $this->db->prepare('SELECT id, item_code, name, is_archived FROM inventory_items WHERE id = ?');
        $st->execute([$itemId]);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }
}
