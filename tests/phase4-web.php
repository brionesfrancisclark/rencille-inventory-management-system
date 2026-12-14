<?php
declare(strict_types=1);

/*
 * Phase 4, suite V: the inventory and category pages through a real web server, like a browser uses them
 * (cookies, forms, redirects). tests/phase3-web.sh starts a TEMPORARY Apache on 127.0.0.1:8099 in test mode
 * and runs this. Covers the B and C checklist through the forms (docs/PLAN.md Section 13), the login and CSRF
 * protection of every new page, escaping (A12), the JSON endpoint, and the page-time requirement of Section 3
 * (under 1 second with 10,000 items and 100,000 movements). Needs a freshly installed rencille_test.
 */

require __DIR__ . '/lib.php';
require __DIR__ . '/web-lib.php';   // Resp, Client

use App\Core\Database;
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
$sub = static fn(string $cat, string $name): int => (int) $one(
    'SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = ? AND s.name = ?', [$cat, $name]);
$itemId = static fn(string $name): int => (int) $one('SELECT id FROM inventory_items WHERE name = ?', [$name]);
$count = static fn(string $table, string $where = '1', array $p = []): int => (int) $one("SELECT COUNT(*) FROM $table WHERE $where", $p);
$csrfRefusals = 0;
$sessionsBefore = scandir("$PROJECT/storage/sessions");

(new UserService(Database::app()))->create('Rencille Owner', 'owner', test_password());
$c = new Client($BASE);
$c->post('/login.php', ['_csrf' => $c->get('/login.php')->token(), 'username' => 'owner', 'password' => test_password()]);
$tok = $c->get('/index.php')->token();
T::check(strlen($tok) === 64, 'logged in as the owner');
/** The page a redirect leads to. */
$follow = static fn(Client $cl, Resp $r): Resp => $cl->get(substr($r->location(), strlen($PATH)));
/** The add form's fields, with defaults. */
$fields = static fn(array $f) => $f + ['_csrf' => $tok, 'item_code' => '', 'name' => 'Test item', 'subcategory_id' => '', 'brand' => '', 'model_number' => '',
    'unit' => 'pc', 'capital_price' => '100', 'retail_price' => '150', 'opening_qty' => '0', 'low_stock_level' => '', 'description' => '',
    'specifications' => '', 'compatibility_notes' => ''];
$LCD = $sub('CP', 'LCD / Display');
$BAT = $sub('CP', 'Battery');
$RAM = $sub('PC', 'RAM');
$SSD = $sub('PC', 'SSD / HDD');
$CAM = $sub('CCTV', 'CCTV Cameras');

// ------------------------------------------------------------------------------------------------------------
T::section('V1 every new page needs a login (A7); the JSON endpoint answers 401');
$anon = new Client($BASE);
foreach (['/items/index.php', '/items/create.php', '/items/view.php?id=1', '/items/edit.php?id=1', '/items/archive.php?id=1', '/items/delete.php?id=1',
          '/items/restore.php?id=1', '/categories/index.php', '/categories/category-edit.php', '/categories/category-edit.php?id=1',
          '/categories/subcategory-edit.php?category=1', '/categories/subcategory-edit.php?id=1', '/categories/delete.php?subcategory=1',
          '/categories/delete.php?category=1'] as $p) {
    $r = $anon->get($p);
    T::check($r->status === 303 && str_ends_with($r->location(), '/login.php') && !$r->has('<table'), "$p: to the login page, nothing shown", "$r->status {$r->location()}");
}
$r = $anon->get('/items/api-similar.php?name=iPhone');
T::check($r->status === 401 && str_starts_with((string) $r->header('content-type'), 'application/json') && json_decode($r->body, true) === ['error' => 'Please log in again.'],
    'api-similar.php without a login: 401 JSON, no data', "$r->status $r->body");
$anonTok = $anon->get('/login.php')->token();
foreach (['/items/create.php', '/items/archive.php', '/items/delete.php', '/items/restore.php', '/categories/category-edit.php', '/categories/delete.php'] as $p) {
    $r = $anon->post($p, ['_csrf' => $anonTok, 'id' => '1', 'name' => 'x', 'category' => '1', 'action' => 'delete']);
    T::check($r->status === 303 && str_ends_with($r->location(), '/login.php'), "POST $p with a valid form token but no login: to the login page", (string) $r->status);
}
T::check($count('categories') === 4 && $count('inventory_items') === 0, 'nothing was changed');

// ------------------------------------------------------------------------------------------------------------
T::section('V2 every new form refuses a POST without the right CSRF token (A9)');
foreach (['/items/create.php' => $fields(['name' => 'CSRF item', 'subcategory_id' => (string) $LCD]), '/items/archive.php' => ['id' => '1'], '/items/delete.php' => ['id' => '1'],
          '/items/restore.php' => ['id' => '1'], '/categories/category-edit.php' => ['name' => 'X cat', 'code' => 'XC', 'detail_type' => 'specifications'],
          '/categories/subcategory-edit.php?category=1' => ['name' => 'X sub'], '/categories/delete.php' => ['subcategory' => (string) $BAT, 'action' => 'delete']] as $p => $f) {
    foreach (['missing' => null, 'wrong' => str_repeat('0', 64)] as $how => $t) {
        $post = $f;
        unset($post['_csrf']);
        if ($t !== null) {
            $post['_csrf'] = $t;
        }
        $r = $c->post($p, $post);
        $csrfRefusals++;
        T::check($r->status === 403 && $r->has('Form expired'), "$p, token $how: 403", (string) $r->status);
    }
}
T::check($count('inventory_items') === 0 && $count('categories') === 4 && $count('subcategories', 'name = ?', ['X sub']) === 0 && $count('subcategories', 'id = ?', [$BAT]) === 1,
    'nothing was changed');

// ------------------------------------------------------------------------------------------------------------
T::section('V3 Add Item: errors are shown on the form, nothing is saved (B4, B5)');
$r = $c->get('/items/create.php?subcategory=' . $LCD);
T::check($r->status === 200 && $r->has('name="item_code"') && $r->has('placeholder="Automatic: CP-00001"') && $r->has('<optgroup label="Computer Parts and Hardware"')
    && $r->has('name="opening_qty"') && $r->has('js/item-form.js') && preg_match('#<option value="' . $LCD . '"[^>]*selected#', $r->body) === 1,
    'the form: code (automatic CP-00001 for the chosen subcategory), grouped subcategories, opening quantity, its script');
$r = $c->post('/items/create.php', $fields(['name' => '', 'subcategory_id' => '', 'capital_price' => '-5', 'retail_price' => 'abc', 'opening_qty' => '-1']));
T::check($r->status === 422 && $r->has('Name is required.') && $r->has('Choose a subcategory.') && $r->has('Capital price cannot be negative.')
    && $r->has('Retail price must be an amount in pesos') && $r->has('Opening quantity must be a whole number from 0 to 999999.')
    && $r->has('The item was not saved.') && $r->has('aria-invalid="true"'), 'B4 missing name and subcategory, negative and text prices, quantity −1: 422 with each message');
$r = $c->post('/items/create.php', $fields(['name' => 'Comma test', 'subcategory_id' => (string) $LCD, 'capital_price' => '1,50', 'retail_price' => '1,500.50']));
T::check($r->status === 422 && $r->has('Capital price has a misplaced comma (write 1,500.50 or 1500.50).') && $r->has('value="1,50"') && $r->has('value="1,500.50"'),
    'B5 "1,50" refused; what was typed stays in the form');
$r = $c->post('/items/create.php', $fields(['name' => ['array'], 'subcategory_id' => ['1'], 'capital_price' => ['1'], 'unit' => ['pc']]));
T::check($r->status === 422 && $r->has('Name is not valid text.'), 'fields sent as arrays: 422 with messages, no error page');
$r = $c->post('/items/create.php', $fields(['name' => 'Ghost', 'subcategory_id' => '999999']));
T::check($r->status === 422 && $r->has('Choose a subcategory.'), 'a subcategory that does not exist: refused');
$r = $c->post('/items/create.php', $fields(['name' => 'Phone part with specs', 'subcategory_id' => (string) $LCD, 'specifications' => 'Not for phones']));
T::check($r->status === 422 && $r->has('Specifications are kept only for items of specification categories'), 'specifications on a cellphone part: refused, not silently dropped');
T::check($count('inventory_items') === 0, 'nothing was saved');

// ------------------------------------------------------------------------------------------------------------
T::section('V4 B1, B2 Add Item saves the item, its opening stock and its initial price');
$r = $c->post('/items/create.php', $fields(['name' => 'Kingston 8GB DDR4 RAM', 'subcategory_id' => (string) $RAM, 'brand' => 'Kingston', 'model_number' => 'KVR26N19S8/8',
    'capital_price' => '1,200', 'retail_price' => '1800.00', 'opening_qty' => '3', 'low_stock_level' => '5', 'description' => "Line 1\r\nLine 2",
    'specifications' => "DDR4 2666MHz\r\n8GB", 'compatibility_notes' => 'Desktop DIMM']));
$ram = $itemId('Kingston 8GB DDR4 RAM');
T::check($r->status === 303 && str_ends_with($r->location(), "/items/view.php?id=$ram&added=1"), 'B1 saved: 303 to the item page', "$r->status {$r->location()}");
$p = $follow($c, $r);
T::check($p->status === 200 && $p->has('Item PC-00001 &quot;Kingston 8GB DDR4 RAM&quot; was added with an opening stock of 3 pc.') && $p->has('₱1,200.00') && $p->has('₱1,800.00')
    && $p->has('₱600.00') && $p->has('₱3,600.00') && $p->has('DDR4 2666MHz') && $p->has('Desktop DIMM') && $p->has('Opening stock') && $p->has('Initial price'),
    'B1 the item page: message, prices, profit ₱600.00 (E1), stock value ₱3,600.00, specifications, opening movement, initial price');
T::check($count('stock_movements', "item_id = ? AND movement_type = 'opening' AND quantity_change = 3", [$ram]) === 1
    && $count('price_history', "item_id = ? AND source = 'initial' AND new_capital_price = 1200 AND new_retail_price = 1800", [$ram]) === 1
    && $one('SELECT description FROM inventory_items WHERE id = ?', [$ram]) === "Line 1\nLine 2", 'B1 in the database: one opening movement +3, one initial price row');
$r = $c->post('/items/create.php', $fields(['name' => 'Crucial 500GB NVMe SSD', 'subcategory_id' => (string) $SSD, 'capital_price' => '1650', 'retail_price' => '2300', 'opening_qty' => '']));
$ssd = $itemId('Crucial 500GB NVMe SSD');
$p = $follow($c, $r);
T::check($r->status === 303 && $p->has('(no opening stock)') && $count('stock_movements', 'item_id = ?', [$ssd]) === 0 && $count('price_history', 'item_id = ?', [$ssd]) === 1,
    'B2 no opening quantity: saved, no movement, initial price row');
$r = $c->post('/items/create.php', $fields(['name' => 'iPhone 11 LCD (Incell)', 'subcategory_id' => (string) $LCD, 'capital_price' => '900', 'retail_price' => '1500', 'opening_qty' => '2']));
$lcd = $itemId('iPhone 11 LCD (Incell)');
$p = $follow($c, $r);
T::check($p->has('Compatible phone models') && $p->has('Next step: add the phone models this part fits.') && $p->has('id="model-find"') && !$p->has('No specifications recorded'),
    'a cellphone part: its page offers "Add compatible models" (working since Phase 5) instead of specifications');
$r = $c->post('/items/create.php', $fields(['name' => 'Clearance mouse', 'subcategory_id' => (string) $sub('PC', 'Keyboards and Mouse'), 'capital_price' => '250', 'retail_price' => '199.50', 'opening_qty' => '1']));
$p = $follow($c, $r);
T::check($p->has("\u{2212}₱50.50") && $p->has('stat-negative') && $p->has('Retail is below capital'), 'E2 retail below capital: saved; the page shows −₱50.50 in red with a note');

// ------------------------------------------------------------------------------------------------------------
T::section('V5 B3 duplicates and similar items through the form');
$r = $c->post('/items/create.php', $fields(['name' => '  iphone 11   LCD (INCELL) ', 'subcategory_id' => (string) $LCD]));
T::check($r->status === 422 && $r->has('This item already exists: CP-00001 &quot;iPhone 11 LCD (Incell)&quot;') && $r->has("items/view.php?id=$lcd")
    && $count('inventory_items', 'name_key = ?', ['iphone11lcdincell']) === 1, 'B3a exact duplicate: 422, the existing item is named and linked, nothing saved');
$r = $c->post('/items/create.php', $fields(['name' => 'iPhone11 LCD (Incell)', 'subcategory_id' => (string) $LCD, 'brand' => 'GX']));
T::check($r->status === 422 && $r->has('Similar items already exist') && $r->has('iPhone 11 LCD (Incell)') && $r->has('same name')
    && $r->has('Tick &quot;This is a different item&quot; to save it anyway.') && $count('inventory_items', 'brand = ?', ['GX']) === 0,
    'B3b/B3c similar item without the tick: 422, the similar item is listed, nothing saved (checked by the server)');
$r = $c->post('/items/create.php', $fields(['name' => 'iPhone11 LCD (Incell)', 'subcategory_id' => (string) $LCD, 'brand' => 'GX', 'different' => '1']));
T::check($r->status === 303 && $count('inventory_items', 'brand = ?', ['GX']) === 1, 'B3b with "This is a different item" ticked: saved');
$r = $c->post('/items/create.php', $fields(['name' => 'Iphone 11 LDC (Incell)', 'subcategory_id' => (string) $LCD, 'different' => 'yes']));
T::check($r->status === 422 && $r->has('similar name in the same subcategory'), 'B3c "Iphone 11 LDC (Incell)": warned; a tick value other than 1 does not count');
$r = $c->post('/items/create.php', $fields(['name' => 'Router', 'subcategory_id' => (string) $sub('PW', 'WiFi Routers'), 'item_code' => 'pc-00001']));
T::check($r->status === 422 && $r->has('Code PC-00001 is already used by &quot;Kingston 8GB DDR4 RAM&quot;.') && $r->has('value="pc-00001"'), 'B3 a used code typed in lower case: refused, naming the item');
$r = $c->post('/items/create.php', $fields(['name' => 'Router', 'subcategory_id' => (string) $sub('PW', 'WiFi Routers'), 'item_code' => 'PW 01']));
T::check($r->status === 422 && $r->has('Item code may contain only letters A–Z'), 'a code with a space inside: refused');

// ------------------------------------------------------------------------------------------------------------
T::section('V6 A12 text is shown as text: script tags in names, quotes in searches');
$xss = '<script>alert(1)</script> "Quote" & \'apos\'';
$r = $c->post('/items/create.php', $fields(['name' => $xss, 'subcategory_id' => (string) $CAM, 'brand' => '<b>bold</b>', 'description' => '<img src=x onerror=alert(2)>',
    'specifications' => "<i>spec</i>\nline 2"]));
$x = $itemId($xss);
$pages = ['item page' => $c->get("/items/view.php?id=$x"), 'item list' => $c->get('/items/index.php?q=alert'), 'edit form' => $c->get("/items/edit.php?id=$x"),
          'archive page' => $c->get("/items/archive.php?id=$x"), 'dashboard' => $c->get('/index.php')];
foreach ($pages as $label => $pg) {
    T::check($pg->status === 200 && !str_contains($pg->body, '<script>alert(1)') && !str_contains($pg->body, '<img src=x') && !str_contains($pg->body, '<b>bold')
        && ($label === 'dashboard' || $pg->has('&lt;script&gt;alert(1)&lt;/script&gt;')), "$label: the name is escaped, never run");
}
$r = $c->get('/items/index.php?q=' . rawurlencode('"><script>alert(3)</script>'));
T::check($r->status === 200 && !str_contains($r->body, '<script>alert(3)') && $r->has('value="&quot;&gt;&lt;script&gt;alert(3)&lt;/script&gt;"'), 'a search with a script tag is shown escaped in the search box');
$r = $c->get('/items/index.php?q=' . rawurlencode("' OR 1=1 --"));
T::check($r->status === 200 && $r->has('No items match these filters.'), "a search for ' OR 1=1 -- finds nothing and causes no error");
$r = $c->get('/items/api-similar.php?name=' . rawurlencode('<script>alert(1)</script> "Quote" & \'apos\'') . "&subcategory_id=$CAM");
T::check($r->status === 200 && !str_contains($r->body, '<script>') && str_contains($r->body, '\\' . 'u003Cscript' . '\\' . 'u003E') && (json_decode($r->body, true)['similar'][0]['name'] ?? '') === $xss,
    'the JSON endpoint escapes < > & (and the browser script inserts names as text)', $r->status . ' ' . substr($r->body, 0, 400));

// ------------------------------------------------------------------------------------------------------------
T::section('V7 item page, list, edit (B6)');
foreach (['/items/view.php?id=999999', '/items/view.php?id=abc', '/items/view.php?id[]=1', '/items/view.php', '/items/edit.php?id=0', '/items/archive.php?id=-1', '/items/delete.php?id=1e3'] as $p) {
    $r = $c->get($p);
    T::check($r->status === 404 && $r->has('Item not found') && $r->has('Back to All Items'), "$p: 404 page with a way back", (string) $r->status);
}
$r = $c->get('/items/index.php');
T::check($r->status === 200 && $r->has('PC-00001') && $r->has('Kingston 8GB DDR4 RAM') && $r->has('Low stock') && $r->has('Out of stock') && $r->has('Totals of the')
    && $r->has('aria-current="page"') && $r->has('href="/rencille/items/index.php" aria-current="page"'), 'the list: codes, names, stock badges, totals; All Items is the current menu entry');
$r = $c->get('/items/index.php?sort=profit&dir=desc&per_page=50&status=low&category=' . (int) $one("SELECT id FROM categories WHERE code = 'PC'"));
T::check($r->status === 200 && $r->has('Kingston 8GB DDR4 RAM') && !$r->has('Crucial 500GB') && $r->has('aria-sort="descending"'), 'filters and sorting are applied and shown');
$r = $c->get("/items/edit.php?id=$ram");
T::check($r->status === 200 && !$r->has('name="item_code"') && !$r->has('name="capital_price"') && !$r->has('name="opening_qty"') && $r->has('Item codes are permanent.')
    && $r->has('value="Kingston 8GB DDR4 RAM"'), 'B6 the edit form shows the code read-only and has no price or quantity fields');
$before = $root->query("SELECT item_code, quantity, capital_price, retail_price FROM inventory_items WHERE id = $ram")->fetch();
$r = $c->post("/items/edit.php?id=$ram", ['_csrf' => $tok, 'name' => 'Kingston 8GB DDR4 Desktop RAM', 'subcategory_id' => (string) $RAM, 'brand' => 'Kingston',
    'model_number' => 'KVR26N19S8/8', 'unit' => 'pc', 'low_stock_level' => '', 'description' => 'Edited', 'specifications' => "DDR4 2666MHz\n8GB", 'compatibility_notes' => '',
    'item_code' => 'HACK-1', 'capital_price' => '1', 'retail_price' => '1', 'quantity' => '999', 'opening_qty' => '999', 'id' => '1']);
$after = $root->query("SELECT item_code, quantity, capital_price, retail_price, name, description FROM inventory_items WHERE id = $ram")->fetch();
T::check($r->status === 303 && $after['name'] === 'Kingston 8GB DDR4 Desktop RAM' && $after['description'] === 'Edited'
    && [$after['item_code'], $after['quantity'], $after['capital_price'], $after['retail_price']] === array_values($before)
    && $count('price_history', 'item_id = ?', [$ram]) === 1 && $count('stock_movements', 'item_id = ?', [$ram]) === 1,
    'B6 saved; code, quantity and prices unchanged even when the request tries to send them; no history written');
$r = $c->post("/items/edit.php?id=$ram", ['_csrf' => $tok, 'name' => '', 'subcategory_id' => (string) $RAM, 'unit' => 'pc']);
T::check($r->status === 422 && $r->has('Name is required.') && $r->has('The changes were not saved.'), 'edit errors: 422 with messages');
$r = $c->post("/items/edit.php?id=$ram", ['_csrf' => $tok, 'name' => 'Crucial 500GB NVMe SSD', 'subcategory_id' => (string) $SSD, 'unit' => 'pc']);
T::check($r->status === 422 && $r->has('This item already exists: PC-00002'), 'editing into an exact duplicate of another item: refused');

// ------------------------------------------------------------------------------------------------------------
T::section('V8 B7 archive and restore, B8 delete');
$r = $c->get("/items/archive.php?id=$ram");
T::check($r->status === 200 && $r->has('It still has 3 pc in stock.') && $r->has('Delete it instead') && !$r->has('Archive this item'),
    'B7 archive page of an item with stock: explains why not, offers delete (only opening stock)');
$r = $c->post('/items/archive.php', ['_csrf' => $tok, 'id' => (string) $ram]);
$p = $follow($c, $r);
T::check($r->status === 303 && $p->has('Not archived: It still has 3 pc in stock.') && (int) $one('SELECT is_archived FROM inventory_items WHERE id = ?', [$ram]) === 0, 'B7 archiving it anyway: refused');
$r = $c->get("/items/archive.php?id=$ssd");
T::check($r->status === 200 && $r->has('Archive this item'), 'archive page of an item with quantity 0: confirmation');
$r = $c->post('/items/archive.php', ['_csrf' => $tok, 'id' => (string) $ssd]);
$p = $follow($c, $r);
T::check($r->status === 303 && $p->has('was archived') && $p->has('This item was archived on') && $p->has('Restore') && !$p->has("items/edit.php?id=$ssd\""),
    'B7 archived: the item page says so, offers Restore, no Edit');
T::check(!$c->get('/items/index.php')->has('Crucial 500GB') && $c->get('/items/index.php?archived=archived')->has('Crucial 500GB'), 'B7 hidden from the list; shown under "Archived items"');
$r = $c->get("/items/edit.php?id=$ssd");
T::check($r->status === 303 && str_ends_with($r->location(), "/items/view.php?id=$ssd"), 'the edit page of an archived item sends back to its page');
$r = $c->post('/items/create.php', $fields(['name' => 'crucial 500gb nvme ssd', 'subcategory_id' => (string) $SSD]));
T::check($r->status === 422 && $r->has('It is archived — restore it instead of adding it again.') && $r->has('Restore the archived item'), 'B3a adding it again: refused, with a Restore button');
$r = $c->get("/items/restore.php?id=$ssd");
T::check($r->status === 303 && (int) $one('SELECT is_archived FROM inventory_items WHERE id = ?', [$ssd]) === 1, 'opening restore.php in the browser changes nothing');
$r = $c->post('/items/restore.php', ['_csrf' => $tok, 'id' => (string) $ssd]);
$p = $follow($c, $r);
T::check($p->has('was restored') && (int) $one('SELECT is_archived FROM inventory_items WHERE id = ?', [$ssd]) === 0 && $c->get('/items/index.php')->has('Crucial 500GB'), 'B7 restored: back in the list');
$r = $c->get("/items/delete.php?id=$ram");
T::check($r->status === 200 && $r->has('added by mistake') && $r->has('its opening stock of 3 pc') && $r->has('stays reserved'), 'B8 delete page: what will be removed; the code stays reserved');
$r = $c->post('/items/delete.php', ['_csrf' => $tok, 'id' => (string) $ram]);
$p = $follow($c, $r);
T::check($r->status === 303 && str_ends_with($r->location(), '/items/index.php') && $p->has('was deleted. Its code PC-00001 stays reserved')
    && $count('inventory_items', 'id = ?', [$ram]) === 0 && $count('stock_movements', 'item_id = ?', [$ram]) === 0 && $count('item_codes', "code = 'PC-00001'") === 1,
    'B8 deleted with its opening stock; the code stays reserved');
$r = $c->post('/items/create.php', $fields(['name' => 'New RAM', 'subcategory_id' => (string) $RAM, 'item_code' => ' pc-00001 ']));
T::check($r->status === 422 && $r->has('Code PC-00001 was already used for &quot;Kingston 8GB DDR4 RAM&quot; (since deleted).'), 'B3e its code is refused, naming the item that first used it (its name when created)');
$root->prepare("INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, unit_price, movement_date, user_id)
                VALUES (?, 'stock_out', 'sold', -2, 2, 0, '900.00', '1500.00', CURDATE(), (SELECT id FROM users))")->execute([$lcd]);
$root->prepare('UPDATE inventory_items SET quantity = 0 WHERE id = ?')->execute([$lcd]);
$r = $c->get("/items/delete.php?id=$lcd");
T::check($r->status === 200 && $r->has('This item cannot be deleted. It has 1 stock movement besides its opening stock.') && $r->has('Archive it instead') && !$r->has('Delete permanently'),
    'B8 an item with other movements: delete refused, archive offered');
$r = $c->post('/items/delete.php', ['_csrf' => $tok, 'id' => (string) $lcd]);
T::check($follow($c, $r)->has('Not deleted: This item cannot be deleted.') && $count('inventory_items', 'id = ?', [$lcd]) === 1, 'B8 deleting it anyway: refused, nothing removed');
T::check(!$c->get("/items/view.php?id=$lcd")->has("items/delete.php?id=$lcd"), 'its page has no Delete button');

// ------------------------------------------------------------------------------------------------------------
T::section('V9 categories (C1-C4)');
$r = $c->get('/categories/index.php');
T::check($r->status === 200 && $r->has('Cellphone Replacement Parts') && $r->has('>CCTV<') && $r->has('Phone compatibility') && $r->has('Specifications')
    && $r->has('LCD / Display') && $r->has('Next automatic code') && substr_count($r->body, '<details') === 4, 'the four main categories with codes, detail types and subcategories');
$r = $c->post('/categories/category-edit.php', ['_csrf' => $tok, 'name' => 'Tools', 'code' => '1A', 'detail_type' => 'other', 'sort_order' => 'x']);
T::check($r->status === 422 && $r->has('Code must be 2 to 6 letters A–Z') && $r->has('Choose a detail type.') && $r->has('Order must be a whole number'), 'invalid code, detail type and order: 422');
$r = $c->post('/categories/category-edit.php', ['_csrf' => $tok, 'name' => 'cctv equipment and accessories', 'code' => 'CC', 'detail_type' => 'specifications']);
T::check($r->status === 422 && $r->has('A main category with this name already exists.'), 'a duplicate name (other capitals): refused');
$r = $c->post('/categories/category-edit.php', ['_csrf' => $tok, 'name' => 'Repair Tools', 'code' => 'tl', 'detail_type' => 'specifications', 'description' => 'Tools', 'sort_order' => '5', 'is_active' => '1']);
$tl = (int) $one("SELECT id FROM categories WHERE code = 'TL'");
T::check($r->status === 303 && $tl > 0 && str_ends_with($r->location(), "/categories/subcategory-edit.php?category=$tl"), 'C1 added (code tl saved as TL); next: add its subcategories');
$r = $c->post("/categories/subcategory-edit.php?category=$tl", ['_csrf' => $tok, 'category_id' => (string) $tl, 'name' => 'Soldering', 'sort_order' => '1', 'is_active' => '1']);
T::check($r->status === 303 && $count('subcategories', 'category_id = ? AND name = ?', [$tl, 'Soldering']) === 1, 'C2 subcategory added');
$r = $c->post("/categories/subcategory-edit.php?category=$tl", ['_csrf' => $tok, 'category_id' => (string) $tl, 'name' => 'SOLDERING']);
T::check($r->status === 422 && $r->has('This main category already has a subcategory with this name.'), 'C2 the same name in the same category: refused');
$r = $c->post('/categories/subcategory-edit.php', ['_csrf' => $tok, 'category_id' => (string) $one("SELECT id FROM categories WHERE code = 'PC'"), 'name' => 'Soldering']);
T::check($r->status === 303, 'C2 the same name in another category: allowed');
$solder = $sub('TL', 'Soldering');
$r = $c->get('/items/create.php');
T::check($r->has('<optgroup label="Repair Tools"') && $r->has('data-next-code="TL-00001"'), 'C1 the new category appears in the item form');
$r = $c->post('/items/create.php', $fields(['name' => 'Soldering iron 60W', 'subcategory_id' => (string) $solder, 'opening_qty' => '2', 'specifications' => '60W']));
T::check($r->status === 303 && $one('SELECT item_code FROM inventory_items WHERE name = ?', ['Soldering iron 60W']) === 'TL-00001', 'C4 a new item in it gets the code TL-00001');
$r = $c->get("/categories/category-edit.php?id=$tl");
T::check($r->status === 200 && $r->has('readonly') && $r->has('Fixed: this category has items'), 'its code is shown fixed once it has items');
$r = $c->post("/categories/category-edit.php?id=$tl", ['_csrf' => $tok, 'name' => 'Repair Tools', 'code' => 'RT', 'detail_type' => 'phone_compatibility', 'is_active' => '1']);
T::check($r->status === 422 && $r->has('The code cannot change while the category has items'), 'changing the code anyway: refused');
$r = $c->post("/categories/category-edit.php?id=$tl", ['_csrf' => $tok, 'name' => 'Repair Tools', 'code' => 'TL', 'detail_type' => 'phone_compatibility', 'is_active' => '1']);
T::check($r->status === 422 && $r->has('The detail type cannot change to phone compatibility: 1 item has specifications'), 'changing the detail type while items have specifications: refused');
$r = $c->get("/categories/delete.php?subcategory=$solder");
T::check($r->status === 200 && $r->has('Move the items to') && $r->has('Move all items') && !$r->has('Delete permanently'), 'C3 a used subcategory: delete page offers to move its items first');
$r = $c->post('/categories/delete.php', ['_csrf' => $tok, 'subcategory' => (string) $solder, 'action' => 'delete']);
T::check($follow($c, $r)->has('It still has 1 item') && $count('subcategories', 'id = ?', [$solder]) === 1, 'C3 deleting it anyway: refused');
$r = $c->post('/categories/delete.php', ['_csrf' => $tok, 'subcategory' => (string) $solder, 'action' => 'move', 'target_id' => '']);
T::check($r->status === 422 && $r->has('Choose a subcategory to move the items to.'), 'moving without a target: 422');
$hand = $c->post("/categories/subcategory-edit.php?category=$tl", ['_csrf' => $tok, 'category_id' => (string) $tl, 'name' => 'Hand Tools', 'is_active' => '1']);
$r = $c->post('/categories/delete.php', ['_csrf' => $tok, 'subcategory' => (string) $solder, 'action' => 'move', 'target_id' => (string) $sub('TL', 'Hand Tools')]);
$p = $follow($c, $r);
T::check($p->has('1 item was moved to Repair Tools › Hand Tools.') && $p->has('Delete permanently'), 'C3 items moved; now it can be deleted');
$r = $c->post('/categories/delete.php', ['_csrf' => $tok, 'subcategory' => (string) $solder, 'action' => 'delete']);
T::check($r->status === 303 && $count('subcategories', 'id = ?', [$solder]) === 0, 'C3 the empty subcategory is deleted');
$r = $c->get("/categories/delete.php?category=$tl");
T::check($r->has('This main category still has items.') && !$r->has('Delete permanently'), 'a main category with items cannot be deleted');
$c->post('/categories/category-edit.php', ['_csrf' => $tok, 'name' => 'Empty', 'code' => 'EM', 'detail_type' => 'specifications', 'is_active' => '1']);
$em = (int) $one("SELECT id FROM categories WHERE code = 'EM'");
$c->post("/categories/subcategory-edit.php?category=$em", ['_csrf' => $tok, 'category_id' => (string) $em, 'name' => 'Nothing', 'is_active' => '1']);
$r = $c->post('/categories/delete.php', ['_csrf' => $tok, 'category' => (string) $em, 'action' => 'delete']);
T::check($r->status === 303 && $count('categories', 'id = ?', [$em]) === 0 && $count('subcategories', 'category_id = ?', [$em]) === 0, 'an empty main category is deleted with its empty subcategories');
foreach (['/categories/category-edit.php?id=999', '/categories/subcategory-edit.php?id=999', '/categories/delete.php?subcategory=999', '/categories/delete.php'] as $p) {
    T::check($c->get($p)->status === 404, "$p: 404");
}

// ------------------------------------------------------------------------------------------------------------
T::section('V10 the live similar-items endpoint, menu and dashboard links');
$j = json_decode($c->get('/items/api-similar.php?name=iphone11+lcd+incell&subcategory_id=' . $LCD)->body, true);
T::check(count($j['similar'] ?? []) === 2 && $j['similar'][0]['why'] === 'same name' && str_starts_with($j['similar'][0]['url'], '/rencille/items/view.php?id='),
    'similar items for "iphone11 lcd incell": both iPhone 11 LCD (Incell) items, with links', json_encode($j));
$j = json_decode($c->get("/items/api-similar.php?name=iPhone+11+LCD+(Incell)&subcategory_id=$LCD&exclude=$lcd")->body, true);
T::check(!in_array($lcd, array_column($j['similar'], 'id'), true), 'exclude= leaves out the item being edited');
$r = $c->get('/items/api-similar.php?name[]=x&brand[]=y&subcategory_id[]=1');
T::check($r->status === 200 && json_decode($r->body, true) === ['similar' => []], 'malformed parameters: an empty answer, no error');
$r = $c->get('/index.php');
T::check($r->has('href="/rencille/items/create.php"><i class="bi bi-plus-square" aria-hidden="true"></i> Add item</a>') && $r->has('href="/rencille/items/index.php"')
    && $r->has('href="/rencille/categories/index.php"') && $r->has('action="/rencille/items/index.php"') && $r->has('items/view.php?id='),
    'dashboard: Add item works; sidebar links to All Items and Categories; the top-bar search opens the item list; list entries link to items');

// ------------------------------------------------------------------------------------------------------------
T::section('V11 page times with 10,000 items and 100,000 stock movements (docs/PLAN.md Section 3: under 1 second)');
$t0 = microtime(true);
$uid = (int) $one('SELECT id FROM users');
$subs = $root->query('SELECT id FROM subcategories WHERE is_active = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$root->exec('CREATE TEMPORARY TABLE perf_subs (n INT PRIMARY KEY, sid INT UNSIGNED NOT NULL)');
foreach ($subs as $k => $sid) {
    $root->exec('INSERT INTO perf_subs VALUES (' . (int) $k . ', ' . (int) $sid . ')');
}
$ns = count($subs);
$root->exec("INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, brand, model_number, capital_price, retail_price, quantity, low_stock_level, specifications)
             SELECT CONCAT('PF-', LPAD(seq, 5, '0')), CONCAT('Perf item ', seq), CONCAT('perfitem', seq), SHA2(CONCAT('perf|', seq), 256),
                    (SELECT sid FROM perf_subs WHERE n = seq % $ns), ELT(1 + seq % 4, 'Samsung', 'Kingston', 'Hikvision', NULL), CONCAT('M-', seq % 500),
                    100 + seq % 900, 150 + seq % 1200, 14, IF(seq % 3 = 0, 20, NULL), IF(seq % 2 = 0, CONCAT('Spec line ', seq, '\\nDDR4'), NULL)
               FROM seq_1_to_10000");
$root->exec("INSERT INTO price_history (item_id, new_capital_price, new_retail_price, source, user_id)
             SELECT id, capital_price, retail_price, 'initial', $uid FROM inventory_items WHERE item_code LIKE 'PF-%'");
$root->exec("INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, movement_date, user_id)
             SELECT i.id, IF(s.seq = 1, 'opening', 'stock_in'), IF(s.seq = 1, 'initial_stock', 'purchase'), IF(s.seq = 1, 5, 1),
                    IF(s.seq = 1, 0, 3 + s.seq), IF(s.seq = 1, 5, 4 + s.seq), i.capital_price, CURDATE() - INTERVAL (10 - s.seq) DAY, $uid
               FROM inventory_items i JOIN seq_1_to_10 s WHERE i.item_code LIKE 'PF-%'");
$nItems = $count('inventory_items');
$nMoves = $count('stock_movements');
printf("timing: test data added in %.1f s: %d items, %d stock movements, %d price rows\n", microtime(true) - $t0, $nItems, $nMoves, $count('price_history'));
T::check($nItems >= 10000 && $nMoves >= 100000, "at least 10,000 items ($nItems) and 100,000 movements ($nMoves)");
$perf = $itemId('Perf item 5000');
$pages = [
    '/items/index.php', '/items/index.php?sort=profit&dir=desc', '/items/index.php?q=perf+item+77', '/items/index.php?q=ddr4&status=low&per_page=100',
    '/items/index.php?archived=all&sort=updated&page=200', "/items/view.php?id=$perf", "/items/edit.php?id=$perf", '/items/create.php',
    '/categories/index.php', '/index.php', "/items/api-similar.php?name=Perf+item+5001&subcategory_id={$subs[0]}", "/items/archive.php?id=$perf", "/items/delete.php?id=$perf",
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
    printf("timing: %-60s %4d ms (median of 3)\n", $p, (int) round($times[1] * 1000));
    T::check($r->status === 200 && $times[1] < 1.0, sprintf('%s: %d ms', $p, (int) round($times[1] * 1000)), (string) $r->status);
}
$r = $c->get('/items/index.php?archived=all&per_page=100');
T::check($r->has('Showing 1–100') && $r->has('aria-label="Item list pages"') && $r->has('Page 2'), 'with 10,000 items the list shows 100 per page with page links');

// ------------------------------------------------------------------------------------------------------------
T::section('V12 nothing else: no PHP errors, no files outside the test folder');
T::check($PHP_ERRORS_IN_PAGES === [], 'no PHP warning or error appeared in any page', implode(', ', array_unique($PHP_ERRORS_IN_PAGES)));
$log = is_file("$TDIR/php-errors.log") ? (string) file_get_contents("$TDIR/php-errors.log") : '';
$entries = preg_split('/\R(?=\[)/', trim($log), -1, PREG_SPLIT_NO_EMPTY);
$others = array_values(array_filter($entries, static fn(string $l): bool => !str_contains($l, 'RENCILLE: refused a POST without a valid CSRF token')));
T::check($others === [], "the test web server's PHP error log has nothing but the refused CSRF posts", substr(implode("\n", $others), 0, 1500));
T::check(count($entries) === $csrfRefusals, "each refused CSRF post was logged ($csrfRefusals)", (string) count($entries));
T::check(scandir("$PROJECT/storage/sessions") === $sessionsBefore, 'storage/sessions unchanged (test sessions live in the test folder)');

T::done();
