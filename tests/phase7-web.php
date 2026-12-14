<?php
declare(strict_types=1);

/*
 * Phase 7, suite J: the stock pages through a real web server, like a browser uses them (cookies, forms, redirects).
 * tests/phase3-web.sh starts a TEMPORARY Apache on 127.0.0.1:8099 in test mode and runs this.
 * Covers checklists F1-F11 and G1-G5 through the pages (docs/PLAN.md Section 13): Stock In with its preview and the
 * weighted average (D2), Stock Out with its confirmation step and the price charged (D3), Adjust with its confirmation
 * and stale forms, double submits (one-time tokens), two tabs stocking out the last unit at the same moment, the item
 * picker, Movement History (M11) with its filters and print header, Alerts (M15) and the sidebar badge, the dashboard and
 * item pages, login and CSRF protection, escaping, bad parameters, and page and query times with 10,000 items and 100,000
 * movements (including the dashboard's recent-movements query, before and after its rewrite).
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
$qty = static fn(int $id): int => (int) $one('SELECT quantity FROM inventory_items WHERE id = ?', [$id]);
$capital = static fn(int $id): string => (string) $one('SELECT capital_price FROM inventory_items WHERE id = ?', [$id]);
$lastMove = static fn(int $id): array => $root->query("SELECT * FROM stock_movements WHERE item_id = $id ORDER BY id DESC LIMIT 1")->fetch() ?: [];
$ledgerBad = static fn(): int => (int) $one(
    'SELECT COUNT(*) FROM inventory_items i LEFT JOIN (SELECT item_id, SUM(quantity_change) AS s FROM stock_movements GROUP BY item_id) m ON m.item_id = i.id
      WHERE i.quantity <> COALESCE(m.s, 0)');
$csrfRefusals = 0;
$sessionsBefore = scandir("$PROJECT/storage/sessions");
$MINUS = "\u{2212}";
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
$follow = static fn(Client $cl, Resp $r): Resp => $cl->get((string) preg_replace('/#.*$/', '', substr($r->location(), strlen($PATH))));
$field = static function (Resp $r, string $name): ?string {   // the value of a hidden or text input
    return preg_match('/name="' . preg_quote($name, '/') . '" value="([^"]*)"/', $r->body, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES) : null;
};
$LCD = $sub('CP', 'LCD / Display');
$BAT = $sub('CP', 'Battery');
$RAM = $sub('PC', 'RAM');
$SSD = $sub('PC', 'SSD / HDD');

// ------------------------------------------------------------------------------------------------------------
T::section('J1 every new page needs a login');
$anon = new Client($BASE);
foreach (['/stock/in.php', '/stock/in.php?item=1', '/stock/out.php?item=1', '/stock/adjust.php?item=1', '/stock/movements.php', '/stock/movements.php?item=1&type=stock_out', '/alerts/index.php'] as $p) {
    $r = $anon->get($p);
    T::check($r->status === 303 && str_ends_with($r->location(), '/login.php') && !$r->has('<table') && !$r->has('<form method="post"'), "$p: to the login page, nothing shown", "$r->status {$r->location()}");
}
$r = $anon->get('/stock/items.php?q=lcd');
T::check($r->status === 401 && json_decode($r->body, true) === ['error' => 'Please log in again.'], 'the type-ahead data without a login: 401, no items', $r->body);
$atok = $anon->get('/login.php')->token();
foreach (['/stock/in.php' => ['quantity' => '1', 'unit_cost' => '1', 'reason' => 'purchase'], '/stock/out.php' => ['quantity' => '1', 'reason' => 'lost', 'step' => 'confirm'],
          '/stock/adjust.php' => ['counted' => '9', 'reason' => 'correction', 'notes' => 'x', 'seen_quantity' => '0', 'step' => 'confirm']] as $p => $post) {
    $r = $anon->post($p, $post + ['_csrf' => $atok, 'item' => '1', 'form_token' => str_repeat('a', 32), 'movement_date' => $TODAY]);
    T::check($r->status === 303 && str_ends_with($r->location(), '/login.php'), "POST $p with a valid form token but no login: to the login page");
}
T::check($count('stock_movements') === 0, 'nothing was written');

// ------------------------------------------------------------------------------------------------------------
T::section('J2 the Phase 7 pages are reachable: sidebar, dashboard, item list, item page; no "Phase 7" placeholder is left');
$A = $addItem(['name' => 'F2 LCD iPhone 11 (Incell)', 'subcategory_id' => (string) $LCD, 'capital_price' => '1200', 'retail_price' => '1800', 'opening_qty' => '3', 'low_stock_level' => '8']);
$Aid = $A['id'];
$r = $c->get('/index.php');
foreach (['stock/in.php' => 'Stock In', 'stock/out.php' => 'Stock Out', 'stock/adjust.php' => 'Adjust Stock', 'stock/movements.php' => 'Movement History', 'alerts/index.php' => 'Alerts'] as $href => $label) {
    T::check(preg_match('#<a class="nav-link" href="' . preg_quote("$PATH/$href", '#') . '">\s*<i class="bi [a-z0-9-]+" aria-hidden="true"></i><span>' . preg_quote($label, '#') . '</span>#', $r->body) === 1,
        "sidebar: $label is a link to $href");
}
T::check(!$r->has('Phase 7') && !$r->has('Arrives in Phase 7'), 'no "Phase 7" placeholder on the dashboard or in the sidebar');
T::check($r->has('href="' . $PATH . '/stock/in.php"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> Stock in</a>') && $r->has('href="' . $PATH . '/stock/out.php"><i class="bi bi-box-arrow-up" aria-hidden="true"></i> Stock out</a>'),
    'dashboard quick actions: Stock in and Stock out are links');
T::check($r->has('href="' . $PATH . '/alerts/index.php">All alerts</a>') && $r->has('href="' . $PATH . '/stock/movements.php">Full movement history</a>'),
    'dashboard: links to all alerts and to the full movement history');
T::check(preg_match('#Alerts</span>\s*<span class="badge rounded-pill badge-alert ms-auto" title="Low or out of stock">1<span class="visually-hidden"> low or out of stock</span></span>#', $r->body) === 1,
    'the sidebar badge counts the one low item (3 on hand, level 8)');
$r = $c->get('/items/view.php?id=' . $Aid);
foreach (['stock/in.php' => 'Stock in', 'stock/out.php' => 'Stock out', 'stock/adjust.php' => 'Adjust'] as $href => $label) {
    T::check($r->has('href="' . $PATH . '/' . $href . '?item=' . $Aid . '"><i class="bi ') && $r->has("</i> $label</a>"), "item page: $label is a link");
}
T::check(!$r->has('Phase 7') && !$r->has('disabled title="Arrives'), 'item page: no disabled "Phase 7" buttons');
$r = $c->get('/items/index.php');
T::check($r->has('href="' . $PATH . '/stock/in.php?item=' . $Aid . '" title="Stock in ') && $r->has('href="' . $PATH . '/stock/out.php?item=' . $Aid . '" title="Stock out '),
    'item list: Stock in and Stock out icons on each active row');
$r = $c->get('/items/edit.php?id=' . $Aid);
T::check($r->has('Changes only through <a href="' . $PATH . '/stock/in.php?item=' . $Aid . '">Stock In</a>') && !$r->has('Phase 7'), 'Edit Item: the quantity note links to the stock pages');
$r = $c->get('/items/archive.php?id=' . $Aid);
T::check($r->has('record the remaining stock as Stock Out or Adjust Stock first.') && !$r->has('Phase 7')
    && $r->has('href="' . $PATH . '/stock/out.php?item=' . $Aid . '"') && $r->has('href="' . $PATH . '/stock/adjust.php?item=' . $Aid . '"'),
    'Archive with stock: the message no longer says "Phase 7" and offers Stock out / Adjust stock');

// ------------------------------------------------------------------------------------------------------------
T::section('J3 the item picker (no JavaScript: a search form; with JavaScript: the same matches as JSON)');
$B = $addItem(['name' => 'F2 LCD iPhone 11 (OLED) <b>bold</b>', 'subcategory_id' => (string) $LCD, 'capital_price' => '1200', 'retail_price' => '1800', 'opening_qty' => '3']);
$Z = $addItem(['name' => 'J3 archived LCD', 'subcategory_id' => (string) $LCD, 'capital_price' => '10', 'retail_price' => '20']);
$itemsSvc->archive($Z['id']);
$r = $c->get('/stock/in.php');
T::check($r->status === 200 && $r->has('<form class="card filter-bar mb-3" method="get" action="' . $PATH . '/stock/in.php" role="search"') && $r->has('Type a code (e.g. CP-00012)')
    && $r->has('data-api="' . $PATH . '/stock/items.php"') && $r->has('js/stock-forms.js'), 'Stock In without an item: the picker (search form, hint, type-ahead data address)');
$r = $c->get('/stock/out.php?q=lcd+iphone');
T::check($r->has('href="' . $PATH . '/stock/out.php?item=' . $Aid . '"') && $r->has('href="' . $PATH . '/stock/out.php?item=' . $B['id'] . '"') && !$r->has('J3 archived LCD')
    && $r->has('F2 LCD iPhone 11 (OLED) &lt;b&gt;bold&lt;/b&gt;') && !$r->has('<b>bold</b>'), '"lcd iphone" on Stock Out: both LCDs with Choose links (names escaped); the archived one is not listed');
$r = $c->get('/stock/adjust.php?q=nothing+like+this');
T::check($r->has('No active item matches “nothing like this”.'), 'no match: a message');
$r = $c->get('/stock/items.php?q=lcd+iphone');
$j = json_decode($r->body, true);
$names = array_column($j['items'] ?? [], 'name');
sort($names);
T::check($r->status === 200 && str_starts_with((string) $r->header('content-type'), 'application/json'), 'JSON: 200, application/json', $r->status . ' ' . $r->header('content-type'));
T::check($j['more'] === false
    && $names === ['F2 LCD iPhone 11 (Incell)', 'F2 LCD iPhone 11 (OLED) <b>bold</b>'] && !$r->has('<b>') && $r->has('\u003Cb\u003E')
    && array_column($j['items'], 'quantity') === [3, 3] && array_column($j['items'], 'status') === ['low', 'low']
    && $j['items'][0]['category'] === 'Cellphone Replacement Parts › LCD / Display' && $j['items'][0]['code'] === $A['item_code'],
    'JSON: the same two items with code, name (< and > sent as \u003C and \u003E), category, quantity and status', $r->body);
$r = $c->get('/stock/items.php?q[]=x');
T::check($r->status === 200 && json_decode($r->body, true)['items'] === [], 'JSON: an array as the search: no items, no error');

// ------------------------------------------------------------------------------------------------------------
T::section('J4 checklist F2 through Stock In: 3 at ₱1,200 + 5 at ₱1,250 → 8, capital ₱1,231.25 (the "Stock In" workflow)');
$r = $c->get('/stock/in.php?item=' . $Aid);
$t1 = (string) $field($r, 'form_token');
T::check($r->status === 200 && $r->has('<span class="code-chip">' . e($A['item_code']) . '</span>') && $r->has('<strong>3</strong> pc')
    && $field($r, 'unit_cost') === '1200.00' && $field($r, 'movement_date') === $TODAY && preg_match('/^[0-9a-f]{32}$/', $t1) === 1 && $field($r, 'quantity') === ''
    && $r->has('name="item" value="' . $Aid . '"') && $r->has('data-stock-form="in"'),
    'the form: the item with 3 on hand, cost pre-filled with the capital (1200.00), today\'s date, a one-time token');
$post = ['_csrf' => $tok, 'item' => (string) $Aid, 'form_token' => $t1, 'quantity' => '5', 'unit_cost' => '1,250', 'reason' => 'purchase', 'reference' => 'Supplier X',
         'movement_date' => $TODAY, 'notes' => ''];
$r = $c->post('/stock/in.php', $post + ['preview' => '1']);
T::check($r->status === 200 && $r->has('Preview only — nothing was saved yet.') && $r->has('<output data-out="qty-after" aria-live="polite">8 pc</output>')
    && $r->has('<output data-out="capital-after" aria-live="polite">₱1,231.25</output>') && $r->has('+₱31.25')
    && $r->has('(3 × ₱1,200.00 + 5 × ₱1,250.00) ÷ 8 = ₱1,231.25') && $r->has('recorded in the price history (source: Stock in)'),
    'Preview (without JavaScript): 3 → 8 pc, capital ₱1,200.00 → ₱1,231.25 (+₱31.25), the formula; nothing saved');
T::check($qty($Aid) === 3 && $count('stock_movements', 'item_id = ?', [$Aid]) === 1 && $field($r, 'form_token') === $t1, 'nothing written by Preview; the same token stays in the form');
$r = $c->post('/stock/in.php', $post);
T::check($r->status === 303 && str_ends_with($r->location(), '/items/view.php?id=' . $Aid), 'saved: back to the item page', "$r->status {$r->location()}");
$m = $lastMove($Aid);
T::check($qty($Aid) === 8 && $capital($Aid) === '1231.25' && $m['movement_type'] === 'stock_in' && (int) $m['quantity_change'] === 5 && $m['unit_cost'] === '1250.00'
    && $m['reference'] === 'Supplier X' && $m['form_token'] === $t1, 'F2: 8 on hand, capital ₱1,231.25; the movement +5 at ₱1,250.00 with its reference and token');
$p = $root->query("SELECT * FROM price_history WHERE item_id = $Aid ORDER BY id DESC LIMIT 1")->fetch();
T::check($p['source'] === 'stock_in' && (int) $p['stock_movement_id'] === (int) $m['id'] && $p['new_capital_price'] === '1231.25' && $p['new_retail_price'] === '1800.00',
    'F2: the stock_in price row, linked to the movement');
$v = $follow($c, $r);
$want = 'Stock in saved: ' . $A['item_code'] . ' "F2 LCD iPhone 11 (Incell)" +5 pc at ₱1,250.00 each (3 → 8 on hand). Capital price ₱1,200.00 → ₱1,231.25 (weighted average); recorded in the price history. It is still low on stock (8 left; low-stock level 8).';
T::check($v->has('alert-warning') && $v->has(e($want)), 'the message: +5, 3 → 8, capital ₱1,200.00 → ₱1,231.25, and still low (8 with level 8)', substr(strip_tags($v->body), 0, 0));
T::check($v->has('Stock in (average cost)') && $v->has('Average cost: 3 on hand at ₱1,200.00 + 5 new at ₱1,250.00 = 8 at ₱1,231.25'),
    'item page: the Price history tab has the stock-in row and how it was averaged');

// ------------------------------------------------------------------------------------------------------------
T::section('J5 F1 and F6 through the page: the same cost changes no price; the same form sent again is recorded once');
$r = $c->get('/stock/in.php?item=' . $B['id']);
$t2 = (string) $field($r, 'form_token');
T::check($t2 !== $t1 && preg_match('/^[0-9a-f]{32}$/', $t2) === 1, 'each new form gets a new token');
$post = ['_csrf' => $tok, 'item' => (string) $B['id'], 'form_token' => $t2, 'quantity' => '2', 'unit_cost' => '1200.00', 'reason' => 'purchase', 'reference' => '', 'movement_date' => $TODAY, 'notes' => ''];
$np = $count('price_history', 'item_id = ?', [$B['id']]);
$r = $c->post('/stock/in.php', $post);
$v = $follow($c, $r);
T::check($r->status === 303 && $qty($B['id']) === 5 && $capital($B['id']) === '1200.00' && $count('price_history', 'item_id = ?', [$B['id']]) === $np
    && $v->has('Capital price unchanged (₱1,200.00).'), 'F1: +2 at the same cost: 3 → 5, capital unchanged, no price row; the message says so');
$moves = $count('stock_movements');
$r = $c->post('/stock/in.php', $post);
$v = $follow($c, $r);
T::check($r->status === 303 && $qty($B['id']) === 5 && $count('stock_movements') === $moves && $v->has('alert-info')
    && $v->has('This form had already been sent, so nothing new was saved. It was recorded once, on ') && $v->has('Stock in +2 pc of ' . e($B['item_code'])),
    'F6: the same form sent again (refresh / Back + send): nothing new; "already sent … recorded once"');

// ------------------------------------------------------------------------------------------------------------
T::section('J6 Stock In: invalid input and refusals (422, a message at each field, the typed text kept and escaped, nothing written)');
$r = $c->get('/stock/in.php?item=' . $B['id']);
$t3 = (string) $field($r, 'form_token');
$base = ['_csrf' => $tok, 'item' => (string) $B['id'], 'form_token' => $t3, 'quantity' => '1', 'unit_cost' => '1200', 'reason' => 'purchase', 'reference' => '', 'movement_date' => $TODAY, 'notes' => ''];
$NEAR = $addItem(['name' => 'J6 near the limit', 'subcategory_id' => (string) $BAT, 'opening_qty' => '999990']);
$moves = $count('stock_movements');
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$r = $c->post('/stock/in.php', ['quantity' => '0', 'unit_cost' => '1,50', 'movement_date' => $tomorrow, 'reason' => 'other', 'reference' => '"><script>alert(1)</script>'] + $base);
T::check($r->status === 422 && $r->has('The stock in was not saved. Please correct the fields marked in red.') && $r->has('Quantity must be a whole number from 1 to 999999.')
    && $r->has('Cost per unit has a misplaced comma') && $r->has('Date cannot be in the future') && $r->has('Notes are required when the reason is Other'),
    'F9 and the field checks: quantity 0, cost "1,50", tomorrow, Other without notes → 422 with four messages', (string) $r->status);
T::check($r->has('value="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"') && !$r->has('<script>alert(1)</script>') && $r->has('aria-invalid="true" aria-describedby="quantity-error"')
    && $field($r, 'form_token') === $t3, 'typed text comes back escaped; fields marked invalid; the same token kept');
$r = $c->post('/stock/in.php', ['quantity' => ['1'], 'unit_cost' => ['x'], 'reason' => ['purchase']] + $base);
T::check($r->status === 422 && $r->has('Quantity must be a whole number') && $r->has('Cost per unit is not a valid amount.') && $r->has('Choose a reason.'), 'arrays instead of values: messages, no error page');
$r = $c->post('/stock/in.php', array_diff_key($base, ['form_token' => 1]));
T::check($r->status === 422 && $r->has('This form was incomplete, so nothing was saved.') && preg_match('/^[0-9a-f]{32}$/', (string) $field($r, 'form_token')) === 1,
    'the one-time token missing: refused, the form comes back with a new token');
$r = $c->post('/stock/in.php', ['form_token' => 'ZZZ'] + $base);
T::check($r->status === 422 && $r->has('This form was incomplete'), 'a malformed token: refused');
$r = $c->post('/stock/in.php', ['item' => (string) $NEAR['id'], 'quantity' => '10'] + $base);
T::check($r->status === 422 && $r->has('The stock on hand can be at most 999,999 pc: it is 999,990 now, so at most 9 more can be added. Nothing was saved.')
    && $r->has('id="quantity-error"'), 'beyond 999,999 on hand: 422, the message at Quantity');
T::check($count('stock_movements') === $moves, 'nothing was written by any of these');
foreach (['/stock/in.php?item=99999999', '/stock/out.php?item=99999999', '/stock/adjust.php?item=99999999'] as $p) {
    $r = $c->get($p);
    T::check($r->status === 404 && $r->has('Item not found') && $r->has('Choose another item'), "$p: 404 Item not found", (string) $r->status);
}
$r = $c->post('/stock/in.php', ['item' => '99999999'] + $base);
T::check($r->status === 404, 'POST for an item that does not exist: 404');
foreach (['/stock/in.php?item=abc', '/stock/in.php?item[]=1', '/stock/in.php?item=-1', '/stock/out.php?item=0', '/stock/adjust.php?item=1e3'] as $p) {
    $r = $c->get($p);
    T::check($r->status === 200 && $r->has('role="search"') && $r->has('Choose the item'), "$p: not an item number: the picker", (string) $r->status);
}
$r = $c->post('/stock/in.php', ['item' => 'abc'] + $base);
T::check($r->status === 303 && str_ends_with($r->location(), '/stock/in.php'), 'POST without an item number: back to the picker ("Choose an item first")');
$c->get('/index.php');
foreach (['in', 'out', 'adjust'] as $pg) {
    $r = $c->get("/stock/$pg.php?item=" . $Z['id']);
    T::check($r->status === 303 && str_ends_with($r->location(), '/items/view.php?id=' . $Z['id']) && $follow($c, $r)->has('Archived items cannot be used for '),
        "$pg: an archived item goes back to its page with a message");
}
$r = $c->post('/stock/in.php', ['item' => (string) $Z['id']] + $base);
T::check($r->status === 303 && $qty($Z['id']) === 0, 'POST Stock In for an archived item: nothing written');
$c->get('/index.php');

// ------------------------------------------------------------------------------------------------------------
T::section('J7 Stock Out (F3, D3): form, confirmation page, saving (the "Stock Out" workflow: 1 used in repair at ₱1,800, JO-0045)');
$r = $c->get('/stock/out.php?item=' . $Aid);
$t4 = (string) $field($r, 'form_token');
T::check($r->status === 200 && $r->has('<option value="" selected>Choose…</option>') && $field($r, 'unit_price') === '1800.00' && $r->has('name="step" value="review"')
    && $r->has('> Review stock out</button>') && !$r->has('Confirm stock out'), 'the form: no reason chosen yet, price charged pre-filled with retail (1800.00), "Review stock out"');
$post = ['_csrf' => $tok, 'item' => (string) $Aid, 'form_token' => $t4, 'step' => 'review', 'quantity' => '1', 'reason' => 'used_in_repair', 'unit_price' => '1,800',
         'reference' => 'JO-0045', 'movement_date' => $TODAY, 'notes' => 'Customer <Juan>'];
$r = $c->post('/stock/out.php', $post);
T::check($r->status === 200 && $r->has('Check before saving.') && $r->has('<strong>8 → 7</strong> pc') && $r->has('Used in repair') && $r->has('₱1,800.00 per pc · sales value ₱1,800.00')
    && $r->has('₱568.75') && $r->has('parts only — repair labor is not included') && $r->has('JO-0045') && $r->has('Customer &lt;Juan&gt;')
    && $r->has('After this, the item will be low on stock (7 left; low-stock level 8).') && $r->has('name="step" value="confirm"') && $r->has('name="edit" value="1"'),
    'Review: the confirmation page: 8 → 7, used in repair, ₱1,800.00, profit ₱568.75 (parts only), JO-0045, notes escaped, the low-stock warning');
T::check($qty($Aid) === 8 && $field($r, 'form_token') === $t4 && $field($r, 'unit_price') === '1,800' && $field($r, 'notes') === 'Customer <Juan>', 'nothing saved yet; the fields go along hidden, as typed');
$r = $c->post('/stock/out.php', ['edit' => '1', 'step' => 'confirm'] + $post);
T::check($r->status === 200 && $r->has('> Review stock out</button>') && $field($r, 'reference') === 'JO-0045' && $r->has('<option value="used_in_repair" selected>') && $qty($Aid) === 8,
    '"Change": back to the form with everything kept, nothing saved');
$r = $c->post('/stock/out.php', ['step' => 'confirm'] + $post);
T::check($r->status === 303 && str_ends_with($r->location(), '/items/view.php?id=' . $Aid), 'Confirm: saved, back to the item page');
$m = $lastMove($Aid);
T::check($qty($Aid) === 7 && $m['movement_type'] === 'stock_out' && $m['reason'] === 'used_in_repair' && (int) $m['quantity_change'] === -1 && $m['unit_price'] === '1800.00'
    && $m['unit_cost'] === '1231.25' && $m['reference'] === 'JO-0045' && $m['notes'] === 'Customer <Juan>', 'F3: 7 left; the movement keeps ₱1,800.00 charged and ₱1,231.25 cost');
$v = $follow($c, $r);
$want = 'Stock out saved: ' . $A['item_code'] . ' "F2 LCD iPhone 11 (Incell)" ' . $MINUS . '1 pc, used in repair at ₱1,800.00 each (8 → 7 on hand). Recorded parts profit ₱568.75 (parts only, repair labor not included). It is now low on stock (7 left; low-stock level 8).';
T::check($v->has('alert-warning') && $v->has(e($want)), 'the message: −1, used in repair at ₱1,800.00, 8 → 7, profit ₱568.75, and the low-stock alert (the PLAN workflow)');
T::check($v->has('<td class="text-end text-nowrap qty-minus">' . $MINUS . '1</td>') && $v->has('JO-0045') && $v->has('charged ₱1,800.00'), 'item page Movements tab: −1, the reference and the price charged');
$r = $c->post('/stock/out.php', ['step' => 'confirm'] + $post);
T::check($r->status === 303 && $qty($Aid) === 7 && $follow($c, $r)->has('This form had already been sent'), 'F6: Confirm sent twice: recorded once');
// other reasons, errors
$r = $c->get('/stock/out.php?item=' . $Aid);
$t5 = (string) $field($r, 'form_token');
$post = ['_csrf' => $tok, 'item' => (string) $Aid, 'form_token' => $t5, 'step' => 'review', 'quantity' => '9', 'reason' => '', 'unit_price' => '', 'reference' => '', 'movement_date' => $TODAY, 'notes' => ''];
$r = $c->post('/stock/out.php', $post);
T::check($r->status === 422 && $r->has('Choose a reason.') && !$r->has('Check before saving.'), 'Review without a reason: 422 "Choose a reason."');
$r = $c->post('/stock/out.php', ['reason' => 'sold'] + $post);
T::check($r->status === 422 && $r->has('Price charged per unit is required.'), 'Sold without a price: 422 at the price field');
$r = $c->post('/stock/out.php', ['reason' => 'lost', 'notes' => 'x'] + $post);
T::check($r->status === 422 && $r->has('Only 7 pc on hand: you cannot stock out 9.') && $r->has('id="quantity-error"') && $qty($Aid) === 7, 'F4: 9 with 7 on hand: 422 already at Review, the message at Quantity');
$r = $c->post('/stock/out.php', ['reason' => 'lost', 'notes' => 'x', 'step' => 'confirm'] + $post);
T::check($r->status === 422 && $r->has('Only 7 pc on hand') && $qty($Aid) === 7, 'F4: a confirmation sent with 9 anyway (an altered form): refused when saving, nothing written');
$r = $c->post('/stock/out.php', ['reason' => 'defective', 'quantity' => '1', 'unit_price' => '999'] + $post);
T::check($r->status === 200 && $r->has('None (not a sale)') && !$r->has('Recorded parts profit'), 'Review "defective": no price, no profit shown');
$r = $c->post('/stock/out.php', ['reason' => 'defective', 'quantity' => '1', 'unit_price' => '999', 'step' => 'confirm'] + $post);
T::check($r->status === 303 && $lastMove($Aid)['unit_price'] === null && $qty($Aid) === 6, 'saved without a price (the typed ₱999 is not used)');
$EMPTY = $addItem(['name' => 'J7 nothing on hand', 'subcategory_id' => (string) $BAT]);
$r = $c->get('/stock/out.php?item=' . $EMPTY['id']);
T::check($r->status === 200 && $r->has('This item is out of stock: there is nothing to stock out.') && preg_match('#<button class="btn btn-primary" type="submit" disabled>#', $r->body) === 1,
    'an item with 0: the page says so and its Review button is disabled');
$r = $c->get('/items/view.php?id=' . $EMPTY['id']);
T::check($r->has('disabled title="Nothing on hand to stock out"') && !$r->has('href="' . $PATH . '/stock/out.php?item=' . $EMPTY['id'] . '"'), 'its item page: Stock out disabled ("Nothing on hand")');

// ------------------------------------------------------------------------------------------------------------
T::section('J8 checklist F5 through the pages: two tabs stock out the last unit at the same moment');
// Sends POSTs at once ([[session cookie, path, fields], ...]). $release is called while they run, until it returns true
// (it lets go of a row lock the test holds once both requests are waiting for it).
$parallel = static function (array $requests, ?callable $release = null) use ($BASE): array {
    $mh = curl_multi_init();
    $hs = [];
    foreach ($requests as $k => [$cookie, $path, $fields]) {
        $h = curl_init($BASE . $path);
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields), CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => ['Cookie: RENCILLE_SESSION=' . $cookie], CURLOPT_TIMEOUT => 60]);
        curl_multi_add_handle($mh, $h);
        $hs[$k] = $h;
    }
    $released = $release === null;
    do {
        $st = curl_multi_exec($mh, $running);
        if (!$released) {
            $released = $release();
        }
        if ($running) {
            curl_multi_select($mh, 0.05);
        }
    } while ($running && $st === CURLM_OK);
    $out = [];
    foreach ($hs as $k => $h) {
        $raw = (string) curl_multi_getcontent($h);
        preg_match('/^Location: (.*)$/mi', $raw, $loc);
        $out[$k] = ['status' => (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), 'location' => trim($loc[1] ?? ''), 'body' => $raw];
        curl_multi_remove_handle($mh, $h);
    }
    curl_multi_close($mh);
    return $out;
};
$waiting = static fn(): int => (int) $one("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER = ? AND COMMAND IN ('Execute', 'Query') AND TIME_MS >= 300", [$DB . '_app']);
$c2 = $login();
$tok2 = $c2->get('/index.php')->token();
for ($k = 1; $k <= 2; $k++) {
    $L = $addItem(['name' => "F5 last unit $k", 'subcategory_id' => (string) $BAT, 'capital_price' => '300', 'retail_price' => '500', 'opening_qty' => '1']);
    $tabs = [];
    foreach ([[$c, $tok], [$c2, $tok2]] as $n => [$cl, $ct]) {
        $form = $cl->get('/stock/out.php?item=' . $L['id']);
        $post = ['_csrf' => $ct, 'item' => (string) $L['id'], 'form_token' => (string) $field($form, 'form_token'), 'step' => 'review', 'quantity' => '1', 'reason' => 'sold',
                 'unit_price' => '500', 'reference' => '', 'movement_date' => $TODAY, 'notes' => ''];
        $rev = $cl->post('/stock/out.php', $post);
        T::check($rev->status === 200 && $rev->has('<strong>1 → 0</strong> pc'), "run $k, tab " . ($n + 1) . ': opened and reviewed: "1 → 0"');
        $tabs[] = [(string) $cl->cookie('RENCILLE_SESSION'), '/stock/out.php', ['step' => 'confirm'] + $post];
    }
    // both confirmations wait for the item row (held here by the test), then go at the same moment
    $root->beginTransaction();
    $root->query('SELECT id FROM inventory_items WHERE id = ' . (int) $L['id'] . ' FOR UPDATE')->fetchAll();
    $t0 = microtime(true);
    $both = false;
    $res = $parallel($tabs, static function () use ($root, $waiting, $t0, &$both): bool {
        $both = $waiting() >= 2;
        if ($both || microtime(true) - $t0 > 15) {
            $root->commit();
            return true;
        }
        return false;
    });
    $saved = array_values(array_filter($res, static fn($x) => $x['status'] === 303));
    $refused = array_values(array_filter($res, static fn($x) => $x['status'] === 422));
    T::check($both && count($saved) === 1 && count($refused) === 1 && str_contains($refused[0]['body'], 'This item is out of stock (0 pc on hand): there is nothing to stock out. Nothing was saved.'),
        "F5 run $k: both confirmations waited for the item together; one is saved, the other refused (out of stock)", json_encode(array_column($res, 'status')));
    T::check($qty($L['id']) === 0 && $count('stock_movements', "item_id = ? AND movement_type = 'stock_out'", [$L['id']]) === 1, "F5 run $k: 0 on hand, exactly one stock-out");
}
// a double click in ONE tab: the same session and the same token, sent at once
$D = $addItem(['name' => 'F6 double click', 'subcategory_id' => (string) $BAT, 'capital_price' => '300', 'retail_price' => '500', 'opening_qty' => '5']);
$form = $c->get('/stock/out.php?item=' . $D['id']);
$post = ['_csrf' => $tok, 'item' => (string) $D['id'], 'form_token' => (string) $field($form, 'form_token'), 'step' => 'confirm', 'quantity' => '2', 'reason' => 'sold',
         'unit_price' => '500', 'reference' => '', 'movement_date' => $TODAY, 'notes' => ''];
$cookie = (string) $c->cookie('RENCILLE_SESSION');
$res = $parallel([[$cookie, '/stock/out.php', $post], [$cookie, '/stock/out.php', $post]]);
T::check($res[0]['status'] === 303 && $res[1]['status'] === 303 && $qty($D['id']) === 3 && $count('stock_movements', 'form_token = ?', [$post['form_token']]) === 1,
    'F6: a double click (two identical confirmations at once): both answered, recorded once (5 → 3)', json_encode(array_column($res, 'status')));
$v = $c->get('/items/view.php?id=' . $D['id']);
T::check($v->has('Stock out saved: ') && $v->has('This form had already been sent'), 'the item page shows both answers: saved, and "already sent … recorded once"');
// the same with the LAST unit: the second copy must say "already sent", not "out of stock"
$D1 = $addItem(['name' => 'F6 double click last unit', 'subcategory_id' => (string) $BAT, 'capital_price' => '300', 'retail_price' => '500', 'opening_qty' => '1']);
$form = $c->get('/stock/out.php?item=' . $D1['id']);
$post = ['form_token' => (string) $field($form, 'form_token'), 'item' => (string) $D1['id'], 'quantity' => '1'] + $post;
$res = $parallel([[$cookie, '/stock/out.php', $post], [$cookie, '/stock/out.php', $post]]);
$v = $c->get('/items/view.php?id=' . $D1['id']);
T::check($res[0]['status'] === 303 && $res[1]['status'] === 303 && $qty($D1['id']) === 0 && $count('stock_movements', 'form_token = ?', [$post['form_token']]) === 1
    && $v->has('Stock out saved: ') && $v->has('This form had already been sent') && !$v->has('out of stock (0 pc on hand)'),
    'F6: a double click on the last unit: recorded once (1 → 0); the second copy says "already sent", not "out of stock"', json_encode(array_column($res, 'status')));
$r = $c->post('/stock/out.php', $post);
T::check($r->status === 303 && $follow($c, $r)->has('This form had already been sent') && $qty($D1['id']) === 0, 'a refresh afterwards: "already sent" again, nothing written');

// ------------------------------------------------------------------------------------------------------------
T::section('J9 Adjust (F7, F8): counted 6 from 7; no change, no reason, no notes, a stale form (the "Adjust" workflow)');
$ADJ = $addItem(['name' => 'F7 RAM DDR4 8GB', 'subcategory_id' => (string) $RAM, 'capital_price' => '300', 'retail_price' => '500', 'opening_qty' => '7']);
$Jid = $ADJ['id'];
$r = $c->get('/stock/adjust.php?item=' . $Jid);
$ta = (string) $field($r, 'form_token');
T::check($r->status === 200 && $field($r, 'seen_quantity') === '7' && $field($r, 'counted') === '' && $r->has('<option value="physical_count" selected>Physical count</option>')
    && $r->has('The system shows 7.') && $r->has('An adjustment is dated today') && $r->has('> Review adjustment</button>') && preg_match('/^[0-9a-f]{32}$/', $ta) === 1,
    'the form: 7 on hand (kept hidden as the stock this form was opened with), reason Physical count, a one-time token');
$post = ['_csrf' => $tok, 'item' => (string) $Jid, 'form_token' => $ta, 'seen_quantity' => '7', 'step' => 'review', 'counted' => '6', 'reason' => 'physical_count',
         'notes' => 'Monthly count: 1 found cracked'];
$r = $c->post('/stock/adjust.php', $post);
T::check($r->status === 200 && $r->has('Check before saving.') && $r->has('Adjustment of 1 pc') && $r->has('<strong>7 → 6</strong> pc') && $r->has('<dt>Counted quantity</dt><dd>6 pc</dd>')
    && $r->has('<dd>Physical count</dd>') && $r->has('Monthly count: 1 found cracked') && $r->has('(today)') && $r->has('Confirm adjustment</button>')
    && $r->has('name="step" value="confirm"') && $field($r, 'seen_quantity') === '7' && $qty($Jid) === 7,
    'Review: the confirmation page: 7 → 6, counted 6, physical count, the notes, dated today; nothing saved yet');
$r = $c->post('/stock/adjust.php', ['edit' => '1', 'step' => 'confirm'] + $post);
T::check($r->status === 200 && $r->has('> Review adjustment</button>') && $field($r, 'counted') === '6' && $field($r, 'notes') === 'Monthly count: 1 found cracked' && $qty($Jid) === 7,
    '"Change": back to the form with everything kept, nothing saved');
$r = $c->post('/stock/adjust.php', ['step' => 'confirm'] + $post);
T::check($r->status === 303 && str_ends_with($r->location(), '/items/view.php?id=' . $Jid), 'Confirm: saved, back to the item page');
$m = $lastMove($Jid);
T::check($qty($Jid) === 6 && $m['movement_type'] === 'adjustment' && $m['reason'] === 'physical_count' && (int) $m['quantity_change'] === -1 && (int) $m['quantity_before'] === 7
    && (int) $m['quantity_after'] === 6 && $m['unit_cost'] === '300.00' && $m['unit_price'] === null && $m['notes'] === 'Monthly count: 1 found cracked'
    && $m['movement_date'] === $TODAY && $m['form_token'] === $ta, 'F7: 6 on hand; an adjustment of −1 (7 → 6), reason and notes kept, dated today, cost at capital');
$v = $follow($c, $r);
T::check($v->has('alert-success') && $v->has(e('Adjustment saved: ' . $ADJ['item_code'] . ' "F7 RAM DDR4 8GB" ' . $MINUS . '1 pc, physical count (7 → 6 on hand).')),
    'the message: −1, physical count, 7 → 6');
foreach (['confirm' => 'Confirm sent again', 'review' => 'the form sent again (Back, then Review)'] as $step => $what) {
    $r = $c->post('/stock/adjust.php', ['step' => $step] + $post);
    $v = $follow($c, $r);
    T::check($r->status === 303 && $qty($Jid) === 6 && $v->has('This form had already been sent') && !$v->has('changed after this form was opened'),
        "F6: $what: \"already sent … recorded once\", not \"the stock changed\"");
}
// F8: refused with a message
$r = $c->get('/stock/adjust.php?item=' . $Jid);
$base = ['_csrf' => $tok, 'item' => (string) $Jid, 'form_token' => (string) $field($r, 'form_token'), 'seen_quantity' => '6', 'step' => 'review', 'counted' => '5',
         'reason' => 'physical_count', 'notes' => 'Count'];
$moves = $count('stock_movements');
foreach (['review', 'confirm'] as $step) {
    $r = $c->post('/stock/adjust.php', ['counted' => '6', 'step' => $step] + $base);
    T::check($r->status === 422 && $r->has('No change: the counted quantity is the same as the stock on hand (6 pc). There is nothing to adjust.') && $r->has('id="counted-error"')
        && !$r->has('Check before saving.'), "F8 no change ($step): 422, the message at Counted quantity");
}
$r = $c->post('/stock/adjust.php', ['reason' => ''] + $base);
T::check($r->status === 422 && $r->has('Choose a reason.') && $r->has('id="reason-error"'), 'F8 without a reason: 422 "Choose a reason."');
$r = $c->post('/stock/adjust.php', ['reason' => 'sold'] + $base);
T::check($r->status === 422 && $r->has('Choose a reason.'), 'a stock-out reason ("sold") for an adjustment: refused');
foreach (['' => 'empty', '   ' => 'only spaces'] as $notes => $how) {
    $r = $c->post('/stock/adjust.php', ['notes' => (string) $notes, 'step' => 'confirm'] + $base);
    T::check($r->status === 422 && $r->has('Notes are required for an adjustment: say why the stock differs.') && $r->has('id="notes-error"'), "F8 notes $how: 422 at Notes");
}
foreach (['-1', 'abc', '1000000', '2.5'] as $bad) {
    $r = $c->post('/stock/adjust.php', ['counted' => $bad] + $base);
    T::check($r->status === 422 && $r->has('Counted quantity must be a whole number from 0 to 999999.') && $r->has('value="' . e($bad) . '"'), "counted \"$bad\": 422, the typed text kept");
}
foreach (['seen_quantity' => 'the stock it was opened with', 'form_token' => 'the one-time token'] as $k => $what) {
    $r = $c->post('/stock/adjust.php', array_diff_key(['step' => 'confirm'] + $base, [$k => 1]));
    T::check($r->status === 422 && $r->has('This form was incomplete, so nothing was saved. The current stock is shown again: check your count and send it once more.')
        && $field($r, 'seen_quantity') === '6' && preg_match('/^[0-9a-f]{32}$/', (string) $field($r, 'form_token')) === 1, "$what missing: refused, the form shown again with 6");
}
$r = $c->post('/stock/adjust.php', ['seen_quantity' => 'x', 'step' => 'confirm'] + $base);
T::check($r->status === 422 && $r->has('This form was incomplete'), 'an altered "stock it was opened with": refused');
T::check($count('stock_movements') === $moves && $qty($Jid) === 6, 'nothing was written by any of these');
// F8: the stock changed in another tab after this form was opened
$staleTok = $base['form_token'];
$r = $c2->post('/stock/out.php', ['_csrf' => $tok2, 'item' => (string) $Jid, 'form_token' => (string) $field($c2->get('/stock/out.php?item=' . $Jid), 'form_token'), 'step' => 'confirm',
    'quantity' => '1', 'reason' => 'lost', 'unit_price' => '', 'reference' => '', 'movement_date' => $TODAY, 'notes' => '']);
T::check($r->status === 303 && $qty($Jid) === 5, 'meanwhile, in another tab: 1 lost (6 → 5)');
$r = $c->post('/stock/adjust.php', ['counted' => '4'] + $base);
T::check($r->status === 422 && $r->has(e('The stock of this item changed after this form was opened: it is now 5 pc, not 6. Nothing was saved. Check your count against the new figure and save again.'))
    && $field($r, 'seen_quantity') === '5' && $field($r, 'counted') === '4' && $field($r, 'form_token') === $staleTok && $r->has('The system shows 5.'),
    'F8 stale at Review: 422 "changed after this form was opened: now 5, not 6"; shown again with 5, the count typed kept');
$base['seen_quantity'] = '5';
$r = $c->post('/stock/adjust.php', ['counted' => '4', 'reason' => 'damaged', 'notes' => 'Dropped, screen cracked'] + $base);
T::check($r->status === 200 && $r->has('<strong>5 → 4</strong> pc'), 'sent again: the confirmation page with 5 → 4');
$r = $c2->post('/stock/in.php', ['_csrf' => $tok2, 'item' => (string) $Jid, 'form_token' => (string) $field($c2->get('/stock/in.php?item=' . $Jid), 'form_token'),
    'quantity' => '1', 'unit_cost' => '300', 'reason' => 'customer_return', 'reference' => '', 'movement_date' => $TODAY, 'notes' => '']);
T::check($r->status === 303 && $qty($Jid) === 6, 'and while it was shown, another tab: 1 customer return (5 → 6)');
$moves = $count('stock_movements');
$r = $c->post('/stock/adjust.php', ['counted' => '4', 'reason' => 'damaged', 'notes' => 'Dropped, screen cracked', 'step' => 'confirm'] + $base);
T::check($r->status === 422 && $r->has('it is now 6 pc, not 5. Nothing was saved.') && $field($r, 'seen_quantity') === '6' && $count('stock_movements') === $moves && $qty($Jid) === 6,
    'F8 stale at Confirm: refused ("now 6, not 5"), nothing written');
$base['seen_quantity'] = '6';
$r = $c->post('/stock/adjust.php', ['counted' => '4', 'reason' => 'damaged', 'notes' => 'Dropped, screen cracked', 'step' => 'confirm'] + $base);
$m = $lastMove($Jid);
T::check($r->status === 303 && $qty($Jid) === 4 && (int) $m['quantity_change'] === -2 && $m['reason'] === 'damaged' && (int) $m['quantity_before'] === 6,
    'confirmed against the new figure: −2, damaged (6 → 4)');
T::check($follow($c, $r)->has(e('Adjustment saved: ' . $ADJ['item_code'] . ' "F7 RAM DDR4 8GB" ' . $MINUS . '2 pc, damaged (6 → 4 on hand). It is now low on stock (4 left; low-stock level 5).')),
    'the message: −2, damaged, 6 → 4, now low (default level 5)');
$r = $c->get('/stock/adjust.php?item=' . $Jid);
$post = ['_csrf' => $tok, 'item' => (string) $Jid, 'form_token' => (string) $field($r, 'form_token'), 'seen_quantity' => '4', 'step' => 'confirm', 'counted' => '10',
         'reason' => 'correction', 'notes' => 'Found a box of 6 in the back room'];
$r = $c->post('/stock/adjust.php', $post);
T::check($r->status === 303 && $qty($Jid) === 10 && $follow($c, $r)->has(e('Adjustment saved: ' . $ADJ['item_code'] . ' "F7 RAM DDR4 8GB" +6 pc, correction (4 → 10 on hand).')),
    'an adjustment up: +6, correction (4 → 10)');
T::check($capital($Jid) === '300.00' && $count('price_history', "item_id = ? AND source <> 'initial'", [$Jid]) === 0, 'adjustments never change prices (no price row)');

// ------------------------------------------------------------------------------------------------------------
T::section('J10 Movement History (M11, F10): every movement, latest first, filters, before → after, print header');
$CP = $catId('CP');
$PC = $catId('PC');
$past = date('Y-m-d', strtotime('-3 days'));
$r = $c->post('/stock/in.php', ['_csrf' => $tok, 'item' => (string) $Jid, 'form_token' => (string) $field($c->get('/stock/in.php?item=' . $Jid), 'form_token'),
    'quantity' => '1', 'unit_cost' => '300', 'reason' => 'purchase', 'reference' => 'Old receipt', 'movement_date' => $past, 'notes' => 'Entered late']);
T::check($r->status === 303 && $lastMove($Jid)['movement_date'] === $past && $qty($Jid) === 11, 'a stock in dated 3 days ago (entered late) is accepted with its date');
$ids = static fn(Resp $r): array => preg_match_all('#<span class="item-code">[^<]*</span>\s*<a class="item-link" href="[^"]*/items/view\.php\?id=(\d+)">#', $r->body, $mm) ? array_map('intval', $mm[1]) : [];
$rowsOf = static function (Resp $r) use ($MINUS): array {   // [change, before, after] of each row, as shown
    preg_match_all('#<td class="text-end text-nowrap qty-(?:minus|plus)">([^<]+)</td>\s*<td class="text-end d-none d-sm-table-cell print-cell">([\d,]+)</td>\s*<td class="text-end"><strong>([\d,]+)</strong>#',
        $r->body, $mm, PREG_SET_ORDER);
    return array_map(static fn($x) => [(int) str_replace(['+', $MINUS, ','], ['', '-', ''], $x[1]), (int) str_replace(',', '', $x[2]), (int) str_replace(',', '', $x[3])], $mm);
};
$dbRows = static function (string $where = '1', array $p = [], int $limit = 25) use ($root): array {   // [item, change, before, after], latest first
    $st = $root->prepare("SELECT m.item_id, m.quantity_change, m.quantity_before, m.quantity_after FROM stock_movements m JOIN inventory_items i ON i.id = m.item_id
                           JOIN subcategories s ON s.id = i.subcategory_id WHERE $where ORDER BY m.id DESC LIMIT $limit");
    $st->execute($p);
    return array_map(static fn($x) => array_map('intval', $x), $st->fetchAll(PDO::FETCH_NUM));
};
$shown = static fn(array $rows): array => array_map(static fn($x) => array_slice($x, 1), $rows);
$total = $count('stock_movements');
$r = $c->get('/stock/movements.php');
$want = $dbRows();
T::check($r->status === 200 && $r->has(number_format($total) . ' movements') && $r->has('latest recorded first') && $ids($r) === array_column($want, 0) && $rowsOf($r) === $shown($want),
    "all $total movements, the latest recorded first: the rows, their changes and before → after equal the database", json_encode(array_slice($rowsOf($r), 0, 3)));
T::check($r->has('data-print') && $r->has('<p class="print-title">Movement History</p>') && $r->has('Filters: none (all stock movements)') && $r->has('Printed '),
    'a Print button; the printout header: business name, title, "Filters: none", the print date');
T::check($r->has('F2 LCD iPhone 11 (OLED) &lt;b&gt;bold&lt;/b&gt;') && !$r->has('<b>bold</b>'), 'names are shown as text (escaped)');
$r = $c->get('/stock/movements.php?item=' . $Aid);
$want = $dbRows('m.item_id = ?', [$Aid]);
T::check($r->status === 200 && count($want) === 4 && $ids($r) === array_fill(0, 4, $Aid) && $rowsOf($r) === $shown($want)
    && $r->has('Only <span class="code-chip">' . e($A['item_code']) . '</span>') && $r->has('Show all items') && $r->has('JO-0045') && $r->has('₱1,800.00') && $r->has('Customer &lt;Juan&gt;'),
    'F10 item filter: only its 4 movements, the same before → after as the database; the reference, the price charged, the notes (escaped)');
$chain = array_map(static fn($x) => array_map('intval', $x), $root->query("SELECT quantity_before, quantity_after FROM stock_movements WHERE item_id = $Aid ORDER BY id")->fetchAll(PDO::FETCH_NUM));
T::check($chain === [[0, 3], [3, 8], [8, 7], [7, 6]] && $qty($Aid) === 6, 'F10: each movement starts where the one before ended (0 → 3 → 8 → 7 → 6), the last ends at the stock on hand', json_encode($chain));
$cases = [
    'type=stock_out&reason=used_in_repair' => ["m.movement_type = 'stock_out' AND m.reason = 'used_in_repair'", []],
    'type=adjustment' => ["m.movement_type = 'adjustment'", []],
    'reason=lost' => ["m.reason = 'lost'", []],
    "category=$PC" => ['s.category_id = ?', [$PC]],
    "subcategory=$LCD" => ['i.subcategory_id = ?', [$LCD]],
    'q=f2+lcd' => ["(i.item_code LIKE '%f2%' OR i.name LIKE '%f2%') AND (i.item_code LIKE '%lcd%' OR i.name LIKE '%lcd%')", []],
    "from=$TODAY&to=$TODAY&item=$Jid" => ['m.item_id = ? AND m.movement_date = ?', [$Jid, $TODAY]],
    "to=$past&item=$Jid" => ['m.item_id = ? AND m.movement_date <= ?', [$Jid, $past]],
    "type=stock_in&category=$CP&per_page=50" => ["m.movement_type = 'stock_in' AND s.category_id = ?", [$CP]],
];
foreach ($cases as $qs => [$where, $p]) {
    $r = $c->get("/stock/movements.php?$qs");
    $per = str_contains($qs, 'per_page=50') ? 50 : 25;
    $want = $dbRows($where, $p, $per);
    $n = $count('stock_movements m JOIN inventory_items i ON i.id = m.item_id JOIN subcategories s ON s.id = i.subcategory_id', $where, $p);
    T::check($r->status === 200 && $n > 0 && $ids($r) === array_column($want, 0) && $rowsOf($r) === $shown($want)
        && $r->has(number_format($n) . ' movement' . ($n === 1 ? '' : 's') . ' found'), "F10 filter $qs: $n movement(s), the same rows as the database");
}
$r = $c->get("/stock/movements.php?to=$past&item=$Jid");
T::check($r->has('Old receipt') && $r->has('Entered late') && !$r->has('Monthly count'), 'the date filter uses the day the stock moved (the late entry, 3 days ago)');
$r = $c->get('/stock/movements.php?item=' . $Aid . '&type=stock_out');
T::check($r->has(e('Filters: Item ' . $A['item_code'] . ' F2 LCD iPhone 11 (Incell) · Type: Stock out')) && $r->has('2 movements'),
    'the printout header names the filters: the item and the type');
$r = $c->get('/stock/movements.php?type=stock_in&reason=sold');
T::check($r->status === 200 && $r->has(e('The reason "Sold" is not used by Stock in movements, so it was ignored.'))
    && $r->has(number_format($count('stock_movements', "movement_type = 'stock_in'")) . ' movements found'), 'a reason that does not fit the type: ignored, with a notice; the type still applies');
$r = $c->get("/stock/movements.php?from=$TODAY&to=2000-01-01");
T::check($r->status === 200 && $r->has('The From date was after the To date, so the two were swapped.') && $r->has('id="f-from" name="from" type="date" min="2000-01-01" max="2099-12-31" value="2000-01-01"'),
    'From after To: swapped, with a notice');
$r = $c->get('/stock/movements.php?from=2026-02-30&to=yesterday');
T::check($r->status === 200 && $r->has('The From date was not a valid date and was ignored.') && $r->has('The To date was not a valid date and was ignored.')
    && $r->has(number_format($count('stock_movements')) . ' movements'), 'dates that do not exist: ignored, with a notice; all movements listed');
$r = $c->get('/stock/movements.php?item=99999999');
T::check($r->status === 200 && $r->has('Only item #99999999 — this item does not exist (any more).') && $r->has('No stock movements match these filters.'), 'an item that does not exist: said so, no rows');
$r = $c->get('/stock/movements.php?q=%3Cscript%3E');
T::check($r->status === 200 && $r->has('Search &quot;&lt;script&gt;&quot;') && !$r->has('<script>"') && $r->has('value="&lt;script&gt;"'), 'the search text is shown escaped (field and printout header)');

// ------------------------------------------------------------------------------------------------------------
T::section('J11 Alerts (M15, G1-G5): two tabs, counts, a Stock in button on each row, the sidebar badge');
$settings = new App\Services\SettingsService($app);
$alertCounts = static function () use ($count, $app): array {
    $lvl = (new App\Services\SettingsService($app))->int('low_stock_default');
    return ['out' => $count('inventory_items', 'is_archived = 0 AND quantity = 0'),
            'low' => $count('inventory_items', 'is_archived = 0 AND quantity > 0 AND quantity <= COALESCE(low_stock_level, ?)', [$lvl])];
};
$badge = static fn(Resp $r): int => preg_match('#Alerts</span>\s*<span class="badge rounded-pill badge-alert ms-auto" title="Low or out of stock">([\d,]+)<span class="visually-hidden"> low or out of stock</span></span>#',
    $r->body, $mm) === 1 ? (int) str_replace(',', '', $mm[1]) : 0;
$tabCounts = static fn(Resp $r): array => [
    'out' => preg_match('#<span class="badge badge-out">([\d,]+)</span>#', $r->body, $mo) === 1 ? (int) str_replace(',', '', $mo[1]) : -1,
    'low' => preg_match('#<span class="badge badge-low">([\d,]+)</span>#', $r->body, $ml) === 1 ? (int) str_replace(',', '', $ml[1]) : -1];
$stat = static fn(Resp $r, string $label): int => preg_match('#<div class="stat-label">' . preg_quote($label, '#') . '</div>\s*<div class="stat-value">([\d,]+)</div>#', $r->body, $ms) === 1
    ? (int) str_replace(',', '', $ms[1]) : -1;
$tabIds = static function (string $tab) use ($root, $app): array {
    $lvl = (new App\Services\SettingsService($app))->int('low_stock_default');
    $sql = $tab === 'out' ? 'SELECT id FROM inventory_items WHERE is_archived = 0 AND quantity = 0 ORDER BY name, id LIMIT 25'
        : "SELECT id FROM inventory_items WHERE is_archived = 0 AND quantity > 0 AND quantity <= COALESCE(low_stock_level, $lvl) ORDER BY quantity, name, id LIMIT 25";
    return array_map('intval', $root->query($sql)->fetchAll(PDO::FETCH_COLUMN));
};
$sameEverywhere = static function (string $what) use ($c, $alertCounts, $badge, $tabCounts, $stat, $tabIds, $ids): void {
    $want = $alertCounts();
    $a = $c->get('/alerts/index.php?tab=out');
    $l = $c->get('/alerts/index.php?tab=low');
    $d = $c->get('/index.php');
    T::check($tabCounts($a) === $want && $tabCounts($l) === $want && $badge($a) === $want['out'] + $want['low'] && $badge($d) === $want['out'] + $want['low']
        && $stat($d, 'Low stock') === $want['low'] && $stat($d, 'Out of stock') === $want['out'] && $ids($a) === $tabIds('out') && $ids($l) === $tabIds('low'),
        "$what: tabs, sidebar badge and dashboard cards agree with the items (out {$want['out']}, low {$want['low']}); each tab lists the right items in order",
        json_encode([$tabCounts($a), $badge($a), $stat($d, 'Low stock'), $stat($d, 'Out of stock')]));
};
$sameEverywhere('now');
$r = $c->get('/alerts/index.php');
$want = $alertCounts();
T::check($r->status === 200 && $r->has('<a class="nav-link active" href="' . $PATH . '/alerts/index.php?tab=' . ($want['out'] > 0 ? 'out' : 'low') . '" aria-current="page">')
    && $r->has('Archived items are not listed.') && $r->has('href="' . $PATH . '/settings/index.php?tab=inventory"'), 'no tab chosen: the tab with something in it; the page explains both tabs');
$r = $c->get('/alerts/index.php?tab=low');
T::check($r->has('href="' . $PATH . '/stock/in.php?item=' . $B['id'] . '" aria-label="Stock in ' . e($B['item_code'] . ' F2 LCD iPhone 11 (OLED) <b>bold</b>') . '">')
    && $r->has('<span class="cell-note">default</span>') && $r->has('F2 LCD iPhone 11 (OLED) &lt;b&gt;bold&lt;/b&gt;'),
    'each row has a Stock in button for its item (named for screen readers); the default level is marked; names escaped');
$outForm = static function (int $id, array $f) use ($c, $tok, $field, $TODAY): Resp {
    $post = $f + ['_csrf' => $tok, 'item' => (string) $id, 'form_token' => (string) $field($c->get('/stock/out.php?item=' . $id), 'form_token'), 'quantity' => '1', 'reason' => 'sold',
        'unit_price' => '1300', 'reference' => '', 'movement_date' => $TODAY, 'notes' => ''];
    $c->post('/stock/out.php', ['step' => 'review'] + $post);
    return $c->post('/stock/out.php', ['step' => 'confirm'] + $post);
};
// G1: down to the item's own level
$G1 = $addItem(['name' => 'G1 SSD 240GB', 'subcategory_id' => (string) $SSD, 'capital_price' => '900', 'retail_price' => '1300', 'opening_qty' => '4', 'low_stock_level' => '3']);
$sameEverywhere('G1 an item with 4 on hand, level 3 (not low)');
$r = $outForm($G1['id'], []);
T::check($r->status === 303 && $qty($G1['id']) === 3 && $follow($c, $r)->has('It is now low on stock (3 left; low-stock level 3).'), 'G1: sold 1 → 3, at its level: "now low on stock"');
$sameEverywhere('G1 at its level');
T::check(in_array($G1['id'], $ids($c->get('/alerts/index.php?tab=low')), true) && !in_array($G1['id'], $ids($c->get('/alerts/index.php?tab=out')), true), 'G1 is on the Low stock tab only');
// G2: down to 0
$r = $outForm($G1['id'], ['quantity' => '3']);
T::check($r->status === 303 && $qty($G1['id']) === 0 && $follow($c, $r)->has('It is now out of stock.'), 'G2: sold the last 3: "now out of stock"');
$sameEverywhere('G2 at 0');
T::check(in_array($G1['id'], $ids($c->get('/alerts/index.php?tab=out')), true) && !in_array($G1['id'], $ids($c->get('/alerts/index.php?tab=low')), true), 'G2: it moved to the Out of stock tab');
// G4: level 0 — never "low", only "out"
$G4 = $addItem(['name' => 'G4 SATA cable', 'subcategory_id' => (string) $SSD, 'capital_price' => '10', 'retail_price' => '25', 'opening_qty' => '1', 'low_stock_level' => '0']);
$sameEverywhere('G4 level 0 with 1 on hand (not low)');
T::check(!in_array($G4['id'], $ids($c->get('/alerts/index.php?tab=low')), true), 'G4: 1 on hand with level 0 is not low');
$r = $outForm($G4['id'], ['reason' => 'defective', 'unit_price' => '']);
T::check($r->status === 303 && $qty($G4['id']) === 0 && $follow($c, $r)->has('It is now out of stock.'), 'G4: at 0 it is out of stock');
$sameEverywhere('G4 at 0');
// G3: the default level from Settings
$G3 = $addItem(['name' => 'G3 RAM DDR3 4GB', 'subcategory_id' => (string) $RAM, 'capital_price' => '400', 'retail_price' => '600', 'opening_qty' => '5']);
T::check(in_array($G3['id'], $ids($c->get('/alerts/index.php?tab=low')), true), 'G3: 5 on hand, no level of its own, default 5: low');
$stok = $c->get('/settings/index.php?tab=inventory')->token();
$r = $c->post('/settings/index.php', ['_csrf' => $stok, 'section' => 'inventory', 'low_stock_default' => '4']);
T::check($r->status === 303 && !in_array($G3['id'], $ids($c->get('/alerts/index.php?tab=low')), true), 'G3: default changed to 4 in Settings: no longer low');
$sameEverywhere('G3 default 4');
$r = $c->post('/settings/index.php', ['_csrf' => $stok, 'section' => 'inventory', 'low_stock_default' => '5']);
T::check($r->status === 303 && in_array($G3['id'], $ids($c->get('/alerts/index.php?tab=low')), true), 'G3: back to 5: low again');
// G5: archived items are not alerts
$before = $alertCounts();
$itemsSvc->archive($G1['id']);
T::check($alertCounts()['out'] === $before['out'] - 1 && !in_array($G1['id'], $ids($c->get('/alerts/index.php?tab=out')), true), 'G5: the out-of-stock G1 archived: no longer in the alerts');
$sameEverywhere('G5 after archiving');
foreach (['tab=bogus', 'tab[]=low', 'page=abc', 'page=-3', 'tab=low&page=99999', 'tab=out&page[]=2'] as $qs) {
    $r = $c->get("/alerts/index.php?$qs");
    T::check($r->status === 200 && $r->has('Archived items are not listed.'), "alerts?$qs: the page, no error", (string) $r->status);
}

// ------------------------------------------------------------------------------------------------------------
T::section('J12 the item page: Movements tab with every kind of movement, its count and the link to the full history');
$r = $c->get('/items/view.php?id=' . $Jid);
$n = $count('stock_movements', 'item_id = ?', [$Jid]);
T::check($r->has('Movements <span class="badge text-bg-secondary">' . $n . '</span>') && $r->has($n . ' movements.')
    && $r->has('href="' . $PATH . '/stock/movements.php?item=' . $Jid . '">Full movement history of this item</a>'), "the tab counts all $n movements and links to the full history of the item");
T::check($r->has('Adjustment') && $r->has('physical count · ') && $r->has('damaged · ') && $r->has('correction · ') && $r->has('customer return · ') && $r->has('lost · ') && $r->has('Opening stock')
    && $r->has('Found a box of 6 in the back room') && $r->has('>+6</td>') && $r->has('>' . $MINUS . '2</td>'), 'each kind of movement is listed with its reason, notes and signed change');
$many = $addItem(['name' => 'J12 many movements', 'subcategory_id' => (string) $BAT, 'capital_price' => '50', 'retail_price' => '80', 'opening_qty' => '100']);
$inv = new App\Services\InventoryService($app);
for ($k = 1; $k <= 21; $k++) {
    $inv->stockOut($many['id'], ['quantity' => 1, 'reason' => 'lost', 'unit_price' => null, 'reference' => null, 'movement_date' => $TODAY, 'notes' => null], App\Core\OnceToken::create(), $uid);
}
$r = $c->get('/items/view.php?id=' . $many['id']);
T::check($r->has('Movements <span class="badge text-bg-secondary">22</span>') && $r->has('Latest 20 of 22 movements.'), 'an item with 22 movements: the tab shows the latest 20 of 22 and links to the rest');

// ------------------------------------------------------------------------------------------------------------
T::section('J13 every stock form refuses a POST without the right CSRF token');
foreach (['in' => ['quantity' => '1', 'unit_cost' => '1200', 'reason' => 'purchase', 'reference' => '', 'movement_date' => $TODAY, 'notes' => ''],
          'out' => ['step' => 'confirm', 'quantity' => '1', 'reason' => 'lost', 'unit_price' => '', 'reference' => '', 'movement_date' => $TODAY, 'notes' => ''],
          'adjust' => ['step' => 'confirm', 'counted' => '1', 'reason' => 'correction', 'notes' => 'x', 'seen_quantity' => '6']] as $pg => $fields) {
    foreach (['missing' => null, 'wrong' => str_repeat('0', 64)] as $how => $t) {
        $post = ['item' => (string) $Aid, 'form_token' => (string) $field($c->get("/stock/$pg.php?item=$Aid"), 'form_token')] + $fields;
        if ($t !== null) {
            $post['_csrf'] = $t;
        }
        $n = $count('stock_movements');
        $r = $c->post("/stock/$pg.php", $post);
        $csrfRefusals++;
        T::check($r->status === 403 && $r->has('Form expired') && $count('stock_movements') === $n && $qty($Aid) === 6, "$pg, CSRF token $how: 403, nothing written", (string) $r->status);
    }
}

// ------------------------------------------------------------------------------------------------------------
T::section('J14 bad addresses and parameters: never an error page, never a write');
$n = $count('stock_movements');
foreach (['/stock/movements.php?item[]=1&page[]=2&per_page=abc&type[]=x&reason=nonsense&from[]=1&category=-5&subcategory=abc&q[]=x', '/stock/movements.php?page=999999',
          '/stock/movements.php?per_page=7&page=0', '/stock/movements.php?item=0&category=99999999', "/stock/out.php?item=$Aid&step=confirm&quantity=1&reason=lost",
          "/stock/adjust.php?item=$Aid&step=confirm&counted=0&reason=correction&notes=x", "/stock/in.php?item=$Aid&quantity=5&unit_cost=1&reason=purchase", '/stock/in.php?q[]=x',
          '/stock/out.php?q=' . str_repeat('x', 500)] as $p) {
    $r = $c->get($p);
    T::check($r->status === 200 && !$r->has('Fatal error') && !$r->has('Warning:'), 'GET ' . substr($p, 0, 90) . ': 200', (string) $r->status);
}
T::check($count('stock_movements') === $n && $qty($Aid) === 6, 'GET never saves (the form fields in an address are ignored)');
foreach (['q=', 'q=%27+OR+1%3D1+--+', 'q=%25', 'q=_'] as $qs) {
    $r = $c->get("/stock/items.php?$qs");
    $j = json_decode($r->body, true);
    T::check($r->status === 200 && is_array($j['items'] ?? null) && $j['items'] === [], "items.php?$qs: no items (an empty search; quotes and wildcards are plain text)", $r->body);
}
$r = $c->get('/stock/items.php?q=' . rawurlencode($A['item_code']));
$j = json_decode($r->body, true);
T::check(($j['items'][0]['id'] ?? 0) === $Aid, 'an exact item code comes first');
$r = $c->post('/stock/movements.php', ['_csrf' => $tok, 'item' => (string) $Aid]);
T::check(in_array($r->status, [200, 405], true) && $count('stock_movements') === $n, 'POST to the history page: nothing written', (string) $r->status);

// ------------------------------------------------------------------------------------------------------------
T::section('J15 page and query times with 10,000 items and 100,000 stock movements (docs/PLAN.md Section 3: under 1 second)');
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
$nItems = $count('inventory_items');
$nMoves = $count('stock_movements');
printf("timing: test data added in %.1f s: %d items, %d stock movements, %d price rows\n", microtime(true) - $t0, $nItems, $nMoves, $count('price_history'));
T::check($nItems >= 10000 && $nMoves >= 100000, "at least 10,000 items ($nItems) and 100,000 movements ($nMoves)");
T::check($ledgerBad() === 0, 'the test data keeps F11: each item\'s stock equals the sum of its movements');
$perf = (int) $one("SELECT id FROM inventory_items WHERE name = 'Perf item 5000'");
$last = (int) ceil($nMoves / 25);
$weekAgo = date('Y-m-d', strtotime('-7 days'));
$pages = [
    '/stock/movements.php', "/stock/movements.php?page=$last", '/stock/movements.php?per_page=100&page=500', '/stock/movements.php?q=perf+item+77',
    "/stock/movements.php?category=$CP", "/stock/movements.php?subcategory={$subs[3]}&type=stock_out", '/stock/movements.php?type=stock_out&reason=sold',
    "/stock/movements.php?from=$weekAgo&to=$TODAY", "/stock/movements.php?type=adjustment&from=$TODAY", "/stock/movements.php?item=$perf",
    '/alerts/index.php', '/alerts/index.php?tab=low', '/alerts/index.php?tab=low&page=100',
    "/stock/in.php?item=$perf", "/stock/out.php?item=$perf", "/stock/adjust.php?item=$perf", '/stock/in.php?q=perf+item+5', '/stock/items.php?q=perf+item+5',
    '/stock/items.php?q=PF-05000', "/items/view.php?id=$perf", '/index.php', '/items/index.php',
];
foreach ($pages as $p) {
    $c->get($p);   // warm-up (first use of the page's code)
    $times = [];
    for ($k = 0; $k < 3; $k++) {
        $t = microtime(true);
        $r = $c->get($p);
        $times[] = microtime(true) - $t;
    }
    sort($times);
    printf("timing: %-70s %4d ms (median of 3)\n", $p, (int) round($times[1] * 1000));
    T::check($r->status === 200 && $times[1] < 1.0, sprintf('%s: %d ms', $p, (int) round($times[1] * 1000)), (string) $r->status);
}
$r = $c->get("/stock/movements.php?page=$last");
T::check($r->has('Showing ' . number_format(($last - 1) * 25 + 1) . '–' . number_format($nMoves)) && $r->has('aria-label="Movement history pages"'), "the last page ($last) lists the oldest movements");
$r = $c->get('/alerts/index.php?tab=low&page=100');
T::check($r->has('aria-label="Low stock pages"') && count($ids($r)) === 25, 'the Low stock tab is paged (25 per page)');
// saving with the large catalogue
$cap = $capital($perf);
$cap11 = App\Core\Money::fromCentavos(App\Core\Money::toCentavos($cap) + 1100);   // ₱11 more than the capital
$t = microtime(true);
$r = $c->post('/stock/in.php', ['_csrf' => $tok, 'item' => (string) $perf, 'form_token' => (string) $field($c->get("/stock/in.php?item=$perf"), 'form_token'), 'quantity' => '8',
    'unit_cost' => $cap11, 'reason' => 'purchase', 'reference' => 'PF test', 'movement_date' => $TODAY, 'notes' => '']);
$ms = (int) round((microtime(true) - $t) * 1000);
printf("timing: %-70s %4d ms\n", 'POST /stock/in.php (Perf item 5000: 22 + 8)', $ms);
T::check($r->status === 303 && $ms < 1000 && $qty($perf) === 30 && $capital($perf) === App\Services\PriceService::weightedAverage(22, $cap, 8, $cap11),
    "saving a stock in of a large-catalogue item: $ms ms, 22 + 8 = 30, the weighted average capital");
// Where the dashboard's time goes: each query of DashboardService::summary(), as the daily account, timed by MariaDB's own
// query profiling. This month's parts profit (D3) must read every sale of the month, so its time grows with the month's
// sales; this data has an extreme month (every movement within the last 10 days: tens of thousands of sales). It is
// reported and held to 500 ms; every other dashboard query to 100 ms; the whole page to 1 second (above).
$app->exec('SET profiling = 1, profiling_history_size = 100');
$dash = (new App\Services\DashboardService($app, $settings))->summary();
$slowest = 0;
$profitMs = -1;
foreach ($app->query('SHOW PROFILES')->fetchAll(PDO::FETCH_NUM) as [, $sec, $sql]) {
    $sql = preg_replace('/\s+/', ' ', (string) $sql);
    if (!str_starts_with($sql, 'SET ')) {
        $ms = (int) round((float) $sec * 1000);
        str_contains($sql, 'SUM(-quantity_change)') ? $profitMs = $ms : $slowest = max($slowest, $ms);
        printf("timing: dashboard query %5d ms  %s\n", $ms, substr($sql, 0, 110));
    }
}
$app->exec('SET profiling = 0');
$sales = $count('stock_movements', "movement_type = 'stock_out' AND reason IN ('sold', 'used_in_repair') AND movement_date >= ? AND movement_date <= CURDATE()", [date('Y-m-01')]);
foreach ($app->query("EXPLAIN SELECT COALESCE(SUM(-quantity_change), 0) FROM stock_movements WHERE movement_type = 'stock_out' AND reason IN ('sold', 'used_in_repair')
                       AND movement_date >= '" . date('Y-m-01') . "' AND movement_date <= CURDATE()")->fetchAll() as $e) {
    printf("plan (month's parts profit): table %-16s type %-6s key %-24s rows %8s  %s\n", $e['table'], $e['type'], (string) $e['key'], (string) $e['rows'], (string) $e['Extra']);
}
T::check($slowest <= 100, "every dashboard query but the month's parts profit takes at most 100 ms with 100,000 movements (slowest $slowest ms)");
T::check($profitMs >= 0 && $profitMs <= 500, "this month's parts profit reads each of the month's " . number_format($sales) . " sales: $profitMs ms (at most 500 ms)");
// The "recent stock movements" query, investigated (docs/PLAN.md Phase 6 note): the Phase 3 form (a plain join, newest
// first, LIMIT 10) next to the Phase 7 form (the newest 10 movements first, then their items), on the same data; and the
// old form made to read the items first, the plan MariaDB chose for the same form of the price query in Phase 6 (H14).
// Which plan MariaDB picks for the old form depends on its table statistics; the new form has one plan only: its derived
// table, with its LIMIT, is computed first.
$oldSql = 'SELECT SQL_NO_CACHE m.id, m.movement_type, m.reason, m.quantity_change, m.quantity_after, m.movement_date, m.created_at, i.id AS item_id, i.item_code, i.name
             FROM stock_movements m JOIN inventory_items i ON i.id = m.item_id ORDER BY m.id DESC LIMIT 10';
$itemsFirstSql = str_replace('FROM stock_movements m JOIN inventory_items i', 'FROM inventory_items i STRAIGHT_JOIN stock_movements m', $oldSql);
$newSql = 'SELECT SQL_NO_CACHE m.id, m.movement_type, m.reason, m.quantity_change, m.quantity_after, m.movement_date, m.created_at, i.id AS item_id, i.item_code, i.name
             FROM (SELECT id, item_id, movement_type, reason, quantity_change, quantity_after, movement_date, created_at FROM stock_movements ORDER BY id DESC LIMIT 10) m
             JOIN inventory_items i ON i.id = m.item_id ORDER BY m.id DESC';
$timed = static function (string $sql) use ($app): array {   // [median ms of 5 runs by MariaDB's profiling, rows]
    $app->exec('SET profiling = 0');
    $app->exec('SET profiling = 1');
    for ($k = 0; $k < 5; $k++) {
        $rows = $app->query($sql)->fetchAll();
    }
    $ms = array_map(static fn($x) => (float) $x[1] * 1000, array_slice($app->query('SHOW PROFILES')->fetchAll(PDO::FETCH_NUM), -5));
    $app->exec('SET profiling = 0');
    sort($ms);
    return [$ms[2], $rows];
};
[$oldMs, $oldRows] = $timed($oldSql);
[$itemsFirstMs, $itemsFirstRows] = $timed($itemsFirstSql);
[$newMs, $newRows] = $timed($newSql);
printf("timing: recent stock movements, old form, plan chosen by MariaDB now:   %7.1f ms (median of 5)\n", $oldMs);
printf("timing: recent stock movements, old form, reading the items first:     %7.1f ms (median of 5)\n", $itemsFirstMs);
printf("timing: recent stock movements, new form (newest 10 movements first):  %7.1f ms (median of 5)\n", $newMs);
foreach (['old' => $oldSql, 'old, items first' => $itemsFirstSql, 'new' => $newSql] as $k => $sql) {
    foreach ($app->query('EXPLAIN ' . str_replace('SQL_NO_CACHE ', '', $sql))->fetchAll() as $e) {
        printf("plan (%s): id %s %-8s table %-16s type %-6s key %-20s rows %8s  %s\n", $k, $e['id'], $e['select_type'], $e['table'], $e['type'], (string) $e['key'], (string) $e['rows'], (string) $e['Extra']);
    }
}
T::check($newMs <= 100, sprintf('the recent stock movements query takes at most 100 ms: %.1f ms (the old form %.1f ms with the plan chosen now, %.1f ms reading the items first)', $newMs, $oldMs, $itemsFirstMs));
T::check($oldRows === $newRows && $itemsFirstRows === $newRows && count($newRows) === 10
    && array_map('intval', array_column($dash['movements'], 'id')) === array_map('intval', array_column($newRows, 'id'))
    && array_column($dash['movements'], 'item_code') === array_column($oldRows, 'item_code')
    && array_map('intval', array_column($newRows, 'id')) === array_map('intval', $root->query('SELECT id FROM stock_movements ORDER BY id DESC LIMIT 10')->fetchAll(PDO::FETCH_COLUMN)),
    'all three give the same 10 rows, the newest movements, with their items; the dashboard shows them');

// ------------------------------------------------------------------------------------------------------------
T::section('J16 checklist F11 and the price history after everything above');
T::check($ledgerBad() === 0, 'F11: for every item (' . number_format($count('inventory_items')) . '), the stock on hand equals the sum of its movements');
$broken = (int) $one('SELECT COUNT(*) FROM (SELECT quantity_before, LAG(quantity_after) OVER (PARTITION BY item_id ORDER BY id) AS prev FROM stock_movements) x
                      WHERE prev IS NOT NULL AND prev <> quantity_before');
$firstBad = (int) $one('SELECT COUNT(*) FROM (SELECT quantity_before, ROW_NUMBER() OVER (PARTITION BY item_id ORDER BY id) AS n FROM stock_movements) x WHERE n = 1 AND quantity_before <> 0');
$lastBad = (int) $one('SELECT COUNT(*) FROM inventory_items i JOIN (SELECT item_id, MAX(id) AS last FROM stock_movements GROUP BY item_id) l ON l.item_id = i.id
                        JOIN stock_movements m ON m.id = l.last WHERE m.quantity_after <> i.quantity');
T::check($broken === 0 && $firstBad === 0 && $lastBad === 0, 'every item\'s movements form an unbroken chain: from 0, each starting where the one before ended, the last at the stock on hand',
    "$broken / $firstBad / $lastBad");
$badLinks = (int) $one("SELECT COUNT(*) FROM price_history p LEFT JOIN stock_movements m ON m.id = p.stock_movement_id
                         WHERE p.source = 'stock_in' AND (m.id IS NULL OR m.item_id <> p.item_id OR m.movement_type <> 'stock_in' OR p.old_retail_price <> p.new_retail_price)");
$priceBad = (int) $one('SELECT COUNT(*) FROM inventory_items i JOIN (SELECT item_id, MAX(id) AS last FROM price_history GROUP BY item_id) l ON l.item_id = i.id
                         JOIN price_history p ON p.id = l.last WHERE p.new_capital_price <> i.capital_price OR p.new_retail_price <> i.retail_price');
T::check($badLinks === 0 && $priceBad === 0 && $count('price_history', "source = 'stock_in'") >= 2,
    'each Stock-in price row belongs to a stock in of the same item and changes the capital only; each item\'s prices equal its newest price row', "$badLinks / $priceBad");

// ------------------------------------------------------------------------------------------------------------
T::section('J17 nothing else: no PHP errors, no files outside the test folder');
T::check($PHP_ERRORS_IN_PAGES === [], 'no PHP warning or error appeared in any page', implode(', ', array_unique($PHP_ERRORS_IN_PAGES)));
$log = is_file("$TDIR/php-errors.log") ? (string) file_get_contents("$TDIR/php-errors.log") : '';
$entries = preg_split('/\R(?=\[)/', trim($log), -1, PREG_SPLIT_NO_EMPTY);
$others = array_values(array_filter($entries, static fn(string $l): bool => !str_contains($l, 'RENCILLE: refused a POST without a valid CSRF token')));
T::check($others === [], "the test web server's PHP error log has nothing but the refused CSRF posts", substr(implode("\n", $others), 0, 1500));
T::check(count($entries) === $csrfRefusals, "each refused CSRF post was logged ($csrfRefusals)", (string) count($entries));
T::check(scandir("$PROJECT/storage/sessions") === $sessionsBefore, 'storage/sessions unchanged (test sessions live in the test folder)');

T::done();
