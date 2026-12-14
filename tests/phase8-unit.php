<?php
declare(strict_types=1);

/*
 * Phase 8, suite M: the smart search and the reports through the services directly, on a freshly installed test database,
 * connected as the daily account. Covers docs/PLAN.md Section 13 checklists H1-H5 (search) and I1-I4 (reports) against
 * hand-computed values: every searched field and registered phone models, several words, why each item matched, filters and
 * sorts combined; R1 = the dashboard's totals, R2/R3 statuses, R4 only movements in range with units in and out, R5, R6
 * (price charged - cost) x units for sold / used in repair only, R7 models with parts and parts without a model.
 * Needs RENCILLE_DB_NAME=rencille_test (the runner installs it first).
 */

require __DIR__ . '/lib.php';

use App\Core\Database;
use App\Core\OnceToken;
use App\Core\Validator;
use App\Services\CompatibilityService;
use App\Services\DashboardService;
use App\Services\InventoryService;
use App\Services\ItemService;
use App\Services\PriceService;
use App\Services\ReportService;
use App\Services\SearchService;
use App\Services\SettingsService;
use App\Services\UserService;

$DB = require_test_mode();
$root = root_pdo($DB);
$app = Database::app();
$items = new ItemService($app);
$inv = new InventoryService($app);
$ps = new PriceService($app);
$settings = new SettingsService($app);
$dash = new DashboardService($app, $settings);
$cs = new CompatibilityService($app);
$rep = new ReportService($app);
$uid = (int) (new UserService($app))->create('Rencille Owner', 'owner', test_password())['id'];
$one = static function (string $sql, array $p = []) use ($root): mixed { $st = $root->prepare($sql); $st->execute($p); return $st->fetchColumn(); };
$sub = static fn(string $cat, string $name): int => (int) $one('SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = ? AND s.name = ?', [$cat, $name]);
$catId = static fn(string $code): int => (int) $one('SELECT id FROM categories WHERE code = ?', [$code]);
$same = static fn(mixed $got, mixed $want, string $what) => T::check($got === $want, $what, 'got ' . json_encode($got, JSON_UNESCAPED_UNICODE) . ' want ' . json_encode($want, JSON_UNESCAPED_UNICODE));
$add = static function (int $subId, string $name, string $cap, string $ret, int $qty, string $level = '', array $more = []) use ($items, $uid): int {
    $v = new Validator($more + ['name' => $name, 'subcategory_id' => (string) $subId, 'item_code' => '', 'brand' => '', 'model_number' => '', 'unit' => 'pc', 'capital_price' => $cap,
        'retail_price' => $ret, 'opening_qty' => (string) $qty, 'low_stock_level' => $level, 'description' => '', 'specifications' => '', 'compatibility_notes' => '', 'confirm_different' => '1']);
    $d = ItemService::readForm($v, true);
    if ($v->errors() !== []) { throw new RuntimeException("$name: " . json_encode($v->errors())); }
    return $items->create($d, $uid)['id'];
};
[$LCD, $BAT, $RAM, $SSD] = [$sub('CP', 'LCD / Display'), $sub('CP', 'Battery'), $sub('PC', 'RAM'), $sub('PC', 'SSD / HDD')];
$apple = $cs->saveBrand(null, 'Apple');
$samsung = $cs->saveBrand(null, 'Samsung');
$ip11 = $cs->saveModel(null, $apple, 'iPhone 11', null);
$ip11p = $cs->saveModel(null, $apple, 'iPhone 11 Pro', null);
$a12 = $cs->saveModel(null, $samsung, 'Galaxy A12', 'SM-A125F, A125');
$a02 = $cs->saveModel(null, $samsung, 'Galaxy A02', null);
$z1 = $cs->saveModel(null, $samsung, 'Galaxy Z1', null);

$A = $add($LCD, 'LCD iPhone 11 Incell', '1200', '1800', 3, '2');
$B = $add($LCD, 'LCD Incell Black', '700', '1100', 2, '5', ['brand' => 'GX', 'model_number' => 'GX-INC-9']);
$C = $add($BAT, 'Battery 5000mAh', '300', '550', 0);
$D = $add($RAM, 'Fury 8GB memory', '850.50', '800', 4, '', ['brand' => 'Kingston', 'model_number' => 'KF426', 'specifications' => "Type: DDR4\nSpeed: 2666MHz\nLatency: CL16"]);
$E = $add($SSD, 'SSD 240GB', '1100', '1500', 10, '', ['description' => 'Taken from Samsung laptops, tested.', 'compatibility_notes' => 'Any desktop or laptop with a SATA port']);
$F = $add($LCD, 'Old LCD Samsung A12', '100', '200', 0);
$items->archive($F);
$G = $add($BAT, 'Charging flex Samsung A12', '50', '150', 6);
$H = $add($RAM, 'Thermal paste 100%', '80.25', '120', 1, '0');
$cs->addLinks($A, [$ip11, $ip11p], null);
$cs->addLinks($B, [$a12], 'Incell only');
$cs->addLinks($C, [$a12, $a02], null);
$names = [$A => 'A', $B => 'B', $C => 'C', $D => 'D', $E => 'E', $F => 'F', $G => 'G', $H => 'H'];
$level = 5;
$find = static fn(array $q): array => $items->search(ItemService::filters($q), $level);
$ids = static function (array $q, bool $ordered = false) use ($find, $names): string {
    $l = array_map(static fn($r) => $names[(int) $r['id']], $find($q)['rows']);
    if (!$ordered) { sort($l); }
    return implode('', $l);
};

T::section('M1 checklist H1: every field, and registered phone models');
foreach (['iphone 11 incell' => 'A', 'KINGSTON' => 'D', 'kf42' => 'D', 'ddr4' => 'D', 'sata' => 'E', 'tested' => 'E', 'mory' => 'D', 'apple' => 'A', 'SM-A125F' => 'BC', 'a125' => 'BC', 'galaxy a02' => 'C'] as $q => $want) {
    $same($ids(['q' => (string) $q]), $want, "\"$q\" finds " . $want);
}
$code = (string) $one('SELECT item_code FROM inventory_items WHERE id = ?', [$D]);
$same($ids(['q' => strtolower($code)]), 'D', "a code ($code), also in lower case");
$same([$ids(['q' => '%']), $ids(['q' => '_']), $ids(['q' => '\\'])], ['H', '', ''], '%, _ and \\ are plain text, not wildcards');

T::section('M2 checklist H2: several words: each must match somewhere');
$same($ids(['q' => 'samsung a12 lcd']), 'B', '"samsung a12 lcd": only the LCD registered for the Galaxy A12 (its own text has no "samsung" or "a12")');
$same($ids(['q' => 'samsung a12 lcd', 'archived' => 'all']), 'BF', 'with archived items: also the archived LCD that says so in its name');
$same($ids(['q' => 'samsung']), 'BCEG', '"samsung": registered models, a description and a name');
$same($ids(['q' => 'lcd sata']), '', 'words that match different items only: nothing');
$same(count(SearchService::words(str_repeat('w ', 20))), 8, 'at most 8 words are used');

T::section('M3 checklist H3: why each item matched');
$why = static fn(string $q, int $id): array => $find(['q' => $q])['why'][$id] ?? [];
$same($why('iphone 11', $A), ['fields' => ['name'], 'quotes' => [], 'models' => ['Apple iPhone 11', 'Apple iPhone 11 Pro'], 'more' => 0], '"iphone 11": found in its name, and compatible with both registered iPhone 11 models');
$same($why('samsung a12 lcd', $B), ['fields' => ['name'], 'quotes' => [], 'models' => ['Samsung Galaxy A12'], 'more' => 0], '"samsung a12 lcd": name, and Samsung Galaxy A12 (registered)');
$same($why('samsung galaxy a02', $C)['models'], ['Samsung Galaxy A02'], 'the model that matches every word is named, not the other Samsung');
$same($why('a12 a02 battery', $C)['models'], ['Samsung Galaxy A02', 'Samsung Galaxy A12'], 'two models when each explains a different word');
$same($why('samsung a12', $G), ['fields' => ['name'], 'quotes' => [], 'models' => [], 'more' => 0], 'a part that only mentions the model in its name is never called registered');
$same($why('2666mhz', $D)['quotes'], [['Specifications', 'Type: DDR4 Speed: 2666MHz Latency: CL16']], 'a match in the specifications is quoted');
$same($why('samsung', $E)['quotes'], [['Description', 'Taken from Samsung laptops, tested.']], 'so is one in the description');
$same($find(['q' => ''])['why'], [], 'no search, no reasons');
$cs->removeLink($B, $a12);
$same($ids(['q' => 'samsung a12 lcd']), '', 'link removed: no longer found by that model');
$cs->addLinks($B, [$a12], 'Incell only');

T::section('M4 checklist H4 and H5: filters and sorts combined with a search; no results');
$same([$ids(['q' => 'samsung', 'status' => 'low']), $ids(['q' => 'samsung', 'status' => 'out']), $ids(['q' => 'samsung', 'status' => 'ok']), $ids(['q' => 'samsung', 'category' => (string) $catId('PC')]), $ids(['q' => 'samsung', 'subcategory' => (string) $BAT])],
    ['B', 'C', 'EG', 'E', 'CG'], 'search + stock status, category, subcategory');
$same($ids(['q' => 'samsung', 'archived' => 'archived']), 'F', 'search + archived only');
foreach (['name' => 'CGBEADH', 'qty' => 'CHBADGE', 'capital' => 'GHCBDEA', 'retail' => 'HGCDBEA', 'profit' => 'DHGCBEA'] as $s => $want) {
    $same([$ids(['sort' => $s], true), $ids(['sort' => $s, 'dir' => 'desc'], true)], [$want = $s === 'name' ? 'CGDBAEH' : $want, strrev($want)], "sort by $s, both ways");
}
$r = $find(['q' => 'no such thing', 'category' => (string) $catId('CP')]);
$same([$r['rows'], $r['pager']->total, $r['totals']['units'], $r['why']], [[], 0, 0, []], 'H5 no results: an empty list, totals 0');

T::section('M5 checklist I1: R1 Inventory Valuation against hand totals, the dashboard and the item list');
$f = static fn(array $q = []): array => ['q' => '', 'archived' => 'active'] + ItemService::filters($q);
$r1 = $rep->valuationByCategory($f(), 0);
$v = static fn(array $r): array => [$r['items'], $r['units'], $r['capital'], $r['retail'], $r['profit']];
$by = array_column($r1['categories'], null, 'name');
$cp = (string) $one("SELECT name FROM categories WHERE code = 'CP'");
$pc = (string) $one("SELECT name FROM categories WHERE code = 'PC'");
$same($v($by[$cp]), [4, 11, '5300.00', '8500.00', '3200.00'], "$cp: 3x1200 + 2x700 + 0 + 6x50 = 5,300 capital; profit 3,200");
$same($v($by[$pc]), [3, 15, '14482.25', '18320.00', '3837.75'], "$pc: 4x850.50 + 10x1100 + 80.25 = 14,482.25; profit 3,837.75 (RAM at a loss)");
$same($v($r1['total']), [7, 26, '19782.25', '26820.00', '7037.75'], 'grand total');
$same(array_map(static fn($s) => [$s['name'], $s['items'], $s['profit']], $by[$pc]['subs']), [['RAM', 2, '-162.25'], ['SSD / HDD', 1, '4000.00']], 'subcategories: RAM -202.00 + 39.75 = -162.25');
$s = $dash->summary();
$same([$s['items'], $s['units'], $s['capital'], $s['retail'], $s['potential_profit']], $v($r1['total']), 'I1: the dashboard shows the same totals');
$same($v($rep->valuationByCategory($f(['category' => (string) $catId('PC')]), 0)['total']), $v($by[$pc]), 'limited to one category: its total');

T::section('M6 R2 Stock Status and R3 Reorder List');
$r2 = $rep->stock($f(), $level);
$same($r2['counts'], ['items' => 7, 'units' => 26, 'out' => 1, 'low' => 2, 'ok' => 4], 'R2: 7 items, 26 units; C out; B and D low; A, E, G, H in stock (H has level 0)');
$same([$s['out'], $s['low']], [1, 2], 'the dashboard and alerts count the same');
$order = static fn(array $r): string => implode('', array_map(static fn($i) => $names[(int) $i['id']], $r['rows']));
$subOrder = $root->query("SELECT i.id FROM inventory_items i JOIN subcategories s ON s.id = i.subcategory_id JOIN categories c ON c.id = s.category_id WHERE i.is_archived = 0 ORDER BY c.sort_order, c.name, s.sort_order, s.name, i.name")->fetchAll(PDO::FETCH_COLUMN);
$same($order($r2), implode('', array_map(static fn($i) => $names[(int) $i], $subOrder)), 'listed by category, subcategory and name; the archived item is left out');
$r3 = $rep->stock(['status' => 'alert'] + $f(), $level, true);
$same([$r3['counts']['items'], $order($r3)[0], strlen($order($r3))], [3, 'C', 3], 'R3: C (out of stock) first, then the 2 low ones');
$same($order($rep->stock($f(['status' => 'low', 'category' => (string) $catId('PC')]), $level, true)), 'D', 'low items of one category');

T::section('M7 checklist I2: R4 Stock Movements of a period; checklist I3: R6 Recorded Parts Profit');
$token = static fn(): string => OnceToken::create();
$month = strtotime('first day of last month');
[$d1, $d2, $m1, $m2] = [date('Y-m-05', $month), date('Y-m-20', $month), date('Y-m-01', $month), date('Y-m-t', $month)];
$today = date('Y-m-d');
$base = ['reference' => null, 'notes' => null, 'movement_date' => $d2, 'unit_price' => null];
$in = static fn(int $id, int $q, string $cost, string $d) => $inv->stockIn($id, ['quantity' => $q, 'unit_cost' => $cost, 'reason' => 'purchase', 'movement_date' => $d] + $base, $token(), $uid);
$out = static fn(int $id, int $q, string $why, ?string $price, string $d) => $inv->stockOut($id, ['quantity' => $q, 'reason' => $why, 'unit_price' => $price, 'movement_date' => $d] + $base, $token(), $uid);
$in($B, 8, '750.00', $d1);                       // (2x700 + 8x750) / 10 = 740
$out($B, 3, 'sold', '1100.00', $d2);             // 3,300 - 2,220 = 1,080
$in($C, 5, '300.00', $d2);
$out($C, 2, 'used_in_repair', '600.00', $d2);    // 1,200 - 600 = 600
$out($D, 1, 'sold', '800.00', $d2);              // 800 - 850.50 = -50.50
$out($E, 1, 'lost', null, $d2);
$out($B, 1, 'defective', null, $d2);
$J = $add($BAT, 'Old charger', '10', '20', 1);
$names[$J] = 'J';
$out($J, 1, 'sold', '25.00', $d2);               // 25 - 10 = 15, then archived
$items->archive($J);
$inv->adjust($A, ['counted' => 2, 'reason' => 'damaged', 'notes' => 'cracked', 'seen_quantity' => 3], $token(), $uid);
$out($A, 1, 'sold', '1800.00', $today);          // this month: 600
$g = static fn(array $q): array => InventoryService::filters($q);
$r4 = $rep->movements($g(['from' => $m1, 'to' => $m2]));
$same($r4['total'], ['movements' => 8, 'units_in' => 13, 'units_out' => 9], 'I2: last month: 8 movements, 8 + 5 = 13 units in, 3 + 2 + 1 + 1 + 1 + 1 = 9 out');
$same([count($r4['rows']), min(array_column($r4['rows'], 'movement_date')), max(array_column($r4['rows'], 'movement_date'))], [8, $d1, $d2], 'only movements in the range are listed, by date');
$same($rep->movements($g(['from' => $d2, 'to' => $d2]))['total'], ['movements' => 7, 'units_in' => 5, 'units_out' => 9], 'one day (both ends included)');
$same($rep->movements($g(['from' => $m1, 'to' => $m2, 'type' => 'stock_out', 'reason' => 'sold']))['total'], ['movements' => 3, 'units_in' => 0, 'units_out' => 5], 'type and reason');
$same($rep->movements($g(['from' => $m1, 'to' => $m2, 'category' => (string) $catId('PC')]))['total'], ['movements' => 2, 'units_in' => 0, 'units_out' => 2], 'a category');
$all = $rep->movements($g([]));
$same($all['total']['units_in'] - $all['total']['units_out'], (int) $one('SELECT SUM(quantity) FROM inventory_items'), 'all dates: units in minus units out = the units on hand (F11)');
$same(array_sum(array_column($all['groups'], 'movements')), (int) $one('SELECT COUNT(*) FROM stock_movements'), 'the groups by type and reason cover every movement');

$p = static fn(array $r): array => [$r['units'], $r['sales'], $r['cost'], $r['profit']];
$r6 = $rep->partsProfit($g(['from' => $m1, 'to' => $m2]));
$by = array_column($r6['categories'], null, 'name');
$same($p($r6['total']), [7, '5325.00', '3680.50', '1644.50'], 'I3: last month: sales 5,325.00, cost 3,680.50, parts profit 1,644.50 (lost and defective are not sales)');
$same([$p($by[$cp]), $p($by[$pc])], [[6, '4525.00', '2830.00', '1695.00'], [1, '800.00', '850.50', '-50.50']], 'per category; a loss stays negative');
$row = array_column($by[$cp]['items'], null, 'item_id');
$same([$p($row[$B]), $p($row[$C]), $p($row[$J]), (int) $row[$J]['is_archived']], [[3, '3300.00', '2220.00', '1080.00'], [2, '1200.00', '600.00', '600.00'], [1, '25.00', '10.00', '15.00'], 1], 'per item; a part sold and archived since is still counted');
$same($p($rep->partsProfit($g(['from' => $m1, 'to' => $m2, 'reason' => 'used_in_repair']))['total']), [2, '1200.00', '600.00', '600.00'], 'only used in repair');
$s = $dash->summary();
$now = $rep->partsProfit($g(['from' => date('Y-m-01'), 'to' => $today]))['total'];
$same([$now['units'], $now['profit']], [$s['parts_units_month'], $s['parts_profit_month']], 'this month equals the dashboard\'s recorded parts profit (' . $s['parts_profit_month'] . ')');
$same([$now['units'], $now['profit']], [1, '600.00'], 'which is 1 unit, 1,800 - 1,200 = 600.00');

T::section('M8 R5 Price Changes; checklist I4: R7 Phone Compatibility');
$root->prepare('UPDATE price_history SET changed_at = ? WHERE item_id = ? AND source = \'initial\'')->execute(["$d2 23:59:59", $A]);
$h = static fn(array $q): array => PriceService::filters($q);
$r5 = $rep->prices($h(['from' => date('Y-m-01'), 'to' => $today]));
$same([$r5['total'], $r5['sources']], [9, ['initial' => 8, 'stock_in' => 1]], 'this month: 8 first prices and the stock-in average of B');
$sin = array_values(array_filter($r5['rows'], static fn($x) => $x['source'] === 'stock_in'))[0];
$same([(int) $sin['item_id'], $sin['old_capital_price'], $sin['new_capital_price'], $sin['old_profit'], $sin['new_profit']], [$B, '700.00', '740.00', '400.00', '360.00'], 'capital 700 → 740, profit per unit 400 → 360');
$same(array_column($rep->prices($h(['from' => $m1, 'to' => $d2]))['rows'], 'item_id'), [$A], 'the last second of the To day is included');
$r7 = $rep->compatibility(null, $level);
$same([$r7['models'], $r7['links'], $r7['empty'], count($r7['rows'])], [5, 5, 1, 6], 'I4: 5 models, 5 links, 1 model without a part');
$got = array_map(static fn($x) => $x['model_name'] . ':' . ($x['item_id'] === null ? '-' : $names[(int) $x['item_id']]), $r7['rows']);
$same($got, ['iPhone 11:A', 'iPhone 11 Pro:A', 'Galaxy A02:C', 'Galaxy A12:C', 'Galaxy A12:B', 'Galaxy Z1:-'], 'each model with its registered parts; Galaxy Z1 says none');
$same($rep->compatibility($samsung, $level)['links'], 3, 'one brand');
$w = $rep->partsWithoutModel($level);
$same([$w['total'], $order($w)], [1, 'G'], 'I4: cellphone parts without a model: only G (archived and computer items are not listed)');

T::section('M9 reports and search only read');
$bad = [];
foreach (array_merge(glob(dirname(__DIR__) . '/reports/*.php'), glob(dirname(__DIR__) . '/app/Views/reports/*.php'), [dirname(__DIR__) . '/app/Services/ReportService.php', dirname(__DIR__) . '/app/Services/SearchService.php', dirname(__DIR__) . '/app/Core/ReportPage.php']) as $file) {
    if (preg_match('/\b(INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|TRUNCATE|REPLACE\s+INTO|ALTER\s|DROP\s)/i', (string) file_get_contents($file))) { $bad[] = basename($file); }
}
$same($bad, [], 'no write statement in any report or search file');
T::done();
