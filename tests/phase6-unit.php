<?php
declare(strict_types=1);

/*
 * Phase 6, suite L: pricing and profit calculations through the services directly (no web server), on a freshly
 * installed test database, connected as the test database's daily account (the same rights as rencille_app).
 * Covers docs/PLAN.md Section 13 checklist E1-E6 against hand-computed values, the formulas of Section 6 (exact
 * decimals, also at the largest amounts the forms accept), Change price (M7: stale forms, archived and missing items,
 * invalid input, "nothing changed", retail below capital), the price history (M12: rows, filters, pages), the
 * "one gatekeeper for prices" rule (Section 4.1), two saves at the same moment, and that the Phase 4 rules still hold.
 * Needs RENCILLE_DB_NAME=rencille_test (the runner installs it first).
 */

require __DIR__ . '/lib.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\Validator;
use App\Services\DashboardService;
use App\Services\ItemService;
use App\Services\PriceService;
use App\Services\Refused;
use App\Services\ReportService;
use App\Services\SettingsService;
use App\Services\UserService;

$DB = require_test_mode();
$root = root_pdo($DB);
$app = Database::app();
$items = new ItemService($app);
$ps = new PriceService($app);
$rs = new ReportService($app);
$dash = new DashboardService($app, new SettingsService($app));
$uid = (int) (new UserService($app))->create('Rencille Owner', 'owner', test_password())['id'];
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
$prices = static fn(int $id): array => array_values($row('SELECT capital_price, retail_price FROM inventory_items WHERE id = ?', [$id]));
// A Change price form as the page sends it, read by PriceService::readForm (the same validation as the page).
$form = static function (array $post): array {
    $v = new Validator($post);
    $d = PriceService::readForm($v);
    return [$d, $v->errors()];
};
$change = static function (int $id, string $capital, string $retail, ?string $note = null, ?array $seen = null) use ($ps, $uid, $prices, $form): array {
    $seen ??= $prices($id);
    [$d, $errors] = $form(['capital_price' => $capital, 'retail_price' => $retail, 'note' => $note ?? '', 'seen_capital' => $seen[0], 'seen_retail' => $seen[1]]);
    if ($errors !== []) {
        throw new RuntimeException('price form not valid: ' . json_encode($errors));
    }
    return $ps->change($id, $d, $uid);
};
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
$MINUS = "\u{2212}";
$LCD = $sub('CP', 'LCD / Display');
$BAT = $sub('CP', 'Battery');
$RAM = $sub('PC', 'RAM');
$SSD = $sub('PC', 'SSD / HDD');
T::check($LCD > 0 && $BAT > 0 && $RAM > 0 && $SSD > 0, 'seeded subcategories found (LCD / Display, Battery, RAM, SSD / HDD)');

// ------------------------------------------------------------------------------------------------------------
T::section('L1 checklist E3: three items with known quantities and prices; the totals equal the hand calculation');
// By hand (docs/PLAN.md Section 6):
//   A  3 × capital 1,231.25 = 3,693.75     3 × retail 1,900.00 = 5,700.00     profit  2,006.25
//   B  7 × capital     0.10 =     0.70     7 × retail     0.30 =     2.10     profit      1.40   (0.1 + 0.2 is not 0.3 in floating point)
//   C 12 × capital   850.50 = 10,206.00   12 × retail   799.99 = 9,599.88     profit   −606.12   (sold below capital)
//   total capital 13,900.45   retail value 15,301.98   potential profit 1,401.53   units 22   items 3
$A = $add(['name' => 'E3 LCD iPhone 11', 'subcategory_id' => (string) $LCD, 'capital_price' => '1,231.25', 'retail_price' => '1900', 'opening_qty' => '3'])['id'];
$B = $add(['name' => 'E3 Screw set', 'subcategory_id' => (string) $BAT, 'capital_price' => '0.10', 'retail_price' => '0.30', 'opening_qty' => '7'])['id'];
$C = $add(['name' => 'E3 DDR4 8GB', 'subcategory_id' => (string) $RAM, 'capital_price' => '850.50', 'retail_price' => '799.99', 'opening_qty' => '12'])['id'];
$Z = $add(['name' => 'E3 archived SSD', 'subcategory_id' => (string) $SSD, 'capital_price' => '5000', 'retail_price' => '9000', 'opening_qty' => '0'])['id'];
$items->archive($Z);
$hand = ['items' => 3, 'units' => 22, 'capital' => '13900.45', 'retail' => '15301.98', 'profit' => '1401.53'];
$val = $rs->valuation();
T::check($val === $hand, 'ReportService::valuation(): items 3, units 22, capital 13900.45, retail 15301.98, profit 1401.53 (the archived item is left out)', json_encode($val));
$d = $dash->summary();
T::check([$d['items'], $d['units'], $d['capital'], $d['retail'], $d['potential_profit']] === [3, 22, '13900.45', '15301.98', '1401.53'],
    'the dashboard figures are the same hand totals', json_encode([$d['items'], $d['units'], $d['capital'], $d['retail'], $d['potential_profit']]));
T::check([peso($d['capital']), peso($d['retail']), peso($d['potential_profit'])] === ['₱13,900.45', '₱15,301.98', '₱1,401.53'], 'shown as ₱13,900.45, ₱15,301.98 and ₱1,401.53');
$list = $items->search(ItemService::filters([]), 5)['totals'];
T::check($list === ['units' => 22, 'capital' => '13900.45', 'retail' => '15301.98', 'profit' => '1401.53'], 'the item list footer (all active items) has the same totals', json_encode($list));
$listC = $items->search(ItemService::filters(['category' => (string) $catId('PC')]), 5)['totals'];
T::check($listC === ['units' => 12, 'capital' => '10206.00', 'retail' => '9599.88', 'profit' => '-606.12'] && peso($listC['profit']) === "{$MINUS}₱606.12",
    'filtered to Computer parts (item C only): potential profit −₱606.12, negative', json_encode($listC));
$listAll = $items->search(ItemService::filters(['archived' => 'all']), 5)['totals'];
T::check($listAll['units'] === 22 && $listAll['capital'] === '13900.45', 'with archived items listed too: unchanged (an archived item always has quantity 0)');
$one1 = $rs->valuation('FROM inventory_items i WHERE i.id = ?', [$A]);
T::check($one1 === ['items' => 1, 'units' => 3, 'capital' => '3693.75', 'retail' => '5700.00', 'profit' => '2006.25'], 'item A alone: 3,693.75 / 5,700.00 / 2,006.25', json_encode($one1));
$empty = $rs->valuation('FROM inventory_items i WHERE i.id = 0');
T::check($empty === ['items' => 0, 'units' => 0, 'capital' => '0.00', 'retail' => '0.00', 'profit' => '0.00'], 'no items: zeros, not empty values', json_encode($empty));

// ------------------------------------------------------------------------------------------------------------
T::section('L2 exact at the largest amounts the forms accept (beyond what floating point can hold)');
// 999,999 × ₱9,999,999,999.99 = ₱9,999,989,999,990,000.01 (19 digits; a double keeps about 15-16)
// 999,999 × ₱0.01 = ₱9,999.99; profit 9,999.99 − 9,999,989,999,990,000.01 = −9,999,989,999,980,000.02
$Big = $add(['name' => 'L2 extreme item', 'subcategory_id' => (string) $SSD, 'capital_price' => '9,999,999,999.99', 'retail_price' => '0.01', 'opening_qty' => '999999'])['id'];
$v = $rs->valuation('FROM inventory_items i WHERE i.id = ?', [$Big]);
T::check($v === ['items' => 1, 'units' => 999999, 'capital' => '9999989999990000.01', 'retail' => '9999.99', 'profit' => '-9999989999980000.02'],
    'valuation: capital 9999989999990000.01, retail 9999.99, profit -9999989999980000.02', json_encode($v));
T::check(Money::times('9999999999.99', 999999) === '9999989999990000.01' && Money::times(Money::subtract('0.01', '9999999999.99'), 999999) === '-9999989999980000.02',
    'Money::times gives the same (the item page uses it)');
T::check(peso($v['profit']) === "{$MINUS}₱9,999,989,999,980,000.02" && peso($v['capital']) === '₱9,999,989,999,990,000.01', 'shown as −₱9,999,989,999,980,000.02 and ₱9,999,989,999,990,000.01');
$all = $rs->valuation();
T::check($all['capital'] === '9999990000003900.46' && $all['profit'] === '-9999989999978598.49',
    'added to the three E3 items: 13,900.45 + 9,999,989,999,990,000.01 = 9,999,990,000,003,900.46; profit 1,401.53 − 9,999,989,999,980,000.02', json_encode($all));
$items->delete($Big);
T::check($rs->valuation() === $hand, 'after deleting the extreme item (decision D4: no history but its opening stock) the totals are the E3 totals again');

// ------------------------------------------------------------------------------------------------------------
T::section('L3 checklist E6: peso display and reading of amounts');
foreach (['1234567.5' => '₱1,234,567.50', '-50' => "{$MINUS}₱50.00", '0' => '₱0.00', '-0.00' => '₱0.00', '0.005' => '₱0.01', '-0.004' => '₱0.00',
          '999.995' => '₱1,000.00', '1401.53' => '₱1,401.53', '-606.12' => "{$MINUS}₱606.12", '9999999999.99' => '₱9,999,999,999.99'] as $in => $out) {
    $in = (string) $in;   // PHP turns numeric array keys into integers
    T::check(Money::format($in) === $out && peso($in) === $out, "peso($in) = $out", Money::format($in));
}
T::check(str_contains(Money::format('-50'), "\u{2212}") && !str_contains(Money::format('-50'), '-'), 'negative amounts use the minus sign U+2212, not a hyphen');
foreach (['1200' => '1200.00', '1,200' => '1200.00', '₱1,500.50' => '1500.50', 'P 1500.5' => '1500.50', ' 0.30 ' => '0.30', '0' => '0.00', '9,999,999,999.99' => '9999999999.99'] as $in => $out) {
    $in = (string) $in;
    T::check(Money::parse($in) === $out, "typed \"$in\" is read as $out", var_export(Money::parse($in), true));
}
foreach (['1,50' => 'misplaced comma', '1.505' => 'at most 2 decimal', '-5' => 'cannot be negative', "{$MINUS}5" => 'cannot be negative', '' => 'is required',
          '12345678901' => 'too large', 'abc' => 'must be an amount', '1e3' => 'must be an amount', '1 200' => 'must be an amount'] as $in => $why) {
    $in = (string) $in;
    $r = Money::parse($in, $err);
    T::check($r === null && str_contains((string) $err, $why), "typed \"$in\" is refused: $why", (string) $err);
}

// ------------------------------------------------------------------------------------------------------------
T::section('L4 checklist E1: capital 1,200 and retail 1,800 give a profit of ₱600.00 per unit');
$E = $add(['name' => 'E1 Battery A12', 'subcategory_id' => (string) $BAT, 'capital_price' => '1200', 'retail_price' => '1800', 'opening_qty' => '5'])['id'];
$it = $items->find($E);
T::check(Money::subtract((string) $it['retail_price'], (string) $it['capital_price']) === '600.00', 'profit per unit 600.00 (Money)');
$rows = $items->search(ItemService::filters(['q' => 'E1 Battery']), 5)['rows'];
T::check(count($rows) === 1 && $rows[0]['profit'] === '600.00' && peso($rows[0]['profit']) === '₱600.00', 'the item list computes ₱600.00 too (database)', json_encode($rows[0]['profit'] ?? null));
T::check($rs->valuation('FROM inventory_items i WHERE i.id = ?', [$E])['profit'] === '3000.00', 'and 5 on hand: potential profit ₱3,000.00');

// ------------------------------------------------------------------------------------------------------------
T::section('L5 checklist E4: changing the retail price records old → new with source "manual"');
$before = $count('price_history');
$res = $change($E, '1200', '1,900', 'Supplier raised the price');
$h = $row('SELECT * FROM price_history WHERE id = ?', [$res['history_id']]);
T::check($prices($E) === ['1200.00', '1900.00'], 'the item\'s retail price is now 1900.00; capital unchanged', json_encode($prices($E)));
T::check($count('price_history') === $before + 1 && $h['item_id'] == $E && $h['source'] === 'manual' && $h['old_capital_price'] === '1200.00'
    && $h['new_capital_price'] === '1200.00' && $h['old_retail_price'] === '1800.00' && $h['new_retail_price'] === '1900.00'
    && $h['notes'] === 'Supplier raised the price' && (int) $h['user_id'] === $uid && $h['stock_movement_id'] === null,
    'one history row: retail 1800.00 → 1900.00, capital 1200.00 → 1200.00, source manual, the note, the owner', json_encode($h));
T::check(abs(strtotime($h['changed_at']) - time()) < 120, 'stamped with the time of the change', $h['changed_at']);
T::check($res['old_profit'] === '600.00' && $res['new_profit'] === '700.00' && $res['loss'] === false, 'the result: profit per unit 600.00 → 700.00, no loss', json_encode($res));
T::check($ps->changeCount($E) === 1 && $ps->countForItem($E) === 2, 'the item has its initial row and 1 change');
// The workflow of docs/PLAN.md Section 11: capital ₱1,231.25, retail ₱1,800 → ₱1,900 → profit ₱668.75
$W = $add(['name' => 'Workflow LCD', 'subcategory_id' => (string) $LCD, 'capital_price' => '1231.25', 'retail_price' => '1800', 'opening_qty' => '8'])['id'];
$res = $change($W, '1231.25', '1900');
T::check($res['new_profit'] === '668.75' && peso($res['new_profit']) === '₱668.75', 'workflow "Change price": capital ₱1,231.25, retail ₱1,900 → profit ₱668.75', $res['new_profit']);
$res = $change($W, '1250', '1950.50', 'Both prices');
$h = $row('SELECT old_capital_price, new_capital_price, old_retail_price, new_retail_price, notes FROM price_history WHERE id = ?', [$res['history_id']]);
T::check(array_values($h) === ['1231.25', '1250.00', '1900.00', '1950.50', 'Both prices'] && $prices($W) === ['1250.00', '1950.50'], 'both prices changed at once: one row with both changes', json_encode($h));
$res = $change($W, '1,300', '1950.50');
T::check($prices($W) === ['1300.00', '1950.50'] && $res['old_retail'] === '1950.50' && $res['new_retail'] === '1950.50', 'capital only: retail stays');
T::check($row("SELECT notes FROM price_history WHERE id = ?", [$res['history_id']])['notes'] === null, 'no note given: stored as empty (NULL), not as ""');

// ------------------------------------------------------------------------------------------------------------
T::section('L6 checklist E5: saving the form with no change is refused ("nothing changed")');
$n = $count('price_history');
$r = $refused(fn() => $change($E, '1200', '1900'), 'the same prices again: refused', 'Nothing changed');
T::check($r !== null && ($r->data['nothing'] ?? false) === true, 'the refusal says it is "nothing changed" (the page shows it on the form)');
$refused(fn() => $change($E, '1,200.00', '₱1,900'), 'the same prices written differently (1,200.00 and ₱1,900): still nothing changed', 'Nothing changed');
$refused(fn() => $change($E, '1200.0', '1900.00'), '1200.0 / 1900.00: nothing changed', 'Nothing changed');
T::check($count('price_history') === $n && $prices($E) === ['1200.00', '1900.00'], 'no row was written and the prices are as before');

// ------------------------------------------------------------------------------------------------------------
T::section('L7 checklist E2: retail below capital is allowed, with a warning; the profit is negative');
$res = $change($E, '1200', '1150', 'Clearance');
T::check($res['loss'] === true && $res['new_profit'] === '-50.00' && peso($res['new_profit']) === "{$MINUS}₱50.00", 'saved; the result flags a loss: profit −₱50.00', json_encode($res));
$rows = $items->search(ItemService::filters(['q' => 'E1 Battery']), 5)['rows'];
T::check($rows[0]['profit'] === '-50.00' && str_starts_with($rows[0]['profit'], '-'), 'the item list has profit -50.00 (shown red, see suites H and Y)');
T::check($rs->valuation('FROM inventory_items i WHERE i.id = ?', [$E])['profit'] === '-250.00', '5 on hand: potential profit −250.00');
$res = $change($E, '1200', '1200');
T::check($res['loss'] === false && $res['new_profit'] === '0.00' && peso($res['new_profit']) === '₱0.00', 'retail equal to capital: profit ₱0.00, no loss warning');
$res = $change($E, '0', '0', 'Free sample');
T::check($prices($E) === ['0.00', '0.00'] && $res['new_profit'] === '0.00', 'both prices 0 are allowed (giveaway)');
$change($E, '1200', '1800', 'Back to normal');

// ------------------------------------------------------------------------------------------------------------
T::section('L8 the history is only added to: earlier rows never change');
$snap = $root->query('SELECT * FROM price_history ORDER BY id')->fetchAll();
$change($A, '1231.25', '1950');
$change($A, '1231.25', '1900');
$after = $root->query('SELECT * FROM price_history ORDER BY id')->fetchAll();
T::check(array_slice($after, 0, count($snap)) === $snap && count($after) === count($snap) + 2, 'after two more changes: every earlier row is byte for byte the same; two rows were added');
$chain = $root->prepare('SELECT old_capital_price, old_retail_price, new_capital_price, new_retail_price, source FROM price_history WHERE item_id = ? ORDER BY id');
$chain->execute([$W]);
$c = $chain->fetchAll();
$linked = true;
for ($k = 1; $k < count($c); $k++) {
    $linked = $linked && $c[$k]['old_capital_price'] === $c[$k - 1]['new_capital_price'] && $c[$k]['old_retail_price'] === $c[$k - 1]['new_retail_price'];
}
T::check($c[0]['source'] === 'initial' && $c[0]['old_capital_price'] === null && $linked && end($c)['new_capital_price'] === $prices($W)[0] && end($c)['new_retail_price'] === $prices($W)[1],
    'the rows of an item form a chain: each "old" is the previous "new", the last "new" is the current price', json_encode($c));

// ------------------------------------------------------------------------------------------------------------
T::section('L9 a form opened before another change is refused (stale form); nothing is overwritten');
$n = $count('price_history');
$stale = ['1200.00', '1900.00'];   // what a form opened before "Back to normal" showed
$r = $refused(fn() => $change($E, '1300', '2000', null, $stale), 'saving a form that showed other prices: refused', 'changed after this form was opened');
T::check($r !== null && ($r->data['stale'] ?? false) === true && $r->data['capital'] === '1200.00' && $r->data['retail'] === '1800.00'
    && str_contains($r->getMessage(), '₱1,200.00') && str_contains($r->getMessage(), '₱1,800.00'), 'the message names the current prices; the page gets them to show again', $r?->getMessage() ?? '');
T::check($count('price_history') === $n && $prices($E) === ['1200.00', '1800.00'], 'nothing written; the prices stay');
$res = $change($E, '1300', '2000', null, ['1,200', '₱1,800.00']);
T::check($prices($E) === ['1300.00', '2000.00'], 'the prices the form showed, written differently, still count as the same: saved');

// ------------------------------------------------------------------------------------------------------------
T::section('L10 archived and missing items are refused');
$Q = $add(['name' => 'L10 empty item', 'subcategory_id' => (string) $RAM, 'capital_price' => '10', 'retail_price' => '20'])['id'];
$items->archive($Q);
$n = $count('price_history');
$refused(fn() => $change($Q, '11', '20'), 'an archived item: refused', 'archived');
$refused(fn() => $ps->change(99999999, ['capital' => '1.00', 'retail' => '2.00', 'note' => null, 'seen_capital' => '1.00', 'seen_retail' => '1.00'], $uid),
    'an item that does not exist: refused', 'no longer exists');
T::check($count('price_history') === $n && $prices($Q) === ['10.00', '20.00'], 'nothing written');
$items->restore($Q);
$change($Q, '11', '20');
T::check($prices($Q) === ['11.00', '20.00'], 'after Restore the prices can be changed again');

// ------------------------------------------------------------------------------------------------------------
T::section('L11 invalid input on the form is refused with a message per field');
$seenE = $prices($E);
$cases = [
    [['capital_price' => '-5'], 'capital_price', 'New capital price cannot be negative.'],
    [['retail_price' => '1,50'], 'retail_price', 'New retail price has a misplaced comma'],
    [['retail_price' => '1.505'], 'retail_price', 'at most 2 decimal places'],
    [['capital_price' => ''], 'capital_price', 'New capital price is required.'],
    [['capital_price' => '99999999999'], 'capital_price', 'is too large'],
    [['retail_price' => 'abc'], 'retail_price', 'must be an amount in pesos'],
    [['capital_price' => ['1']], 'capital_price', 'is not a valid amount'],
    [['note' => str_repeat('n', 256)], 'note', 'Note must be at most 255 characters.'],
    [['note' => "two\nlines"], 'note', 'Note must be a single line of text.'],
    [['note' => "\xC3\x28"], 'note', 'Note is not valid text.'],
    [['seen_capital' => ''], 'seen_capital', null],
    [['seen_retail' => 'x'], 'seen_retail', null],
];
foreach ($cases as [$post, $field, $msg]) {
    [, $errors] = $form($post + ['capital_price' => '1300', 'retail_price' => '2100', 'note' => '', 'seen_capital' => $seenE[0], 'seen_retail' => $seenE[1]]);
    T::check(isset($errors[$field]) && ($msg === null || str_contains($errors[$field], $msg)) && count($errors) === 1,
        json_encode(array_map(static fn($x) => is_string($x) && strlen($x) > 30 ? substr($x, 0, 12) . '…(' . strlen($x) . ')' : $x, $post), JSON_UNESCAPED_UNICODE) . " → $field: " . ($msg ?? 'refused'),
        json_encode($errors));
}
[$d, $errors] = $form(['capital_price' => '1300', 'retail_price' => '2100', 'note' => '  ' . str_repeat('n', 255) . '  ', 'seen_capital' => $seenE[0], 'seen_retail' => $seenE[1]]);
T::check($errors === [] && strlen($d['note']) === 255, 'a note of exactly 255 characters (spaces around trimmed) is accepted');
[$d, $errors] = $form(['capital_price' => '1300', 'retail_price' => '2100', 'note' => '   ', 'seen_capital' => $seenE[0], 'seen_retail' => $seenE[1]]);
T::check($errors === [] && $d['note'] === null, 'a note of only spaces counts as no note');
foreach ([['capital' => '1,300'], ['retail' => '-1.00'], ['seen_capital' => '1300'], ['note' => '']] as $bad) {
    try {
        $ps->change($E, $bad + ['capital' => '1.00', 'retail' => '2.00', 'note' => null, 'seen_capital' => '1300.00', 'seen_retail' => '2000.00'], $uid);
        T::check(false, 'PriceService::change with ' . json_encode($bad) . ' (not from readForm) is a programming error', 'accepted');
    } catch (InvalidArgumentException) {
        T::check(true, 'PriceService::change with ' . json_encode($bad) . ' (not from readForm) is a programming error, never saved');
    }
}
T::check($prices($E) === ['1300.00', '2000.00'], 'the item\'s prices did not change');

// ------------------------------------------------------------------------------------------------------------
T::section('L12 the database refuses impossible price rows even without the service (Phase 2 design, still in force)');
$denied($app, "INSERT INTO price_history (item_id, old_capital_price, new_capital_price, old_retail_price, new_retail_price, source, user_id)
               VALUES ($E, 1300, 1300, 2000, 2000, 'manual', $uid)", [4025], 'a "manual" row where nothing changed: refused (ck_prices_shape)');
$denied($app, "INSERT INTO price_history (item_id, new_capital_price, new_retail_price, source, user_id) VALUES ($E, 1, 2, 'manual', $uid)",
    [4025, 1048], 'a "manual" row without old prices: refused');
$denied($app, "INSERT INTO price_history (item_id, new_capital_price, new_retail_price, source, user_id) VALUES ($E, -1, 2, 'initial', $uid)",
    [4025], 'a negative price: refused');
$denied($app, "UPDATE inventory_items SET retail_price = -0.01 WHERE id = $E", [4025], 'a negative retail price on the item: refused');
$denied($app, "UPDATE inventory_items SET capital_price = 10000000000 WHERE id = $E", [1264, 1406, 4025], 'a capital price beyond DECIMAL(12,2): refused');
T::check($prices($E) === ['1300.00', '2000.00'], 'nothing changed');

// ------------------------------------------------------------------------------------------------------------
T::section('L13 one gatekeeper for prices (docs/PLAN.md Section 4.1): only PriceService changes prices or writes their history');
$sources = [];
$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT, FilesystemIterator::SKIP_DOTS));
foreach ($rii as $file) {
    $rel = str_replace('\\', '/', substr($file->getPathname(), strlen(APP_ROOT) + 1));
    if ($file->getExtension() === 'php' && !preg_match('#^(tests|docs|storage|vendor)/#', $rel)) {
        $sources[$rel] = (string) file_get_contents($file->getPathname());
    }
}
$where = static function (string $pattern) use ($sources): array {
    return array_keys(array_filter($sources, static fn($s) => preg_match($pattern, $s) === 1));
};
T::check(count($sources) > 50 && isset($sources['app/Services/PriceService.php']), count($sources) . ' PHP files of the system scanned (tests and docs excluded)');
T::check($where('/UPDATE\s+inventory_items\s+SET[^;]*?(capital_price|retail_price)/is') === ['app/Services/PriceService.php'],
    'UPDATE ... capital_price / retail_price appears only in PriceService', json_encode($where('/UPDATE\s+inventory_items\s+SET[^;]*?(capital_price|retail_price)/is')));
// app/Core/AppRights.php is the installer's rights self-test: it tries INSERT, UPDATE and DELETE on every table inside ONE
// transaction that it always rolls back (docs/DATABASE.md 11.2), so it never leaves a row behind.
$rightsCheck = $sources['app/Core/AppRights.php'];
T::check(str_contains($rightsCheck, '$app->rollBack()') || str_contains($rightsCheck, '->rollBack()'), 'AppRights::check rolls its test writes back');
T::check($where('/INSERT\s+INTO\s+price_history/i') === ['app/Core/AppRights.php', 'app/Services/PriceService.php'], 'INSERT INTO price_history appears only in PriceService (and in the rolled-back rights self-test)',
    json_encode($where('/INSERT\s+INTO\s+price_history/i')));
T::check($where('/(UPDATE\s+price_history|DELETE\s+FROM\s+price_history|REPLACE\s+INTO\s+price_history)/i') === ['app/Core/AppRights.php'], 'no code changes or deletes price history rows (only the rolled-back rights self-test tries it)',
    json_encode($where('/(UPDATE\s+price_history|DELETE\s+FROM\s+price_history|REPLACE\s+INTO\s+price_history)/i')));
T::check(!preg_match('/capital_price|retail_price/', (string) preg_replace('/^.*?public function update\(.*?\n    }\n/s', '', '') . substr($sources['app/Services/ItemService.php'],
    (int) strpos($sources['app/Services/ItemService.php'], 'public function update('), (int) strpos($sources['app/Services/ItemService.php'], 'public static function duplicateMessage(') - (int) strpos($sources['app/Services/ItemService.php'], 'public function update('))),
    'ItemService::update (Edit Item) does not mention the prices at all');

// ------------------------------------------------------------------------------------------------------------
T::section('L14 rounding: the PHP, database and display calculations agree exactly on 2,000 random amounts');
mt_srand(20261213);
$bad = [];
$cmp = $root->prepare('SELECT CAST(? AS DECIMAL(13,2)) - CAST(? AS DECIMAL(13,2)), CAST(? AS DECIMAL(13,2)) * CAST(? AS UNSIGNED)');
for ($k = 0; $k < 2000; $k++) {
    $cent = static fn(): int => $k % 4 === 0 ? mt_rand(0, 999) : ($k % 4 === 1 ? mt_rand(0, 99999999) : mt_rand(0, 999999999999));
    $a = Money::fromCentavos($cent());
    $b = Money::fromCentavos($cent());
    $q = mt_rand(0, 999999);
    $cmp->execute([$a, $b, $a, $q]);
    [$dbDiff, $dbTimes] = $cmp->fetch(PDO::FETCH_NUM);
    $diff = Money::subtract($a, $b);
    $times = Money::times($a, $q);
    $fmt = number_format(Money::toCentavos($a) / 100, 2);   // the floating-point way, for comparison only
    if ($diff !== $dbDiff || $times !== $dbTimes || Money::parse(str_replace('₱', '', Money::format($a))) !== $a) {
        $bad[] = "$a $b $q: $diff/$dbDiff $times/$dbTimes";
    }
}
T::check($bad === [], 'Money::subtract and Money::times equal the database DECIMAL results; format → parse gives the amount back', implode('; ', array_slice($bad, 0, 3)));
$floatWrong = 0;
foreach ([['0.10', 3], ['0.70', 3], ['1231.25', 999999], ['9999999999.99', 999999]] as [$a, $q]) {
    $floatWrong += number_format((float) $a * $q, 2, '.', '') !== Money::times($a, $q) ? 1 : 0;
}
T::check($floatWrong >= 1, "floating point would get $floatWrong of 4 sample products wrong; Money gets all of them right");
$rand = [];
$beforeRandom = $rs->valuation();
$R = $sub('CC', 'Cameras') ?: $SSD;
for ($k = 0; $k < 40; $k++) {
    $cap = Money::fromCentavos(mt_rand(1, 100000000));
    $ret = Money::fromCentavos(mt_rand(1, 100000000));
    $qty = mt_rand(0, 1000);
    $rand[] = [$add(['name' => "L14 random $k", 'subcategory_id' => (string) $R, 'capital_price' => $cap, 'retail_price' => $ret, 'opening_qty' => (string) $qty])['id'], $cap, $ret, $qty];
}
$sc = $sr = $sq = 0;
foreach ($rand as [, $cap, $ret, $qty]) {
    $sc += Money::toCentavos($cap) * $qty;
    $sr += Money::toCentavos($ret) * $qty;
    $sq += $qty;
}
$ids = implode(',', array_column($rand, 0));
$vr = $rs->valuation("FROM inventory_items i WHERE i.id IN ($ids)");
T::check($vr === ['items' => 40, 'units' => $sq, 'capital' => Money::fromCentavos($sc), 'retail' => Money::fromCentavos($sr), 'profit' => Money::fromCentavos($sr - $sc)],
    '40 random items: the database totals equal a centavo-by-centavo sum in PHP', json_encode([$vr, Money::fromCentavos($sc), Money::fromCentavos($sr)]));
foreach ($rand as [$id]) {
    $items->delete($id);
}
T::check($rs->valuation() === $beforeRandom, 'random items removed again: the totals are as before');

// ------------------------------------------------------------------------------------------------------------
T::section('L15 the Price History list (M12): filters, newest first, pages, profit before → after');
// A stock-in row like the one Phase 7 will write (weighted average, decision D2), made directly in the TEST database so the
// "Stock in (average cost)" source can be listed and filtered now: 8 on hand at 1,300.00 + 2 at 1,350.00 → 1,310.00.
$S = $add(['name' => 'L15 stock-in SSD', 'subcategory_id' => (string) $SSD, 'capital_price' => '1300', 'retail_price' => '1800', 'opening_qty' => '8'])['id'];
$root->beginTransaction();
$root->exec("INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, movement_date, user_id)
             VALUES ($S, 'stock_in', 'purchase', 2, 8, 10, 1350.00, CURDATE(), $uid)");
$mv = (int) $root->lastInsertId();
$root->exec("UPDATE inventory_items SET quantity = 10, capital_price = 1310.00 WHERE id = $S");
$root->exec("INSERT INTO price_history (item_id, old_capital_price, new_capital_price, old_retail_price, new_retail_price, source, stock_movement_id, user_id)
             VALUES ($S, 1300.00, 1310.00, 1800.00, 1800.00, 'stock_in', $mv, $uid)");
$root->commit();
// Dates: three rows moved into the past (test data only) so the date filters have something to tell apart.
$old1 = $change($B, '0.12', '0.30', 'Dated row 1')['history_id'];
$old2 = $change($B, '0.12', '0.35', 'Dated row 2')['history_id'];
$root->exec("UPDATE price_history SET changed_at = '2026-01-15 09:30:00' WHERE id = $old1");
$root->exec("UPDATE price_history SET changed_at = '2026-02-01 23:59:59' WHERE id = $old2");
// 30 more changes of one part, so the list has more than two pages of 25.
$Pg = $add(['name' => 'L15 paging part', 'subcategory_id' => (string) $BAT, 'capital_price' => '100', 'retail_price' => '200'])['id'];
for ($k = 1; $k <= 30; $k++) {
    $change($Pg, '100', (string) (200 + $k));
}
$total = $count('price_history');
$h = $ps->history(PriceService::filters([]));
T::check($h['pager']->total === $total && count($h['rows']) === min(25, $total), "no filter: all $total rows, 25 on the first page");
$times = array_column($h['rows'], 'changed_at');
$sorted = $times;
rsort($sorted);
T::check($times === $sorted && $h['rows'][0]['id'] > $h['rows'][1]['id'], 'newest first');
$byItem = $ps->history(PriceService::filters(['item' => (string) $W]));
T::check($byItem['pager']->total === 4 && array_unique(array_column($byItem['rows'], 'item_id')) === [$W] && end($byItem['rows'])['source'] === 'initial',
    'item filter: the 4 rows of the workflow item, its initial row last');
$first = $byItem['rows'][0];
T::check($first['old_profit'] === '700.50' && $first['new_profit'] === '650.50' && end($byItem['rows'])['old_profit'] === null && end($byItem['rows'])['new_profit'] === '568.75',
    'profit before → after per row (newest: 1950.50 − 1250.00 = 700.50 → 1950.50 − 1300.00 = 650.50; none before the initial price, 568.75 after it)', json_encode([$first['old_profit'], $first['new_profit']]));
$q = $ps->history(PriceService::filters(['q' => 'workflow lcd']));
T::check($q['pager']->total === 4, 'search "workflow lcd" (every word, any case) finds the 4 rows');
$code = (string) $one('SELECT item_code FROM inventory_items WHERE id = ?', [$W]);
T::check($ps->history(PriceService::filters(['q' => strtolower($code)]))['pager']->total === 4, "search by item code $code works too");
T::check($ps->history(PriceService::filters(['q' => '100%_']))['pager']->total === 0, '% and _ in the search are plain characters, not wildcards');
$cat = $ps->history(PriceService::filters(['category' => (string) $catId('PC')]));
$names = array_unique(array_column($cat['rows'], 'name'));
sort($names);
T::check($names === ['E3 DDR4 8GB', 'E3 archived SSD', 'L10 empty item', 'L15 stock-in SSD'] && $cat['pager']->total === 6,
    'category filter (Computer parts): its items\' rows only, archived ones included', json_encode([$names, $cat['pager']->total]));
T::check($ps->history(PriceService::filters(['subcategory' => (string) $SSD]))['pager']->total === 3, 'subcategory filter (SSD / HDD): 3 rows');
$src = $ps->history(PriceService::filters(['source' => 'stock_in']));
T::check($src['pager']->total === 1 && $src['rows'][0]['item_id'] === $S && $src['rows'][0]['old_capital_price'] === '1300.00' && $src['rows'][0]['new_capital_price'] === '1310.00',
    'source "Stock in (average cost)": the one stock-in row, capital 1300.00 → 1310.00');
$nManual = $count('price_history', "source = 'manual'");
$nInitial = $count('price_history', "source = 'initial'");
T::check($ps->history(PriceService::filters(['source' => 'manual']))['pager']->total === $nManual && $ps->history(PriceService::filters(['source' => 'initial']))['pager']->total === $nInitial,
    "source \"Price change\": $nManual rows; \"Initial price\": $nInitial rows");
$dt = static fn(array $q): int => $ps->history(PriceService::filters($q))['pager']->total;
T::check($dt(['from' => '2026-01-15', 'to' => '2026-01-15']) === 1 && $dt(['from' => '2026-02-01', 'to' => '2026-02-01']) === 1,
    'one-day ranges include the whole day (09:30:00 on Jan 15; 23:59:59 on Feb 1)');
T::check($dt(['from' => '2026-01-01', 'to' => '2026-02-28']) === 2 && $dt(['to' => '2026-01-31']) === 1 && $dt(['from' => '2026-02-02']) === $total - 2,
    'From and To alone or together');
$f = PriceService::filters(['from' => '2026-02-28', 'to' => '2026-01-01']);
T::check($f['from'] === '2026-01-01' && $f['to'] === '2026-02-28' && str_contains((string) $f['notice'], 'swapped') && $dt(['from' => '2026-02-28', 'to' => '2026-01-01']) === 2,
    'From after To: the dates are swapped and the page says so');
$f = PriceService::filters(['from' => '2026-02-30', 'to' => 'yesterday', 'item' => 'abc', 'category' => '-1', 'source' => 'bogus', 'per_page' => '7', 'page' => '0',
    'q' => ["x"], 'subcategory' => '1e3']);
T::check($f['from'] === '' && $f['to'] === '' && $f['item'] === null && $f['category'] === null && $f['subcategory'] === null && $f['source'] === ''
    && $f['per_page'] === 25 && $f['page'] === 1 && $f['q'] === '' && str_contains((string) $f['notice'], 'From date was not a valid date') && str_contains((string) $f['notice'], 'To date'),
    'invalid filter values fall back to the defaults, and the page says which dates were ignored', json_encode($f));
T::check(PriceService::filters(['from' => '1999-12-31'])['from'] === '' && PriceService::filters(['to' => '2100-01-01'])['to'] === '', 'dates before 2000 or after 2099 are ignored');
$p2 = $ps->history(PriceService::filters(['per_page' => '25', 'page' => '2']));
$allIds = array_column($ps->history(PriceService::filters(['per_page' => '100']))['rows'], 'id');
T::check($total > 50 && $total <= 100 && $p2['pager']->page === 2 && array_merge(array_column($h['rows'], 'id'), array_column($p2['rows'], 'id')) === array_slice($allIds, 0, 50),
    'page 2 continues exactly where page 1 ended (the same order as one list of 100)', "total $total");
$p99 = $ps->history(PriceService::filters(['page' => '99']));
T::check($p99['pager']->page === $p99['pager']->pages && $p99['rows'] !== [], 'a page number past the end shows the last page');
$recent = $ps->recentForItem($W);
T::check(array_column($recent, 'id') === array_column($byItem['rows'], 'id') && $recent[0]['new_profit'] === '650.50' && $ps->countForItem($W) === 4,
    'the item page\'s Price history tab has the same rows, newest first');
T::check($ps->itemLabel($W)['item_code'] === $code && $ps->itemLabel(99999999) === null, 'the label of the item a list is limited to (or null)');

// ------------------------------------------------------------------------------------------------------------
T::section('L16 two saves of the same item at the same moment (separate processes, forced to overlap)');
// The root connection of the TEST database holds the item's row lock while both saves start; a save waiting for it is seen
// in the process list (a statement of the test database's daily account running for 300 ms or more).
$procs = [];
$launch = static function (string $key, array $args) use (&$procs): void {
    $p = proc_open(array_merge([PHP_BINARY, __DIR__ . '/phase6-race.php'], array_map('strval', $args)), [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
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
$show = static fn(array $r): string => isset($r['ok']) ? 'saved' : (isset($r['refused']) ? 'refused: ' . $r['refused'] : (isset($r['pdo']) ? 'DATABASE ERROR ' . $r['pdo'] : 'ERROR ' . ($r['error'] ?? '?')));
$hold = static function (int $id, array $first, array $second) use ($root, $launch, $result, $waiting, $until): array {
    $root->beginTransaction();
    $root->query("SELECT id FROM inventory_items WHERE id = $id FOR UPDATE")->fetchAll();
    $launch('1', $first);
    $w1 = $until(static fn() => $waiting() >= 1);
    $launch('2', $second);
    $w2 = $until(static fn() => $waiting() >= 2);
    $root->commit();
    return [$result('1'), $result('2'), $w1 && $w2];
};
for ($k = 1; $k <= 3; $k++) {
    $X = $add(['name' => "L16 race $k", 'subcategory_id' => (string) $BAT, 'capital_price' => '500', 'retail_price' => '800', 'opening_qty' => '2'])['id'];
    $n = $count('price_history', 'item_id = ?', [$X]);
    [$r1, $r2, $both] = $hold($X, ['price', $X, '500.00', '850.00', '500.00', '800.00'], ['price', $X, '520.00', '800.00', '500.00', '800.00']);
    T::check($both && isset($r1['ok']) && str_contains((string) ($r2['refused'] ?? ''), 'changed after this form was opened'),
        "run $k: two Change price forms opened together, saved together: the first is saved, the second refused as stale", $show($r1) . ' | ' . $show($r2));
    T::check($count('price_history', 'item_id = ?', [$X]) === $n + 1 && $prices($X) === ['500.00', '850.00'], "run $k: exactly one new row; the item has the first form's prices");
}
$X = $add(['name' => 'L16 delete race', 'subcategory_id' => (string) $BAT, 'capital_price' => '500', 'retail_price' => '800', 'opening_qty' => '2'])['id'];
[$r1, $r2, $both] = $hold($X, ['delete', $X], ['price', $X, '500.00', '900.00', '500.00', '800.00']);
T::check($both && isset($r1['ok']) && str_contains((string) ($r2['refused'] ?? ''), 'no longer exists') && $items->find($X) === null && $count('price_history', 'item_id = ?', [$X]) === 0,
    'Delete first, Change price waiting: the item is deleted; the price change is refused ("no longer exists"), nothing left behind', $show($r1) . ' | ' . $show($r2));
$X = $add(['name' => 'L16 delete race 2', 'subcategory_id' => (string) $BAT, 'capital_price' => '500', 'retail_price' => '800', 'opening_qty' => '2'])['id'];
[$r1, $r2, $both] = $hold($X, ['price', $X, '500.00', '900.00', '500.00', '800.00'], ['delete', $X]);
T::check($both && isset($r1['ok']) && str_contains((string) ($r2['refused'] ?? ''), '1 price change') && $prices($X) === ['500.00', '900.00'],
    'Change price first, Delete waiting: the change is saved; the delete is refused because the item now has a price change (decision D4)', $show($r1) . ' | ' . $show($r2));
$X = $add(['name' => 'L16 archive race', 'subcategory_id' => (string) $BAT, 'capital_price' => '500', 'retail_price' => '800'])['id'];
[$r1, $r2, $both] = $hold($X, ['archive', $X], ['price', $X, '500.00', '900.00', '500.00', '800.00']);
T::check($both && isset($r1['ok']) && str_contains((string) ($r2['refused'] ?? ''), 'archived') && $prices($X) === ['500.00', '800.00'],
    'Archive first, Change price waiting: archived; the change is refused ("archived"), prices unchanged', $show($r1) . ' | ' . $show($r2));
$orph = (int) $one('SELECT COUNT(*) FROM price_history p LEFT JOIN inventory_items i ON i.id = p.item_id WHERE i.id IS NULL');
T::check($orph === 0, 'no price row without its item anywhere');

// ------------------------------------------------------------------------------------------------------------
T::section('L17 the Phase 4 rules with real price changes');
T::check($items->deleteBlocker($E) === 'It has ' . $ps->changeCount($E) . ' price changes after its initial price.', 'an item with price changes cannot be deleted (decision D4)', (string) $items->deleteBlocker($E));
$refused(fn() => $items->delete($E), 'Delete is refused, so the price history stays complete', 'cannot be deleted');
$P = $add(['name' => 'L17 archive with history', 'subcategory_id' => (string) $RAM, 'capital_price' => '10', 'retail_price' => '15'])['id'];
$change($P, '12', '15');
$items->archive($P);
T::check($count('price_history', 'item_id = ?', [$P]) === 2 && (int) $one('SELECT is_archived FROM inventory_items WHERE id = ?', [$P]) === 1,
    'an item with price changes and quantity 0 can be archived; its history stays');
$v = new Validator(['name' => 'L17 archive with history', 'subcategory_id' => (string) $RAM, 'brand' => '', 'model_number' => '', 'unit' => 'pc',
    'low_stock_level' => '', 'description' => 'edited', 'specifications' => '', 'compatibility_notes' => '', 'capital_price' => '1', 'retail_price' => '1']);
$items->restore($P);
$items->update($P, ItemService::readForm($v, false));
T::check($prices($P) === ['12.00', '15.00'] && $count('price_history', 'item_id = ?', [$P]) === 2, 'Edit Item with price fields added to the form: the prices do not change (B6)');

T::done();
