<?php
declare(strict_types=1);

/*
 * Phase 8, suite N: the search and the report pages through a real web server, like a browser WITHOUT JavaScript.
 * tests/phase3-web.sh starts a TEMPORARY Apache on 127.0.0.1:8099 in test mode and runs this.
 * Login on every page, the search with its reasons and empty message, R1-R7 with their figures, filters and print header
 * (D10), names and notes shown as text, bad parameters, and page times with 10,000 items, 100,000 movements, 2,000 phone
 * models and 40,000 links. The figures themselves are checked against hand values in suite M (tests/phase8-unit.php).
 * Needs a freshly installed rencille_test.
 */

require __DIR__ . '/lib.php';
require __DIR__ . '/web-lib.php';   // Resp, Client

use App\Core\Database;
use App\Core\Validator;
use App\Services\ItemService;
use App\Services\UserService;

$DB = require_test_mode();
$BASE = rtrim((string) getenv('RENCILLE_TEST_BASE'), '/');
$TDIR = (string) getenv('RENCILLE_TEST_DIR');
if (!preg_match('#^http://127\.0\.0\.1:\d+/rencille$#', $BASE) || !str_starts_with(basename($TDIR), 'rencille-test-') || !is_dir("$TDIR/sessions")) {
    fwrite(STDERR, "Run through tests/phase3-web.sh (needs RENCILLE_TEST_BASE and RENCILLE_TEST_DIR).\n");
    exit(1);
}
$PATH = (string) parse_url($BASE, PHP_URL_PATH);
$PROJECT = dirname(__DIR__);
$root = root_pdo($DB);
$one = static function (string $sql, array $p = []) use ($root): mixed {
    $st = $root->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
};
$count = static fn(string $table, string $where = '1', array $p = []): int => (int) $one("SELECT COUNT(*) FROM $table WHERE $where", $p);
$sub = static fn(string $cat, string $name): int => (int) $one(
    'SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = ? AND s.name = ?', [$cat, $name]);
$catId = static fn(string $code): int => (int) $one('SELECT id FROM categories WHERE code = ?', [$code]);
$sessionsBefore = scandir("$PROJECT/storage/sessions");
$TODAY = date('Y-m-d');

$app = Database::app();
$uid = (int) (new UserService($app))->create('Rencille Owner', 'owner', test_password())['id'];
$itemsSvc = new ItemService($app);
$addItem = static function (array $f) use ($itemsSvc, $uid): array {
    $v = new Validator($f + ['item_code' => '', 'brand' => '', 'model_number' => '', 'unit' => 'pc', 'capital_price' => '100', 'retail_price' => '150',
        'opening_qty' => '0', 'low_stock_level' => '', 'description' => '', 'specifications' => '', 'compatibility_notes' => '']);
    $d = ItemService::readForm($v, true);
    if ($v->errors() !== []) {
        throw new RuntimeException('test item not valid: ' . json_encode($v->errors()));
    }
    return $itemsSvc->create($d, $uid);
};
$login = static function () use ($BASE): Client {
    $cl = new Client($BASE);
    $cl->post('/login.php', ['_csrf' => $cl->get('/login.php')->token(), 'username' => 'owner', 'password' => test_password()]);
    return $cl;
};
$c = $login();
$tok = $c->get('/index.php')->token();
T::check(strlen($tok) === 64, 'logged in as the owner');
$cs = new App\Services\CompatibilityService($app);
$inv = new App\Services\InventoryService($app);
$LCD = $sub('CP', 'LCD / Display');
$BAT = $sub('CP', 'Battery');
$RAM = $sub('PC', 'RAM');
$REPORTS = ['valuation' => 'Inventory Valuation', 'stock-status' => 'Stock Status', 'reorder' => 'Reorder List', 'movements' => 'Stock Movements',
    'prices' => 'Price Changes', 'parts-profit' => 'Recorded Parts Profit', 'compatibility' => 'Phone Compatibility'];
$text = static fn(Resp $r): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode((string) preg_replace('/<[^>]*>/', ' ', $r->body), ENT_QUOTES)));

// ------------------------------------------------------------------------------------------------------------
T::section('N1 every page needs a login; the Reports page; empty reports');
$anon = new Client($BASE);
foreach (array_merge(['index'], array_keys($REPORTS)) as $k) {
    $r = $anon->get("/reports/$k.php");
    T::check($r->status === 303 && str_ends_with($r->location(), '/login.php') && !$r->has('<table'), "reports/$k.php without a login: to the login page, nothing shown", "$r->status");
}
$r = $c->get('/reports/index.php');
T::check($r->status === 200 && array_filter(array_keys($REPORTS), static fn($k) => !$r->has("reports/$k.php\">{$REPORTS[$k]}</a>")) === [], 'Reports: a card for each of R1-R7');
T::check(!$r->has('Phase 8') && preg_match('#href="[^"]*/reports/index\.php"[^>]*aria-current="page"#', $r->body) === 1, 'the sidebar\'s Reports entry is active, no "Phase 8" label is left');
foreach (array_keys($REPORTS) as $k) {
    $r = $c->get("/reports/$k.php");
    T::check($r->status === 200 && $r->has('empty-state') && $r->has('data-print'), "$k with no data: a friendly message and a Print button", "$r->status");
}

T::section('N2 checklist H through the pages: the search says why; texts are shown as text');
$sam = $cs->saveBrand(null, 'Samsung');
$a12 = $cs->saveModel(null, $sam, 'Galaxy A12', 'SM-A125F');
$evil = $cs->saveModel(null, $sam, 'X<i>1</i>', null);
$cs->saveModel(null, $sam, 'Galaxy Z9', null);
$B = $addItem(['name' => 'LCD Incell <b>Black</b>', 'subcategory_id' => (string) $LCD, 'capital_price' => '700', 'retail_price' => '1100', 'opening_qty' => '9', 'low_stock_level' => '8'])['id'];
$D = $addItem(['name' => 'Fury 8GB', 'subcategory_id' => (string) $RAM, 'capital_price' => '850.50', 'retail_price' => '800', 'opening_qty' => '4', 'specifications' => 'DDR4 <script>alert(1)</script> 2666MHz'])['id'];
$G = $addItem(['name' => 'Battery Samsung A12', 'subcategory_id' => (string) $BAT, 'capital_price' => '50', 'retail_price' => '150'])['id'];
$cs->addLinks($B, [$a12, $evil], 'Incell <u>only</u>');
$r = $c->get('/index.php');
T::check(preg_match('#<form class="topbar-search"[^>]*action="[^"]*/items/index\.php"#', $r->body) === 1 && $r->has('name="q"'), 'the top bar searches the item list');
$r = $c->get('/items/index.php?q=samsung+a12+lcd');
T::check($r->has('1 item found') && str_contains($text($r), 'Compatible with Samsung Galaxy A12 — registered') && $r->has("items/view.php?id=$B"), 'H2, H3 "samsung a12 lcd": the registered LCD, with the reason');
$r = $c->get('/items/index.php?q=samsung+a12');
T::check($r->has('2 items found') && substr_count($r->body, '— registered') === 1, '"samsung a12": also the battery that only mentions it, not called registered');
$r = $c->get('/items/index.php?q=ddr4');
T::check($r->has('&lt;script&gt;alert(1)') && !$r->has('<script>alert(1)') && str_contains($text($r), 'Specifications: “DDR4'), 'a quoted text is escaped');
$r = $c->get('/items/index.php?q=x%3Ci%3E1');
T::check($r->has('X&lt;i&gt;1&lt;/i&gt;') && !$r->has('X<i>1'), 'a model name is escaped');
$r = $c->get('/items/index.php?q=zzz+%22%3E%3Cb%3E&status=low&sort=qty&dir=desc');
T::check($r->status === 200 && $r->has('No items match these filters.') && $r->has('Nothing was found for “zzz &quot;&gt;&lt;b&gt;”') && $r->has('option value="low" selected'), 'H5 no results: a friendly message, the filters kept');

T::section('N3 R1-R7: figures, filters, print header, names as text');
$tokenNew = static fn(): string => App\Core\OnceToken::create();
$base = ['reference' => null, 'notes' => null, 'movement_date' => $TODAY, 'unit_price' => null];
$inv->stockOut($B, ['quantity' => 2, 'reason' => 'sold', 'unit_price' => '1100.00', 'reference' => 'OR<1>', 'notes' => 'for <em>Ana</em>'] + $base, $tokenNew(), $uid);
$old = date('Y-m-15', strtotime('first day of last month'));
$inv->stockOut($D, ['quantity' => 1, 'reason' => 'lost', 'movement_date' => $old] + $base, $tokenNew(), $uid);
$day = static fn(string $d): string => date('M j, Y', strtotime($d));
$get = static fn(string $p): Resp => $c->get("/reports/$p");
$head = static fn(Resp $r, string $title, string $filters): bool => preg_match('#<div class="print-header.*?</div>#s', $r->body, $m) === 1
    && str_contains($m[0], '<p class="print-title">' . $title . '</p>') && str_contains(html_entity_decode($m[0], ENT_QUOTES), "Filters: $filters<") && str_contains($m[0], 'Printed ' . date('M j, Y'))
    && preg_match('#<p class="print-business">[^<]+</p>#', $m[0]) === 1;
$r = $get('valuation.php');
T::check($head($r, 'Inventory Valuation', 'none') && str_contains($text($r), 'Total') && $r->has('₱7,451.50') && $r->has('₱10,100.00') && $r->has('₱2,648.50') && $r->has('money-negative'), 'R1: 7x700 + 3x850.50 = ₱7,451.50 capital, ₱10,100.00 retail, ₱2,648.50 profit; the RAM loss in red', substr($text($r), -700));
$r = $get('valuation.php?category=' . $catId('PC'));
T::check($head($r, 'Inventory Valuation', 'Category ' . $one("SELECT name FROM categories WHERE code = 'PC'")) && !$r->has('₱7,451.50'), 'R1 for one category, named in the print header');
$r = $get('stock-status.php');
T::check($head($r, 'Stock Status', 'none') && str_contains($text($r), '3 items · 10 units · 0 in stock · 2 low · 1 out of stock') && $r->has('&lt;b&gt;Black&lt;/b&gt;') && !$r->has('<b>Black'), 'R2: the counts; names as text', substr($text($r), -500));
$r = $get('reorder.php');
T::check($head($r, 'Reorder List', 'none') && $r->has('Order qty') && substr_count($r->body, '<td class="write-cell"></td>') === 3 && strpos($r->body, 'Battery Samsung') < strpos($r->body, 'LCD Incell'), 'R3: 3 items, an empty column to write in, the one out of stock first');
$r = $get('reorder.php?status=out');
T::check($head($r, 'Reorder List', 'Only out of stock') && substr_count($r->body, '<td class="write-cell"></td>') === 1, 'R3: only out of stock');
$r = $get('movements.php');
$this1 = 'Dates ' . $day(date('Y-m-01')) . ' – ' . $day($TODAY);
T::check($head($r, 'Stock Movements', $this1) && str_contains($text($r), 'Total · net change +11 units 3 13 2') && $r->has('OR&lt;1&gt;') && $r->has('&lt;em&gt;Ana') && !$r->has('<em>Ana'), 'R4 opens with this month: 9 + 4 in, 2 out (the lost one last month is not in it); notes as text', substr($text($r), 0, 900));
$r = $get('movements.php?from=&to=');
T::check($head($r, 'Stock Movements', 'All dates') && str_contains($text($r), 'net change +10 units 4 13 3'), 'R4 with both dates empty: all dates');
$r = $get("movements.php?from=$old&to=$old&type=stock_out&reason=lost");
T::check($head($r, 'Stock Movements', 'Dates ' . $day($old) . ' – ' . $day($old) . ' · Type Stock out · Reason Lost') && str_contains($text($r), 'units 1 0 1'), 'R4: one day, type and reason');
$r = $get("movements.php?from=$TODAY&to=$old");
T::check($r->has('two were swapped') && str_contains($text($r), 'net change +10 units 4 13 3'), 'R4: From after To: swapped, with a notice');
$r = $get('prices.php');
T::check($head($r, 'Price Changes', $this1) && str_contains($text($r), '3 price rows: initial price 3'), 'R5: this month');
T::check($get('prices.php?source=manual')->has('No price changes in this period'), 'R5: only manual changes: none');
$r = $get('parts-profit.php');
T::check($head($r, 'Recorded Parts Profit', $this1) && $r->has('Parts only: excludes labor and expenses') && $r->has('Parts only: repair labor and expenses are not included.') && $r->has('₱2,200.00') && $r->has('₱1,400.00') && $r->has('₱800.00'), 'R6: sales ₱2,200.00, cost ₱1,400.00, parts profit ₱800.00; labelled parts only, on screen and on paper');
$r = $get('parts-profit.php?reason=lost');
T::check($r->has('₱800.00') && !$r->has('Reason Lost'), 'R6: a reason that is not a sale is ignored');
$r = $get('compatibility.php');
T::check($head($r, 'Phone Compatibility', 'none') && str_contains($text($r), '3 models · 2 registered links · 1 without a part') && $r->has('No part registered yet.') && $r->has('Incell &lt;u&gt;only') && !$r->has('<i>1</i>')
    && str_contains($text($r), '1 part of all brands') && strpos($r->body, 'without-title') < strrpos($r->body, 'Battery Samsung A12'), 'R7: models with their parts, one without a part, and the battery without a model');
$r = $get("compatibility.php?brand=$sam&show=models");
T::check($head($r, 'Phone Compatibility', 'Brand Samsung · Models and their parts') && !$r->has('without-title'), 'R7: one brand, only the models');

T::section('N4 bad parameters: the page, never an error');
foreach (['reports/valuation.php?category[]=1&subcategory=x', 'reports/stock-status.php?status=bogus&category=99999', 'reports/reorder.php?status[]=low&archived=all', 'reports/movements.php?from=2026-02-31&to[]=1&type=%27&reason=%00',
    'reports/movements.php?from=9999-01-01', 'reports/prices.php?source=%22%3E&from=x', 'reports/parts-profit.php?type=opening&item=1&q=%25', 'reports/compatibility.php?brand=-1&show=1', 'items/index.php?q[]=a&sort=x', 'items/index.php?q=%FF%FE',
    'items/index.php?q=' . rawurlencode(str_repeat("a' OR 1=1 -- ", 8))] as $p) {
    $r = $c->get("/$p");
    T::check($r->status === 200 && !$r->has('Something went wrong'), $p, (string) $r->status);
}
T::check($get('movements.php?from=2026-02-31&to=')->has('was not a valid date'), 'an impossible date is ignored, with a notice');

T::section('N5 page times with 10,000 items, 100,000 movements, 2,000 phone models and 40,000 links (under 1 second)');
$t0 = microtime(true);
$subs = $root->query('SELECT id FROM subcategories WHERE is_active = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$root->exec('CREATE TEMPORARY TABLE perf_subs (n INT PRIMARY KEY, sid INT UNSIGNED NOT NULL)');
foreach ($subs as $k => $sid) {
    $root->exec('INSERT INTO perf_subs VALUES (' . (int) $k . ', ' . (int) $sid . ')');
}
$ns = count($subs);
$root->exec("INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, brand, capital_price, retail_price, quantity, low_stock_level)
             SELECT CONCAT('PF-', LPAD(seq, 5, '0')), CONCAT('Perf item ', seq), CONCAT('perfitem', seq), SHA2(CONCAT('perf|', seq), 256),
                    (SELECT sid FROM perf_subs WHERE n = seq % $ns), ELT(1 + seq % 4, 'Samsung', 'Kingston', 'Hikvision', NULL),
                    100 + seq % 900, 150 + seq % 1200, 22, IF(seq % 3 = 0, 30, NULL)
               FROM seq_1_to_10000");
$root->exec("INSERT INTO price_history (item_id, new_capital_price, new_retail_price, source, user_id)
             SELECT id, capital_price, retail_price, 'initial', $uid FROM inventory_items WHERE item_code LIKE 'PF-%'");
// Per item 10 movements, a chain over 10 days: opening 20; then +3 purchase and −2 sold, four times each; then an
// adjustment of −2 (physical count): 22 on hand. Every 3rd item has level 30, so it is low (3,334 rows on the Low tab).
$root->exec("INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, unit_price, reference, notes, movement_date, user_id)
             SELECT i.id,
                    CASE WHEN s.seq = 1 THEN 'opening' WHEN s.seq = 10 THEN 'adjustment' WHEN s.seq % 2 = 0 THEN 'stock_in' ELSE 'stock_out' END,
                    CASE WHEN s.seq = 1 THEN 'initial_stock' WHEN s.seq = 10 THEN 'physical_count' WHEN s.seq % 2 = 0 THEN 'purchase' ELSE 'sold' END,
                    CASE WHEN s.seq = 1 THEN 20 WHEN s.seq = 10 THEN -2 WHEN s.seq % 2 = 0 THEN 3 ELSE -2 END,
                    CASE WHEN s.seq = 1 THEN 0 WHEN s.seq = 10 THEN 24 WHEN s.seq % 2 = 0 THEN 20 + (s.seq - 2) DIV 2 ELSE 23 + (s.seq - 3) DIV 2 END,
                    CASE WHEN s.seq = 1 THEN 20 WHEN s.seq = 10 THEN 22 WHEN s.seq % 2 = 0 THEN 23 + (s.seq - 2) DIV 2 ELSE 21 + (s.seq - 3) DIV 2 END,
                    i.capital_price, IF(s.seq % 2 = 1 AND s.seq > 1, i.retail_price, NULL), IF(s.seq % 2 = 0 AND s.seq < 10, CONCAT('DR-', i.id, '-', s.seq), NULL),
                    IF(s.seq = 10, 'Monthly count', NULL), CURDATE() - INTERVAL (10 - s.seq) DAY, $uid
               FROM inventory_items i JOIN seq_1_to_10 s WHERE i.item_code LIKE 'PF-%' ORDER BY s.seq, i.id");
$root->exec("INSERT INTO phone_brands (name) SELECT CONCAT('Brand ', seq) FROM seq_1_to_20");
$root->exec("INSERT INTO phone_models (brand_id, name, other_names) SELECT (SELECT id FROM phone_brands WHERE name = CONCAT('Brand ', 1 + seq % 20)), CONCAT('Phone M', seq), CONCAT('SM-', 10000 + seq) FROM seq_1_to_2000");
$root->exec("CREATE TEMPORARY TABLE perf_parts (n INT AUTO_INCREMENT PRIMARY KEY, id INT UNSIGNED NOT NULL)");
$root->exec("INSERT INTO perf_parts (id) SELECT i.id FROM inventory_items i JOIN subcategories s ON s.id = i.subcategory_id JOIN categories c ON c.id = s.category_id WHERE c.detail_type = 'phone_compatibility' AND i.item_code LIKE 'PF-%' ORDER BY i.id");
$np = (int) $one('SELECT COUNT(*) FROM perf_parts');
$m0 = (int) $one("SELECT MIN(id) FROM phone_models WHERE name LIKE 'Phone M%'");
$root->exec("INSERT INTO item_compatibility (item_id, phone_model_id) SELECT (SELECT id FROM perf_parts WHERE n = 1 + (m.seq * 20 + k.seq) % $np), $m0 + m.seq - 1 FROM seq_1_to_2000 m JOIN seq_1_to_20 k");
printf("timing: test data added in %.1f s: %d items (%d cellphone parts), %d movements, %d models, %d links\n", microtime(true) - $t0, $count('inventory_items'), $np, $count('stock_movements'), $count('phone_models'), $count('item_compatibility'));
T::check($count('inventory_items') >= 10000 && $count('stock_movements') >= 100000 && $count('item_compatibility') >= 40000, 'the test data is there');
$cp = $catId('CP');
foreach (['/items/index.php?q=brand+7+phone', '/items/index.php?q=sm-11999', '/items/index.php?q=perf+samsung+m1500', '/items/index.php?q=brand&per_page=100&page=20', '/items/index.php?q=zzzz+yyyy', '/items/index.php', '/reports/index.php', '/reports/valuation.php', "/reports/stock-status.php?category=$cp",
    '/reports/stock-status.php', '/reports/reorder.php', '/reports/movements.php?from=&to=', "/reports/movements.php?from=$TODAY&to=$TODAY", '/reports/prices.php', '/reports/parts-profit.php', '/reports/compatibility.php', '/reports/compatibility.php?show=without', '/index.php'] as $p) {
    $c->get($p);
    $times = [];
    for ($k = 0; $k < 3; $k++) {
        $t = microtime(true);
        $r = $c->get($p);
        $times[] = microtime(true) - $t;
    }
    sort($times);
    printf("timing: %-60s %4d ms  %5d KB\n", $p, (int) round($times[1] * 1000), (int) (strlen($r->body) / 1024));
    T::check($r->status === 200 && $times[1] < 1.0, sprintf('%s: %d ms', $p, (int) round($times[1] * 1000)), (string) $r->status);
}
$nm = $count('stock_movements');
$r = $get('movements.php?from=&to=');
T::check($r->has('Only the first 5,000 rows') && $r->has(number_format($nm - 5000) . ' more are left out') && str_contains($text($r), 'units ' . number_format($nm) . ' ' . number_format((int) $one('SELECT SUM(GREATEST(quantity_change, 0)) FROM stock_movements'))),
    'R4 of everything: 5,000 rows listed, said so, the totals cover all ' . number_format($nm));
$dash = $c->get('/index.php');
$v = (new App\Services\ReportService($app))->valuation();
$r = $get('valuation.php');
T::check($r->has(peso($v['capital'])) && $dash->has(peso($v['capital'])) && $r->has(peso($v['profit'])) && $dash->has(peso($v['profit'])), 'I1 at this size: R1 and the dashboard show the same totals (' . peso($v['capital']) . ')');

T::section('N6 nothing else: no PHP errors, no files outside the test folder');
T::check($PHP_ERRORS_IN_PAGES === [], 'no PHP warning or error appeared in any page', implode(', ', array_unique($PHP_ERRORS_IN_PAGES)));
$log = is_file("$TDIR/php-errors.log") ? trim((string) file_get_contents("$TDIR/php-errors.log")) : '';
T::check($log === '', "the test web server's PHP error log is empty", substr($log, 0, 1500));
T::check(scandir("$PROJECT/storage/sessions") === $sessionsBefore, 'storage/sessions unchanged (test sessions live in the test folder)');
T::done();
