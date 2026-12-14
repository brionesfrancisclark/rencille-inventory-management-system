<?php
declare(strict_types=1);

/*
 * Phase 6, suite H: the pricing pages through a real web server, like a browser uses them (cookies, forms, redirects).
 * tests/phase3-web.sh starts a TEMPORARY Apache on 127.0.0.1:8099 in test mode and runs this.
 * Covers checklist E1-E6 through the pages (docs/PLAN.md Section 13; "done when: dashboard totals equal hand
 * calculations on test data"), Change price (M7) with its preview, errors, stale forms and archived items, the Price
 * History page (M12) with its filters, pages and print header (D10), the item page's Price history tab, login and CSRF
 * protection of the new pages, escaping, bad parameters, and page times with 10,000 items and 100,000 price rows.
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
$prices = static fn(int $id): array => array_values($root->query("SELECT capital_price, retail_price FROM inventory_items WHERE id = $id")->fetch() ?: []);
$csrfRefusals = 0;
$sessionsBefore = scandir("$PROJECT/storage/sessions");
$MINUS = "\u{2212}";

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
$c = new Client($BASE);
$c->post('/login.php', ['_csrf' => $c->get('/login.php')->token(), 'username' => 'owner', 'password' => test_password()]);
$tok = $c->get('/index.php')->token();
T::check(strlen($tok) === 64, 'logged in as the owner');
// Location headers may end in "#pane-prices": the fragment stays in the browser, it is not part of the request.
$follow = static fn(Client $cl, Resp $r): Resp => $cl->get((string) preg_replace('/#.*$/', '', substr($r->location(), strlen($PATH))));
$LCD = $sub('CP', 'LCD / Display');
$BAT = $sub('CP', 'Battery');
$RAM = $sub('PC', 'RAM');
$SSD = $sub('PC', 'SSD / HDD');
// the form as the page sends it: the shown prices go back in the hidden fields
$priceForm = static function (int $id, array $f) use ($prices, $tok): array {
    [$cap, $ret] = $prices($id);
    return $f + ['_csrf' => $tok, 'id' => (string) $id, 'capital_price' => $cap, 'retail_price' => $ret, 'note' => '', 'seen_capital' => $cap, 'seen_retail' => $ret];
};
$section = static function (string $html, string $id): string {   // the part of a page from an element's id on
    $p = strpos($html, 'id="' . $id . '"');
    return $p === false ? '' : substr($html, $p);
};

// ------------------------------------------------------------------------------------------------------------
T::section('H1 every new page needs a login');
$anon = new Client($BASE);
foreach (['/items/price.php?id=1', '/prices/history.php', '/prices/history.php?item=1&source=manual'] as $p) {
    $r = $anon->get($p);
    T::check($r->status === 303 && str_ends_with($r->location(), '/login.php') && !$r->has('<table') && !$r->has('<form method="post" action="/rencille/items/price.php'),
        "$p: to the login page, nothing shown", "$r->status {$r->location()}");
}
$r = $anon->post('/items/price.php', ['_csrf' => $anon->get('/login.php')->token(), 'id' => '1', 'capital_price' => '1', 'retail_price' => '2', 'seen_capital' => '1', 'seen_retail' => '1']);
T::check($r->status === 303 && str_ends_with($r->location(), '/login.php'), 'POST Change price with a valid form token but no login: to the login page');
T::check($count('price_history') === 0, 'nothing was written');

// ------------------------------------------------------------------------------------------------------------
T::section('H2 checklist E3 through the pages: dashboard and item list totals equal the hand calculation');
// By hand: A 3 × 1,231.25 / 1,900.00; B 7 × 0.10 / 0.30; C 12 × 850.50 / 799.99 (below capital); Z archived.
//   capital 13,900.45   retail value 15,301.98   potential profit 1,401.53   units 22   items 3
$A = $addItem(['name' => 'E3 LCD iPhone 11', 'subcategory_id' => (string) $LCD, 'capital_price' => '1231.25', 'retail_price' => '1900', 'opening_qty' => '3']);
$B = $addItem(['name' => 'E3 Screw set', 'subcategory_id' => (string) $BAT, 'capital_price' => '0.10', 'retail_price' => '0.30', 'opening_qty' => '7']);
$C = $addItem(['name' => 'E3 DDR4 8GB', 'subcategory_id' => (string) $RAM, 'capital_price' => '850.50', 'retail_price' => '799.99', 'opening_qty' => '12']);
$Z = $addItem(['name' => 'E3 archived SSD', 'subcategory_id' => (string) $SSD, 'capital_price' => '5000', 'retail_price' => '9000']);
$itemsSvc->archive($Z['id']);
$r = $c->get('/index.php');
$money = substr($r->body, (int) strpos($r->body, 'aria-label="Money summary"'), 3000);
T::check($r->status === 200 && str_contains($money, '<div class="stat-value">₱13,900.45</div>') && str_contains($money, '<div class="stat-value">₱15,301.98</div>')
    && str_contains($money, '<div class="stat-value">₱1,401.53</div>') && !str_contains($money, 'stat-negative'),
    'dashboard: inventory capital ₱13,900.45, retail value ₱15,301.98, potential profit ₱1,401.53 (the hand totals)');
T::check(preg_match('#Active items</div>\s*<div class="stat-value">3</div>#', $r->body) === 1 && preg_match('#Units in stock</div>\s*<div class="stat-value">22</div>#', $r->body) === 1,
    'dashboard: 3 active items, 22 units (the archived item is left out)');
$r = $c->get('/items/index.php');
$foot = substr($r->body, (int) strpos($r->body, '<tfoot>'), 2500);
T::check(str_contains($foot, '22 units') && str_contains($foot, '₱13,900.45') && str_contains($foot, '₱15,301.98') && str_contains($foot, '₱1,401.53') && !str_contains($foot, 'money-negative'),
    'item list footer: 22 units, ₱13,900.45, ₱15,301.98, ₱1,401.53');
$r = $c->get('/items/index.php?category=' . $catId('PC'));
$foot = substr($r->body, (int) strpos($r->body, '<tfoot>'), 2500);
T::check(str_contains($foot, '₱10,206.00') && str_contains($foot, '₱9,599.88') && str_contains($foot, "{$MINUS}₱606.12") && substr_count($foot, 'money-negative') === 2,
    'filtered to Computer parts: potential profit −₱606.12, shown red (also in the phone-width note)');
T::check(preg_match('#money-negative">' . preg_quote("{$MINUS}₱50.51", '#') . '</td>#u', $r->body) === 1, 'item C\'s profit per unit −₱50.51 is red in the list');

// ------------------------------------------------------------------------------------------------------------
T::section('H3 the Change price page (M7): current prices filled in, before-and-after figures, no Phase 6 placeholder');
$W = $addItem(['name' => 'Workflow LCD', 'subcategory_id' => (string) $LCD, 'capital_price' => '1,231.25', 'retail_price' => '1800', 'opening_qty' => '8']);
$r = $c->get('/items/view.php?id=' . $W['id']);
T::check($r->has('href="/rencille/items/price.php?id=' . $W['id'] . '"') && $r->has('> Change price</a>') && !$r->has('Phase 6') && !$r->has('Arrives in Phase 6'),
    'the item page\'s Change price button opens the form; "Phase 6" appears nowhere');
$r = $c->get('/items/price.php?id=' . $W['id']);
T::check($r->status === 200 && $r->has('<h1 class="page-title">Change price</h1>') && $r->has($W['item_code'] . ' · Workflow LCD') && $r->has('js/price-form.js'),
    'the page: title, item code and name, its script');
T::check($r->has('name="capital_price" value="1231.25"') && $r->has('name="retail_price" value="1800.00"') && $r->has('name="seen_capital" value="1231.25"')
    && $r->has('name="seen_retail" value="1800.00"') && $r->has('maxlength="255"') && $r->has('data-current-capital="123125"') && $r->has('data-qty="8"'),
    'both prices filled in with the current ones; the shown prices in hidden fields; note up to 255 characters');
T::check($r->has('Now ₱1,231.25.') && $r->has('Now ₱1,800.00.') && $r->has('<output id="new-profit" data-new="profit" aria-live="polite">₱568.75</output>')
    && $r->has('Both prices are the same as now') && preg_match('#data-loss-warning hidden#', $r->body) === 1,
    'before and after: profit ₱568.75 now; "same as now" hint; no loss warning');
T::check($r->has('Potential profit <span class="cell-note">of the 8 pc on hand</span>') && $r->has('₱4,550.00'), 'the potential profit of the 8 on hand: ₱4,550.00');
T::check($r->has('name="preview" value="1"') && $r->has('Save new prices') && $r->has('href="/rencille/items/view.php?id=' . $W['id'] . '">Cancel</a>'), 'Save, Preview (for browsers without JavaScript) and Cancel');
$r = $c->get('/items/edit.php?id=' . $W['id']);
T::check($r->has('Prices change with <a href="/rencille/items/price.php?id=' . $W['id'] . '"><strong>Change price</strong></a>') && !$r->has('Phase 6'), 'Edit Item points to Change price (no "Phase 6")');
$r = $c->get('/index.php');
T::check($r->has('href="/rencille/prices/history.php"') && !preg_match('#Price History</span>\s*<span class="soon#', $r->body), 'the sidebar\'s Price History entry is a link now');

// The largest amounts the forms accept: the stock total has more digits than a unit price (found by suite Y while
// building Phase 6: the page must read the sign of such a total from its text).
$X = $addItem(['name' => 'Extreme item', 'subcategory_id' => (string) $SSD, 'capital_price' => '9,999,999,999.99', 'retail_price' => '0.01', 'opening_qty' => '999999']);
$r = $c->get('/items/price.php?id=' . $X['id']);
T::check($r->status === 200 && $r->has("{$MINUS}₱9,999,989,999,980,000.02") && $r->has('money-negative">' . "{$MINUS}₱9,999,989,999,980,000.02"),
    'an item with 999,999 units at ₱9,999,999,999.99 capital and ₱0.01 retail: the page shows the stock loss −₱9,999,989,999,980,000.02 in red', (string) $r->status);
$itemsSvc->delete($X['id']);

// ------------------------------------------------------------------------------------------------------------
T::section('H4 bad addresses: not found, never an error page');
foreach (['/items/price.php', '/items/price.php?id=0', '/items/price.php?id=abc', '/items/price.php?id[]=1', '/items/price.php?id=99999999', '/items/price.php?id=1e3', '/items/price.php?id=-1'] as $p) {
    $r = $c->get($p);
    T::check($r->status === 404 && $r->has('Item not found'), "$p: 404 Item not found", (string) $r->status);
}
$r = $c->post('/items/price.php', ['_csrf' => $tok, 'id' => '99999999', 'capital_price' => '1', 'retail_price' => '2', 'seen_capital' => '1', 'seen_retail' => '1']);
T::check($r->status === 404 && $count('price_history', "source = 'manual'") === 0, 'POST for an item that does not exist: 404, nothing written');

// ------------------------------------------------------------------------------------------------------------
T::section('H5 checklist E4 through the form: retail ₱1,800 → ₱1,900, profit ₱668.75 (the "Change price" workflow)');
$note = '<b>Supplier</b> raised & "fixed" price';
$r = $c->post('/items/price.php', $priceForm($W['id'], ['retail_price' => '1,900', 'note' => $note]));
T::check($r->status === 303 && str_ends_with($r->location(), '/items/view.php?id=' . $W['id'] . '#pane-prices'), 'saved: back to the item page, at its Price history', "$r->status {$r->location()}");
$h = $root->query("SELECT * FROM price_history WHERE item_id = {$W['id']} AND source = 'manual'")->fetch();
T::check($prices($W['id']) === ['1231.25', '1900.00'] && $h !== false && $h['old_retail_price'] === '1800.00' && $h['new_retail_price'] === '1900.00'
    && $h['old_capital_price'] === '1231.25' && $h['new_capital_price'] === '1231.25' && $h['notes'] === $note && (int) $h['user_id'] === $uid,
    'the database: retail 1900.00; one "manual" row 1800.00 → 1900.00 with the note as typed and the owner');
$r = $follow($c, $r);
T::check($r->has('New prices of ' . $W['item_code'] . ' &quot;Workflow LCD&quot; saved: capital ₱1,231.25 (unchanged), retail ₱1,800.00 → ₱1,900.00; profit per unit ₱668.75. Recorded in the price history.'),
    'the success message names old → new and the new profit ₱668.75');
$tab = $section($r->body, 'pane-prices');
T::check(str_contains($r->body, 'Price history <span class="badge text-bg-secondary">2</span>') && str_contains($tab, '<span class="price-old">₱1,800.00</span> <i class="bi bi-arrow-right" aria-hidden="true"></i><span class="visually-hidden"> to</span> <span class="price-new">₱1,900.00</span>')
    && str_contains($tab, '<span class="price-old">₱568.75</span>') && str_contains($tab, '<span class="price-new">₱668.75</span>'),
    'the item\'s Price history tab: 2 rows; retail ₱1,800.00 → ₱1,900.00, profit ₱568.75 → ₱668.75');
T::check(str_contains($tab, e($note)) && !str_contains($r->body, '<b>Supplier</b>'), 'the note is shown as text (escaped), never as HTML');
T::check(str_contains($tab, 'Full price history of this item') && str_contains($tab, 'href="/rencille/prices/history.php?item=' . $W['id'] . '"') && str_contains($tab, '2 price rows.'),
    'the tab links to the full history of this item');
T::check(preg_match('#Profit per unit</div>\s*<div class="stat-value">₱668.75</div>#', $r->body) === 1, 'the item\'s Profit per unit card: ₱668.75');

// ------------------------------------------------------------------------------------------------------------
T::section('H6 checklist E5 through the form: no change is refused');
$n = $count('price_history');
$r = $c->post('/items/price.php', $priceForm($W['id'], ['capital_price' => '1,231.25', 'retail_price' => '₱1900']));
T::check($r->status === 422 && $r->has('Nothing changed: the new prices are the same as the current ones.') && $count('price_history') === $n,
    'the same prices (written differently): 422 "Nothing changed", nothing written', (string) $r->status);

// ------------------------------------------------------------------------------------------------------------
T::section('H7 invalid input: 422, a message at each field, the typed text kept (escaped), nothing written');
$r = $c->post('/items/price.php', $priceForm($W['id'], ['capital_price' => '-5', 'retail_price' => '1,50', 'note' => str_repeat('x', 256)]));
T::check($r->status === 422 && $r->has('The new prices were not saved. Please correct the fields marked in red.') && $r->has('New capital price cannot be negative.')
    && $r->has('New retail price has a misplaced comma') && $r->has('Note must be at most 255 characters.'), '422 with the three messages', (string) $r->status);
T::check($r->has('id="capital_price" name="capital_price" value="-5"') && $r->has('aria-invalid="true" aria-describedby="capital_price-error"') && $r->has('value="1,50"'),
    'the fields keep what was typed and are marked invalid');
$r = $c->post('/items/price.php', $priceForm($W['id'], ['retail_price' => '"><script>alert(1)</script>']));
T::check($r->status === 422 && !$r->has('<script>alert(1)</script>') && $r->has('value="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"'), 'typed HTML comes back escaped, never as HTML');
$r = $c->post('/items/price.php', ['_csrf' => $tok, 'id' => (string) $W['id'], 'capital_price' => ['1'], 'retail_price' => '1900', 'seen_capital' => '1231.25', 'seen_retail' => '1900.00']);
T::check($r->status === 422 && $r->has('New capital price is not a valid amount.'), 'an array instead of a price: a message, no error page');
$r = $c->post('/items/price.php', ['_csrf' => $tok, 'id' => (string) $W['id'], 'capital_price' => '1300', 'retail_price' => '2000']);
T::check($r->status === 422 && $r->has('This form was incomplete, so nothing was saved.') && $r->has('name="seen_capital" value="1231.25"'),
    'the hidden "shown prices" missing: refused, the form comes back with the current prices');
T::check($count('price_history') === $n && $prices($W['id']) === ['1231.25', '1900.00'], 'nothing was written');

// ------------------------------------------------------------------------------------------------------------
T::section('H8 a form opened before another change: refused, shown again with the new prices');
$stale = $priceForm($W['id'], ['capital_price' => '1300', 'retail_price' => '2100']);   // the form as opened now
$c->post('/items/price.php', $priceForm($W['id'], ['capital_price' => '1250']));         // meanwhile, another change
$n = $count('price_history');
$r = $c->post('/items/price.php', $stale);
T::check($r->status === 422 && $r->has('The prices of this item were changed after this form was opened: they are now capital ₱1,250.00 and retail ₱1,900.00. Nothing was saved.')
    && $count('price_history') === $n && $prices($W['id']) === ['1250.00', '1900.00'], 'the old form is refused; the newer change is kept', (string) $r->status);
T::check($r->has('name="seen_capital" value="1250.00"') && $r->has('name="capital_price" value="1300"') && $r->has('Now ₱1,250.00.'),
    'the form shows the current prices and keeps the typed new ones');
$r = $c->post('/items/price.php', $priceForm($W['id'], ['capital_price' => '1300', 'retail_price' => '2100']));
T::check($r->status === 303 && $prices($W['id']) === ['1300.00', '2100.00'], 'saved again after checking: accepted');

// ------------------------------------------------------------------------------------------------------------
T::section('H9 checklist E2: retail below capital — warning before saving (Preview) and after; profit red and negative');
$E = $addItem(['name' => 'E2 Battery A12', 'subcategory_id' => (string) $BAT, 'capital_price' => '1200', 'retail_price' => '1800', 'opening_qty' => '5']);
$r = $c->get('/items/view.php?id=' . $E['id']);
T::check(preg_match('#Profit per unit</div>\s*<div class="stat-value">₱600.00</div>#', $r->body) === 1, 'checklist E1 on the item page: capital ₱1,200, retail ₱1,800 → Profit per unit ₱600.00');
$n = $count('price_history');
$r = $c->post('/items/price.php', $priceForm($E['id'], ['retail_price' => '1150', 'preview' => '1']));
T::check($r->status === 200 && $r->has('Preview only — nothing was saved yet.') && $count('price_history') === $n && $prices($E['id']) === ['1200.00', '1800.00'],
    'Preview: 200, says nothing was saved; nothing was saved', (string) $r->status);
T::check($r->has('data-new-cell="profit"><output id="new-profit" data-new="profit" aria-live="polite">' . "{$MINUS}₱50.00</output>") && $r->has('text-end text-nowrap money-negative" data-new-cell="profit"')
    && preg_match('#<p class="price-warning mb-1" data-loss-warning>#', $r->body) === 1 && $r->has('Retail price is below capital: this item would be sold at a loss.'),
    'the preview shows the new profit −₱50.00 in red and the loss warning');
T::check($r->has("{$MINUS}₱250.00") && $r->has('<span class="cell-note" data-diff="retail">' . "{$MINUS}₱650.00</span>"), 'and −₱250.00 for the 5 on hand; retail −₱650.00 compared with now');
$r = $c->post('/items/price.php', $priceForm($E['id'], ['retail_price' => '1150', 'note' => 'Clearance']));
T::check($r->status === 303 && $prices($E['id']) === ['1200.00', '1150.00'], 'saved: a price below capital is allowed');
$r = $follow($c, $r);
T::check($r->has('alert alert-warning') && $r->has('Retail is below capital: each unit sells at a loss of ₱50.00.'), 'the message after saving is a warning that names the loss per unit');
T::check(preg_match('#stat-card h-100 stat-negative">\s*<div class="card-body">\s*<div class="stat-icon"><i class="bi bi-graph-up-arrow" aria-hidden="true"></i></div>\s*<div class="stat-label">Profit per unit</div>\s*<div class="stat-value">' . preg_quote("{$MINUS}₱50.00", '#') . '</div>#u', $r->body) === 1
    && $r->has('Retail is below capital'), 'the Profit per unit card is red: −₱50.00');
T::check(str_contains($section($r->body, 'pane-prices'), '<span class="price-new money-negative">' . "{$MINUS}₱50.00</span>"), 'the Price history tab shows the profit after the change red: −₱50.00');
$r = $c->get('/items/index.php?q=E2+Battery');
T::check(preg_match('#money-negative">' . preg_quote("{$MINUS}₱50.00", '#') . '</td>#u', $r->body) === 1, 'the item list shows its profit per unit red: −₱50.00');
// The whole stock below capital: the dashboard's potential profit turns red.
$c->post('/items/price.php', $priceForm($A['id'], ['retail_price' => '0']));
$c->post('/items/price.php', $priceForm($W['id'], ['retail_price' => '0']));
$r = $c->get('/index.php');
$money = substr($r->body, (int) strpos($r->body, 'aria-label="Money summary"'), 3000);
$exp = (string) $one('SELECT SUM(quantity * (retail_price - capital_price)) FROM inventory_items WHERE is_archived = 0');
T::check(str_starts_with($exp, '-') && str_contains($money, 'stat-negative') && str_contains($money, '<div class="stat-value">' . peso($exp) . '</div>')
    && str_contains($money, 'Retail value is below capital: the stock on hand would sell at a loss.'), 'potential profit below zero: the dashboard card is red (' . peso($exp) . ')', $exp);
$c->post('/items/price.php', $priceForm($A['id'], ['retail_price' => '1900']));
$c->post('/items/price.php', $priceForm($W['id'], ['retail_price' => '2100']));

// ------------------------------------------------------------------------------------------------------------
T::section('H10 archived items: no Change price');
$Q = $addItem(['name' => 'Archived RAM', 'subcategory_id' => (string) $RAM, 'capital_price' => '10', 'retail_price' => '20']);
$itemsSvc->archive($Q['id']);
$r = $c->get('/items/price.php?id=' . $Q['id']);
T::check($r->status === 303 && str_ends_with($r->location(), '/items/view.php?id=' . $Q['id']) && $follow($c, $r)->has('Archived items cannot have their prices changed. Restore it first.'),
    'opening Change price of an archived item: back to the item with a message');
$n = $count('price_history');
$r = $c->post('/items/price.php', $priceForm($Q['id'], ['retail_price' => '25']));
T::check($r->status === 303 && $count('price_history') === $n && $prices($Q['id']) === ['10.00', '20.00'], 'saving one anyway: nothing written');
T::check(!$c->get('/items/view.php?id=' . $Q['id'])->has('items/price.php?id='), 'the archived item\'s page has no Change price button');

// ------------------------------------------------------------------------------------------------------------
T::section('H11 the Price History page (M12): every row, newest first, filters, print header');
$r = $c->get('/prices/history.php');
$total = $count('price_history');
T::check($r->status === 200 && $r->has('<h1 class="page-title">Price History</h1>') && $r->has('aria-current="page"') && $r->has('href="/rencille/prices/history.php"')
    && preg_match('#' . number_format($total) . ' price rows\s*</h2>#', $r->body) === 1, "200; the menu entry is marked current; all $total rows counted");
T::check($r->has('data-print') && $r->has('class="btn btn-outline-primary js-only" hidden data-print') && $r->has('print-header d-none d-print-block')
    && $r->has('<p class="print-business">RENCILLE COMPUTER AND CELLPHONE REPAIR</p>') && $r->has('Filters: none (all price changes)') && $r->has('Printed ' . date('M j, Y')),
    'a Print button (with JavaScript) and a print-only header: business name, filters, print date (D10)');
$tbody = substr($r->body, (int) strpos($r->body, '<tbody>'));
$posA = strpos($tbody, 'E3 LCD iPhone 11');
$posZ = strpos($tbody, 'E3 archived SSD');
T::check($posA !== false && $posZ !== false && $posA < $posZ && str_contains($tbody, 'Archived</span>') && str_contains($tbody, 'Initial price') && str_contains($tbody, 'Price change'),
    'newest first (the latest change of E3 LCD before the initial row of the archived SSD); archived items marked');
T::check(str_contains($tbody, e($note)) && !str_contains($tbody, '<b>Supplier</b>'), 'notes are escaped');
$nW = $count('price_history', 'item_id = ?', [$W['id']]);   // initial, E4, H8 (two), H9 (loss and back)
$r = $c->get('/prices/history.php?item=' . $W['id']);
T::check($nW === 6 && $r->has("$nW price rows found") && $r->has('Only <span class="code-chip">' . $W['item_code'] . '</span>') && $r->has('Show all items')
    && $r->has('name="item" value="' . $W['id'] . '"') && $r->has('Filters: Item ' . $W['item_code'] . ' Workflow LCD'),
    'from the item page: only this item\'s 6 rows, with a way back to all items; the print header names the item');
$r = $c->get('/prices/history.php?item=99999999');
T::check($r->status === 200 && $r->has('Only item #99999999 — this item does not exist (any more).') && $r->has('0 price rows found'), 'an item that does not exist: an empty list that says so');
$r = $c->get('/prices/history.php?q=workflow');
T::check($r->has("$nW price rows found") && $r->has('value="workflow"'), 'search "workflow": the same 6 rows; the search stays in the box');
$r = $c->get('/prices/history.php?category=' . $catId('PC'));
$tb = substr($r->body, (int) strpos($r->body, '<tbody>'));
T::check(str_contains($tb, 'E3 DDR4 8GB') && str_contains($tb, 'Archived RAM') && !str_contains($tb, 'Workflow LCD') && $r->has('Filters: Category Computer Parts and Hardware'),
    'category filter: only its items\' rows', '');
$r = $c->get('/prices/history.php?subcategory=' . $BAT);
$tb = substr($r->body, (int) strpos($r->body, '<tbody>'));
T::check(str_contains($tb, 'E2 Battery A12') && str_contains($tb, 'E3 Screw set') && !str_contains($tb, 'DDR4') && $r->has('Subcategory Cellphone Replacement Parts › Battery'), 'subcategory filter');
$r = $c->get('/prices/history.php?source=manual');
$nManual = $count('price_history', "source = 'manual'");
T::check($r->has("$nManual price rows found") && !str_contains(substr($r->body, (int) strpos($r->body, '<tbody>')), 'Initial price</span>') && $r->has('Source: Price change'),
    "source \"Price change\": the $nManual manual rows only");
$today = date('Y-m-d');
T::check($c->get("/prices/history.php?from=$today&to=$today")->has(number_format($total) . ' price rows found') && $c->get('/prices/history.php?to=2025-12-31')->has('0 price rows found')
    && $c->get('/prices/history.php?to=2025-12-31')->has('No price changes match these filters.'), 'date range: today has every row; before 2026 none ("no price changes match")');
$r = $c->get('/prices/history.php?from=2026-13-45&to=' . $today . '&source=x&category=abc&page=-3');
T::check($r->status === 200 && $r->has('The From date was not a valid date and was ignored.') && $r->has(number_format($total) . ' price rows'), 'invalid filter values: ignored, the page says which');
$r = $c->get('/prices/history.php?from=' . $today . '&to=2026-01-01');
T::check($r->has('The From date was after the To date, so the two were swapped.') && $r->has('value="2026-01-01"'), 'From after To: swapped, with a note');
foreach (['/prices/history.php?q[]=x', '/prices/history.php?item[]=1&page[]=2', '/prices/history.php?per_page=1000000', '/prices/history.php?q=%00%FF', '/prices/history.php?from[]=1'] as $p) {
    $r = $c->get($p);
    T::check($r->status === 200 && $r->has('<table'), "$p: 200, no error", (string) $r->status);
}

// ------------------------------------------------------------------------------------------------------------
T::section('H12 pages keep the filters; the dashboard links to the full history');
$P = $addItem(['name' => 'Paging part', 'subcategory_id' => (string) $BAT, 'capital_price' => '100', 'retail_price' => '200']);
for ($k = 1; $k <= 30; $k++) {
    $c->post('/items/price.php', $priceForm($P['id'], ['retail_price' => (string) (200 + $k)]));
}
$r = $c->get('/prices/history.php?item=' . $P['id'] . '&source=manual');
T::check($r->has('30 price rows found') && $r->has('Showing 1–25, newest first') && $r->has('href="/rencille/prices/history.php?item=' . $P['id'] . '&amp;source=manual&amp;page=2"'),
    '30 rows: 25 on page 1; the link to page 2 keeps the item and source filters');
$r = $c->get('/prices/history.php?item=' . $P['id'] . '&source=manual&page=2');
T::check($r->has('Showing 26–30, newest first') && $r->has('<span class="price-old">₱200.00</span>'), 'page 2: rows 26–30, down to the first change (₱200.00 → ₱201.00)');
T::check($r->has('page 2 of 2 (rows 26–30)'), 'the print header says which page is printed');
$r = $c->get('/index.php');
T::check($r->has('Full price history</a>') && str_contains($section($r->body, 'prices-title'), '<span class="price-old">₱229.00</span>'), 'the dashboard\'s recent price changes show old → new and link to the full history');
$r = $c->get('/items/view.php?id=' . $P['id']);
T::check($r->has('Price history <span class="badge text-bg-secondary">31</span>') && $r->has('Latest 20 of 31 price rows.'), 'the item page tab shows the latest 20 of 31 rows and the total');

// ------------------------------------------------------------------------------------------------------------
T::section('H13 every new form refuses a POST without the right CSRF token');
foreach (['missing' => null, 'wrong' => str_repeat('0', 64)] as $how => $t) {
    $post = $priceForm($E['id'], ['retail_price' => '1700']);
    unset($post['_csrf']);
    if ($t !== null) {
        $post['_csrf'] = $t;
    }
    $n = $count('price_history');
    $r = $c->post('/items/price.php', $post);
    $csrfRefusals++;
    T::check($r->status === 403 && $r->has('Form expired') && $count('price_history') === $n, "Change price, token $how: 403, nothing written", (string) $r->status);
}

// ------------------------------------------------------------------------------------------------------------
T::section('H14 page times with 10,000 items and 100,000 price rows (docs/PLAN.md Section 3: under 1 second)');
$t0 = microtime(true);
$subs = $root->query('SELECT id FROM subcategories WHERE is_active = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$root->exec('CREATE TEMPORARY TABLE perf_subs (n INT PRIMARY KEY, sid INT UNSIGNED NOT NULL)');
foreach ($subs as $k => $sid) {
    $root->exec('INSERT INTO perf_subs VALUES (' . (int) $k . ', ' . (int) $sid . ')');
}
$ns = count($subs);
$root->exec("INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, brand, capital_price, retail_price, quantity)
             SELECT CONCAT('PF-', LPAD(seq, 5, '0')), CONCAT('Perf item ', seq), CONCAT('perfitem', seq), SHA2(CONCAT('perf|', seq), 256),
                    (SELECT sid FROM perf_subs WHERE n = seq % $ns), ELT(1 + seq % 4, 'Samsung', 'Kingston', 'Hikvision', NULL),
                    100 + seq % 900 + 9, 150 + seq % 1200, 14
               FROM seq_1_to_10000");
// per item: its initial row and 9 changes of the capital price (a chain: each "old" is the previous "new"), spread over 10 days
$root->exec("INSERT INTO price_history (item_id, old_capital_price, new_capital_price, old_retail_price, new_retail_price, source, notes, user_id, changed_at)
             SELECT i.id, IF(s.seq = 1, NULL, i.capital_price - 11 + s.seq), i.capital_price - 10 + s.seq, IF(s.seq = 1, NULL, i.retail_price), i.retail_price,
                    IF(s.seq = 1, 'initial', 'manual'), IF(s.seq % 3 = 0, CONCAT('Supplier price ', s.seq), NULL), $uid, NOW() - INTERVAL (10 - s.seq) DAY - INTERVAL i.id SECOND
               FROM inventory_items i JOIN seq_1_to_10 s WHERE i.item_code LIKE 'PF-%'");
$nItems = $count('inventory_items');
$nPrices = $count('price_history');
printf("timing: test data added in %.1f s: %d items, %d price rows\n", microtime(true) - $t0, $nItems, $nPrices);
T::check($nItems >= 10000 && $nPrices >= 100000, "at least 10,000 items ($nItems) and 100,000 price rows ($nPrices)");
$perf = (int) $one("SELECT id FROM inventory_items WHERE name = 'Perf item 5000'");
$last = (int) ceil($nPrices / 25);
$weekAgo = date('Y-m-d', strtotime('-7 days'));
$pages = [
    '/prices/history.php', "/prices/history.php?page=$last", '/prices/history.php?per_page=100&page=500', '/prices/history.php?q=perf+item+77',
    '/prices/history.php?category=' . $catId('CP'), "/prices/history.php?subcategory={$subs[3]}&source=manual", "/prices/history.php?from=$weekAgo&to=" . date('Y-m-d'),
    "/prices/history.php?source=initial&from=$weekAgo", "/prices/history.php?item=$perf", "/items/view.php?id=$perf", "/items/price.php?id=$perf", '/index.php',
    '/items/index.php', '/items/index.php?sort=profit&dir=desc&per_page=100',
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
// Where the dashboard's time goes: each query of DashboardService::summary(), as the daily account, timed by MariaDB's
// own query profiling. Its "recent price changes" query took 413 ms here before it was rewritten (it sorted the whole
// price history); now no query of the dashboard may take more than 100 ms, and the newest 5 rows must still be listed.
$app->exec('SET profiling = 1, profiling_history_size = 50');
$dash = (new App\Services\DashboardService($app, new App\Services\SettingsService($app)))->summary();
$slowest = 0;
foreach ($app->query('SHOW PROFILES')->fetchAll(PDO::FETCH_NUM) as [, $sec, $sql]) {
    $sql = preg_replace('/\s+/', ' ', (string) $sql);
    if (!str_starts_with($sql, 'SET ')) {
        $slowest = max($slowest, (int) round((float) $sec * 1000));
        printf("timing: dashboard query %5d ms  %s\n", (int) round((float) $sec * 1000), substr($sql, 0, 110));
    }
}
$app->exec('SET profiling = 0');
T::check($slowest <= 100, "every dashboard query takes at most 100 ms with 100,000 price rows (slowest $slowest ms)");
T::check(array_map('intval', array_column($dash['prices'], 'id')) === array_map('intval', $root->query('SELECT id FROM price_history ORDER BY id DESC LIMIT 5')->fetchAll(PDO::FETCH_COLUMN))
    && array_column($dash['prices'], 'item_code') === $root->query('SELECT i.item_code FROM price_history p JOIN inventory_items i ON i.id = p.item_id ORDER BY p.id DESC LIMIT 5')->fetchAll(PDO::FETCH_COLUMN),
    'the dashboard lists the newest 5 price rows with their items', json_encode(array_column($dash['prices'], 'id')));
$r = $c->get("/prices/history.php?page=$last");
T::check($r->has('Showing ' . number_format(($last - 1) * 25 + 1) . '–' . number_format($nPrices)) && $r->has('aria-label="Price history pages"'), "the last page ($last) lists the oldest rows");
$r = $c->get("/items/price.php?id=$perf");
T::check($r->status === 200 && $r->has('Change price'), 'Change price of a large-catalogue item works');
$r = $c->post('/items/price.php', $priceForm($perf, ['retail_price' => '1234.56']));
T::check($r->status === 303 && $count('price_history', 'item_id = ?', [$perf]) === 11, 'and saving it adds the 11th row of that item');

// ------------------------------------------------------------------------------------------------------------
T::section('H15 nothing else: no PHP errors, no files outside the test folder');
T::check($PHP_ERRORS_IN_PAGES === [], 'no PHP warning or error appeared in any page', implode(', ', array_unique($PHP_ERRORS_IN_PAGES)));
$log = is_file("$TDIR/php-errors.log") ? (string) file_get_contents("$TDIR/php-errors.log") : '';
$entries = preg_split('/\R(?=\[)/', trim($log), -1, PREG_SPLIT_NO_EMPTY);
$others = array_values(array_filter($entries, static fn(string $l): bool => !str_contains($l, 'RENCILLE: refused a POST without a valid CSRF token')));
T::check($others === [], "the test web server's PHP error log has nothing but the refused CSRF posts", substr(implode("\n", $others), 0, 1500));
T::check(count($entries) === $csrfRefusals, "each refused CSRF post was logged ($csrfRefusals)", (string) count($entries));
T::check(scandir("$PROJECT/storage/sessions") === $sessionsBefore, 'storage/sessions unchanged (test sessions live in the test folder)');

T::done();
