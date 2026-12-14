<?php
declare(strict_types=1);

/*
 * Phase 7, suite Z: the stock pages in a real browser (headless Chrome) at 360, 768, 1280 and 1920 px wide, dark and
 * light. Every page view gets the checks of Phase 3 suite K (tests/browser-lib.php): no sideways scroll, no
 * console/script/load/CSP errors, contrast WCAG AA from the real colours, labels and names, one h1; a screenshot of
 * each goes to <run results folder>/screenshots/.
 * It also uses the pages like a person: the item picker's matches while typing (names shown as text), Stock In's
 * "Before and after" with the weighted average while typing (assets/js/stock-forms.js, compared with the server's own
 * calculation for valid and invalid input), Stock Out's price field, sales value, cost, parts profit and warnings, the
 * confirmation pages, Adjust, the pages without JavaScript (the server's Preview and confirmation pages), Movement
 * History's filters and print layout (D10), the Alerts tabs, the dashboard and item page, and the longest names,
 * references and notes the forms accept.
 *
 * Run through tests/phase3-web.sh (temporary Apache in test mode) on a freshly installed test database, with
 * RENCILLE_TEST_OUT set to the run's results folder. Chrome runs with its own profile inside the run's temporary
 * folder and is closed at the end (only the processes it started are ever stopped).
 */

require __DIR__ . '/lib.php';
require __DIR__ . '/browser-lib.php';   // Cdp, BrowserSession

use App\Core\Database;
use App\Core\Money;
use App\Core\OnceToken;
use App\Core\Validator;
use App\Services\CompatibilityService;
use App\Services\InventoryService;
use App\Services\ItemService;
use App\Services\PriceService;
use App\Services\UserService;

$DB = require_test_mode();
$BASE = rtrim((string) getenv('RENCILLE_TEST_BASE'), '/');
$TDIR = (string) getenv('RENCILLE_TEST_DIR');
$OUT = (string) getenv('RENCILLE_TEST_OUT');
if (!preg_match('#^http://127\.0\.0\.1:\d+/rencille$#', $BASE) || !str_starts_with(basename($TDIR), 'rencille-test-') || !is_dir($TDIR)
    || !str_contains(str_replace('\\', '/', $OUT), '/tests/results/runs/') || !is_dir($OUT)) {
    fwrite(STDERR, "Run through tests/phase3-web.sh with RENCILLE_TEST_OUT set to the run's results folder.\n");
    exit(1);
}
$SHOTS = "$OUT/screenshots";
if (!is_dir($SHOTS) && !mkdir($SHOTS)) {
    fwrite(STDERR, "cannot create $SHOTS\n");
    exit(1);
}

$root = root_pdo($DB);
$one = static function (string $sql, array $p = []) use ($root): mixed {
    $st = $root->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
};
$sub = static fn(string $cat, string $name): int => (int) $one(
    'SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = ? AND s.name = ?', [$cat, $name]);
$qty = static fn(int $id): int => (int) $one('SELECT quantity FROM inventory_items WHERE id = ?', [$id]);
$capital = static fn(int $id): string => (string) $one('SELECT capital_price FROM inventory_items WHERE id = ?', [$id]);
$MINUS = "\u{2212}";
$TODAY = date('Y-m-d');

$app = Database::app();
$items = new ItemService($app);
$inv = new InventoryService($app);
$uid = (int) (new UserService($app))->create('Rencille Owner', 'owner', test_password())['id'];
$add = static function (array $f) use ($items, $uid): int {
    $v = new Validator($f + ['item_code' => '', 'brand' => '', 'model_number' => '', 'unit' => 'pc', 'capital_price' => '100', 'retail_price' => '150',
        'opening_qty' => '0', 'low_stock_level' => '', 'description' => '', 'specifications' => '', 'compatibility_notes' => '']);
    $d = ItemService::readForm($v, true);
    if ($v->errors() !== []) {
        throw new RuntimeException('test item not valid: ' . json_encode($v->errors()));
    }
    return $items->create($d, $uid)['id'];
};
$move = static function (string $kind, int $id, array $d) use ($inv, $uid, $TODAY, $qty): array {
    $d += ['reference' => null, 'notes' => null, 'movement_date' => $TODAY, 'unit_price' => null];
    return match ($kind) {
        'in' => $inv->stockIn($id, $d, OnceToken::create(), $uid),
        'out' => $inv->stockOut($id, $d, OnceToken::create(), $uid),
        'adjust' => $inv->adjust($id, $d + ['seen_quantity' => $qty($id)], OnceToken::create(), $uid),
    };
};

$b = new BrowserSession($BASE, $TDIR, $SHOTS);
$set = static function (string $id, string $value, string $event = 'input') use ($b): void {
    $b->js('(() => { const el = document.getElementById(' . json_encode($id) . '); el.value = ' . json_encode($value)
        . '; el.dispatchEvent(new Event(' . json_encode($event) . ', {bubbles: true})); })()');
};
$text = static fn(string $sel): string => (string) $b->js('(document.querySelector(' . json_encode($sel) . ') || {}).textContent || ""');
$isHidden = static fn(string $sel): bool => (bool) $b->js('(() => { const el = document.querySelector(' . json_encode($sel) . '); return !el || el.hidden || el.closest("[hidden]") !== null || getComputedStyle(el).display === "none"; })()');
$hasClass = static fn(string $sel, string $class): bool => (bool) $b->js('(() => { const el = document.querySelector(' . json_encode($sel) . '); return !!el && el.classList.contains(' . json_encode($class) . '); })()');
$body = static fn(): string => (string) $b->js('document.body.innerText');
$path = static fn(): string => (string) $b->js('location.pathname + location.search + location.hash');
$scrollingTables = static fn(): string => (string) $b->js('JSON.stringify([...document.querySelectorAll(".table-responsive")].filter(e => e.offsetParent !== null && e.scrollWidth > e.clientWidth + 1).map(e => (e.closest("[id]") || {}).id + ": " + e.scrollWidth + " > " + e.clientWidth))');
$color = static fn(string $sel): string => (string) $b->js('getComputedStyle(document.querySelector(' . json_encode($sel) . ')).color');
$waitFor = static fn(string $cond, int $ms = 5000): bool => (bool) $b->js('new Promise(r => { const t0 = performance.now(); (function w() { let ok = false; try { ok = !!(' . $cond
    . '); } catch (e) {} if (ok) r(true); else if (performance.now() - t0 > ' . $ms . ') r(false); else setTimeout(w, 50); })(); })', true);
$LCD = $sub('CP', 'LCD / Display');
$BAT = $sub('CP', 'Battery');
$RAM = $sub('PC', 'RAM');
$SSD = $sub('PC', 'SSD / HDD');

// Sample stock: the Stock In workflow item of docs/PLAN.md (3 at ₱1,200, level 8), a battery for Stock Out, RAM for
// Adjust, an empty SSD, an archived item, a name with HTML in it, 22 screw sets (more than the picker shows) and a history.
$A = $add(['name' => 'LCD iPhone 11 Incell', 'subcategory_id' => (string) $LCD, 'capital_price' => '1200', 'retail_price' => '1800', 'opening_qty' => '3', 'low_stock_level' => '8']);
$W = $add(['name' => 'Battery Samsung A12', 'subcategory_id' => (string) $BAT, 'capital_price' => '450', 'retail_price' => '750', 'opening_qty' => '8']);
$R = $add(['name' => 'Kingston 8GB DDR4 2666MHz RAM', 'subcategory_id' => (string) $RAM, 'capital_price' => '850.50', 'retail_price' => '1200', 'opening_qty' => '7']);
$E = $add(['name' => 'SSD 240GB Kingston A400', 'subcategory_id' => (string) $SSD, 'capital_price' => '1100', 'retail_price' => '1500']);
$Z = $add(['name' => 'Old LCD iPhone 6', 'subcategory_id' => (string) $LCD, 'capital_price' => '300', 'retail_price' => '500']);
$items->archive($Z);
$X = $add(['name' => 'LCD <img src=x onerror="window.__xss=1"> test', 'subcategory_id' => (string) $LCD, 'capital_price' => '10', 'retail_price' => '20', 'opening_qty' => '1']);
for ($k = 1; $k <= 22; $k++) {
    $add(['name' => "Screw set P$k", 'subcategory_id' => (string) $BAT, 'capital_price' => '5', 'retail_price' => '10', 'opening_qty' => (string) (10 + $k)]);
}
$move('in', $W, ['quantity' => 4, 'unit_cost' => '480.00', 'reason' => 'purchase', 'reference' => 'DR-1001']);
$move('out', $W, ['quantity' => 2, 'reason' => 'sold', 'unit_price' => '750.00', 'reference' => 'OR-2231']);
$move('out', $W, ['quantity' => 1, 'reason' => 'used_in_repair', 'unit_price' => '800.00', 'reference' => 'JO-0044', 'notes' => 'Galaxy A12, no power']);
$move('out', $W, ['quantity' => 1, 'reason' => 'defective']);
$move('adjust', $W, ['counted' => 7, 'reason' => 'physical_count', 'notes' => 'Monthly count']);
$move('out', $R, ['quantity' => 1, 'reason' => 'returned_to_supplier', 'reference' => 'RMA-77']);

try {
    $b->start();

    // ------------------------------------------------------------------------------------------------------------
    T::section('Z1 logging in; the item picker at every width; matches while typing, shown as text');
    $b->viewport(1280, 800);
    $b->go('/login.php');
    $set('username', 'owner');
    $set('password', test_password());
    $b->submit('form button[type=submit]');
    T::check(str_ends_with($path(), '/index.php'), 'logged in', $path());
    $b->problems();
    $b->everyView('stock-pick', '/stock/in.php');
    $b->viewport(1280, 800);
    $b->go('/stock/out.php');
    $set('pick-q', 'lcd');
    T::check($waitFor('document.querySelector("#pick-results caption") && document.querySelector("#pick-results caption").textContent.includes("“lcd”")'), 'typing "lcd": the matches appear without pressing Search');
    $want = array_column($inv->pick('lcd', 5)['rows'], 'item_code');
    $got = json_decode((string) $b->js('JSON.stringify([...document.querySelectorAll("#pick-results tbody tr .item-code")].map(e => e.textContent))'), true);
    T::check($got === $want && !in_array($one('SELECT item_code FROM inventory_items WHERE id = ?', [$Z]), $got, true), 'the same items, in the same order, as the server\'s search; the archived LCD is not offered', json_encode($got));
    T::check(str_contains($text('#pick-results'), 'LCD <img src=x onerror="window.__xss=1"> test') && (bool) $b->js('document.querySelector("#pick-results img") === null && window.__xss === undefined'),
        'a name with HTML in it is shown as text (nothing runs)');
    T::check((bool) $b->js('[...document.querySelectorAll("#pick-results a.btn")].every(a => a.getAttribute("href").includes("/stock/out.php?item=") && a.getAttribute("aria-label").startsWith("Choose "))'),
        'each match has a Choose button for Stock Out, named for screen readers');
    $set('pick-q', 'screw');
    T::check($waitFor('document.querySelector("#pick-results caption") && document.querySelector("#pick-results caption").textContent.includes("“screw”")')
        && (int) $b->js('document.querySelectorAll("#pick-results tbody tr").length') === 20 && str_contains($text('#pick-results'), 'More items match: only the first 20 are shown.'),
        '22 screw sets: the first 20 and "More items match"');
    $set('pick-q', 'nothing like this');
    T::check($waitFor('document.querySelector("#pick-results").textContent.includes("No active item matches “nothing like this”")'), 'no match: said so');
    $set('pick-q', 'lcd iphone 11');
    $waitFor('document.querySelector("#pick-results caption") && document.querySelector("#pick-results caption").textContent.includes("“lcd iphone 11”")');
    $b->submit('#pick-results a[href$="/stock/out.php?item=' . $A . '"]');
    T::check(str_ends_with($path(), "/stock/out.php?item=$A") && str_contains($body(), 'LCD iPhone 11 Incell'), 'Choose opens Stock Out for that item');
    $b->everyView('stock-pick-results', '/stock/adjust.php?q=screw', null, [360, 1280]);
    $b->everyView('stock-pick-typed', '/stock/in.php', static function () use ($set, $waitFor): void {
        $set('pick-q', 'kingston');
        $waitFor('document.querySelector("#pick-results caption")');
    }, [360, 1280], true);

    // ------------------------------------------------------------------------------------------------------------
    T::section('Z2 Stock In: "Before and after" while typing, the weighted average (D2), the same figures as the server');
    $b->everyView('stock-in', "/stock/in.php?item=$A");
    $b->viewport(1280, 800);
    $b->go("/stock/in.php?item=$A");
    T::check($hasClass('#stock-form', 'is-live') && $isHidden('.preview-button') && (string) $b->js('document.getElementById("unit_cost").value') === '1200.00',
        'with JavaScript: no Preview button needed; the cost is pre-filled with the capital price');
    $set('quantity', '5');
    $set('unit_cost', '1,250');
    T::check($text('[data-out="qty-after"]') === '8 pc' && $text('[data-out="capital-after"]') === '₱1,231.25' && $text('[data-out="capital-diff"]') === '+₱31.25'
        && $text('[data-out="formula-text"]') === '(3 × ₱1,200.00 + 5 × ₱1,250.00) ÷ 8 = ₱1,231.25' && !$isHidden('[data-out="price-row"]') && $isHidden('[data-out="same-cost"]')
        && $text('[data-out="profit-after"]') === '₱568.75', 'checklist F2 typed: 3 → 8 pc, capital ₱1,231.25 (+₱31.25), the formula, a price-history row announced, profit ₱568.75');
    $cases = [['5', '1250.00'], ['1', '1200'], ['2', '₱1,000.50'], ['1', '0'], ['7', ' 1200 '], ['999996', '9,999,999,999.99'], ['999997', '1'], ['0', '100'], ['1.5', '100'],
              ['', '100'], ['5', '1,50'], ['5', ''], ['5', '-1'], ['5', "{$MINUS}1"], ['5', '1.505'], ['5', '1e3'], ['12', 'P 1,199.99'], ['4', '1200.004']];
    $bad = [];
    foreach ($cases as [$n, $cost]) {
        $set('quantity', $n);
        $set('unit_cost', $cost);
        $q = preg_match('/^\d{1,9}$/', trim($n)) === 1 ? (int) trim($n) : null;
        $q = $q !== null && $q >= 1 && 3 + $q <= ItemService::QTY_MAX ? $q : null;
        $c = Money::parse($cost);
        $avg = $q !== null && $c !== null ? PriceService::weightedAverage(3, '1200.00', $q, $c) : null;
        $d = $avg === null ? null : Money::subtract($avg, '1200.00');
        $want = [$q === null ? '—' : number_format(3 + $q) . ' pc', $avg === null ? '—' : Money::format($avg),
                 $d === null ? '' : ($d === '0.00' ? 'unchanged' : (Money::isNegative($d) ? '' : '+') . Money::format($d)), $avg === null ? '—' : Money::format(Money::subtract('1800.00', $avg))];
        $got = [$text('[data-out="qty-after"]'), $text('[data-out="capital-after"]'), $text('[data-out="capital-diff"]'), $text('[data-out="profit-after"]')];
        if ($got !== $want || $isHidden('[data-out="invalid"]') !== ($avg !== null) || $isHidden('[data-out="same-cost"]') === ($d === '0.00')) {
            $bad[] = json_encode([$n, $cost, $got, $want], JSON_UNESCAPED_UNICODE);
        }
    }
    T::check($bad === [], count($cases) . ' typed quantity / cost pairs (valid, invalid, the largest): the script shows exactly what the server computes', implode(' | ', $bad));
    $set('quantity', '999996');
    $set('unit_cost', '9,999,999,999.99');
    T::check($text('[data-out="capital-after"]') === Money::format(PriceService::weightedAverage(3, '1200.00', 999996, '9999999999.99'))
        && Money::format(PriceService::weightedAverage(3, '1200.00', 999996, '9999999999.99')) === '₱9,999,969,999.96' && $hasClass('[data-out-cell="profit-after"]', 'money-negative') && !$isHidden('[data-out="loss"]'),
        'the largest batch: average ₱9,999,969,999.96 exactly (BigInt, half up), the profit red with the loss warning');
    $b->everyView('stock-in-typed', "/stock/in.php?item=$A", static function () use ($set): void {
        $set('quantity', '5');
        $set('unit_cost', '1,250');
        $set('reference', 'Supplier X, DR-0457');
    }, [360, 1280], true);
    // checklist F2 in the browser: save
    $b->viewport(1280, 800);
    $b->go("/stock/in.php?item=$A");
    $set('quantity', '5');
    $set('unit_cost', '1,250');
    $set('reference', 'Supplier X');
    $b->submit('#stock-form button[type=submit]:not(.preview-button)');
    T::check(str_ends_with($path(), "/items/view.php?id=$A") && $qty($A) === 8 && $capital($A) === '1231.25', 'saved: 8 on hand, capital ₱1,231.25; the item page', $path());
    T::check(str_contains($body(), 'Stock in saved: ') && str_contains($body(), 'Capital price ₱1,200.00 → ₱1,231.25 (weighted average); recorded in the price history.')
        && str_contains($body(), 'It is still low on stock (8 left; low-stock level 8).'), 'the message: the new capital and "still low"');
    $b->problems();
    $b->everyView('item-movements', "/items/view.php?id=$A", null, [360, 768, 1280, 1920]);

    // ------------------------------------------------------------------------------------------------------------
    T::section('Z3 Stock Out (D3): the price field, sales value, cost, parts profit and warnings while typing; the confirmation page');
    $b->everyView('stock-out', "/stock/out.php?item=$A");
    $b->viewport(1280, 800);
    $b->go("/stock/out.php?item=$A");
    T::check(!$isHidden('[data-price-field]') && !$isHidden('[data-out="invalid"]') && $isHidden('[data-out="sale"]'), 'no reason yet: the price field shown, the "type the quantity" hint');
    $set('quantity', '1');
    $set('reason', 'used_in_repair', 'change');
    T::check($text('[data-out="qty-after"]') === '7 pc' && $text('[data-out="sales"]') === '₱1,800.00' && $text('[data-out="cost"]') === '₱1,231.25' && $text('[data-out="profit"]') === '₱568.75'
        && !$isHidden('[data-out="sale"]') && !$isHidden('[data-out="alert"]') && $text('[data-out="alert-text"]') === 'After this, the item will be low on stock (7 left; low-stock level 8).',
        'F3 typed: 1 used in repair at ₱1,800: 8 → 7, sales ₱1,800.00, cost ₱1,231.25, profit ₱568.75, the low-stock warning');
    $set('reason', 'defective', 'change');
    T::check($isHidden('[data-price-field]') && $isHidden('[data-out="sale"]') && !$isHidden('[data-out="no-price"]'), '"Defective": no price field, "not a sale"');
    $set('reason', 'sold', 'change');
    $set('quantity', '2');
    $set('unit_price', '1000');
    T::check(!$isHidden('[data-price-field]') && $text('[data-out="profit"]') === "{$MINUS}₱462.50" && $hasClass('[data-out="profit"]', 'money-negative') && !$isHidden('[data-out="loss"]'),
        'sold below capital: profit −₱462.50 in red, with the warning');
    T::check($color('[data-out="profit"]') !== $color('[data-out="sales"]'), 'the negative profit really is a different (red) colour', $color('[data-out="profit"]'));
    $set('quantity', '9');
    T::check(!$isHidden('[data-out="too-many"]') && $text('[data-out="qty-after"]') === '—' && $isHidden('[data-out="sale"]'), 'checklist F4 typed: 9 with 8 on hand: "too many", no figures');
    $set('quantity', '8');
    T::check($text('[data-out="alert-text"]') === 'After this, the item will be out of stock.', 'all 8: "will be out of stock"');
    $b->everyView('stock-out-typed', "/stock/out.php?item=$A", static function () use ($set): void {
        $set('quantity', '1');
        $set('reason', 'used_in_repair', 'change');
        $set('reference', 'JO-0045');
    }, [360, 1280], true);
    $b->everyView('stock-out-confirm', "/stock/out.php?item=$A", static function () use ($set, $b): void {
        $set('quantity', '1');
        $set('reason', 'used_in_repair', 'change');
        $set('reference', 'JO-0045');
        $set('notes', 'Customer: iPhone 11, screen replaced');
        $b->submit('#stock-form button[type=submit]');
    }, [], true);
    T::check($qty($A) === 8, 'nothing was saved by showing the confirmation page');
    // the workflow of docs/PLAN.md: Review, Change, Review, Confirm
    $b->viewport(1280, 800);
    $b->go("/stock/out.php?item=$A");
    $set('quantity', '1');
    $set('reason', 'used_in_repair', 'change');
    $set('reference', 'JO-0045');
    $b->submit('#stock-form button[type=submit]');
    T::check(str_contains($body(), 'Check before saving.') && str_contains($body(), '8 → 7') && str_contains($body(), '₱568.75'), 'Review: the confirmation page');
    $b->submit('button[name=edit]');
    T::check((string) $b->js('document.getElementById("reference").value') === 'JO-0045' && (string) $b->js('document.getElementById("reason").value') === 'used_in_repair'
        && $text('[data-out="profit"]') === '₱568.75', 'Change: back to the form, everything kept, the figures shown again');
    $b->submit('#stock-form button[type=submit]');
    $b->submit('form[data-once][action$="/stock/' . (str_contains($path(), 'adjust') ? 'adjust' : 'out') . '.php"] button[type=submit]');
    T::check(str_ends_with($path(), "/items/view.php?id=$A") && $qty($A) === 7 && str_contains($body(), 'Recorded parts profit ₱568.75 (parts only, repair labor not included).'),
        'Confirm: saved, 7 left, the parts profit in the message', $path());

    // ------------------------------------------------------------------------------------------------------------
    T::section('Z4 Adjust: the difference while typing; the confirmation page');
    $b->everyView('adjust', "/stock/adjust.php?item=$R");
    $b->viewport(1280, 800);
    $b->go("/stock/adjust.php?item=$R");
    $set('counted', '5');
    T::check($text('[data-out="qty-after"]') === '5 pc' && $text('[data-out="qty-diff"]') === "{$MINUS}1" && $isHidden('[data-out="nothing"]') && !$isHidden('[data-out="alert"]'),
        'counted 5 of 6: −1, "will be low" (default level 5)');
    $set('counted', '6');
    T::check($text('[data-out="qty-diff"]') === 'no change' && !$isHidden('[data-out="nothing"]'), 'counted 6 of 6: "no change", nothing to adjust');
    $set('counted', '0');
    T::check($text('[data-out="alert-text"]') === 'After this, the item will be out of stock.', 'counted 0: "will be out of stock"');
    $set('counted', '-1');
    T::check(!$isHidden('[data-out="invalid"]') && $text('[data-out="qty-diff"]') === '—', 'counted −1: not a count, the hint');
    $set('counted', '9');
    T::check($text('[data-out="qty-diff"]') === '+3', 'counted 9: +3');
    $b->everyView('adjust-confirm', "/stock/adjust.php?item=$R", static function () use ($set, $b): void {
        $set('counted', '5');
        $set('reason', 'damaged', 'change');
        $set('notes', 'One module dropped and cracked');
        $b->submit('#stock-form button[type=submit]');
    }, [], true);
    $b->viewport(1280, 800);
    $b->go("/stock/adjust.php?item=$R");
    $set('counted', '5');
    $set('reason', 'damaged', 'change');
    $set('notes', 'One module dropped and cracked');
    $b->submit('#stock-form button[type=submit]');
    $b->submit('form[data-once][action$="/stock/' . (str_contains($path(), 'adjust') ? 'adjust' : 'out') . '.php"] button[type=submit]');
    T::check(str_ends_with($path(), "/items/view.php?id=$R") && $qty($R) === 5 && str_contains($body(), 'Adjustment saved: ') && str_contains($body(), 'damaged (6 → 5 on hand)'),
        'checklist F7 in the browser: saved, −1, damaged', $path());

    // ------------------------------------------------------------------------------------------------------------
    T::section('Z5 without the system\'s scripts (as with JavaScript off): every stock page still works');
    $b->viewport(1280, 800);
    $b->cdp->send('Network.enable', [], $b->S);
    $b->cdp->send('Network.setBlockedURLs', ['urls' => ['*/rencille/assets/js/*']], $b->S);
    $b->go('/stock/in.php');
    $set('pick-q', 'battery samsung');
    $b->submit('form[role=search] button[type=submit]');
    T::check(str_contains($path(), '/stock/in.php?q=battery+samsung') && (bool) $b->js('!!document.querySelector("#pick-results a[href$=\'/stock/in.php?item=' . $W . '\']")'),
        'the picker: Search shows the matches (server)');
    $b->submit('#pick-results a[href$="/stock/in.php?item=' . $W . '"]');
    T::check(!(bool) $b->js('document.documentElement.classList.contains("js")') && !$hasClass('#stock-form', 'is-live') && !$isHidden('.preview-button'), 'Stock In: no script ran; the Preview button is shown');
    $set('quantity', '3');
    $set('unit_cost', '500');
    $b->submit('.preview-button');
    $cap = $capital($W);
    $avg = PriceService::weightedAverage(7, $cap, 3, '500.00');
    T::check(str_contains($body(), 'Preview only — nothing was saved yet.') && $text('[data-out="capital-after"]') === Money::format($avg) && $qty($W) === 7,
        'Preview: the server shows the new average ' . Money::format($avg) . '; nothing saved');
    $b->shot("$SHOTS/stock-in-nojs-preview-1280-" . ((string) $b->js('document.documentElement.dataset.bsTheme')) . '.png', true, 1280, 800);
    $b->submit('#stock-form button[type=submit]:not(.preview-button)');
    T::check($qty($W) === 10 && $capital($W) === $avg && str_contains($path(), "/items/view.php?id=$W"), 'Record stock in: saved');
    $b->go("/stock/out.php?item=$W");
    T::check(!$isHidden('[data-price-field]'), 'Stock Out: the price field is shown (the server ignores it unless Sold / Used in repair)');
    $set('quantity', '2');
    $set('reason', 'sold', 'change');
    $set('unit_price', '750');
    $b->submit('#stock-form button[type=submit]');
    T::check(str_contains($body(), 'Check before saving.') && str_contains($body(), '10 → 8'), 'Review: the server\'s confirmation page');
    $b->submit('form[data-once][action$="/stock/' . (str_contains($path(), 'adjust') ? 'adjust' : 'out') . '.php"] button[type=submit]');
    T::check($qty($W) === 8, 'Confirm: saved');
    $b->go("/stock/adjust.php?item=$W");
    $set('counted', '9');
    $set('reason', 'correction', 'change');
    $set('notes', 'Miscounted last time');
    $b->submit('#stock-form button[type=submit]');
    T::check(str_contains($body(), '8 → 9'), 'Adjust: the confirmation page shows the difference');
    $b->submit('form[data-once][action$="/stock/' . (str_contains($path(), 'adjust') ? 'adjust' : 'out') . '.php"] button[type=submit]');
    T::check($qty($W) === 9, 'Confirm: saved');
    $b->cdp->send('Network.setBlockedURLs', ['urls' => []], $b->S);
    $b->cdp->send('Network.disable', [], $b->S);
    $b->problems();   // the blocked script loads were reported as load errors on purpose

    // ------------------------------------------------------------------------------------------------------------
    T::section('Z6 Movement History (M11): every width, filters, category → subcategory, phones');
    $b->everyView('movements', '/stock/movements.php');
    $b->everyView('movements-item', "/stock/movements.php?item=$W", null, [360, 1280]);
    $b->viewport(360, 740);
    $b->go('/stock/movements.php');
    T::check($scrollingTables() === '[]', 'at 360 px the movement table fits its card (Item, Change, After on screen; the rest as notes)', $scrollingTables());
    T::check(str_contains($text('.movement-table tbody'), 'JO-0044') && str_contains($text('.movement-table tbody'), 'Galaxy A12, no power'), 'at 360 px the reference and notes are still shown (under the item)');
    $b->viewport(1280, 800);
    $b->go('/stock/movements.php');
    $set('f-category', (string) $one("SELECT id FROM categories WHERE code = 'CP'"), 'change');
    $groups = (string) $b->js('JSON.stringify([...document.querySelectorAll("#f-subcategory optgroup")].filter(g => !g.hidden && !g.disabled).map(g => g.label))');
    T::check($groups === '["Cellphone Replacement Parts"]', 'choosing a category narrows the subcategory list (app.js)', $groups);
    $set('f-subcategory', (string) $BAT, 'change');
    $set('f-type', 'stock_out', 'change');
    $b->submit('form.filter-bar button[type=submit]');
    $n = (int) $one("SELECT COUNT(*) FROM stock_movements m JOIN inventory_items i ON i.id = m.item_id WHERE i.subcategory_id = ? AND m.movement_type = 'stock_out'", [$BAT]);
    T::check(str_contains($path(), 'subcategory=' . $BAT) && str_contains($path(), 'type=stock_out') && str_contains($body(), "$n movements found") && str_contains($body(), 'OR-2231'),
        "Apply: the $n stock outs of batteries", $path());
    $b->everyView('movements-filtered', '/stock/movements.php?' . explode('?', $path())[1], null, [360, 1280]);

    // ------------------------------------------------------------------------------------------------------------
    T::section('Z7 printing (D10): Movement History\'s Print button and print layout');
    $b->viewport(1280, 800);
    $b->go("/stock/movements.php?item=$W");
    $b->js('window.__printed = 0; window.print = function () { window.__printed++; };');
    $b->js('document.querySelector("[data-print]").click()');
    T::check((int) $b->js('window.__printed') === 1, 'the Print button opens the browser\'s print dialog');
    $b->viewport(794, 1123);   // A4 portrait at 96 dpi
    $b->cdp->send('Emulation.setEmulatedMedia', ['media' => 'print'], $b->S);
    $b->settle();
    $vis = static fn(string $sel): bool => (bool) $b->js('(() => { const el = document.querySelector(' . json_encode($sel) . '); return !!el && getComputedStyle(el).display !== "none"; })()');
    T::check($vis('.print-header') && !$vis('.filter-bar') && !$vis('.app-sidebar') && !$vis('[data-print]') && !$vis('.app-topbar'),
        'printed: the business header instead of the filters, menus and buttons');
    T::check(str_contains($text('.print-header'), 'RENCILLE COMPUTER AND CELLPHONE REPAIR') && str_contains($text('.print-header'), 'Filters: Item ') && str_contains($text('.print-header'), 'Battery Samsung A12')
        && str_contains($text('.print-header'), 'Printed '), 'the header: business name, the item filter, print date');
    $cols = (int) $b->js('[...document.querySelectorAll(".movement-table thead th")].filter(th => getComputedStyle(th).display !== "none").length');
    T::check($cols === 9 && !$vis('.movement-table tbody .print-hide'), 'every column is printed (Date … Reference and notes: 9), the phone-width notes are not', (string) $cols);
    T::check((string) $b->js('getComputedStyle(document.body).backgroundColor') === 'rgb(255, 255, 255)' && !$vis('.page-head'), 'printouts are light (white paper); the title is not printed twice');
    $b->shot("$SHOTS/movements-print-0794.png", true, 794, 1123);
    // a real printout has margins: 717 px are left of an A4 page with Chrome's default margins
    $b->viewport(717, 1046);
    $tooWide = static fn(): string => (string) $b->js('JSON.stringify([...document.querySelectorAll(".table-responsive")].filter(e => e.scrollWidth > e.clientWidth + 1 || e.querySelector("table").getBoundingClientRect().right > innerWidth + 1).map(e => e.querySelector("table").getBoundingClientRect().width + " > " + e.clientWidth))');
    foreach (['movements-print-margins' => '/stock/movements.php', 'movements-print-item-margins' => "/stock/movements.php?item=$W"] as $name => $view) {
        $b->go($view);
        T::check($tooWide() === '[]', "within A4 margins (717 px) the whole table fits, no column is cut off on paper: $view", $tooWide());
        $b->shot("$SHOTS/$name-0717.png", true, 717, 1046);
    }
    $b->go('/prices/history.php');
    echo '  info  the Price History page (Phase 6) within A4 margins, tables wider than the paper: ', $tooWide(), "\n";
    $b->shot("$SHOTS/price-history-print-margins-0717.png", true, 717, 1046);
    $b->cdp->send('Emulation.setEmulatedMedia', ['media' => ''], $b->S);
    $b->viewport(1280, 800);
    foreach (['movements-print' => '/stock/movements.php', 'movements-print-item' => "/stock/movements.php?item=$W"] as $name => $view) {
        $b->go($view);
        $pdf = base64_decode((string) $b->cdp->send('Page.printToPDF', ['paperWidth' => 8.27, 'paperHeight' => 11.69, 'printBackground' => false], $b->S)['data']);
        file_put_contents("$SHOTS/$name.pdf", $pdf);
        T::check(str_starts_with($pdf, '%PDF-') && preg_match_all('#/Type\s*/Page\b#', $pdf) >= 1, "printed to a real A4 PDF by Chrome: $name.pdf (" . preg_match_all('#/Type\s*/Page\b#', $pdf) . ' page(s))');
    }
    $b->cdp->send('Emulation.setEmulatedMedia', ['media' => ''], $b->S);
    $b->problems();

    // ------------------------------------------------------------------------------------------------------------
    T::section('Z8 Alerts (M15) and the dashboard: every width; the badge; Stock in from an alert');
    $b->everyView('alerts-out', '/alerts/index.php?tab=out');
    $b->everyView('alerts-low', '/alerts/index.php?tab=low');
    $b->everyView('dashboard', '/index.php');
    $b->viewport(1280, 800);
    $b->go('/alerts/index.php?tab=out');
    $badge = (string) $b->js('(document.querySelector(".badge-alert") || {}).textContent || ""');
    $want = (int) $one('SELECT COUNT(*) FROM inventory_items WHERE is_archived = 0 AND (quantity = 0 OR quantity <= COALESCE(low_stock_level, 5))');
    T::check($badge === $want . ' low or out of stock', 'the sidebar badge: ' . $want . ' (read out as "… low or out of stock")', $badge);
    $b->submit('a[href$="/stock/in.php?item=' . $E . '"]');
    T::check(str_ends_with($path(), "/stock/in.php?item=$E") && str_contains($body(), 'SSD 240GB Kingston A400'), 'Stock in on an out-of-stock row opens Stock In for it');
    $set('quantity', '2');
    $set('unit_cost', '2,100');
    T::check($text('[data-out="formula-text"]') === "Nothing on hand, so the capital price becomes this batch's cost." && $text('[data-out="capital-after"]') === '₱2,100.00',
        'nothing on hand: the capital becomes the batch cost (₱2,100.00)');
    $b->submit('#stock-form button[type=submit]:not(.preview-button)');
    T::check($qty($E) === 2 && $capital($E) === '2100.00' && str_contains($body(), 'It is still low on stock (2 left; low-stock level 5).'), 'saved; still low (2, default level 5)');
    $b->go('/index.php');
    T::check((bool) $b->js('!!document.querySelector("a[href$=\'/alerts/index.php\']")') && (bool) $b->js('!!document.querySelector("a[href$=\'/stock/movements.php\']")')
        && str_contains($text('#moves-title') . $body(), 'Recent stock movements'), 'the dashboard links to all alerts and to the full movement history');
    $b->viewport(360, 740);
    $b->go('/index.php');
    T::check($scrollingTables() === '[]', 'at 360 px the dashboard\'s tables fit (a status badge is never pushed out of sight)', $scrollingTables());

    // ------------------------------------------------------------------------------------------------------------
    T::section('Z8b approved pages that share the stylesheet keep their look: the lists of the Delete model and Delete brand pages');
    $cs = new CompatibilityService($app);
    $brand = $cs->saveBrand(null, 'Testphone');
    $model = $cs->saveModel(null, $brand, 'T1', null);
    $cs->addLinks($A, [$model], null);
    $cs->addLinks($W, [$model], null);
    $b->viewport(1280, 800);
    foreach (['Delete model' => "/compatibility/model-delete.php?id=$model", 'Delete brand' => "/compatibility/brand-delete.php?id=$brand"] as $what => $view) {
        $b->go($view);
        $look = json_decode((string) $b->js('(() => { const ul = document.querySelector("ul.confirm-list"); if (!ul) return "null"; const c = getComputedStyle(ul), li = ul.querySelector("li"), l = getComputedStyle(li); return JSON.stringify({display: c.display, margin: c.marginBottom, item: l.display, line: l.borderBottomWidth, full: li.getBoundingClientRect().width === ul.getBoundingClientRect().width}); })()'), true);
        T::check($look === ['display' => 'block', 'margin' => '16px', 'item' => 'list-item', 'line' => '1px', 'full' => true], "$what: a plain list, one row per entry, as approved in Phase 5", json_encode($look));
    }

    // ------------------------------------------------------------------------------------------------------------
    T::section('Z9 the longest names, references and notes the forms accept, without spaces: nothing wider than the screen');
    $long = $add(['name' => 'L' . str_repeat('W', 149), 'subcategory_id' => (string) $LCD, 'capital_price' => '9,999,999,999.99', 'retail_price' => '9,999,999,999.99', 'opening_qty' => '999990']);
    $move('in', $long, ['quantity' => 9, 'unit_cost' => '9999999999.99', 'reason' => 'other', 'reference' => str_repeat('R', 100), 'notes' => str_repeat('N', 255)]);
    $move('out', $long, ['quantity' => 999999, 'reason' => 'sold', 'unit_price' => '9999999999.99', 'reference' => str_repeat('S', 100), 'notes' => str_repeat('M', 255)]);
    foreach (['long-movements' => "/stock/movements.php?item=$long", 'long-item' => "/items/view.php?id=$long", 'long-stock-in' => "/stock/in.php?item=$long"] as $name => $view) {
        $b->everyView($name, $view, null, [360, 768, 1280], true);
    }
    $b->everyView('long-adjust-confirm', "/stock/adjust.php?item=$long", static function () use ($set, $b): void {
        $set('counted', '999999');
        $set('notes', str_repeat('A', 255));
        $b->submit('#stock-form button[type=submit]');
    }, [360, 1280], true);
    $b->viewport(360, 740);
    $b->go("/stock/movements.php?item=$long");
    T::check((bool) $b->js('document.body.innerText.includes("N".repeat(255))') && (bool) $b->js('document.documentElement.scrollWidth <= document.documentElement.clientWidth'),
        'the full 255-character note is shown, wrapped inside a 360 px screen');
    echo "  info  at 360 px with ₱9,999,999,999.99 amounts the table boxes that scroll sideways: ", $scrollingTables(), "\n";
    // the widest date and time there is, so the result does not depend on the hour this suite runs (Phase 10)
    $root->prepare("UPDATE stock_movements SET created_at = '2026-05-28 10:58:00', movement_date = '2026-05-28' WHERE item_id = ?")->execute([$long]);
    $b->viewport(1280, 800);
    $b->go("/stock/movements.php?item=$long");
    T::check($scrollingTables() === '[]' && !$isHidden('.movement-table .d-xxl-none.movement-extra') && str_contains($text('.movement-table tbody'), str_repeat('R', 100)),
        'at 1280 px the history with ten-billion amounts and 255-character notes fits its card; reference and notes under the item', $scrollingTables());
    $b->viewport(1920, 1080);
    $b->go("/stock/movements.php?item=$long");
    T::check($scrollingTables() === '[]' && $isHidden('.movement-table .d-xxl-none.movement-extra') && !$isHidden('.movement-table td.note-cell'),
        'at 1920 px they have their own column, and everything fits', $scrollingTables());

    // ------------------------------------------------------------------------------------------------------------
    $disabled = array_filter(array_column($b->summary, 5), static fn($v) => $v !== null);
    echo "\nscreenshots: " . (count($b->summary) + 2) . " in $SHOTS\n";
    if ($disabled) {
        printf("inactive (disabled) items, exempt from WCAG contrast: lowest ratio %.2f:1\n", min($disabled));
    }
    $bad = (int) $one('SELECT COUNT(*) FROM inventory_items i LEFT JOIN (SELECT item_id, SUM(quantity_change) AS s FROM stock_movements GROUP BY item_id) m ON m.item_id = i.id
                        WHERE i.quantity <> COALESCE(m.s, 0)');
    T::check($bad === 0, 'checklist F11 after everything done in the browser: each item\'s stock equals the sum of its movements');
} catch (Throwable $e) {
    T::check(false, 'browser checks ran to the end', $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $b->close();
}
T::done();
