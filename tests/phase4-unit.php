<?php
declare(strict_types=1);

/*
 * Phase 4, suite I: inventory and categories, through the services directly (no web server), on a freshly
 * installed test database, connected as the test database's daily account (the same rights as rencille_app).
 * Covers docs/PLAN.md Section 13 B1-B8 (with B3a-B3j) and C1-C4, peso parsing edge cases, the D4/D5 rules of
 * docs/DATABASE.md 5.1-5.3, the category rules of M4 and the item list's search, filters and sorting.
 * Needs RENCILLE_DB_NAME=rencille_test (the runner installs it first). Creates no other resources.
 */

require __DIR__ . '/lib.php';

use App\Core\Database;
use App\Core\Money;
use App\Core\Validator;
use App\Services\CategoryService;
use App\Services\ItemService;
use App\Services\Refused;
use App\Services\UserService;

$DB = require_test_mode();
$root = root_pdo($DB);
$app = Database::app();
$items = new ItemService($app);
$cats = new CategoryService($app);
$uid = (int) (new UserService($app))->create('Rencille Owner', 'owner', test_password())['id'];
$one = static function (string $sql, array $p = []) use ($root): mixed {
    $st = $root->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
};
$row = static function (string $sql, array $p = []) use ($root): ?array {
    $st = $root->prepare($sql);
    $st->execute($p);
    $r = $st->fetch();
    return $r === false ? null : $r;
};
$sub = static fn(string $cat, string $name): int => (int) $one(
    'SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = ? AND s.name = ?', [$cat, $name]);
/** The add form's fields as the browser sends them, with sensible defaults. */
$form = static fn(array $f): array => $f + ['name' => 'Test item', 'subcategory_id' => '', 'item_code' => '', 'brand' => '', 'model_number' => '',
    'unit' => 'pc', 'capital_price' => '100', 'retail_price' => '150', 'opening_qty' => '0', 'low_stock_level' => '',
    'description' => '', 'specifications' => '', 'compatibility_notes' => ''];
/** readForm on a form: [data, field errors]. */
$read = static function (array $f, bool $creating = true) use ($form): array {
    $v = new Validator($creating ? $form($f) : $f);
    $d = ItemService::readForm($v, $creating);
    return [$d, $v->errors()];
};
/** Adds an item like the Add form does (expects no errors and no exact duplicate). */
$add = static function (array $f) use ($read, $items, $uid): array {
    [$d, $errors] = $read($f);
    $c = $errors === [] ? $items->check($d) : ['errors' => [], 'duplicate' => null];
    if ($errors !== [] || $c['errors'] !== [] || $c['duplicate'] !== null) {
        throw new RuntimeException('test item not valid: ' . json_encode([$errors, $c['errors'], $c['duplicate']]));
    }
    return $items->create($d, $uid) + ['data' => $d];
};
$refused = static function (callable $fn, string $what, ?string $contains = null, ?string $field = null): ?Refused {
    try {
        $fn();
        T::check(false, $what, 'it was NOT refused');
        return null;
    } catch (Refused $r) {
        T::check(($contains === null || str_contains($r->getMessage(), $contains)) && ($field === null || $r->field === $field),
            $what, "[{$r->field}] {$r->getMessage()}");
        return $r;
    }
};
/** A statement the database must refuse with one of $codes (error numbers). */
$denied = static function (PDO $db, string $sql, array $codes, string $what): void {
    try {
        $db->exec($sql);
        T::check(false, $what, 'it was accepted');
    } catch (PDOException $e) {
        T::check(in_array((int) ($e->errorInfo[1] ?? 0), $codes, true), $what, ($e->errorInfo[1] ?? '?') . ' ' . $e->getMessage());
    }
};
$count = static fn(string $table, string $where = '1', array $p = []) => (int) $one("SELECT COUNT(*) FROM $table WHERE $where", $p);

$LCD = $sub('CP', 'LCD / Display');
$BAT = $sub('CP', 'Battery');
$CPOTHER = $sub('CP', 'Other Cellphone Parts');
$RAM = $sub('PC', 'RAM');
$SSD = $sub('PC', 'SSD / HDD');
$CAM = $sub('CCTV', 'CCTV Cameras');
$ROUTER = $sub('PW', 'WiFi Routers');
T::check($LCD > 0 && $BAT > 0 && $RAM > 0 && $CAM > 0 && $ROUTER > 0, 'seeded subcategories found (LCD, Battery, RAM, CCTV Cameras, WiFi Routers)');

// ------------------------------------------------------------------------------------------------------------
T::section('I1 peso amounts (B5, docs/PLAN.md Section 6): parsing and exact arithmetic');
foreach ([['1,500.50', '1500.50'], ['1500', '1500.00'], ['1,500', '1500.00'], ['1500.5', '1500.50'], ['₱1,500.50', '1500.50'], ['P 250', '250.00'],
          ['php 75', '75.00'], [' 0.5 ', '0.50'], ['0', '0.00'], ['007', '7.00'], ['1,234,567.89', '1234567.89'], ['9,999,999,999.99', '9999999999.99'],
          ["\u{00A0}1500\u{00A0}", '1500.00']] as [$in, $want]) {
    T::check(Money::parse($in, $why) === $want && $why === null, "'$in' -> $want");
}
foreach ([['1,50', 'has a misplaced comma (write 1,500.50 or 1500.50)'], ['15,00', 'has a misplaced comma (write 1,500.50 or 1500.50)'],
          ['1,5000', 'has a misplaced comma (write 1,500.50 or 1500.50)'], ['12,34.5', 'has a misplaced comma (write 1,500.50 or 1500.50)'],
          ['1,500.505', 'can have at most 2 decimal places (centavos)'], ['-5', 'cannot be negative'], ["\u{2212}5", 'cannot be negative'],
          ['abc', 'must be an amount in pesos, like 1500 or 1,500.50'], ['', 'is required'], ['   ', 'is required'], ['₱', 'is required'],
          ['1 500', 'must be an amount in pesos, like 1500 or 1,500.50'], ['1.2.3', 'must be an amount in pesos, like 1500 or 1,500.50'],
          ['.5', 'must be an amount in pesos, like 1500 or 1,500.50'], ['1e3', 'must be an amount in pesos, like 1500 or 1,500.50'],
          ['0x1A', 'must be an amount in pesos, like 1500 or 1,500.50'], ['١٢٣', 'must be an amount in pesos, like 1500 or 1,500.50'],
          ['10000000000', 'is too large (at most ₱9,999,999,999.99)'], [['1500'], 'is not a valid amount'], [null, 'is not a valid amount']] as [$in, $want]) {
    T::check(Money::parse($in, $why) === null && $why === $want, 'refused ' . json_encode($in, JSON_UNESCAPED_UNICODE) . ": $want", (string) $why);
}
T::check(Money::format('-50') === "\u{2212}₱50.00" && Money::format('1234567.5') === '₱1,234,567.50', 'E6 display: −₱50.00 (U+2212 minus sign) and ₱1,234,567.50');
T::check(Money::subtract('1800.00', '1200.00') === '600.00' && Money::subtract('100.00', '150.50') === '-50.50', 'E1 profit 1,800 − 1,200 = 600.00; 100 − 150.50 = −50.50');
T::check(Money::times('350.50', 3) === '1051.50' && Money::times('0.10', 7) === '0.70' && Money::toCentavos('0.05') === 5 && Money::fromCentavos(-5) === '-0.05',
    'exact centavo arithmetic (350.50 × 3, 0.10 × 7, 5 centavos)');
$v = new Validator(['c' => '1,50', 'r' => '-1']);
$v->money('c', 'Capital price');
$v->money('r', 'Retail price');
T::check($v->errors() === ['c' => 'Capital price has a misplaced comma (write 1,500.50 or 1500.50).', 'r' => 'Retail price cannot be negative.'],
    'field messages name the field', json_encode($v->errors(), JSON_UNESCAPED_UNICODE));

// ------------------------------------------------------------------------------------------------------------
T::section('I2 form fields: multi-line text, optional values, choices');
$v = new Validator(['a' => "  line 1  \r\n\tline\t2 \r\n\r\n", 'b' => "x\x07y", 'c' => str_repeat('é', 5001), 'd' => str_repeat('é', 5000), 'e' => " \r\n ", 'f' => ['x']]);
T::check($v->multiline('a', 'Specs', 5000) === "line 1\n line 2", 'line endings unified, tabs become spaces, trailing spaces and blank end lines removed');
$v->multiline('b', 'Specs', 5000);
$v->multiline('c', 'Specs', 5000);
T::check($v->multiline('d', 'Specs', 5000) === str_repeat('é', 5000) && $v->multiline('e', 'Specs', 5000) === null, '5,000 characters accepted; only spaces = empty (null)');
$v->multiline('f', 'Specs', 5000);
T::check($v->errors() === ['b' => 'Specs contains characters that are not allowed.', 'c' => 'Specs must be at most 5,000 characters.', 'f' => 'Specs is not valid text.'],
    'control characters, 5,001 characters and arrays are refused', json_encode($v->errors()));
$v = new Validator(['o' => '', 'n' => '', 'm' => '-1', 'k' => '1.5', 'i1' => ' 7 ', 'i2' => '0', 'i3' => '01', 'i4' => ['1'], 'ch' => 'x', 't' => '1', 't2' => 'on']);
T::check($v->optionalText('o', 'Brand', 80) === null && $v->optionalInt('n', 'Level', 0, 9) === null && $v->id('i1', 'subcategory') === 7, 'empty optional fields are null; an id may have spaces around it');
$v->optionalInt('m', 'Level', 0, 9);
$v->optionalInt('k', 'Level', 0, 9);
$v->id('i2', 'subcategory');
$v->id('i3', 'subcategory');
$v->id('i4', 'subcategory');
$v->choice('ch', 'detail type', ['a', 'b']);
T::check(array_keys($v->errors()) === ['m', 'k', 'i2', 'i3', 'i4', 'ch'] && $v->ticked('t') && !$v->ticked('t2'),
    'negative / decimal whole numbers, ids 0 / 01 / arrays and unknown choices are refused; a tick is only "1"', json_encode($v->errors()));

// ------------------------------------------------------------------------------------------------------------
T::section('I3 identity key and name key (docs/DATABASE.md 5.1, 5.2)');
$h = ItemService::identityHash($LCD, 'iPhone 11 LCD (Incell)', null, null, null);
T::check($h === ItemService::identityHash($LCD, "  iphone 11 \t lcd (INCELL) ", '', '  ', "\n\n"), 'same item typed with other capitals, extra spaces, empty brand/model/specs: same key');
T::check($h !== ItemService::identityHash($LCD, 'iPhone 11 LCD (Incell)', 'GX', null, null)
    && $h !== ItemService::identityHash($BAT, 'iPhone 11 LCD (Incell)', null, null, null)
    && $h !== ItemService::identityHash($LCD, 'iPhone 11 LCD (Incell)', null, 'A2221', null)
    && $h !== ItemService::identityHash($LCD, 'iPhone 11 LCD (Incell)', null, null, 'OLED'), 'another brand, subcategory, model number or specifications: another key');
T::check(ItemService::normSpecs("DDR4   3200MHz \r\n\r\n  8GB\r\nCL16  ") === "ddr4 3200mhz\n8gb\ncl16", 'specifications: lines trimmed, inner spaces collapsed, blank lines removed, lower case');
T::check(ItemService::identityHash($RAM, 'RAM', null, null, "DDR4 3200MHz\n8GB") === ItemService::identityHash($RAM, 'ram', null, null, "ddr4  3200mhz\r\n\r\n8gb "),
    'specifications that differ only in spacing, blank lines and capitals: same key');
T::check(ItemService::nameKey('iPhone 11 LCD (Incell)') === 'iphone11lcdincell' && ItemService::nameKey('Ñandú 5G!') === 'ñandú5g' && ItemService::nameKey('---') === '',
    'name key: lower-case letters and digits only (also ñ, ú)');
T::check(ItemService::distance('iphone11lcd', 'iphone11ldc') === 2 && ItemService::distance('ñandu', 'nandu') === 1 && ItemService::distance('abc', 'abc') === 0,
    'typing differences are counted in characters (ñ → n is one change)');

// ------------------------------------------------------------------------------------------------------------
T::section('I4 B4 field errors on the add form');
[, $e] = $read(['name' => '', 'subcategory_id' => '']);
T::check(($e['name'] ?? '') === 'Name is required.' && ($e['subcategory_id'] ?? '') === 'Choose a subcategory.', 'missing name and subcategory', json_encode($e));
[, $e] = $read(['subcategory_id' => (string) $LCD, 'capital_price' => '-100', 'retail_price' => 'abc', 'opening_qty' => '-1', 'low_stock_level' => 'x', 'unit' => ' ']);
T::check($e === ['unit' => 'Unit is required.', 'low_stock_level' => 'Low-stock level must be a whole number from 0 to 999999.',
                 'capital_price' => 'Capital price cannot be negative.', 'retail_price' => 'Retail price must be an amount in pesos, like 1500 or 1,500.50.',
                 'opening_qty' => 'Opening quantity must be a whole number from 0 to 999999.'], 'negative and text prices, quantity −1, bad level and empty unit', json_encode($e));
foreach ([['1.5', false], ['1000000', false], ['', true], ['0', true], ['999999', true]] as [$q, $ok]) {
    [$d, $e] = $read(['subcategory_id' => (string) $LCD, 'opening_qty' => $q]);
    T::check(!isset($e['opening_qty']) === $ok && (!$ok || $d['opening_qty'] === (int) $q), "opening quantity '$q' " . ($ok ? 'accepted' : 'refused'));
}
[, $e] = $read(['name' => '-- / --', 'subcategory_id' => (string) $LCD]);
T::check(($e['name'] ?? '') === 'Name must contain at least one letter or digit.', 'a name without letters or digits is refused');
[, $e] = $read(['name' => str_repeat('x', 151), 'subcategory_id' => (string) $LCD]);
T::check(($e['name'] ?? '') === 'Name must be at most 150 characters.', 'a name of 151 characters is refused');
[$d, $e] = $read(['item_code' => '  cp-00003 ', 'subcategory_id' => (string) $LCD]);
T::check($e === [] && $d['item_code'] === 'CP-00003', 'a typed code is trimmed and turned into capitals (cp-00003 -> CP-00003)');
foreach (['CP 0003', "CP-0000\u{FF13}", '-AB', 'AB_1', 'ÑA-1', str_repeat('A', 21), 'CP-00003;'] as $bad) {
    [, $e] = $read(['item_code' => $bad, 'subcategory_id' => (string) $LCD]);
    T::check(str_starts_with($e['item_code'] ?? '', 'Item code may contain only letters A–Z'), "code '$bad' refused (format)");
}
[$d, $e] = $read(['subcategory_id' => (string) $RAM, 'specifications' => str_repeat('s', 5001)]);
T::check(($e['specifications'] ?? '') === 'Specifications must be at most 5,000 characters.', 'specifications over 5,000 characters are refused');

// ------------------------------------------------------------------------------------------------------------
T::section('I5 C1, C2, C4 categories and subcategories');
$tl = $cats->saveCategory(null, ['name' => 'Tools and Equipment', 'code' => 'TL', 'detail_type' => 'specifications', 'description' => 'Repair tools', 'sort_order' => 5, 'is_active' => true]);
T::check(!in_array($tl, array_map('intval', array_column($cats->choices(), 'id')), true), 'C1 a new main category without subcategories is not offered for items yet');
$solder = $cats->saveSubcategory(null, $tl, 'Soldering', 1, true);
$choice = array_values(array_filter($cats->choices(null, true), static fn($c) => (int) $c['id'] === $tl))[0] ?? null;
T::check($choice !== null && $choice['subcategories'][0]['name'] === 'Soldering' && $choice['next_code'] === 'TL-00001', 'C1 with a subcategory it appears in the item form, next code TL-00001');
$refused(fn() => $cats->saveCategory(null, ['name' => 'tools and EQUIPMENT', 'code' => 'TQ', 'detail_type' => 'specifications', 'description' => null, 'sort_order' => 0, 'is_active' => true]),
    'C1 the same name in other capitals is refused', 'already exists', 'name');
$refused(fn() => $cats->saveCategory(null, ['name' => 'Other tools', 'code' => 'CP', 'detail_type' => 'specifications', 'description' => null, 'sort_order' => 0, 'is_active' => true]),
    'C1 a code another category uses is refused', 'already uses this code', 'code');
$refused(fn() => $cats->saveSubcategory(null, $tl, 'soldering', 2, true), 'C2 a duplicate subcategory name in the same category is refused', 'already has a subcategory', 'name');
$pcSolder = $cats->saveSubcategory(null, (int) $one("SELECT id FROM categories WHERE code = 'PC'"), 'Soldering', 20, true);
T::check($pcSolder > 0, 'C2 the same subcategory name in another main category is allowed');
$t1 = $add(['name' => 'Soldering iron 60W', 'subcategory_id' => (string) $solder, 'specifications' => "60W\nAdjustable 200-450°C"]);
$t2 = $add(['name' => 'Solder wire 0.8mm', 'subcategory_id' => (string) $solder]);
T::check($t1['item_code'] === 'TL-00001' && $t2['item_code'] === 'TL-00002', 'C4 new items in the new category get codes with its prefix: TL-00001, TL-00002', "{$t1['item_code']} {$t2['item_code']}");
$refused(fn() => $cats->saveCategory($tl, ['name' => 'Tools and Equipment', 'code' => 'TO', 'detail_type' => 'specifications', 'description' => null, 'sort_order' => 5, 'is_active' => true]),
    'the code cannot change while the category has items', 'cannot change while the category has items', 'code');
$cats->saveCategory($tl, ['name' => 'Repair Tools', 'code' => 'TL', 'detail_type' => 'specifications', 'description' => null, 'sort_order' => 6, 'is_active' => true]);
T::check($one('SELECT name FROM categories WHERE id = ?', [$tl]) === 'Repair Tools' && (int) $one('SELECT sort_order FROM categories WHERE id = ?', [$tl]) === 6, 'rename and reorder a main category');
$refused(fn() => $cats->saveCategory($tl, ['name' => 'Repair Tools', 'code' => 'TL', 'detail_type' => 'phone_compatibility', 'description' => null, 'sort_order' => 6, 'is_active' => true]),
    'detail type cannot change to phone compatibility while items have specifications', 'specifications or compatibility notes', 'detail_type');
$pa = $cats->saveCategory(null, ['name' => 'Phone Accessories', 'code' => 'PA', 'detail_type' => 'specifications', 'description' => null, 'sort_order' => 7, 'is_active' => true]);
$paCases = $cats->saveSubcategory(null, $pa, 'Cases', 1, true);
$add(['name' => 'Clear case', 'subcategory_id' => (string) $paCases]);
$cats->saveCategory($pa, ['name' => 'Phone Accessories', 'code' => 'PA', 'detail_type' => 'phone_compatibility', 'description' => null, 'sort_order' => 7, 'is_active' => true]);
T::check($one('SELECT detail_type FROM categories WHERE id = ?', [$pa]) === 'phone_compatibility', 'detail type can change when no item has specifications or phone links');
$code = $cats->saveCategory(null, ['name' => 'Empty One', 'code' => 'EO', 'detail_type' => 'specifications', 'description' => null, 'sort_order' => 9, 'is_active' => true]);
$cats->saveCategory($code, ['name' => 'Empty One', 'code' => 'EZ', 'detail_type' => 'specifications', 'description' => null, 'sort_order' => 9, 'is_active' => true]);
T::check($one('SELECT code FROM categories WHERE id = ?', [$code]) === 'EZ', 'the code can change while the category has no items');

// ------------------------------------------------------------------------------------------------------------
T::section('I6 B1, B2 create: the item, its opening movement and its initial price, in one save');
$b1 = $add(['name' => 'Kingston 8GB DDR4 RAM', 'subcategory_id' => (string) $RAM, 'brand' => 'Kingston', 'model_number' => 'KVR26N19S8/8', 'unit' => 'pc',
            'capital_price' => '1,200.00', 'retail_price' => '1,800', 'opening_qty' => '3', 'low_stock_level' => '2',
            'description' => "Desktop memory.\r\nTested OK.", 'specifications' => "DDR4 2666MHz\n8GB\nCL19", 'compatibility_notes' => 'Desktop DIMM; B450 / B550 boards']);
$i = $row('SELECT * FROM inventory_items WHERE id = ?', [$b1['id']]);
T::check($b1['item_code'] === 'PC-00001' && $i['name'] === 'Kingston 8GB DDR4 RAM' && $i['brand'] === 'Kingston' && $i['model_number'] === 'KVR26N19S8/8'
    && $i['capital_price'] === '1200.00' && $i['retail_price'] === '1800.00' && (int) $i['quantity'] === 3 && (int) $i['low_stock_level'] === 2
    && $i['description'] === "Desktop memory.\nTested OK." && $i['specifications'] === "DDR4 2666MHz\n8GB\nCL19" && $i['name_key'] === 'kingston8gbddr4ram'
    && $i['identity_hash'] === ItemService::identityHash($RAM, 'Kingston 8GB DDR4 RAM', 'Kingston', 'KVR26N19S8/8', "DDR4 2666MHz\n8GB\nCL19"),
    'B1 saved with every field, code PC-00001, quantity 3, name key and identity key', json_encode($i));
$m = $root->query("SELECT * FROM stock_movements WHERE item_id = {$b1['id']}")->fetchAll();
T::check(count($m) === 1 && $m[0]['movement_type'] === 'opening' && $m[0]['reason'] === 'initial_stock' && (int) $m[0]['quantity_change'] === 3
    && (int) $m[0]['quantity_before'] === 0 && (int) $m[0]['quantity_after'] === 3 && $m[0]['unit_cost'] === '1200.00' && $m[0]['unit_price'] === null
    && $m[0]['movement_date'] === $one('SELECT CURDATE()') && (int) $m[0]['user_id'] === $uid, 'B1 one opening movement: +3, 0 → 3, at capital price, today, by the owner', json_encode($m));
$p = $root->query("SELECT * FROM price_history WHERE item_id = {$b1['id']}")->fetchAll();
T::check(count($p) === 1 && $p[0]['source'] === 'initial' && $p[0]['old_capital_price'] === null && $p[0]['old_retail_price'] === null
    && $p[0]['new_capital_price'] === '1200.00' && $p[0]['new_retail_price'] === '1800.00' && (int) $p[0]['user_id'] === $uid, 'B1 one initial price row: 1,200.00 / 1,800.00', json_encode($p));
T::check($one('SELECT first_item_name FROM item_codes WHERE code = ?', ['PC-00001']) === 'Kingston 8GB DDR4 RAM' && (int) $one("SELECT next_item_no FROM categories WHERE code = 'PC'") === 2,
    'B1/B3j the code was reserved by the database (created through the daily account) and the counter moved on');
$b2 = $add(['name' => 'Crucial 500GB NVMe SSD', 'subcategory_id' => (string) $SSD, 'capital_price' => '1650', 'retail_price' => '2300', 'opening_qty' => '0']);
T::check($count('stock_movements', 'item_id = ?', [$b2['id']]) === 0 && $count('price_history', "item_id = ? AND source = 'initial'", [$b2['id']]) === 1
    && (int) $one('SELECT quantity FROM inventory_items WHERE id = ?', [$b2['id']]) === 0, 'B2 opening quantity 0: saved, no movement, initial price row');
$loss = $add(['name' => 'Clearance mouse', 'subcategory_id' => (string) $sub('PC', 'Keyboards and Mouse'), 'capital_price' => '250', 'retail_price' => '199.50', 'opening_qty' => '1']);
T::check($one('SELECT retail_price - capital_price FROM inventory_items WHERE id = ?', [$loss['id']]) === '-50.50', 'E2 retail below capital is allowed (profit −50.50)');

// ------------------------------------------------------------------------------------------------------------
T::section('I7 B3 a code that is already used, typed in other capitals');
$rtr = $add(['name' => 'TP-Link TL-WR840N Router', 'subcategory_id' => (string) $ROUTER, 'item_code' => 'PW-RTR1']);
[$d] = $read(['name' => 'Another router', 'subcategory_id' => (string) $ROUTER, 'item_code' => 'pw-rtr1']);
$c = $items->check($d);
T::check(($c['errors']['item_code'] ?? '') === 'Code PW-RTR1 is already used by "TP-Link TL-WR840N Router". Choose another code, or leave the field empty for an automatic code.',
    'B3 check(): refused with the name of the item using it', $c['errors']['item_code'] ?? '');
$n = $count('inventory_items');
$refused(fn() => $items->create($d, $uid), 'B3 a save that skips the check is refused by the database (code registry)', 'is already used by', 'item_code');
T::check($count('inventory_items') === $n, 'B3 nothing was saved');

// ------------------------------------------------------------------------------------------------------------
T::section('I8 B3a exact duplicates (other capitals, extra spaces, blank lines; also archived)');
$lcd = $add(['name' => 'iPhone 11 LCD (Incell)', 'subcategory_id' => (string) $LCD, 'capital_price' => '900', 'retail_price' => '1500']);
[$d] = $read(['name' => '  iphone 11   LCD (INCELL) ', 'subcategory_id' => (string) $LCD, 'brand' => '  ']);
$c = $items->check($d);
T::check(($c['duplicate']['id'] ?? 0) === $lcd['id'] && ItemService::duplicateMessage($c['duplicate']) === "This item already exists: {$lcd['item_code']} \"iPhone 11 LCD (Incell)\" has the same subcategory, name, brand, model number and specifications.",
    'B3a check() finds the exact duplicate', json_encode($c['duplicate']));
$r = $refused(fn() => $items->create($d, $uid), 'B3a a save that skips the check is refused by the identity key', 'This item already exists', 'name');
T::check(($r?->data['duplicate']['id'] ?? 0) === $lcd['id'], 'B3a the refusal names the existing item');
[$d] = $read(['name' => 'kingston 8gb ddr4 ram', 'subcategory_id' => (string) $RAM, 'brand' => 'KINGSTON', 'model_number' => 'kvr26n19s8/8', 'specifications' => "ddr4   2666mhz\r\n\r\n8gb\ncl19  "]);
T::check(($items->check($d)['duplicate']['id'] ?? 0) === $b1['id'], 'B3a same specifications with other spacing, blank lines and capitals: duplicate');
$arch = $add(['name' => 'Old 2MP Bullet Camera', 'subcategory_id' => (string) $CAM]);
$items->archive($arch['id']);
[$d] = $read(['name' => 'OLD 2MP bullet camera', 'subcategory_id' => (string) $CAM]);
$c = $items->check($d);
T::check(($c['duplicate']['id'] ?? 0) === $arch['id'] && str_ends_with(ItemService::duplicateMessage($c['duplicate']), 'It is archived — restore it instead of adding it again.'),
    'B3a an archived exact duplicate is refused too, offering to restore it');

// ------------------------------------------------------------------------------------------------------------
T::section('I9 B3b same name, different brand / subcategory / specifications: allowed after the warning');
foreach ([['brand', ['brand' => 'GX'], $LCD], ['subcategory', [], $CPOTHER], ['model number', ['model_number' => 'A2221'], $LCD]] as [$what, $extra, $s]) {
    [$d] = $read(['name' => 'iPhone 11 LCD (Incell)', 'subcategory_id' => (string) $s] + $extra);
    $c = $items->check($d);
    T::check($c['duplicate'] === null && $c['errors'] === [] && in_array($lcd['id'], array_map('intval', array_column($c['similar'], 'id')), true)
        && $c['similar'][0]['why'] === 'same name', "B3b different $what: not a duplicate; the similar item is listed (same name)");
}
[$d] = $read(['name' => 'Kingston 8GB DDR4 RAM', 'subcategory_id' => (string) $RAM, 'brand' => 'Kingston', 'model_number' => 'KVR26N19S8/8', 'specifications' => "DDR4 3200MHz\n8GB"]);
$c = $items->check($d);
T::check($c['duplicate'] === null && in_array($b1['id'], array_map('intval', array_column($c['similar'], 'id')), true), 'B3b different specifications: not a duplicate; listed as similar');
$gx = $items->create($d, $uid);
T::check($gx['id'] > 0, 'B3b it saves (the page asks for the "different item" tick first; suite V checks that)');

// ------------------------------------------------------------------------------------------------------------
T::section('I10 B3c similar names and same brand + model number');
$lcd2 = $add(['name' => 'iPhone 11 LCD', 'subcategory_id' => (string) $LCD]);
$sim = static fn(string $name, int $s, ?string $brand = null, ?string $model = null): array => array_map(
    static fn($r) => [(int) $r['id'], $r['why']], $items->findSimilar($name, $brand, $model, $s));
T::check(in_array([$lcd2['id'], 'same name'], $sim('iPhone11 LCD', $LCD), true), "'iPhone11 LCD' ≈ 'iPhone 11 LCD' (same name ignoring spaces)");
T::check(in_array([$lcd2['id'], 'similar name in the same subcategory'], $sim('Iphone 11 LDC', $LCD), true), "'Iphone 11 LDC' ≈ 'iPhone 11 LCD' (2 typing differences, same subcategory)");
T::check(!in_array($lcd2['id'], array_column($sim('Iphone 11 LDC', $BAT), 0), true), "'Iphone 11 LDC' in another subcategory: not similar");
T::check(!in_array($lcd2['id'], array_column($sim('iPhone 12 LCD Pro', $LCD), 0), true), "'iPhone 12 LCD Pro': more than 2 differences, not similar");
$bat = $add(['name' => 'Samsung A12 Battery', 'subcategory_id' => (string) $BAT, 'brand' => 'Samsung', 'model_number' => 'EB-BA125ABY']);
T::check(in_array([$bat['id'], 'same brand and model number'], $sim('Battery for Galaxy A12', $BAT, 'samsung', 'eb-ba125aby'), true), 'same brand and model number (other capitals): similar');
T::check(!in_array($bat['id'], array_column($sim('Battery for Galaxy A12', $BAT, 'Generic', 'EB-BA125ABY'), 0), true), 'same model number but another brand: not similar by that rule');
T::check(!in_array($lcd2['id'], array_map('intval', array_column($items->findSimilar('iPhone 11 LCD', null, null, $LCD, [$lcd2['id']]), 'id')), true),
    'an item is never listed as similar to itself (edit)');

// ------------------------------------------------------------------------------------------------------------
T::section('I11 B3d two saves of the same new item at the same moment');
$race = static function (array $a, array $b) use ($uid): array {
    $start = sprintf('%.6f', microtime(true) + 1.5);
    $procs = [];
    foreach ([$a, $b] as $k => $d) {
        $procs[$k] = proc_open([PHP_BINARY, __DIR__ . '/phase4-race.php', $start, json_encode($d), (string) $uid], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes[$k]);
    }
    $out = [];
    foreach ($procs as $k => $p) {
        $out[$k] = json_decode(trim((string) stream_get_contents($pipes[$k][1])), true) ?? ['error' => 'no answer'];
        fclose($pipes[$k][1]);
        proc_close($p);
    }
    return $out;
};
[$d] = $read(['name' => 'Race LCD Same', 'subcategory_id' => (string) $LCD, 'opening_qty' => '2']);
$next = (int) $one("SELECT next_item_no FROM categories WHERE code = 'CP'");
$res = $race($d, $d);
$oks = array_values(array_filter($res, static fn($r) => ($r['ok'] ?? false) === true));
$ref = array_values(array_filter($res, static fn($r) => isset($r['refused'])));
T::check(count($oks) === 1 && count($ref) === 1 && str_starts_with($ref[0]['refused'], 'This item already exists'), 'B3d one save succeeded, the other was refused as an exact duplicate', json_encode($res));
T::check($count('inventory_items', 'name = ?', ['Race LCD Same']) === 1 && $count('stock_movements', 'item_id = ?', [$oks[0]['id'] ?? 0]) === 1
    && (int) $one("SELECT next_item_no FROM categories WHERE code = 'CP'") === $next + 1 && $count('item_codes', 'first_item_name = ?', ['Race LCD Same']) === 1,
    'B3d one item, one opening movement, one code used; the refused save left nothing behind');
[$da] = $read(['name' => 'Race item A', 'subcategory_id' => (string) $BAT]);
[$db] = $read(['name' => 'Race item B', 'subcategory_id' => (string) $BAT]);
$res = $race($da, $db);
T::check(($res[0]['ok'] ?? false) && ($res[1]['ok'] ?? false) && $res[0]['code'] !== $res[1]['code'], 'two different items saved at the same moment get different automatic codes', json_encode($res));

// ------------------------------------------------------------------------------------------------------------
T::section('I12 B3e after deleting an item its code is refused (capitals, lower case, spaces)');
$mist = $add(['name' => 'Mistake Item', 'subcategory_id' => (string) $BAT, 'opening_qty' => '2']);
$items->delete($mist['id']);
$want = "Code {$mist['item_code']} was already used for \"Mistake Item\" (since deleted). Item codes are never reused — please choose another code.";
foreach ([$mist['item_code'], strtolower($mist['item_code']), '  ' . $mist['item_code'] . ' '] as $typed) {
    [$d, $e] = $read(['name' => 'New battery', 'subcategory_id' => (string) $BAT, 'item_code' => $typed]);
    $c = $e === [] ? $items->check($d) : ['errors' => $e];
    T::check(($c['errors']['item_code'] ?? '') === $want, "B3e '$typed' refused, naming the item that first used it", $c['errors']['item_code'] ?? json_encode($e));
}
$refused(fn() => $items->create($d, $uid), 'B3e a save that skips the check is refused by the database too', 'since deleted', 'item_code');

// ------------------------------------------------------------------------------------------------------------
T::section('I13 B3f automatic codes skip codes typed by hand');
$h1 = $add(['name' => 'Hand-coded camera', 'subcategory_id' => (string) $CAM, 'item_code' => 'CCTV-00003']);
$a1 = $add(['name' => 'Auto camera 1', 'subcategory_id' => (string) $CAM]);
$a2 = $add(['name' => 'Auto camera 2', 'subcategory_id' => (string) $CAM]);
$a3 = $add(['name' => 'Auto camera 3', 'subcategory_id' => (string) $CAM]);
T::check([$a1['item_code'], $a2['item_code'], $a3['item_code']] === ['CCTV-00002', 'CCTV-00004', 'CCTV-00005'] && (int) $one("SELECT next_item_no FROM categories WHERE code = 'CCTV'") === 6,
    'B3f with CCTV-00001 (archived) and CCTV-00003 (typed) used: CCTV-00002, then CCTV-00004, CCTV-00005', json_encode([$arch, $a1['item_code'], $a2['item_code'], $a3['item_code']]));

// ------------------------------------------------------------------------------------------------------------
T::section('I14 B3g an item code cannot be changed');
$denied($app, "UPDATE inventory_items SET item_code = 'ZZ-1' WHERE id = {$b1['id']}", [1644], 'B3g direct SQL (daily account) changing a code: refused by the trigger');
$denied($app, "UPDATE inventory_items SET item_code = LOWER(item_code) WHERE id = {$b1['id']}", [1644, 4025], 'B3g changing only the capitals: refused');
T::check($one('SELECT item_code FROM inventory_items WHERE id = ?', [$b1['id']]) === 'PC-00001', 'B3g the code is unchanged');

// ------------------------------------------------------------------------------------------------------------
T::section('I15 B3h, B3j the code registry cannot be changed by the daily account or emptied by anyone');
$denied($app, "INSERT INTO item_codes (code, first_item_name) VALUES ('PC-09999', 'reserved ahead')", [1142], 'B3j daily account: INSERT into item_codes denied');
$denied($app, "UPDATE item_codes SET first_item_name = 'x' WHERE code = 'PC-00001'", [1142], 'B3j daily account: UPDATE item_codes denied');
$denied($app, "DELETE FROM item_codes WHERE code = 'PC-00001'", [1142], 'B3j daily account: DELETE from item_codes denied');
$denied($app, 'TRUNCATE TABLE item_codes', [1142], 'B3j daily account: TRUNCATE item_codes denied');
$denied($app, 'DROP TABLE item_codes', [1142], 'B3j daily account: DROP TABLE item_codes denied');
$denied($app, 'DROP TRIGGER trg_items_reserve_code', [1142, 1227], 'B3j daily account: DROP TRIGGER denied');
$denied($app, 'ALTER TABLE inventory_items DROP FOREIGN KEY fk_items_code', [1142], 'B3j daily account: removing fk_items_code denied');
$denied($root, "DELETE FROM item_codes WHERE code = '{$mist['item_code']}'", [1644], 'B3h even root: DELETE of a retired code refused by the trigger');
$denied($root, "UPDATE item_codes SET code = 'X-1' WHERE code = 'PC-00001'", [1644], 'B3h even root: UPDATE refused by the trigger');
$denied($root, 'TRUNCATE TABLE item_codes', [1701], 'B3h even root: TRUNCATE refused (referenced by a foreign key)');
T::check((int) $one("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? AND TRIGGER_NAME LIKE 'trg\\_item%'", [$DB]) === 4
    && $count('item_codes', 'code = ?', [$mist['item_code']]) === 1, 'the 4 code triggers are still there and the retired code is still reserved');

// ------------------------------------------------------------------------------------------------------------
T::section('I16 B3i a save that fails does not use up its code');
[$d] = $read(['name' => 'iPhone 11 LCD (Incell)', 'subcategory_id' => (string) $LCD, 'item_code' => 'XX-B3I']);
$refused(fn() => $items->create($d, $uid), 'B3i an exact duplicate with a typed code is refused', 'already exists');
T::check($count('item_codes', 'code = ?', ['XX-B3I']) === 0, 'B3i its code was not reserved');
$ok = $add(['name' => 'Brand new part', 'subcategory_id' => (string) $LCD, 'item_code' => 'XX-B3I']);
T::check($ok['item_code'] === 'XX-B3I', 'B3i the next save can use that code');

// ------------------------------------------------------------------------------------------------------------
T::section('I17 B6 edit details: code, quantity and prices never change');
$before = $row('SELECT * FROM inventory_items WHERE id = ?', [$b1['id']]);
$cur = $items->find($b1['id']);
$v = new Validator(['name' => 'Kingston 8GB DDR4 Desktop RAM', 'subcategory_id' => (string) $RAM, 'brand' => 'Kingston', 'model_number' => 'KVR26N19S8/8', 'unit' => 'stick',
    'low_stock_level' => '', 'description' => 'Changed', 'specifications' => "DDR4 2666MHz\n8GB\nCL19", 'compatibility_notes' => '',
    'item_code' => 'HACK-1', 'capital_price' => '1', 'retail_price' => '2', 'quantity' => '99', 'opening_qty' => '99']);
$d = ItemService::readForm($v, false);
T::check($v->ok() && !array_key_exists('item_code', $d) && !array_key_exists('capital_price', $d) && !array_key_exists('opening_qty', $d), 'the edit form does not even read code, prices or quantity');
$c = $items->check($d, $cur);
$items->update($b1['id'], $d);
$after = $row('SELECT * FROM inventory_items WHERE id = ?', [$b1['id']]);
T::check($c['errors'] === [] && $c['duplicate'] === null && $after['name'] === 'Kingston 8GB DDR4 Desktop RAM' && $after['unit'] === 'stick' && $after['low_stock_level'] === null
    && $after['description'] === 'Changed' && $after['compatibility_notes'] === null && $after['item_code'] === $before['item_code'] && $after['quantity'] === $before['quantity']
    && $after['capital_price'] === $before['capital_price'] && $after['retail_price'] === $before['retail_price']
    && $after['identity_hash'] === ItemService::identityHash($RAM, 'Kingston 8GB DDR4 Desktop RAM', 'Kingston', 'KVR26N19S8/8', "DDR4 2666MHz\n8GB\nCL19")
    && $after['name_key'] === 'kingston8gbddr4desktopram', 'B6 details saved; code, quantity and prices unchanged; name key and identity key recalculated', json_encode($after));
T::check($count('price_history', 'item_id = ?', [$b1['id']]) === 1 && $count('stock_movements', 'item_id = ?', [$b1['id']]) === 1, 'B6 no price or stock history was written');
$cur = $items->find($b1['id']);
$c = $items->check(['description' => 'only this changed'] + $d, $cur);
T::check($c['similar'] === [], 'an edit that does not touch name, brand, model or subcategory needs no "different item" tick');
[$dd] = $read(['name' => 'iPhone 11 LCD (Incell)', 'subcategory_id' => (string) $LCD]);
$lcdCur = $items->find($lcd2['id']);
$c = $items->check(array_diff_key($dd, ['item_code' => 1, 'capital_price' => 1, 'retail_price' => 1, 'opening_qty' => 1]), $lcdCur);
T::check(($c['duplicate']['id'] ?? 0) === $lcd['id'], 'an edit that would make an exact duplicate of another item is found');
$refused(fn() => $items->update($lcd2['id'], $dd), 'and refused by the identity key if saved anyway', 'This item already exists', 'name');
$c = $items->check(['subcategory_id' => $LCD, 'specifications' => 'DDR4'] + $d, $cur);
T::check(isset($c['errors']['specifications']), 'moving an item with specifications into a phone category is refused (the specifications would be hidden)');
$refused(fn() => $items->update($arch['id'], array_diff_key($read(['name' => 'Old 2MP Bullet Camera', 'subcategory_id' => (string) $CAM])[0], ['item_code' => 1])),
    'an archived item cannot be edited', 'Restore it first');

// ------------------------------------------------------------------------------------------------------------
T::section('I18 B7 archive and restore');
$refused(fn() => $items->archive($b1['id']), 'B7 archive with quantity 3: refused', 'still has 3 stick in stock');
T::check((int) $one('SELECT is_archived FROM inventory_items WHERE id = ?', [$b1['id']]) === 0, 'B7 still active');
$denied($root, "UPDATE inventory_items SET is_archived = 1, archived_at = NOW() WHERE id = {$b1['id']}", [4025], 'B7 the database refuses it too (ck_items_archived_empty)');
$items->archive($b2['id']);
$r = $row('SELECT is_archived, archived_at FROM inventory_items WHERE id = ?', [$b2['id']]);
$lvl = 5;
$ids = static fn(array $f) => array_map(static fn($x) => (int) $x['id'], $items->search(ItemService::filters($f), $lvl)['rows']);
T::check((int) $r['is_archived'] === 1 && $r['archived_at'] !== null && !in_array($b2['id'], $ids(['per_page' => '100']), true)
    && in_array($b2['id'], $ids(['archived' => 'archived', 'per_page' => '100']), true), 'B7 quantity 0: archived, hidden from the list, shown under "Archived items"');
$refused(fn() => $items->archive($b2['id']), 'archiving it again is refused', 'already archived');
$items->restore($b2['id']);
T::check((int) $one('SELECT is_archived FROM inventory_items WHERE id = ?', [$b2['id']]) === 0 && $one('SELECT archived_at FROM inventory_items WHERE id = ?', [$b2['id']]) === null
    && in_array($b2['id'], $ids(['per_page' => '100']), true), 'B7 restored: back in the list');
$refused(fn() => $items->restore($b2['id']), 'restoring an active item is refused', 'not archived');

// ------------------------------------------------------------------------------------------------------------
T::section('I19 B8 delete only an item without history beyond its opening stock (D4)');
$del = $add(['name' => 'Added by mistake', 'subcategory_id' => (string) $SSD, 'opening_qty' => '4', 'item_code' => 'PC-DEL1']);
T::check($items->deleteBlocker($del['id']) === null, 'B8 an item with only its opening stock may be deleted');
$items->delete($del['id']);
T::check($count('inventory_items', 'id = ?', [$del['id']]) === 0 && $count('stock_movements', 'item_id = ?', [$del['id']]) === 0
    && $count('price_history', 'item_id = ?', [$del['id']]) === 0 && $count('item_codes', 'code = ?', ['PC-DEL1']) === 1,
    'B8 deleted with its opening movement and initial price; its code stays reserved');
$app->prepare("INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, movement_date, user_id)
               VALUES (?, 'stock_in', 'purchase', 2, 1, 3, '250.00', CURDATE(), ?)")->execute([$loss['id'], $uid]);
$app->prepare('UPDATE inventory_items SET quantity = 3 WHERE id = ?')->execute([$loss['id']]);
T::check($items->deleteBlocker($loss['id']) === 'It has 1 stock movement besides its opening stock.', 'B8 an item with another movement (a Phase 7 stock in) has history');
$refused(fn() => $items->delete($loss['id']), 'B8 deleting it is refused, archive offered instead', 'Items with history are archived instead');
T::check($count('inventory_items', 'id = ?', [$loss['id']]) === 1 && $count('stock_movements', 'item_id = ?', [$loss['id']]) === 2, 'B8 nothing was removed');
$app->prepare("INSERT INTO price_history (item_id, old_capital_price, new_capital_price, old_retail_price, new_retail_price, source, user_id)
               VALUES (?, '1650.00', '1650.00', '2300.00', '2400.00', 'manual', ?)")->execute([$b2['id'], $uid]);
$refused(fn() => $items->delete($b2['id']), 'B8 an item with a price change is not deleted either', 'price change');
$refused(fn() => $items->delete(999999), 'deleting an item that does not exist is refused', 'no longer exists');

// ------------------------------------------------------------------------------------------------------------
T::section('I20 C3 delete categories, move items out of a subcategory');
$refused(fn() => $cats->deleteSubcategory($solder), 'C3 deleting a used subcategory is refused', 'still has 2 items');
$moveTo = $cats->saveSubcategory(null, $tl, 'Hand Tools', 2, true);
$items->archive($t2['id']);
$n = $cats->moveItems($solder, $moveTo);
$moved = $root->query("SELECT id, item_code, subcategory_id, identity_hash, name, brand, model_number, specifications FROM inventory_items WHERE id IN ({$t1['id']}, {$t2['id']}) ORDER BY id")->fetchAll();
T::check($n === 2 && array_unique(array_map('intval', array_column($moved, 'subcategory_id'))) === [$moveTo]
    && array_column($moved, 'item_code') === ['TL-00001', 'TL-00002']
    && $moved[0]['identity_hash'] === ItemService::identityHash($moveTo, $moved[0]['name'], $moved[0]['brand'], $moved[0]['model_number'], $moved[0]['specifications']),
    'C3 all items moved (the archived one too), identity keys recalculated, codes unchanged');
$cats->deleteSubcategory($solder);
T::check($count('subcategories', 'id = ?', [$solder]) === 0, 'C3 the empty subcategory is deleted');
$dupSrc = $cats->saveSubcategory(null, $tl, 'Spare', 3, true);
$add(['name' => 'Soldering iron 60W', 'subcategory_id' => (string) $dupSrc, 'specifications' => "60W\nAdjustable 200-450°C"]);
$add(['name' => 'Unique tool', 'subcategory_id' => (string) $dupSrc]);
$refused(fn() => $cats->moveItems($dupSrc, $moveTo), 'moving items that would become exact duplicates is refused', 'Nothing was moved', 'target_id');
T::check($count('inventory_items', 'subcategory_id = ?', [$dupSrc]) === 2, 'and nothing was moved (all or nothing)');
$refused(fn() => $cats->moveItems($dupSrc, $LCD), 'moving items with specifications into a phone category is refused', 'specifications', 'target_id');
$refused(fn() => $cats->moveItems($dupSrc, $dupSrc), 'moving to the same subcategory is refused', 'different subcategory');
$refused(fn() => $cats->deleteCategory($tl), 'deleting a main category with items is refused', 'still has 4 items');
$ec = $cats->saveCategory(null, ['name' => 'Delete Me', 'code' => 'DM', 'detail_type' => 'specifications', 'description' => null, 'sort_order' => 9, 'is_active' => true]);
$cats->saveSubcategory(null, $ec, 'A', 1, true);
$cats->saveSubcategory(null, $ec, 'B', 2, true);
$cats->deleteCategory($ec);
T::check($count('categories', 'id = ?', [$ec]) === 0 && $count('subcategories', 'category_id = ?', [$ec]) === 0, 'an unused main category is deleted with its empty subcategories');

// ------------------------------------------------------------------------------------------------------------
T::section('I21 inactive categories and subcategories');
$cats->saveSubcategory($dupSrc, $tl, 'Spare', 3, false);
T::check(!in_array($dupSrc, array_map('intval', array_merge(...array_map(static fn($c) => array_column($c['subcategories'], 'id'), $cats->choices()))), true)
    && in_array($dupSrc, array_map('intval', array_merge(...array_map(static fn($c) => array_column($c['subcategories'], 'id'), $cats->choices($dupSrc)))), true),
    'an inactive subcategory is not offered for new items, but still for an item already in it');
[$d] = $read(['name' => 'New spare', 'subcategory_id' => (string) $dupSrc]);
T::check(($items->check($d)['errors']['subcategory_id'] ?? '') === 'This subcategory is no longer in use. Choose another one.', 'adding an item to it is refused');
$refused(fn() => $items->create($d, $uid), 'also when the check is skipped', 'no longer in use', 'subcategory_id');
$unique = (int) $one("SELECT id FROM inventory_items WHERE name = 'Unique tool'");
$cur = $items->find($unique);
$c = $items->check(array_diff_key($read(['name' => 'Unique tool renamed', 'subcategory_id' => (string) $dupSrc])[0], ['item_code' => 1]), $cur);
T::check($c['errors'] === [], 'an item already in it can still be edited');
$cats->saveCategory($pa, ['name' => 'Phone Accessories', 'code' => 'PA', 'detail_type' => 'phone_compatibility', 'description' => null, 'sort_order' => 7, 'is_active' => false]);
[$d] = $read(['name' => 'Another case', 'subcategory_id' => (string) $paCases]);
T::check(($items->check($d)['errors']['subcategory_id'] ?? '') === 'This subcategory is no longer in use. Choose another one.', 'an inactive main category: its subcategories are closed for new items');

// ------------------------------------------------------------------------------------------------------------
T::section('I22 phone-model links block changes that would hide them (M4)');
$root->exec("INSERT INTO phone_brands (name) VALUES ('Apple')");
$brand = (int) $root->lastInsertId();
$root->exec("INSERT INTO phone_models (brand_id, name) VALUES ($brand, 'iPhone 11')");
$model = (int) $root->lastInsertId();
$root->exec("INSERT INTO item_compatibility (item_id, phone_model_id) VALUES ({$lcd['id']}, $model)");
$refused(fn() => $cats->saveCategory(1, ['name' => 'Cellphone Replacement Parts', 'code' => 'CP', 'detail_type' => 'specifications', 'description' => null, 'sort_order' => 1, 'is_active' => true]),
    'the detail type of a category whose items are linked to phone models cannot change', 'link', 'detail_type');
$cur = $items->find($lcd['id']);
$c = $items->check(array_diff_key($read(['name' => 'iPhone 11 LCD (Incell)', 'subcategory_id' => (string) $RAM])[0], ['item_code' => 1]), $cur);
T::check(str_contains($c['errors']['subcategory_id'] ?? '', 'linked to 1 phone model'), 'a linked part cannot move to a specifications category');
$refused(fn() => $cats->moveItems($LCD, $SSD), 'nor can a subcategory with linked parts be emptied into one', 'link', 'target_id');
$root->exec("DELETE FROM item_compatibility WHERE item_id = {$lcd['id']}");
$root->exec("DELETE FROM phone_models WHERE id = $model");
$root->exec("DELETE FROM phone_brands WHERE id = $brand");

// ------------------------------------------------------------------------------------------------------------
T::section('I23 item list: search, filters, sorting, pages, totals');
$all = static fn(array $f) => $items->search(ItemService::filters($f + ['per_page' => '100', 'archived' => 'all']), $lvl);
$names = static fn(array $f) => array_column($all($f)['rows'], 'name');
T::check($names(['q' => 'kingston desktop']) === ['Kingston 8GB DDR4 Desktop RAM'], 'every word must match (name)');
T::check($names(['q' => 'PC-00001']) === ['Kingston 8GB DDR4 Desktop RAM'] && $names(['q' => 'kvr26n19']) !== [], 'search by code and by model number');
T::check(in_array('Soldering iron 60W', $names(['q' => '450°C']), true) && $names(['q' => 'B450']) === [], 'specifications are searched; compatibility notes that were cleared are not');
T::check($names(['q' => '%']) === [] && $names(['q' => '_']) === [] && $names(['q' => "' OR 1=1 --"]) === [], '% and _ are matched literally; quotes cannot change the query');
$add(['name' => 'Cable 100% copper_2m', 'subcategory_id' => (string) $sub('CCTV', 'Cables'), 'opening_qty' => '20']);   // also the one item above its low level
T::check($names(['q' => '100%']) === ['Cable 100% copper_2m'] && $names(['q' => 'copper_2']) === ['Cable 100% copper_2m'], 'a literal % or _ is found');
$r = $all(['category' => (string) $one("SELECT id FROM categories WHERE code = 'CCTV'")]);
T::check($r['pager']->total === $count('inventory_items i JOIN subcategories s ON s.id = i.subcategory_id JOIN categories c ON c.id = s.category_id', "c.code = 'CCTV'"),
    'filter by main category');
T::check(array_unique(array_map('intval', array_column($all(['subcategory' => (string) $LCD])['rows'], 'id'))) !== [] && array_diff(array_column($all(['subcategory' => (string) $LCD])['rows'], 'subcategory_name'), ['LCD / Display']) === [],
    'filter by subcategory');
$st = static fn(string $s) => array_map(static fn($x) => stock_status((int) $x['quantity'], (int) $x['level']), $all(['status' => $s, 'archived' => 'active'])['rows']);
T::check(array_unique($st('out')) === ['out'] && array_unique($st('low')) === ['low'] && array_unique($st('ok')) === ['ok']
    && count($st('out')) + count($st('low')) + count($st('ok')) === $count('inventory_items', 'is_archived = 0'), 'stock filters: out, low, in stock add up to all active items');
foreach (array_keys(ItemService::SORTS) as $key) {
    foreach (['asc', 'desc'] as $dir) {
        $rows = $all(['sort' => $key, 'dir' => $dir])['rows'];
        $col = match ($key) { 'name' => 'name', 'code' => 'item_code', 'qty' => 'quantity', 'capital' => 'capital_price', 'retail' => 'retail_price', 'profit' => 'profit', 'updated' => null };
        if ($col === null) {
            T::check(count($rows) > 0, "sort by $key $dir works");
            continue;
        }
        $vals = array_column($rows, $col);
        $sorted = $vals;
        usort($sorted, static fn($a, $b) => is_numeric($a) ? ((float) $a <=> (float) $b) : strcasecmp((string) $a, (string) $b));
        if ($dir === 'desc') {
            $sorted = array_reverse($sorted);
        }
        $okSort = true;
        for ($k = 1; $k < count($vals); $k++) {   // equal values may come in either order
            $cmp = is_numeric($vals[$k]) ? ((float) $vals[$k - 1] <=> (float) $vals[$k]) : strcasecmp((string) $vals[$k - 1], (string) $vals[$k]);
            $okSort = $okSort && ($dir === 'asc' ? $cmp <= 0 : $cmp >= 0);
        }
        T::check($okSort, "sort by $key $dir");
    }
}
$total = $count('inventory_items', 'is_archived = 0');
$r = $items->search(ItemService::filters(['per_page' => '25', 'page' => '999']), $lvl);
T::check($r['pager']->total === $total && $r['pager']->page === $r['pager']->pages && count($r['rows']) === $total - ($r['pager']->pages - 1) * 25, 'a page number past the end shows the last page');
$t = $r['totals'];
T::check($t['units'] === (int) $one('SELECT SUM(quantity) FROM inventory_items WHERE is_archived = 0')
    && $t['capital'] === $one('SELECT SUM(quantity * capital_price) FROM inventory_items WHERE is_archived = 0')
    && $t['retail'] === $one('SELECT SUM(quantity * retail_price) FROM inventory_items WHERE is_archived = 0'), 'totals of the filtered list (units, capital value, retail value) are exact', json_encode($t));
$f = ItemService::filters(['q' => ['x'], 'sort' => 'DROP TABLE', 'dir' => 'sideways', 'per_page' => '1000', 'page' => '-3', 'status' => 'all', 'archived' => 'x', 'category' => '0', 'subcategory' => '1e3']);
T::check($f === ItemService::filters([]), 'unknown or malformed filter values fall back to the defaults', json_encode($f));
T::check(ItemService::filters(['q' => "a\x00b\tc" . str_repeat('x', 200)])['q'] === 'a b c' . str_repeat('x', 95), 'search text: control characters removed, at most 100 characters');

// ------------------------------------------------------------------------------------------------------------
T::section('I24 done when: every created item has its opening movement and its initial price row');
$bad = $root->query("SELECT i.id, i.item_code, i.quantity,
                            (SELECT COUNT(*) FROM price_history p WHERE p.item_id = i.id AND p.source = 'initial') AS initial_rows,
                            (SELECT MIN(p.id) FROM price_history p WHERE p.item_id = i.id) AS first_price,
                            (SELECT MIN(p.id) FROM price_history p WHERE p.item_id = i.id AND p.source = 'initial') AS initial_id,
                            (SELECT COUNT(*) FROM stock_movements m WHERE m.item_id = i.id AND m.movement_type = 'opening') AS openings,
                            (SELECT COALESCE(SUM(m.quantity_change), 0) FROM stock_movements m WHERE m.item_id = i.id) AS moved,
                            (SELECT COALESCE(SUM(m.quantity_change), 0) FROM stock_movements m WHERE m.item_id = i.id AND m.movement_type = 'opening') AS opening_qty,
                            (SELECT m.id FROM stock_movements m WHERE m.item_id = i.id ORDER BY m.id LIMIT 1) AS first_move,
                            (SELECT m.id FROM stock_movements m WHERE m.item_id = i.id AND m.movement_type = 'opening') AS opening_id
                       FROM inventory_items i")->fetchAll();
$problems = array_filter($bad, static fn($r) => (int) $r['initial_rows'] !== 1 || $r['first_price'] !== $r['initial_id'] || (int) $r['openings'] > 1
    || (int) $r['moved'] !== (int) $r['quantity'] || ((int) $r['openings'] === 1 && $r['first_move'] !== $r['opening_id']));
T::check(count($bad) > 15 && $problems === [], count($bad) . ' items: each has exactly one initial price row (its first), at most one opening movement (its first), and movements that add up to its quantity',
    json_encode(array_values($problems)));
T::check($count('inventory_items i', 'NOT EXISTS (SELECT 1 FROM item_codes c WHERE c.code = i.item_code)') === 0, 'every item code is in the permanent registry');

T::done();
