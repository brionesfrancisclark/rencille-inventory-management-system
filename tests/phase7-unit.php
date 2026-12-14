<?php
declare(strict_types=1);

/*
 * Phase 7, suite S: stock management through the services directly (no web server), on a freshly installed test
 * database, connected as the test database's daily account (the same rights as rencille_app).
 * Covers docs/PLAN.md Section 13 checklists F1-F11 (stock) and G1-G5 (alerts) against hand-computed values: Stock In with
 * the weighted-average capital of decision D2 (formula, rounding, the largest amounts, the price-history row), Stock Out
 * with the price charged and the parts profit of D3, Adjust (stale forms, no change), the form checks, archived and
 * missing items, one-time form tokens (double submit, the same token at the same moment), two stock-outs of the last
 * unit at the same moment (F5), the movement history and its filters, "quantity = sum of its movements" for every item
 * (F11), the "one gatekeeper" rules for stock and prices (Section 4.1), the dashboard's recent movements, and that the
 * Phase 4 and 6 rules still hold with real movements.
 * Needs RENCILLE_DB_NAME=rencille_test (the runner installs it first).
 */

require __DIR__ . '/lib.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\OnceToken;
use App\Core\Validator;
use App\Services\AlertService;
use App\Services\DashboardService;
use App\Services\InventoryService;
use App\Services\ItemService;
use App\Services\PriceService;
use App\Services\Refused;
use App\Services\SettingsService;
use App\Services\UserService;

$DB = require_test_mode();
$root = root_pdo($DB);
$app = Database::app();
$items = new ItemService($app);
$inv = new InventoryService($app);
$ps = new PriceService($app);
$settings = new SettingsService($app);
$alerts = new AlertService($app, $settings);
$dash = new DashboardService($app, $settings);
$uid = (int) (new UserService($app))->create('Rencille Owner', 'owner', test_password())['id'];
$TODAY = date('Y-m-d');
$MINUS = "\u{2212}";
$one = static function (string $sql, array $p = []) use ($root): mixed {
    $st = $root->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
};
$row = static function (string $sql, array $p = []) use ($root): array {
    $st = $root->prepare($sql);
    $st->execute($p);
    return $st->fetch() ?: [];
};
$count = static fn(string $table, string $where = '1', array $p = []) => (int) $one("SELECT COUNT(*) FROM $table WHERE $where", $p);
$sub = static fn(string $cat, string $name): int => (int) $one(
    'SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = ? AND s.name = ?', [$cat, $name]);
$catId = static fn(string $code): int => (int) $one('SELECT id FROM categories WHERE code = ?', [$code]);
$add = static function (array $f) use ($items, $uid): array {
    $v = new Validator($f + ['name' => 'Test item', 'subcategory_id' => '', 'item_code' => '', 'brand' => '', 'model_number' => '', 'unit' => 'pc',
        'capital_price' => '100', 'retail_price' => '150', 'opening_qty' => '0', 'low_stock_level' => '', 'description' => '',
        'specifications' => '', 'compatibility_notes' => '']);
    $d = ItemService::readForm($v, true);
    if ($v->errors() !== []) {
        throw new RuntimeException('test item not valid: ' . json_encode($v->errors()));
    }
    return $items->create($d, $uid);
};
$item = static fn(int $id): array => $row('SELECT quantity, capital_price, retail_price, is_archived FROM inventory_items WHERE id = ?', [$id]);
$qty = static fn(int $id): int => (int) $one('SELECT quantity FROM inventory_items WHERE id = ?', [$id]);
$capital = static fn(int $id): string => (string) $one('SELECT capital_price FROM inventory_items WHERE id = ?', [$id]);
$movement = static fn(int $id): array => $row('SELECT * FROM stock_movements WHERE id = ?', [$id]);
// The forms as the pages send them, read by the services' form readers (the same validation as the pages).
$readIn = static function (array $post): array {
    $v = new Validator($post + ['quantity' => '1', 'unit_cost' => '100', 'reason' => 'purchase', 'reference' => '', 'movement_date' => date('Y-m-d'), 'notes' => '']);
    return [InventoryService::readStockIn($v), $v->errors()];
};
$readOut = static function (array $post): array {
    $v = new Validator($post + ['quantity' => '1', 'reason' => 'sold', 'unit_price' => '150', 'reference' => '', 'movement_date' => date('Y-m-d'), 'notes' => '']);
    return [InventoryService::readStockOut($v), $v->errors()];
};
$readAdjust = static function (array $post): array {
    $v = new Validator($post + ['counted' => '0', 'reason' => 'physical_count', 'notes' => 'count', 'seen_quantity' => '0']);
    return [InventoryService::readAdjust($v), $v->errors()];
};
$valid = static function (array $pair): array {
    [$d, $errors] = $pair;
    if ($errors !== []) {
        throw new RuntimeException('form not valid: ' . json_encode($errors));
    }
    return $d;
};
$stockIn = static fn(int $id, array $post, ?string $token = null): array => $inv->stockIn($id, $valid($readIn($post)), $token ?? OnceToken::create(), $uid);
$stockOut = static fn(int $id, array $post, ?string $token = null): array => $inv->stockOut($id, $valid($readOut($post)), $token ?? OnceToken::create(), $uid);
$adjust = static fn(int $id, array $post, ?string $token = null): array => $inv->adjust($id, $valid($readAdjust($post)), $token ?? OnceToken::create(), $uid);
$refused = static function (callable $fn, string $what, ?string $contains = null): ?Refused {
    try {
        $fn();
        T::check(false, $what, 'it was NOT refused');
        return null;
    } catch (Refused $r) {
        T::check($contains === null || str_contains($r->getMessage(), $contains), $what, $r->getMessage());
        return $r;
    }
};
$denied = static function (PDO $db, string $sql, array $codes, string $what): void {
    try {
        $db->exec($sql);
        T::check(false, $what, 'it was accepted');
    } catch (PDOException $e) {
        T::check(in_array((int) ($e->errorInfo[1] ?? 0), $codes, true), $what, ($e->errorInfo[1] ?? '?') . ' ' . $e->getMessage());
    }
};
$ledgerOk = static fn(): int => (int) $one(
    'SELECT COUNT(*) FROM inventory_items i LEFT JOIN (SELECT item_id, SUM(quantity_change) AS s FROM stock_movements GROUP BY item_id) m ON m.item_id = i.id
      WHERE i.quantity <> COALESCE(m.s, 0)');
$LCD = $sub('CP', 'LCD / Display');
$BAT = $sub('CP', 'Battery');
$RAM = $sub('PC', 'RAM');
$SSD = $sub('PC', 'SSD / HDD');

// ------------------------------------------------------------------------------------------------------------
T::section('S1 the weighted average of decision D2 (docs/PLAN.md Section 6), exactly, against hand calculations');
$wa = [PriceService::class, 'weightedAverage'];
foreach ([
    [3, '1200.00', 5, '1250.00', '1231.25', 'the PLAN example: (3 × 1,200 + 5 × 1,250) ÷ 8'],
    [0, '1200.00', 5, '1250.00', '1250.00', 'nothing on hand: the batch cost'],
    [0, '0.00', 1, '0.00', '0.00', 'free stock on an empty item: 0.00'],
    [10, '850.00', 2, '850.00', '850.00', 'the same cost: unchanged'],
    [1, '100.00', 2, '100.01', '100.01', '(100.00 + 2 × 100.01) ÷ 3 = 100.00666… → 100.01 (rounded up)'],
    [2, '100.00', 1, '100.01', '100.00', '(2 × 100.00 + 100.01) ÷ 3 = 100.00333… → 100.00 (rounded down)'],
    [1, '1.00', 1, '1.01', '1.01', '(1.00 + 1.01) ÷ 2 = 1.005 → 1.01 (half up)'],
    [3, '0.10', 1, '0.00', '0.08', '(3 × 0.10 + 0) ÷ 4 = 0.075 → 0.08 (half up)'],
    [999998, '9999999999.99', 1, '0.00', '9999989999.98', 'the largest amounts: 999,998 at ₱9,999,999,999.99 + 1 free → exactly ₱9,999,989,999.98 (999,999,999,999 = 999,999 × 1,000,001)'],
    [1, '9999999999.99', 999998, '9999999999.99', '9999999999.99', '999,999 units at the largest price: unchanged, no overflow'],
] as [$qb, $cap, $qi, $cost, $want, $what]) {
    $got = $wa($qb, $cap, $qi, $cost);
    T::check($got === $want, "$what: $want", $got);
}
foreach ([[999999, '1.00', 1], [0, '1.00', 1000000], [-1, '1.00', 1], [1, '1.00', 0]] as [$qb, $cap, $qi]) {
    try {
        $wa($qb, $cap, $qi, '1.00');
        T::check(false, "quantities $qb + $qi are refused (beyond 999,999 or not a stock-in)");
    } catch (InvalidArgumentException) {
        T::check(true, "quantities $qb + $qi are refused (beyond 999,999 or not a stock-in)");
    }
}
// 3,000 random cases against the database's exact DECIMAL arithmetic, in centavos: quotient and remainder, rounded half up
// when twice the remainder reaches the divisor (a different method from the PHP one, which adds half before dividing)
mt_srand(20261213);
$bad = [];
$cmp = $root->prepare('SELECT (t DIV u) + (2 * (t MOD u) >= u) FROM (SELECT CAST(? AS DECIMAL(65,0)) * CAST(? AS UNSIGNED) + CAST(? AS DECIMAL(65,0)) * CAST(? AS UNSIGNED) AS t,
                                                                         CAST(? AS UNSIGNED) + CAST(? AS UNSIGNED) AS u) x');
for ($k = 0; $k < 3000; $k++) {
    $cent = static fn(): int => $k % 3 === 0 ? mt_rand(0, 99999) : ($k % 3 === 1 ? mt_rand(0, 99999999) : mt_rand(0, 999999999999));
    $qb = $k % 5 === 0 ? 0 : mt_rand(1, $k % 2 ? 50 : 900000);
    $qi = mt_rand(1, 999999 - $qb);
    $a = Money::fromCentavos($cent());
    $b = Money::fromCentavos($cent());
    $cmp->execute([Money::toCentavos($a), $qb, Money::toCentavos($b), $qi, $qb, $qi]);
    $db = Money::fromCentavos((int) $cmp->fetchColumn());
    $php = $wa($qb, $a, $qi, $b);
    if ($db !== $php) {
        $bad[] = "$qb×$a + $qi×$b: db $db php $php";
    }
}
T::check($bad === [], 'PHP and the database agree on 3,000 random averages (up to 999,999 units, up to ₱9,999,999,999.99)', implode('; ', array_slice($bad, 0, 3)));

// ------------------------------------------------------------------------------------------------------------
T::section('S2 checklist F1 and F2: Stock In, the same cost and a different cost (D2)');
$A = $add(['name' => 'F LCD iPhone 11 (Incell)', 'subcategory_id' => (string) $LCD, 'capital_price' => '1200', 'retail_price' => '1800', 'opening_qty' => '3', 'low_stock_level' => '2']);
$Aid = $A['id'];
$pricesBefore = $count('price_history', 'item_id = ?', [$Aid]);
$res = $stockIn($Aid, ['quantity' => '5', 'unit_cost' => '1,200.00', 'reason' => 'purchase', 'reference' => 'Supplier X #101']);
$m = $movement($res['movement_id']);
T::check($res['duplicate'] === false && $res['before'] === 3 && $res['after'] === 8 && $qty($Aid) === 8, 'F1: 3 on hand + 5 at the same cost → 8 on hand');
T::check($m['movement_type'] === 'stock_in' && $m['reason'] === 'purchase' && (int) $m['quantity_change'] === 5 && (int) $m['quantity_before'] === 3
    && (int) $m['quantity_after'] === 8 && $m['unit_cost'] === '1200.00' && $m['unit_price'] === null && $m['reference'] === 'Supplier X #101'
    && $m['movement_date'] === $TODAY && strlen((string) $m['form_token']) === 32 && (int) $m['user_id'] === $uid,
    'F1: one stock_in movement: +5, 3 → 8, batch cost ₱1,200.00, reference, today, its form token, the owner', json_encode($m));
T::check($capital($Aid) === '1200.00' && $res['price_history_id'] === null && $count('price_history', 'item_id = ?', [$Aid]) === $pricesBefore,
    'F1: the capital price stays ₱1,200.00 and NO price row is written');
// F2 from the PLAN: 3 at 1,200 + 5 at 1,250 → 1,231.25
$B = $add(['name' => 'F2 LCD iPhone 11 (OLED)', 'subcategory_id' => (string) $LCD, 'capital_price' => '1200', 'retail_price' => '1800', 'opening_qty' => '3'])['id'];
$res = $stockIn($B, ['quantity' => '5', 'unit_cost' => '1250', 'reason' => 'purchase']);
$p = $row('SELECT * FROM price_history WHERE id = ?', [(int) $res['price_history_id']]);
T::check($qty($B) === 8 && $capital($B) === '1231.25' && $res['old_capital'] === '1200.00' && $res['new_capital'] === '1231.25',
    'F2: 3 at ₱1,200 + 5 at ₱1,250 → 8 on hand, capital ₱1,231.25 (the PLAN workflow "3 → 8; capital ₱1,200.00 → ₱1,231.25")');
T::check($p !== [] && $p['source'] === 'stock_in' && (int) $p['stock_movement_id'] === $res['movement_id'] && $p['old_capital_price'] === '1200.00'
    && $p['new_capital_price'] === '1231.25' && $p['old_retail_price'] === '1800.00' && $p['new_retail_price'] === '1800.00' && (int) $p['user_id'] === $uid,
    'F2: one stock_in price row, linked to the movement: capital 1,200.00 → 1,231.25, retail unchanged (1,800.00 → 1,800.00)', json_encode($p));
T::check($p['notes'] === 'Average cost: 3 on hand at ₱1,200.00 + 5 new at ₱1,250.00 = 8 at ₱1,231.25', 'F2: the price row says how the average was made', (string) $p['notes']);
T::check($movement($res['movement_id'])['unit_cost'] === '1250.00', 'F2: the movement keeps the batch cost (₱1,250.00), the item the average');
// nothing on hand: the batch cost
$E = $add(['name' => 'F2 empty SSD', 'subcategory_id' => (string) $SSD, 'capital_price' => '2000', 'retail_price' => '2600'])['id'];
$res = $stockIn($E, ['quantity' => '2', 'unit_cost' => '2100']);
T::check($qty($E) === 2 && $capital($E) === '2100.00' && $res['price_history_id'] !== null
    && $one('SELECT notes FROM price_history WHERE id = ?', [$res['price_history_id']]) === 'Average cost: none on hand, so the cost of this batch (2 at ₱2,100.00)',
    'nothing on hand: the capital price becomes the batch cost (₱2,100.00), with its price row');
// an average that rounds to the old capital: no price row
$R = $add(['name' => 'F1 rounding', 'subcategory_id' => (string) $BAT, 'capital_price' => '100', 'retail_price' => '150', 'opening_qty' => '999'])['id'];
$n = $count('price_history', 'item_id = ?', [$R]);
$res = $stockIn($R, ['quantity' => '1', 'unit_cost' => '100.01']);
T::check($capital($R) === '100.00' && $res['price_history_id'] === null && $count('price_history', 'item_id = ?', [$R]) === $n && $qty($R) === 1000,
    'an average that rounds to the old capital (999 at 100.00 + 1 at 100.01 = 100.00001) changes no price and writes no price row');
// customer return and "other"
$res = $stockIn($Aid, ['quantity' => '1', 'unit_cost' => '1200', 'reason' => 'customer_return', 'notes' => 'returned unused']);
T::check($movement($res['movement_id'])['reason'] === 'customer_return' && $qty($Aid) === 9, 'reason Customer return: saved (+1)');
$res = $stockIn($Aid, ['quantity' => '1', 'unit_cost' => '1200', 'reason' => 'other', 'notes' => 'found in the drawer']);
T::check($movement($res['movement_id'])['reason'] === 'other' && $movement($res['movement_id'])['notes'] === 'found in the drawer' && $qty($Aid) === 10,
    'reason Other with notes: saved (+1)');
// an earlier date
$res = $stockIn($Aid, ['quantity' => '1', 'unit_cost' => '1200', 'movement_date' => '2026-12-01']);
T::check($movement($res['movement_id'])['movement_date'] === '2026-12-01' && $qty($Aid) === 11, 'an earlier date (Dec 1, 2026) is kept as the movement date');

// ------------------------------------------------------------------------------------------------------------
T::section('S3 checklist F3: Stock Out with the price charged and the parts profit (D3)');
$res = $stockOut($B, ['quantity' => '2', 'reason' => 'sold', 'unit_price' => '1,800']);
$m = $movement($res['movement_id']);
T::check($qty($B) === 6 && $m['movement_type'] === 'stock_out' && $m['reason'] === 'sold' && (int) $m['quantity_change'] === -2
    && (int) $m['quantity_before'] === 8 && (int) $m['quantity_after'] === 6 && $m['unit_price'] === '1800.00' && $m['unit_cost'] === '1231.25',
    'F3: stock out 2 sold at ₱1,800 → 8 → 6; the price charged ₱1,800.00 and the cost of the moment (capital ₱1,231.25) are saved', json_encode($m));
T::check($res['profit'] === '1137.50', 'F3: recorded parts profit (1,800.00 − 1,231.25) × 2 = ₱1,137.50', (string) $res['profit']);
$res = $stockOut($B, ['quantity' => '1', 'reason' => 'used_in_repair', 'unit_price' => '1500', 'reference' => 'JO-0045']);
$m = $movement($res['movement_id']);
T::check($m['reason'] === 'used_in_repair' && $m['unit_price'] === '1500.00' && $m['reference'] === 'JO-0045' && $res['profit'] === '268.75' && $qty($B) === 5,
    'used in repair, ₱1,500, "JO-0045" → saved with its price and reference; profit ₱268.75');
$res = $stockOut($B, ['quantity' => '1', 'reason' => 'sold', 'unit_price' => '1000']);
T::check($res['profit'] === '-231.25' && $movement($res['movement_id'])['unit_price'] === '1000.00', 'sold below capital (₱1,000): allowed, the profit is negative (−₱231.25)');
foreach (['defective', 'returned_to_supplier', 'lost'] as $reason) {
    $res = $stockOut($B, ['quantity' => '1', 'reason' => $reason, 'unit_price' => '999']);
    $m = $movement($res['movement_id']);
    T::check($m['reason'] === $reason && $m['unit_price'] === null && $res['profit'] === null && $m['unit_cost'] === '1231.25',
        "reason $reason: no price is saved (the typed price is ignored), cost at capital");
}
T::check($qty($B) === 1, 'after these stock-outs 1 unit is left');
$res = $stockOut($B, ['quantity' => '1', 'reason' => 'other', 'notes' => 'given to the technician for testing']);
T::check($qty($B) === 0 && $movement($res['movement_id'])['unit_price'] === null, 'reason Other with notes: the last unit leaves, 0 on hand');
// D3 on the dashboard: this month's sold / used in repair, (unit_price − unit_cost) × units
$want = (string) $one("SELECT SUM(-quantity_change * (unit_price - unit_cost)) FROM stock_movements WHERE movement_type = 'stock_out'
                       AND reason IN ('sold','used_in_repair') AND movement_date >= ?", [date('Y-m-01')]);
$d = $dash->summary();
T::check($d['parts_profit_month'] === '1175.00' && $want === '1175.00' && $d['parts_units_month'] === 4,
    'the dashboard\'s recorded parts profit this month: 1,137.50 + 268.75 − 231.25 = ₱1,175.00 over 4 units (sold + used in repair only)', $d['parts_profit_month'] . ' / ' . $want);

// ------------------------------------------------------------------------------------------------------------
T::section('S4 checklist F4: more than on hand, and an out-of-stock item');
$C = $add(['name' => 'F4 Battery A12', 'subcategory_id' => (string) $BAT, 'capital_price' => '300', 'retail_price' => '550', 'opening_qty' => '2'])['id'];
$moves = $count('stock_movements');
$r = $refused(fn() => $stockOut($C, ['quantity' => '3']), 'F4: stock out 3 with 2 on hand: refused', 'Only 2 pc on hand: you cannot stock out 3');
T::check($r !== null && $r->field === 'quantity' && $r->data['quantity'] === 2 && $qty($C) === 2 && $count('stock_movements') === $moves, 'F4: nothing written; the message belongs to Quantity');
$stockOut($C, ['quantity' => '2']);
$refused(fn() => $stockOut($C, ['quantity' => '1']), 'an item with 0 on hand: refused ("out of stock")', 'out of stock (0 pc on hand)');
T::check($qty($C) === 0 && $count('stock_movements') === $moves + 1, 'only the valid stock-out was written');

// ------------------------------------------------------------------------------------------------------------
T::section('S5 checklist F7 and F8: Adjust');
$D = $add(['name' => 'F7 Charging port', 'subcategory_id' => (string) $BAT, 'capital_price' => '45.50', 'retail_price' => '120', 'opening_qty' => '7'])['id'];
$res = $adjust($D, ['counted' => '6', 'reason' => 'physical_count', 'notes' => 'Monthly count', 'seen_quantity' => '7']);
$m = $movement($res['movement_id']);
T::check($qty($D) === 6 && $res['change'] === -1 && $m['movement_type'] === 'adjustment' && (int) $m['quantity_change'] === -1 && (int) $m['quantity_before'] === 7
    && (int) $m['quantity_after'] === 6 && $m['reason'] === 'physical_count' && $m['notes'] === 'Monthly count' && $m['unit_cost'] === '45.50'
    && $m['unit_price'] === null && $m['reference'] === null && $m['movement_date'] === $TODAY,
    'F7: counted 6 with 7 in the system → one adjustment of −1 (7 → 6), valued at capital, notes kept, dated today', json_encode($m));
$moves = $count('stock_movements');
$r = $refused(fn() => $adjust($D, ['counted' => '6', 'notes' => 'again', 'seen_quantity' => '6']), 'F8: counted = on hand: refused ("No change")', 'No change');
T::check($r !== null && $r->field === 'counted' && !empty($r->data['nothing']), 'F8: the "no change" message belongs to Counted quantity');
$r = $refused(fn() => $adjust($D, ['counted' => '5', 'notes' => 'count', 'seen_quantity' => '7']), 'F8: the stock changed after the form was opened (form showed 7, now 6): refused',
    'changed after this form was opened: it is now 6 pc, not 7');
T::check($r !== null && !empty($r->data['stale']) && $r->data['quantity'] === 6 && $qty($D) === 6 && $count('stock_movements') === $moves, 'F8: nothing written; the page gets the current quantity (6)');
[, $errors] = $readAdjust(['counted' => '5', 'reason' => '', 'notes' => '', 'seen_quantity' => '6']);
T::check(isset($errors['reason'], $errors['notes']) && $errors['notes'] === 'Notes are required for an adjustment: say why the stock differs.',
    'F8: without a reason or notes: both fields refused', json_encode($errors));
[, $errors] = $readAdjust(['counted' => '5', 'reason' => 'purchase', 'notes' => 'x', 'seen_quantity' => '6']);
T::check(isset($errors['reason']), 'a stock-in reason (purchase) is not an adjustment reason');
$res = $adjust($D, ['counted' => '9', 'reason' => 'correction', 'notes' => 'box of 3 not counted', 'seen_quantity' => '6']);
T::check($qty($D) === 9 && $res['change'] === 3 && (int) $movement($res['movement_id'])['quantity_change'] === 3, 'an adjustment up: counted 9 → +3');
$res = $adjust($D, ['counted' => '0', 'reason' => 'damaged', 'notes' => 'water damage', 'seen_quantity' => '9']);
T::check($qty($D) === 0 && $res['change'] === -9, 'adjust to 0 (damaged): −9, nothing on hand');
$res = $adjust($D, ['counted' => '2', 'reason' => 'other', 'notes' => 'found two', 'seen_quantity' => '0']);
T::check($qty($D) === 2, 'reason Other with notes: +2');

// ------------------------------------------------------------------------------------------------------------
T::section('S6 checklist F9 and the form checks');
$day = static fn(string $d): array => $readIn(['movement_date' => $d])[1];
$tomorrow = date('Y-m-d', strtotime('+1 day'));
T::check(($day($tomorrow)['movement_date'] ?? '') === 'Date cannot be in the future (today is ' . date('F j, Y') . ').', "F9: tomorrow ($tomorrow) is refused", json_encode($day($tomorrow)));
T::check(isset($readOut(['movement_date' => '2099-01-01'])[1]['movement_date']), 'F9: a future date is refused on Stock Out too');
T::check($day($TODAY) === [] && $day('2000-01-01') === [], 'today and January 1, 2000 are accepted');
foreach (['1999-12-31' => 'cannot be before January 1, 2000', '2026-02-30' => 'must be a date', '13/12/2026' => 'must be a date', '' => 'is required', '2026-12-1' => 'must be a date'] as $bad => $msg) {
    T::check(str_contains($day($bad)['movement_date'] ?? '', $msg), "date \"$bad\" refused ($msg)", json_encode($day($bad)));
}
$cases = [
    'quantity 0' => [$readIn, ['quantity' => '0'], 'quantity'],
    'quantity −1' => [$readIn, ['quantity' => '-1'], 'quantity'],
    'quantity 1.5' => [$readIn, ['quantity' => '1.5'], 'quantity'],
    'quantity 1,000' => [$readIn, ['quantity' => '1,000'], 'quantity'],
    'quantity 1,000,000' => [$readIn, ['quantity' => '1000000'], 'quantity'],
    'quantity as an array' => [$readIn, ['quantity' => ['1']], 'quantity'],
    'cost "1,50" (misplaced comma)' => [$readIn, ['unit_cost' => '1,50'], 'unit_cost'],
    'cost −5' => [$readIn, ['unit_cost' => '-5'], 'unit_cost'],
    'cost 1.005' => [$readIn, ['unit_cost' => '1.005'], 'unit_cost'],
    'Stock In reason "sold"' => [$readIn, ['reason' => 'sold'], 'reason'],
    'Stock In reason Other without notes' => [$readIn, ['reason' => 'other', 'notes' => '  '], 'notes'],
    'reference of 101 characters' => [$readIn, ['reference' => str_repeat('r', 101)], 'reference'],
    'notes of 256 characters' => [$readIn, ['notes' => str_repeat('n', 256)], 'notes'],
    'notes with a line break' => [$readIn, ['notes' => "two\nlines"], 'notes'],
    'Stock Out without a reason' => [$readOut, ['reason' => ''], 'reason'],
    'Stock Out reason "purchase"' => [$readOut, ['reason' => 'purchase'], 'reason'],
    'Sold without a price' => [$readOut, ['reason' => 'sold', 'unit_price' => ''], 'unit_price'],
    'Used in repair, price "abc"' => [$readOut, ['reason' => 'used_in_repair', 'unit_price' => 'abc'], 'unit_price'],
    'Stock Out reason Other without notes' => [$readOut, ['reason' => 'other'], 'notes'],
    'counted −1' => [$readAdjust, ['counted' => '-1'], 'counted'],
    'counted 1,000,000' => [$readAdjust, ['counted' => '1000000'], 'counted'],
    'seen quantity missing' => [$readAdjust, ['seen_quantity' => ''], 'seen_quantity'],
];
foreach ($cases as $what => [$reader, $post, $field]) {
    [, $errors] = $reader($post);
    T::check(isset($errors[$field]), "$what: refused ($field)", json_encode($errors, JSON_UNESCAPED_UNICODE));
}
[$d, $errors] = $readOut(['reason' => 'lost', 'unit_price' => 'not a price']);
T::check($errors === [] && $d['unit_price'] === null, 'reason Lost: the price field is not checked and not used (no price for a reason that is not a sale)');
[$d, $errors] = $readIn(['reference' => '  ', 'notes' => '  ']);
T::check($errors === [] && $d['reference'] === null && $d['notes'] === null, 'empty reference and notes are stored as nothing (NULL)');
[$d, $errors] = $readIn(['quantity' => ' 12 ', 'unit_cost' => '₱1,250.50']);
T::check($errors === [] && $d['quantity'] === 12 && $d['unit_cost'] === '1250.50', '" 12 " and "₱1,250.50" are read as 12 and 1250.50');
// a quantity that would pass 999,999 on hand
$Q = $add(['name' => 'S6 near the limit', 'subcategory_id' => (string) $BAT, 'capital_price' => '1', 'retail_price' => '2', 'opening_qty' => '999990'])['id'];
$refused(fn() => $stockIn($Q, ['quantity' => '10', 'unit_cost' => '1']), 'Stock In beyond 999,999 on hand (999,990 + 10): refused', 'at most 9 more can be added');
$stockIn($Q, ['quantity' => '9', 'unit_cost' => '1']);
T::check($qty($Q) === 999999, 'up to exactly 999,999 on hand is accepted');
try {
    $inv->stockIn($Q, $valid($readIn([])), 'not-a-token', $uid);
    T::check(false, 'a movement without a valid form token is not written');
} catch (InvalidArgumentException) {
    T::check(true, 'a movement without a valid form token is not written');
}

// ------------------------------------------------------------------------------------------------------------
T::section('S7 archived and missing items');
$Z = $add(['name' => 'S7 archived part', 'subcategory_id' => (string) $RAM, 'capital_price' => '500', 'retail_price' => '700'])['id'];
$items->archive($Z);
$moves = $count('stock_movements');
$refused(fn() => $stockIn($Z, ['quantity' => '1']), 'Stock In of an archived item: refused', 'archived. Restore it');
$refused(fn() => $stockOut($Z, ['quantity' => '1']), 'Stock Out of an archived item: refused', 'archived');
$refused(fn() => $adjust($Z, ['counted' => '1', 'seen_quantity' => '0']), 'Adjust of an archived item: refused', 'archived');
$refused(fn() => $stockIn(99999999, ['quantity' => '1']), 'a missing item: refused', 'no longer exists');
T::check($count('stock_movements') === $moves && $qty($Z) === 0, 'nothing was written; the archived item still has 0 (D4)');

// ------------------------------------------------------------------------------------------------------------
T::section('S8 checklist F6: one-time form tokens (double click, refresh, Back button)');
$F = $add(['name' => 'F6 Back cover', 'subcategory_id' => (string) $BAT, 'capital_price' => '80', 'retail_price' => '200', 'opening_qty' => '10'])['id'];
$tok = OnceToken::create();
T::check(preg_match('/^[0-9a-f]{32}$/', $tok) === 1 && $tok !== OnceToken::create(), 'a token is 32 hex characters and new each time');
T::check(OnceToken::read(['form_token' => $tok]) === $tok && OnceToken::read(['form_token' => strtoupper($tok)]) === null && OnceToken::read([]) === null
    && OnceToken::read(['form_token' => [$tok]]) === null && OnceToken::read(['form_token' => $tok . 'a']) === null, 'only a well-formed token is read from a form');
$first = $stockOut($F, ['quantity' => '3', 'reason' => 'sold', 'unit_price' => '200'], $tok);
$moves = $count('stock_movements');
$again = $stockOut($F, ['quantity' => '3', 'reason' => 'sold', 'unit_price' => '200'], $tok);
T::check($first['duplicate'] === false && $again['duplicate'] === true && (int) $again['movement']['id'] === $first['movement_id'] && $qty($F) === 7 && $count('stock_movements') === $moves,
    'F6: the same Stock Out form sent twice: recorded once (10 → 7, not 4); the second answer names the first movement');
$tok = OnceToken::create();
$stockIn($F, ['quantity' => '5', 'unit_cost' => '90'], $tok);
$capAfter = $capital($F);
$pricesN = $count('price_history', 'item_id = ?', [$F]);
$again = $stockIn($F, ['quantity' => '5', 'unit_cost' => '90'], $tok);
T::check($again['duplicate'] === true && $qty($F) === 12 && $capital($F) === $capAfter && $count('price_history', 'item_id = ?', [$F]) === $pricesN,
    'F6: the same Stock In form sent twice: +5 once, the average and its price row once');
$tok = OnceToken::create();
$adjust($F, ['counted' => '11', 'notes' => 'count', 'seen_quantity' => '12'], $tok);
$again = $adjust($F, ['counted' => '11', 'notes' => 'count', 'seen_quantity' => '12'], $tok);
T::check($again['duplicate'] === true && $qty($F) === 11, 'F6: the same Adjust form sent twice: once (and not refused as stale: it was already saved)');
$moves = $count('stock_movements');
$other = $stockIn($A['id'], ['quantity' => '1', 'unit_cost' => '1200'], $tok);
T::check($other['duplicate'] === true && (int) $other['movement']['item_id'] === $F && $count('stock_movements') === $moves,
    'a token already used by another item\'s form (an altered form): nothing is written; the answer names the movement it belongs to');
$denied($app, "INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, movement_date, form_token, user_id)
               VALUES ($F, 'stock_in', 'purchase', 1, 11, 12, 1, CURDATE(), '$tok', $uid)", [1062], 'the database itself refuses a used token (uq_movements_token)');

// ------------------------------------------------------------------------------------------------------------
T::section('S9 checklist F5 and F6 at the same moment: separate processes saving together');
$procs = [];
$launch = static function (string $key, array $args) use (&$procs): void {
    $p = proc_open(array_merge([PHP_BINARY, __DIR__ . '/phase7-race.php'], array_map('strval', $args)), [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $procs[$key] = [$p, $pipes[1]];
};
$result = static function (string $key) use (&$procs): array {
    [$p, $out] = $procs[$key];
    $txt = trim((string) stream_get_contents($out));
    fclose($out);
    proc_close($p);
    unset($procs[$key]);
    $j = json_decode((string) preg_replace('/^.*\n/s', '', $txt), true);
    return is_array($j) ? $j : ['error' => 'no answer: ' . $txt];
};
$waiting = static fn(): int => (int) $one("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER = ? AND COMMAND IN ('Execute', 'Query') AND TIME_MS >= 300",
    [$DB . '_app']);
$until = static function (callable $cond): bool {
    for ($t = 0; $t < 200; $t++) {
        if ($cond()) {
            return true;
        }
        usleep(50000);
    }
    return false;
};
$show = static fn(array $r): string => isset($r['ok']) ? 'saved' : (isset($r['duplicate']) ? 'already saved' : (isset($r['refused']) ? 'refused: ' . $r['refused']
    : (isset($r['pdo']) ? 'DATABASE ERROR ' . $r['pdo'] . ' ' . $r['message'] : 'ERROR ' . ($r['error'] ?? '?'))));
// the test's root connection holds the item rows; both processes start and wait for them; then the test lets go
$hold = static function (array $ids, array $first, array $second) use ($root, $launch, $result, $waiting, $until): array {
    $root->beginTransaction();
    $root->query('SELECT id FROM inventory_items WHERE id IN (' . implode(',', $ids) . ') FOR UPDATE')->fetchAll();
    $launch('1', $first);
    $w1 = $until(static fn() => $waiting() >= 1);
    $launch('2', $second);
    $w2 = $until(static fn() => $waiting() >= 2);
    $root->commit();
    return [$result('1'), $result('2'), $w1 && $w2];
};
for ($k = 1; $k <= 3; $k++) {
    $X = $add(['name' => "F5 last unit $k", 'subcategory_id' => (string) $BAT, 'capital_price' => '100', 'retail_price' => '150', 'opening_qty' => '1'])['id'];
    [$r1, $r2, $both] = $hold([$X], ['out', $X, 1, OnceToken::create()], ['out', $X, 1, OnceToken::create()]);
    $ok = (int) isset($r1['ok']) + (int) isset($r2['ok']);
    $ref = str_contains((string) ($r1['refused'] ?? '') . (string) ($r2['refused'] ?? ''), 'out of stock (0 pc on hand)');
    T::check($both && $ok === 1 && $ref, "F5 run $k: two tabs stock out the last unit at the same moment: one is saved, the other refused (out of stock)", $show($r1) . ' | ' . $show($r2));
    T::check($qty($X) === 0 && $count('stock_movements', "item_id = ? AND movement_type = 'stock_out'", [$X]) === 1, "F5 run $k: quantity 0, exactly one stock-out");
}
$X = $add(['name' => 'F6 same moment', 'subcategory_id' => (string) $BAT, 'capital_price' => '100', 'retail_price' => '150', 'opening_qty' => '5'])['id'];
$tok = OnceToken::create();
[$r1, $r2, $both] = $hold([$X], ['out', $X, 2, $tok], ['out', $X, 2, $tok]);
T::check($both && ((isset($r1['ok']) && isset($r2['duplicate'])) || (isset($r2['ok']) && isset($r1['duplicate']))) && $qty($X) === 3
    && $count('stock_movements', 'form_token = ?', [$tok]) === 1,
    'F6: a double click whose two requests arrive together: one saves, the other answers "already saved" (5 → 3, one movement)', $show($r1) . ' | ' . $show($r2));
$X2 = $add(['name' => 'F6 same token other item', 'subcategory_id' => (string) $BAT, 'capital_price' => '100', 'retail_price' => '150', 'opening_qty' => '5'])['id'];
$tok = OnceToken::create();
[$r1, $r2, $both] = $hold([$X, $X2], ['out', $X, 1, $tok], ['out', $X2, 1, $tok]);
T::check($both && ((isset($r1['ok']) && isset($r2['duplicate'])) || (isset($r2['ok']) && isset($r1['duplicate']))) && $qty($X) + $qty($X2) === 7
    && $count('stock_movements', 'form_token = ?', [$tok]) === 1,
    'one token sent for two different items at the same moment (an altered form): one is saved, the other "already saved" (the database\'s unique token decides)', $show($r1) . ' | ' . $show($r2));
$X = $add(['name' => 'S9 in and out together', 'subcategory_id' => (string) $BAT, 'capital_price' => '100', 'retail_price' => '150', 'opening_qty' => '2'])['id'];
[$r1, $r2, $both] = $hold([$X], ['in', $X, 3, OnceToken::create()], ['out', $X, 4, OnceToken::create()]);
T::check($both && isset($r1['ok'], $r2['ok']) && $qty($X) === 1, 'a stock-in of 3 and a stock-out of 4 at the same moment with 2 on hand: the stock-in first, then the stock-out fits (2 + 3 − 4 = 1)',
    $show($r1) . ' | ' . $show($r2));
$X = $add(['name' => 'S9 adjust and out together', 'subcategory_id' => (string) $BAT, 'capital_price' => '100', 'retail_price' => '150', 'opening_qty' => '7'])['id'];
[$r1, $r2, $both] = $hold([$X], ['out', $X, 1, OnceToken::create()], ['adjust', $X, 5, OnceToken::create(), 7]);
T::check($both && isset($r1['ok']) && str_contains((string) ($r2['refused'] ?? ''), 'changed after this form was opened') && $qty($X) === 6,
    'a stock-out and an Adjust opened at 7, saved together: the stock-out is saved; the adjustment is refused as stale (6, not 7)', $show($r1) . ' | ' . $show($r2));
$X = $add(['name' => 'S9 archive and in together', 'subcategory_id' => (string) $BAT, 'capital_price' => '100', 'retail_price' => '150'])['id'];
[$r1, $r2, $both] = $hold([$X], ['archive', $X], ['in', $X, 1, OnceToken::create()]);
T::check($both && isset($r1['ok']) && str_contains((string) ($r2['refused'] ?? ''), 'archived') && $qty($X) === 0,
    'Archive (quantity 0) first, Stock In waiting: archived; the stock-in is refused, the archived item keeps 0 (D4)', $show($r1) . ' | ' . $show($r2));
$X = $add(['name' => 'S9 in and archive together', 'subcategory_id' => (string) $BAT, 'capital_price' => '100', 'retail_price' => '150'])['id'];
[$r1, $r2, $both] = $hold([$X], ['in', $X, 1, OnceToken::create()], ['archive', $X]);
T::check($both && isset($r1['ok']) && str_contains((string) ($r2['refused'] ?? ''), 'still has 1 pc in stock') && $qty($X) === 1 && (int) $item($X)['is_archived'] === 0,
    'Stock In first, Archive waiting: the stock-in is saved; the archive is refused (it has stock now)', $show($r1) . ' | ' . $show($r2));

// ------------------------------------------------------------------------------------------------------------
T::section('S10 checklist F10: the movement history, its filters and the item history');
$all = $inv->history(InventoryService::filters([]));
T::check($all['pager']->total === $count('stock_movements') && (int) $all['rows'][0]['id'] === (int) $one('SELECT MAX(id) FROM stock_movements'),
    'no filter: every movement, the latest recorded first (' . $all['pager']->total . ')');
$h = $inv->history(InventoryService::filters(['item' => (string) $Aid, 'per_page' => '100']));
$chain = true;
$rows = array_reverse($h['rows']);
foreach ($rows as $k => $m) {
    if ($k > 0 && (int) $m['quantity_before'] !== (int) $rows[$k - 1]['quantity_after']) {
        $chain = false;
    }
}
T::check($h['pager']->total === $count('stock_movements', 'item_id = ?', [$Aid]) && $chain && (int) $rows[0]['quantity_before'] === 0
    && (int) end($rows)['quantity_after'] === $qty($Aid),
    'F10: one item\'s history: each movement starts where the one before ended (0 → … → ' . $qty($Aid) . ', the quantity on hand)');
$f = InventoryService::filters(['type' => 'stock_out', 'reason' => 'sold']);
$h = $inv->history($f);
T::check($h['pager']->total === $count('stock_movements', "movement_type = 'stock_out' AND reason = 'sold'") && $h['pager']->total > 0
    && array_unique(array_column($h['rows'], 'reason')) === ['sold'], 'type Stock out + reason Sold: only those (' . $h['pager']->total . ')');
$f = InventoryService::filters(['type' => 'stock_in', 'reason' => 'sold']);
T::check($f['reason'] === '' && str_contains((string) $f['notice'], 'The reason "Sold" is not used by Stock in movements'), 'type Stock in + reason Sold: the reason is ignored, with a notice');
$f = InventoryService::filters(['reason' => 'other']);
T::check($inv->history($f)['pager']->total === $count('stock_movements', "reason = 'other'"), 'reason Other without a type: the "other" movements of every type');
$h = $inv->history(InventoryService::filters(['category' => (string) $catId('PC')]));
T::check($h['pager']->total === (int) $one('SELECT COUNT(*) FROM stock_movements m JOIN inventory_items i ON i.id = m.item_id JOIN subcategories s ON s.id = i.subcategory_id WHERE s.category_id = ?', [$catId('PC')])
    && array_unique(array_column($h['rows'], 'category_name')) === ['Computer Parts and Hardware'], 'category Computer Parts and Hardware: only its items\' movements');
$h = $inv->history(InventoryService::filters(['subcategory' => (string) $LCD]));
T::check($h['pager']->total === (int) $one('SELECT COUNT(*) FROM stock_movements m JOIN inventory_items i ON i.id = m.item_id WHERE i.subcategory_id = ?', [$LCD])
    && array_unique(array_column($h['rows'], 'subcategory_name')) === ['LCD / Display'], 'subcategory LCD / Display: only its items\' movements');
$h = $inv->history(InventoryService::filters(['q' => 'iphone oled']));
T::check($h['pager']->total === $count('stock_movements', 'item_id = ?', [$B]), 'search "iphone oled": every word must match the code or name (the OLED item only)');
$h = $inv->history(InventoryService::filters(['from' => '2026-12-01', 'to' => '2026-12-01']));
T::check($h['pager']->total === 1 && $h['rows'][0]['movement_date'] === '2026-12-01', 'dates Dec 1 – Dec 1, 2026: the one movement dated that day (by movement date, not when it was recorded)');
$f = InventoryService::filters(['from' => '2026-12-31', 'to' => '2026-12-01', 'type' => 'bogus', 'per_page' => '7', 'page' => 'x', 'item' => '0']);
T::check($f['from'] === '2026-12-01' && $f['to'] === '2026-12-31' && $f['type'] === '' && $f['per_page'] === 25 && $f['page'] === 1 && $f['item'] === null
    && str_contains((string) $f['notice'], 'swapped'), 'reversed dates are swapped (with a notice); unknown values fall back to the defaults');
$f = InventoryService::filters(['from' => '2026-02-30', 'q' => ['x']]);
T::check($f['from'] === '' && $f['q'] === '' && str_contains((string) $f['notice'], 'From date was not a valid date'), 'an impossible date is ignored with a notice; an array as search text is ignored');
$h = $inv->history(InventoryService::filters(['per_page' => '25', 'page' => '2']));
$ids = array_column($inv->history(InventoryService::filters(['per_page' => '50']))['rows'], 'id');
T::check(array_column($h['rows'], 'id') === array_slice($ids, 25, 25), 'page 2 of 25 continues exactly where page 1 ended');
T::check($inv->countForItem($Aid) === $count('stock_movements', 'item_id = ?', [$Aid]) && count($inv->recentForItem($Aid, 3)) === 3
    && (int) $inv->recentForItem($Aid, 3)[0]['id'] === (int) $one('SELECT MAX(id) FROM stock_movements WHERE item_id = ?', [$Aid]),
    'the item page: the count of all its movements and the latest ones first');

// ------------------------------------------------------------------------------------------------------------
T::section('S11 the item picker of the stock pages');
$pick = $inv->pick('lcd iphone', 5);
$names = array_column($pick['rows'], 'name');
sort($names);
T::check($names === ['F LCD iPhone 11 (Incell)', 'F2 LCD iPhone 11 (OLED)'] && $pick['more'] === false,
    '"lcd iphone": both LCDs; every word must match', json_encode(array_column($pick['rows'], 'name')));
$code = (string) $one('SELECT item_code FROM inventory_items WHERE id = ?', [$B]);
T::check((int) $inv->pick($code, 5)['rows'][0]['id'] === $B, "the exact code \"$code\" comes first");
T::check($inv->pick('archived part', 5)['rows'] === [] && $inv->pick('', 5)['rows'] === [] && $inv->pick('   ', 5)['rows'] === [], 'archived items and an empty search give nothing');
T::check($inv->pick('100%_', 5)['rows'] === [], '% and _ are matched literally, not as wildcards');
for ($k = 1; $k <= 22; $k++) {
    $add(['name' => "S11 Screw $k", 'subcategory_id' => (string) $BAT]);
}
$pick = $inv->pick('screw', 5);
T::check(count($pick['rows']) === InventoryService::PICK_LIMIT && $pick['more'] === true, '22 matches: the first 20 and "more"');

// ------------------------------------------------------------------------------------------------------------
T::section('S12 checklists G1-G5: low-stock and out-of-stock alerts (M15)');
$base = $alerts->counts();
$G1 = $add(['name' => 'G1 at the level', 'subcategory_id' => (string) $BAT, 'opening_qty' => '3', 'low_stock_level' => '3'])['id'];
$G1b = $add(['name' => 'G1 above the level', 'subcategory_id' => (string) $BAT, 'opening_qty' => '4', 'low_stock_level' => '3'])['id'];
$G2 = $add(['name' => 'G2 nothing left', 'subcategory_id' => (string) $BAT, 'opening_qty' => '1', 'low_stock_level' => '3'])['id'];
$stockOut($G2, ['quantity' => '1']);
$G4 = $add(['name' => 'G4 level zero', 'subcategory_id' => (string) $BAT, 'opening_qty' => '1', 'low_stock_level' => '0'])['id'];
$G4b = $add(['name' => 'G4 level zero empty', 'subcategory_id' => (string) $BAT, 'low_stock_level' => '0'])['id'];
$G3 = $add(['name' => 'G3 default level', 'subcategory_id' => (string) $BAT, 'opening_qty' => '5'])['id'];
$G5 = $add(['name' => 'G5 archived', 'subcategory_id' => (string) $BAT, 'low_stock_level' => '3'])['id'];
$items->archive($G5);
$c = $alerts->counts();
T::check($c['low'] === $base['low'] + 2 && $c['out'] === $base['out'] + 2,
    'G1, G2, G3 (default 5), G4: two more low (at the level 3; at the default level 5) and two more out (G2 at 0, G4 empty); G5 archived not counted', json_encode([$base, $c]));
$low = array_column($alerts->items('low', 1)['rows'], 'name');
$out = array_column($alerts->items('out', 1)['rows'], 'name');
T::check(in_array('G1 at the level', $low, true) && !in_array('G1 above the level', $low, true), 'G1: quantity 3 with level 3 is Low; 4 with level 3 is not');
T::check(in_array('G2 nothing left', $out, true) && !in_array('G2 nothing left', $low, true), 'G2: quantity 0 is Out of stock (not Low)');
T::check(in_array('G3 default level', $low, true) && $alerts->defaultLevel() === 5, 'G3: an item without its own level uses the default from Settings (5): 5 on hand is Low');
T::check(!in_array('G4 level zero', $low, true) && in_array('G4 level zero empty', $out, true), 'G4: level 0: 1 on hand is no alert; 0 on hand is Out of stock only');
T::check(!in_array('G5 archived', $out, true) && !in_array('G5 archived', $low, true), 'G5: an archived item is in neither list');
$atFive = $count('inventory_items', 'is_archived = 0 AND low_stock_level IS NULL AND quantity = 5');   // G3 and any other item with 5 and no own level
$settings->save(['low_stock_default' => '4']);
T::check(!in_array('G3 default level', array_column($alerts->items('low', 1)['rows'], 'name'), true) && $atFive >= 1 && $alerts->counts()['low'] === $c['low'] - $atFive,
    'G3: the default level lowered to 4 in Settings: the item with 5 is no longer Low (nothing stored, so nothing out of date)');
$settings->save(['low_stock_default' => '5']);
$d = $dash->summary();
T::check($d['low'] === $alerts->counts()['low'] && $d['out'] === $alerts->counts()['out'] && $dash->alertCount() === $alerts->total() && $alerts->total() === $d['low'] + $d['out'],
    'G1: the dashboard cards and the sidebar badge use the same counts as the Alerts page');
$rows = $alerts->items('low', 1)['rows'];
$qs = array_map('intval', array_column($rows, 'quantity'));
$sorted = $qs;
sort($sorted);
T::check($qs === $sorted && (int) $rows[array_search('G3 default level', array_column($rows, 'name'), true)]['level_is_default'] === 1,
    'the Low tab lists the fewest units first and marks the default level');
$res = $stockIn($G2, ['quantity' => '2', 'unit_cost' => '100']);
T::check(in_array('G2 nothing left', array_column($alerts->items('low', 1)['rows'], 'name'), true) && !in_array('G2 nothing left', array_column($alerts->items('out', 1)['rows'], 'name'), true),
    'after a stock-in of 2 (level 3) the item moves from Out of stock to Low');
for ($k = 1; $k <= 30; $k++) {
    $add(['name' => sprintf('S12 empty %02d', $k), 'subcategory_id' => (string) $RAM]);
}
$p1 = $alerts->items('out', 1);
$p2 = $alerts->items('out', 2);
T::check(count($p1['rows']) === AlertService::PER_PAGE && $p1['pager']->total === $alerts->counts()['out'] && array_intersect(array_column($p1['rows'], 'id'), array_column($p2['rows'], 'id')) === [],
    'the Out of stock tab in pages of 25 (no row twice)');

// ------------------------------------------------------------------------------------------------------------
T::section('S13 one gatekeeper for stock and for prices (docs/PLAN.md Section 4.1)');
$sources = [];
$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT, FilesystemIterator::SKIP_DOTS));
foreach ($rii as $file) {
    $rel = str_replace('\\', '/', substr($file->getPathname(), strlen(APP_ROOT) + 1));
    if ($file->getExtension() === 'php' && !preg_match('#^(tests|docs|storage|vendor)/#', $rel)) {
        $sources[$rel] = (string) file_get_contents($file->getPathname());
    }
}
$where = static fn(string $pattern): array => array_keys(array_filter($sources, static fn($s) => preg_match($pattern, $s) === 1));
T::check(count($sources) > 60 && isset($sources['stock/in.php'], $sources['app/Services/InventoryService.php']), count($sources) . ' PHP files of the system scanned (tests and docs excluded)');
T::check($where('/UPDATE\s+inventory_items\s+SET[^;]*?\bquantity\b/is') === ['app/Services/InventoryService.php'],
    'UPDATE inventory_items SET ... quantity appears only in InventoryService', json_encode($where('/UPDATE\s+inventory_items\s+SET[^;]*?\bquantity\b/is')));
T::check($where('/INSERT\s+INTO\s+stock_movements/i') === ['app/Core/AppRights.php', 'app/Services/InventoryService.php'],
    'INSERT INTO stock_movements appears only in InventoryService (and in the rolled-back rights self-test)', json_encode($where('/INSERT\s+INTO\s+stock_movements/i')));
T::check($where('/(UPDATE\s+stock_movements|REPLACE\s+INTO\s+stock_movements)/i') === ['app/Core/AppRights.php'], 'no code changes a movement (only the rolled-back rights self-test tries it)',
    json_encode($where('/(UPDATE\s+stock_movements|REPLACE\s+INTO\s+stock_movements)/i')));
T::check($where('/DELETE\s+FROM\s+stock_movements/i') === ['app/Core/AppRights.php', 'app/Services/InventoryService.php']
    && preg_match_all('/DELETE\s+FROM\s+stock_movements/i', $sources['app/Services/InventoryService.php']) === 1
    && str_contains($sources['app/Services/InventoryService.php'], "DELETE FROM stock_movements WHERE item_id = ? AND movement_type = 'opening'"),
    'the only delete of movements is the opening stock of an item deleted under D4 (removeOpening)');
T::check($where('/UPDATE\s+inventory_items\s+SET[^;]*?(capital_price|retail_price)/is') === ['app/Services/PriceService.php'],
    'prices: UPDATE ... capital_price / retail_price still only in PriceService (the stock-in average goes through PriceService::recordStockIn)',
    json_encode($where('/UPDATE\s+inventory_items\s+SET[^;]*?(capital_price|retail_price)/is')));
T::check($where('/INSERT\s+INTO\s+price_history/i') === ['app/Core/AppRights.php', 'app/Services/PriceService.php'], 'prices: INSERT INTO price_history still only in PriceService');
$inSrc = $sources['app/Services/InventoryService.php'];
T::check(preg_match_all("/FOR UPDATE'/", $inSrc) === 1 && str_contains($inSrc, 'private function write(') && preg_match_all('/return \$this->write\(/', $inSrc) === 3,
    'Stock In, Stock Out and Adjust all go through one locked transaction (InventoryService::write, SELECT ... FOR UPDATE)');
foreach (['stock/in.php', 'stock/out.php', 'stock/adjust.php'] as $page) {
    T::check(!preg_match('/\b(INSERT|UPDATE|DELETE)\b/', $sources[$page]) && !str_contains($sources[$page], '->prepare(') && !str_contains($sources[$page], '->exec('),
        "$page has no SQL of its own: it saves only through InventoryService");
}
try {
    $inv->recordOpening($F, 1, '1', $uid);
    T::check(false, 'recordOpening outside a transaction is refused');
} catch (LogicException) {
    T::check(true, 'recordOpening outside a transaction is refused');
}
try {
    $ps->recordStockIn($F, '1.00', '2.00', '3.00', 1, 'x', $uid);
    T::check(false, 'PriceService::recordStockIn outside a transaction is refused');
} catch (LogicException) {
    T::check(true, 'PriceService::recordStockIn outside a transaction is refused');
}

// ------------------------------------------------------------------------------------------------------------
T::section('S14 the database backs the rules up (as the daily account)');
$denied($app, "INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, movement_date, user_id)
               VALUES ($F, 'stock_out', 'sold', -1, 11, 10, 80, CURDATE(), $uid)", [4025], 'a Sold stock-out without the price charged (ck_movements_price_needed, D3)');
$denied($app, "INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, unit_price, movement_date, user_id)
               VALUES ($F, 'stock_out', 'lost', -1, 11, 10, 80, 100, CURDATE(), $uid)", [4025], 'a Lost stock-out with a price');
$denied($app, "INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, movement_date, user_id)
               VALUES ($F, 'adjustment', 'correction', -1, 11, 10, 80, CURDATE(), $uid)", [4025], 'an adjustment without notes (ck_movements_notes_needed)');
$denied($app, "INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, movement_date, user_id)
               VALUES ($F, 'stock_in', 'sold', 1, 11, 12, 80, CURDATE(), $uid)", [4025], 'a stock-in with a stock-out reason (ck_movements_reason)');
$denied($app, "INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, movement_date, user_id)
               VALUES ($F, 'stock_out', 'other', -12, 11, 0, 80, CURDATE(), $uid)", [4025, 1264], 'a stock-out below zero (ck_movements_balance / quantity_after unsigned)');
$denied($app, "UPDATE inventory_items SET quantity = 1 WHERE id = $Z", [4025], 'an archived item cannot get stock (ck_items_archived_empty, D4)');
$mid = (int) $one("SELECT MAX(id) FROM stock_movements WHERE movement_type = 'stock_in'");
$denied($app, "INSERT INTO price_history (item_id, old_capital_price, new_capital_price, old_retail_price, new_retail_price, source, stock_movement_id, user_id)
               VALUES ($F, 80, 90, 200, 250, 'stock_in', $mid, $uid)", [4025], 'a stock-in price row that changes the retail price (ck_prices_stock_in_capital_only)');
$denied($app, "INSERT INTO price_history (item_id, old_capital_price, new_capital_price, old_retail_price, new_retail_price, source, user_id)
               VALUES ($F, 80, 90, 200, 200, 'stock_in', $uid)", [4025], 'a stock-in price row without its movement (ck_prices_movement)');

// ------------------------------------------------------------------------------------------------------------
T::section('S15 the dashboard\'s recent movements (rewritten as "the newest 10 first, then their items")');
$plain = $root->query('SELECT m.id, m.movement_type, m.reason, m.quantity_change, m.quantity_after, m.movement_date, m.created_at, i.id AS item_id, i.item_code, i.name
                         FROM stock_movements m JOIN inventory_items i ON i.id = m.item_id ORDER BY m.id DESC LIMIT 10')->fetchAll();
$d = $dash->summary();
T::check($d['movements'] === $plain && count($plain) === 10, 'the same 10 rows in the same order as the original query (the newest movements)');

// ------------------------------------------------------------------------------------------------------------
T::section('S16 checklist F11 and the Phase 4 / Phase 6 rules with real movements');
$H = $add(['name' => 'S16 history item', 'subcategory_id' => (string) $RAM, 'capital_price' => '1000', 'retail_price' => '1400', 'opening_qty' => '2'])['id'];
T::check($items->deleteBlocker($H) === null, 'an item with only its opening stock can still be deleted (D4)');
$stockIn($H, ['quantity' => '1', 'unit_cost' => '1000']);
T::check($items->deleteBlocker($H) === 'It has 1 stock movement besides its opening stock.', 'after one stock-in it has history: delete refused', (string) $items->deleteBlocker($H));
$r = $refused(fn() => $items->archive($H), 'archive with 3 on hand: refused', 'It still has 3 pc in stock. Only items with quantity 0 can be archived: record the remaining stock as Stock Out or Adjust Stock first.');
T::check($r !== null && !str_contains($r->getMessage(), 'Phase 7'), 'the archive message no longer says "arrives in Phase 7"');
$adjust($H, ['counted' => '0', 'reason' => 'correction', 'notes' => 'sold off the books', 'seen_quantity' => '3']);
$items->archive($H);
T::check((int) $item($H)['is_archived'] === 1, 'after an adjustment to 0 the item can be archived; its history stays');
$items->restore($H);
$stockIn($H, ['quantity' => '1', 'unit_cost' => '1100']);
T::check($qty($H) === 1 && $capital($H) === '1100.00', 'restored, then stocked in again (nothing on hand: capital = the batch cost ₱1,100.00)');
$pcount = $count('price_history', 'item_id = ?', [$H]);
$ps->change($H, ['capital' => '1100.00', 'retail' => '1500.00', 'note' => null, 'seen_capital' => '1100.00', 'seen_retail' => '1400.00'], $uid);
$stockIn($H, ['quantity' => '1', 'unit_cost' => '1200']);
$last = $row('SELECT * FROM price_history WHERE item_id = ? ORDER BY id DESC LIMIT 1', [$H]);
T::check($count('price_history', 'item_id = ?', [$H]) === $pcount + 2 && $last['source'] === 'stock_in' && $last['old_retail_price'] === '1500.00' && $last['new_capital_price'] === '1150.00',
    'Change price and Stock In write to the same price history: the stock-in row keeps the retail price set by hand (₱1,500.00), capital 1,100 → 1,150');
$bad = $ledgerOk();
T::check($bad === 0 && $count('inventory_items') > 60, 'F11: for every item (' . $count('inventory_items') . '), quantity = the sum of its movements (the PLAN\'s "done when" query)', "$bad items differ");
$neg = (int) $one('SELECT COUNT(*) FROM stock_movements WHERE CAST(quantity_after AS SIGNED) <> CAST(quantity_before AS SIGNED) + quantity_change');
T::check($neg === 0, 'every movement: after = before + change');
$broken = (int) $one('SELECT COUNT(*) FROM stock_movements m JOIN stock_movements n ON n.item_id = m.item_id AND n.id = (SELECT MIN(id) FROM stock_movements x WHERE x.item_id = m.item_id AND x.id > m.id)
                      WHERE n.quantity_before <> m.quantity_after');
T::check($broken === 0, 'every item\'s movements form one unbroken chain (each "before" is the previous "after")');
$orph = (int) $one("SELECT COUNT(*) FROM price_history p LEFT JOIN stock_movements m ON m.id = p.stock_movement_id WHERE p.source = 'stock_in' AND (m.id IS NULL OR m.item_id <> p.item_id OR m.movement_type <> 'stock_in')");
T::check($orph === 0 && $count('price_history', "source = 'stock_in'") > 3, 'every stock-in price row is linked to a stock-in movement of the same item');

T::done();
