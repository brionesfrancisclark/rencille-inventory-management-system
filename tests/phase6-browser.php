<?php
declare(strict_types=1);

/*
 * Phase 6, suite Y: the pricing pages in a real browser (headless Chrome) at 360, 768, 1280 and 1920 px wide, dark and
 * light. Every page view gets the checks of Phase 3 suite K (tests/browser-lib.php): no sideways scroll, no
 * console/script/load/CSP errors, contrast WCAG AA from the real colours, labels and names, one h1; a screenshot of
 * each goes to <run results folder>/screenshots/.
 * It also uses the pages like a person: the Change price form's "Before and after" while typing
 * (assets/js/price-form.js, compared with the server's own calculation for valid and invalid amounts), saving, the
 * item page opening at its Price history tab, a price below capital shown red, the form without JavaScript (Preview),
 * the Price History page's filters and its print layout (D10), the dashboard and item list totals, and the longest
 * names and notes the forms accept.
 *
 * Run through tests/phase3-web.sh (temporary Apache in test mode) on a freshly installed test database, with
 * RENCILLE_TEST_OUT set to the run's results folder. Chrome runs with its own profile inside the run's temporary
 * folder and is closed at the end (only the processes it started are ever stopped).
 */

require __DIR__ . '/lib.php';
require __DIR__ . '/browser-lib.php';   // Cdp, BrowserSession

use App\Core\Database;
use App\Core\Money;
use App\Core\Validator;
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
$prices = static fn(int $id): array => array_values($root->query("SELECT capital_price, retail_price FROM inventory_items WHERE id = $id")->fetch() ?: []);
$MINUS = "\u{2212}";

$app = Database::app();
$items = new ItemService($app);
$ps = new PriceService($app);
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
$change = static function (int $id, string $capital, string $retail, ?string $note = null) use ($ps, $uid, $prices): void {
    [$c, $r] = $prices($id);
    $ps->change($id, ['capital' => Money::parse($capital), 'retail' => Money::parse($retail), 'note' => $note, 'seen_capital' => $c, 'seen_retail' => $r], $uid);
};

$b = new BrowserSession($BASE, $TDIR, $SHOTS);
// Loading the same address again with only a "#..." part is a jump inside the page (no load event), so the page views
// below open the item page normally and click its Price history tab, as a person does.
$priceTab = static function () use ($b): void {
    $b->js('document.getElementById("tab-prices").click()');
    $b->settle();
};
$set = static function (string $id, string $value, string $event = 'input') use ($b): void {
    $b->js('(() => { const el = document.getElementById(' . json_encode($id) . '); el.value = ' . json_encode($value)
        . '; el.dispatchEvent(new Event(' . json_encode($event) . ', {bubbles: true})); })()');
};
$text = static fn(string $sel): string => (string) $b->js('(document.querySelector(' . json_encode($sel) . ') || {}).textContent || ""');
$isHidden = static fn(string $sel): bool => (bool) $b->js('(() => { const el = document.querySelector(' . json_encode($sel) . '); return !el || el.hidden || el.closest("[hidden]") !== null || getComputedStyle(el).display === "none"; })()');
$hasClass = static fn(string $sel, string $class): bool => (bool) $b->js('(() => { const el = document.querySelector(' . json_encode($sel) . '); return !!el && el.classList.contains(' . json_encode($class) . '); })()');
$body = static fn(): string => (string) $b->js('document.body.innerText');
$path = static fn(): string => (string) $b->js('location.pathname + location.search + location.hash');
// Tables sit in a sideways-scrolling box (.table-responsive): the page cannot get wider, but a table that needs that
// box to scroll hides columns on a phone. Returns the boxes that would scroll (none expected).
$scrollingTables = static fn(): string => (string) $b->js('JSON.stringify([...document.querySelectorAll(".table-responsive")].filter(e => e.offsetParent !== null && e.scrollWidth > e.clientWidth + 1).map(e => (e.closest("[id]") || {}).id + ": " + e.scrollWidth + " > " + e.clientWidth))');
$color = static fn(string $sel): string => (string) $b->js('getComputedStyle(document.querySelector(' . json_encode($sel) . ')).color');
$LCD = $sub('CP', 'LCD / Display');
$BAT = $sub('CP', 'Battery');
$RAM = $sub('PC', 'RAM');
$SSD = $sub('PC', 'SSD / HDD');

// Sample stock: the E3 items of suite L (capital 13,900.45, retail 15,301.98, potential profit 1,401.53), the workflow item
// of docs/PLAN.md Section 11 and a battery for E1/E2.
$A = $add(['name' => 'LCD iPhone 11 OLED', 'subcategory_id' => (string) $LCD, 'capital_price' => '1231.25', 'retail_price' => '1900', 'opening_qty' => '3']);
$Bx = $add(['name' => 'Screw set P2 pentalobe', 'subcategory_id' => (string) $BAT, 'capital_price' => '0.10', 'retail_price' => '0.30', 'opening_qty' => '7']);
$C = $add(['name' => 'Kingston 8GB DDR4 2666MHz RAM', 'subcategory_id' => (string) $RAM, 'capital_price' => '850.50', 'retail_price' => '799.99', 'opening_qty' => '12']);
$Z = $add(['name' => 'Old SATA SSD 120GB', 'subcategory_id' => (string) $SSD, 'capital_price' => '5000', 'retail_price' => '9000']);
$items->archive($Z);
$W = $add(['name' => 'LCD iPhone 12 Incell', 'subcategory_id' => (string) $LCD, 'capital_price' => '1231.25', 'retail_price' => '1800', 'opening_qty' => '8']);
$E = $add(['name' => 'Battery Samsung A12', 'subcategory_id' => (string) $BAT, 'capital_price' => '1200', 'retail_price' => '1800', 'opening_qty' => '5']);
$change($C, '850.50', '820', 'Market price dropped');
$change($C, '850.50', '799.99', 'Clearance of old stock');
$change($Bx, '0.10', '0.35');
$change($Bx, '0.10', '0.30', 'Back to the usual price');

try {
    $b->start();

    // ------------------------------------------------------------------------------------------------------------
    T::section('Y1 logging in; the Change price page at every width, dark and light');
    $b->viewport(1280, 800);
    $b->go('/login.php');
    $set('username', 'owner');
    $set('password', test_password());
    $b->submit('form button[type=submit]');
    T::check(str_ends_with($path(), '/index.php'), 'logged in', $path());
    $b->problems();
    $b->everyView('price-form', "/items/price.php?id=$W");

    // ------------------------------------------------------------------------------------------------------------
    T::section('Y2 "Before and after" while typing (assets/js/price-form.js), the same figures as the server');
    $b->viewport(1280, 800);
    $b->go("/items/price.php?id=$W");
    T::check($hasClass('#price-form', 'is-live') && $isHidden('.preview-button') && !$isHidden('[data-nothing-hint]') && $isHidden('[data-loss-warning]'),
        'with JavaScript: the Preview button is not needed (hidden); "same as now" hint shown at first');
    $set('retail_price', '1,900');
    T::check($text('[data-new="profit"]') === '₱668.75' && $text('[data-diff="retail"]') === '+₱100.00' && $text('[data-diff="capital"]') === 'unchanged'
        && $text('[data-new="stock-profit"]') === '₱5,350.00' && $isHidden('[data-nothing-hint]') && $isHidden('[data-invalid-hint]'),
        'retail ₱1,900 typed: profit ₱668.75 (the workflow of docs/PLAN.md Section 11), +₱100.00, 8 on hand ₱5,350.00', $text('[data-new="profit"]'));
    $set('retail_price', '1000');
    T::check($text('[data-new="profit"]') === "{$MINUS}₱231.25" && $hasClass('[data-new-cell="profit"]', 'money-negative') && !$isHidden('[data-loss-warning]')
        && $text('[data-new="stock-profit"]') === "{$MINUS}₱1,850.00" && $hasClass('[data-new-cell="stock-profit"]', 'money-negative'),
        'retail below capital: profit −₱231.25 in red and the loss warning (checklist E2)');
    T::check($color('[data-new-cell="profit"]') !== $color('.price-compare tbody tr:first-child td'), 'the negative profit really is a different (red) colour', $color('[data-new-cell="profit"]'));
    // The script's figures for many typed values, compared with App\Core\Money (the server's rules).
    $cases = [['1231.25', '1900'], ['₱1,231.25', '1,900.50'], ['0.10', '0.30'], [' 1200 ', 'P 1800'], ['9,999,999,999.99', '0.01'], ['0', '0'],
              ['1,50', '2'], ['1.505', '2'], ['-5', '2'], ["{$MINUS}5", '2'], ['12345678901', '2'], ['1e3', '2'], ['', '2'], ['1 200', '2'], ['00012.5', '13']];
    $qty = 8;
    $bad = [];
    foreach ($cases as [$cap, $ret]) {
        $set('capital_price', $cap);
        $set('retail_price', $ret);
        $c = Money::parse($cap);
        $r = Money::parse($ret);
        $p = $c !== null && $r !== null ? Money::subtract($r, $c) : null;
        $want = [$c === null ? '—' : Money::format($c), $r === null ? '—' : Money::format($r), $p === null ? '—' : Money::format($p), $p === null ? '—' : Money::format(Money::times($p, $qty))];
        $got = [$text('[data-new="capital"]'), $text('[data-new="retail"]'), $text('[data-new="profit"]'), $text('[data-new="stock-profit"]')];
        if ($got !== $want || $isHidden('[data-invalid-hint]') !== ($p !== null)) {
            $bad[] = json_encode([$cap, $ret, $got, $want], JSON_UNESCAPED_UNICODE);
        }
    }
    T::check($bad === [], count($cases) . ' typed pairs (valid, invalid, the largest amounts): the script shows exactly what the server computes', implode(' | ', $bad));
    T::check($text('[data-new="stock-profit"]') === '₱4.00', 'the last pair 00012.5 → 13: ₱0.50 per unit, ₱4.00 for 8');
    $set('capital_price', '9,999,999,999.99');
    $set('retail_price', '0.01');
    T::check($text('[data-new="stock-profit"]') === "{$MINUS}₱79,999,999,999.84", 'the largest loss on 8 units is exact: −₱79,999,999,999.84 (BigInt, no rounding)');
    $set('capital_price', '1231.25');
    $set('retail_price', '1800');
    T::check(!$isHidden('[data-nothing-hint]') && $text('[data-new="profit"]') === '₱568.75', 'back to the current prices: the "same as now" hint again');
    $b->everyView('price-form-loss', "/items/price.php?id=$W", static function () use ($set): void {
        $set('retail_price', '1000');
        $set('note', 'Clearance');
    }, [360, 1280]);

    // ------------------------------------------------------------------------------------------------------------
    T::section('Y3 checklist E4 in the browser: save; the item page opens at its Price history tab');
    $b->viewport(1280, 800);
    $b->go("/items/price.php?id=$W");
    $set('retail_price', '1,900');
    $set('note', 'Supplier raised the price');
    $b->submit('#price-form button[type=submit]');
    T::check(str_ends_with($path(), "/items/view.php?id=$W#pane-prices") && $prices($W) === ['1231.25', '1900.00'], 'saved; the item page', $path());
    T::check(str_contains($body(), 'saved: capital ₱1,231.25 (unchanged), retail ₱1,800.00 → ₱1,900.00; profit per unit ₱668.75'), 'the success message');
    T::check(!$isHidden('#pane-prices') && $isHidden('#pane-moves') && $hasClass('#tab-prices', 'active'), 'the Price history tab is open (from #pane-prices in the address)');
    T::check(str_contains($text('#pane-prices'), 'Supplier raised the price') && str_contains($text('#pane-prices'), '₱568.75') && str_contains($text('#pane-prices'), '₱668.75'),
        'it shows the change with its note and the profit before and after');
    $b->problems();
    $b->everyView('item-price-tab', "/items/view.php?id=$W", $priceTab, [], true);

    // ------------------------------------------------------------------------------------------------------------
    T::section('Y4 checklist E2 in the browser: a price below capital is saved with a warning and shown red');
    $b->viewport(1280, 800);
    $b->go("/items/view.php?id=$E");
    T::check((bool) $b->js('[...document.querySelectorAll(".stat-card")].some(c => c.innerText.includes("Profit per unit") && c.querySelector(".stat-value").textContent === "₱600.00")'), 'checklist E1: capital ₱1,200, retail ₱1,800 → profit per unit ₱600.00');
    $b->submit('a[href$="items/price.php?id=' . $E . '"]');
    T::check(str_ends_with($path(), "/items/price.php?id=$E"), 'the item page\'s Change price button opens the form');
    $set('retail_price', '1150');
    $b->submit('#price-form button[type=submit]');
    T::check($prices($E) === ['1200.00', '1150.00'] && str_contains($body(), 'Retail is below capital: each unit sells at a loss of ₱50.00.'), 'saved, with the warning');
    T::check((bool) $b->js('!!document.querySelector(".alert-warning")') && (bool) $b->js('[...document.querySelectorAll(".stat-negative .stat-value")].some(e => e.textContent === "' . "{$MINUS}₱50.00" . '")'),
        'the Profit per unit card is red: −₱50.00');
    $b->everyView('item-loss', "/items/view.php?id=$E", $priceTab, [360, 1280], true);

    // ------------------------------------------------------------------------------------------------------------
    T::section('Y5 without the system\'s scripts (as with JavaScript off): the form still works, with the server\'s Preview');
    // The browser blocks this system's own script files (assets/js/), so the page runs none of them, as with JavaScript off.
    // (Turning JavaScript off in the browser would also stop this test from reading the page.)
    $b->viewport(1280, 800);
    $b->cdp->send('Network.enable', [], $b->S);
    $b->cdp->send('Network.setBlockedURLs', ['urls' => ['*/rencille/assets/js/*']], $b->S);
    $b->go("/items/price.php?id=$E");
    T::check(!(bool) $b->js('document.documentElement.classList.contains("js")') && !$hasClass('#price-form', 'is-live') && !$isHidden('.preview-button'),
        'no script ran; the Preview button is shown');
    $set('retail_price', '1300');
    $b->submit('.preview-button');
    T::check(str_contains($body(), 'Preview only — nothing was saved yet.') && $text('[data-new="profit"]') === '₱100.00' && $prices($E) === ['1200.00', '1150.00'],
        'Preview: the server shows the new profit ₱100.00; nothing saved');
    $b->shot("$SHOTS/price-form-nojs-preview-1280-" . ((string) $b->js('document.documentElement.dataset.bsTheme')) . '.png', true, 1280, 800);
    $b->submit('#price-form button[type=submit]:not(.preview-button)');
    T::check($prices($E) === ['1200.00', '1300.00'] && str_contains($path(), "/items/view.php?id=$E"), 'Save new prices: saved');
    T::check(!$isHidden('#pane-moves') && !$isHidden('#pane-prices'), 'without JavaScript the item page shows both histories one under the other');
    $b->cdp->send('Network.setBlockedURLs', ['urls' => []], $b->S);
    $b->cdp->send('Network.disable', [], $b->S);
    $b->problems();   // the blocked script loads were reported as load errors on purpose

    // ------------------------------------------------------------------------------------------------------------
    T::section('Y6 the Price History page: every width, filters, category → subcategory');
    $b->everyView('price-history', '/prices/history.php');
    $b->everyView('price-history-item', "/prices/history.php?item=$C", null, [360, 1280]);
    $b->viewport(360, 740);
    $b->go('/prices/history.php');
    T::check($scrollingTables() === '[]' && !$isHidden('.history-table thead th:nth-child(5)'), 'at 360 px the history table fits its card: Item, Retail and Profit/unit all on screen, no scrolling inside', $scrollingTables());
    $b->go("/items/view.php?id=$W");
    $priceTab();
    T::check($scrollingTables() === '[]', 'at 360 px the item page\'s Price history tab fits too', $scrollingTables());
    $b->go('/index.php');
    T::check($scrollingTables() === '[]', 'and the dashboard\'s tables', $scrollingTables());
    $b->viewport(1280, 800);
    $b->go('/prices/history.php');
    $set('f-category', (string) $one("SELECT id FROM categories WHERE code = 'PC'"), 'change');
    $groups = (string) $b->js('JSON.stringify([...document.querySelectorAll("#f-subcategory optgroup")].filter(g => !g.hidden && !g.disabled).map(g => g.label))');
    T::check($groups === '["Computer Parts and Hardware"]', 'choosing a category narrows the subcategory list (app.js)', $groups);
    $set('f-source', 'manual', 'change');
    $b->submit('form.filter-bar button[type=submit]');
    T::check(str_contains($path(), 'category=') && str_contains($path(), 'source=manual') && str_contains($body(), '2 price rows found') && str_contains($body(), 'Clearance of old stock'),
        'Apply: the two price changes of the RAM, with their notes', $path());
    $b->everyView('price-history-filtered', '/prices/history.php?' . explode('?', $path())[1], null, [360, 1280]);

    // ------------------------------------------------------------------------------------------------------------
    T::section('Y7 printing (D10): the Print button and the print layout');
    $b->viewport(1280, 800);
    $b->go('/prices/history.php');
    $b->js('window.__printed = 0; window.print = function () { window.__printed++; };');
    $b->js('document.querySelector("[data-print]").click()');
    T::check((int) $b->js('window.__printed') === 1, 'the Print button opens the browser\'s print dialog');
    $b->viewport(794, 1123);   // A4 portrait at 96 dpi
    $b->cdp->send('Emulation.setEmulatedMedia', ['media' => 'print'], $b->S);
    $b->settle();
    $vis = static fn(string $sel): bool => (bool) $b->js('(() => { const el = document.querySelector(' . json_encode($sel) . '); return !!el && getComputedStyle(el).display !== "none"; })()');
    T::check($vis('.print-header') && !$vis('.filter-bar') && !$vis('.app-sidebar') && !$vis('[data-print]') && !$vis('.app-topbar'),
        'printed: the business header instead of the filters, menus and buttons');
    T::check(str_contains($text('.print-header'), 'RENCILLE COMPUTER AND CELLPHONE REPAIR') && str_contains($text('.print-header'), 'Filters: none') && str_contains($text('.print-header'), 'Printed '),
        'the header: business name, filters, print date');
    T::check($vis('.history-table thead th:nth-child(1)') && $vis('.history-table thead th:nth-child(3)') && $vis('.history-table thead th:nth-child(6)')
        && !$vis('.history-table tbody .print-hide'), 'every column is printed (Date, Capital, Source and note), the phone-width notes are not');
    T::check((string) $b->js('getComputedStyle(document.body).backgroundColor') === 'rgb(255, 255, 255)', 'printouts are light (white paper)');
    T::check(!$vis('.page-head') && (bool) $b->js('(() => { const n = [...document.querySelectorAll(".unchanged-note")].filter(e => e.getClientRects().length > 0); return n.length > 0 && n.every(e => e.getBoundingClientRect().height < parseFloat(getComputedStyle(e).fontSize) * 2); })()'),
        'the title and breadcrumb are not printed twice; "unchanged" stays on one line');
    $b->shot("$SHOTS/price-history-print-0794.png", true, 794, 1123);
    $b->cdp->send('Emulation.setEmulatedMedia', ['media' => ''], $b->S);
    $b->problems();

    // ------------------------------------------------------------------------------------------------------------
    T::section('Y8 checklist E3: the dashboard and item list totals; a potential loss shown red');
    $b->everyView('dashboard', '/index.php', null, [360, 768, 1280, 1920]);
    $b->viewport(1280, 800);
    $b->go('/index.php');
    $cards = (string) $b->js('JSON.stringify([...document.querySelectorAll("[aria-label=\'Money summary\'] .stat-value")].map(e => e.textContent))');
    $exp = $root->query('SELECT SUM(quantity * capital_price), SUM(quantity * retail_price), SUM(quantity * (retail_price - capital_price)) FROM inventory_items WHERE is_archived = 0')->fetch(PDO::FETCH_NUM);
    T::check(array_slice(json_decode($cards, true), 0, 3) === [peso($exp[0]), peso($exp[1]), peso($exp[2])],
        'the money cards equal the database sums of the active items', $cards);
    $b->everyView('items-footer-loss', '/items/index.php?category=' . $one("SELECT id FROM categories WHERE code = 'PC'"), null, [360, 1280]);
    $b->viewport(1280, 800);
    $b->go('/items/index.php?category=' . $one("SELECT id FROM categories WHERE code = 'PC'"));
    T::check(str_contains($text('tfoot'), "{$MINUS}₱606.12") && (bool) $b->js('[...document.querySelectorAll("tfoot .money-negative")].some(e => getComputedStyle(e).display !== "none")'),
        'the item list footer of Computer parts: potential profit −₱606.12, red');
    $change($W, '1231.25', '0');
    $change($A, '1231.25', '0');
    $b->everyView('dashboard-loss', '/index.php', null, [360, 1280]);
    $b->go('/index.php');
    T::check((bool) $b->js('!!document.querySelector("[aria-label=\'Money summary\'] .stat-negative")') && str_contains($body(), 'Retail value is below capital'),
        'potential profit below zero: the card is red and explains it');
    $change($W, '1231.25', '1900');
    $change($A, '1231.25', '1900');

    // ------------------------------------------------------------------------------------------------------------
    T::section('Y9 the longest names and notes the forms accept, without spaces: nothing wider than the screen');
    $long = $add(['name' => 'L' . str_repeat('W', 149), 'subcategory_id' => (string) $LCD, 'capital_price' => '9,999,999,999.99', 'retail_price' => '9,999,999,999.99', 'opening_qty' => '999999']);
    $change($long, '9999999999.99', '0.01', str_repeat('N', 255));
    foreach (['long-price-form' => "/items/price.php?id=$long", 'long-item-tab' => "/items/view.php?id=$long", 'long-history' => "/prices/history.php?item=$long"] as $name => $view) {
        $b->everyView($name, $view, $name === 'long-item-tab' ? $priceTab : null, [360, 768, 1280], true);
    }
    $b->viewport(360, 740);
    $b->go("/prices/history.php?item=$long");
    T::check((bool) $b->js('document.body.innerText.includes("N".repeat(255))') && (bool) $b->js('document.documentElement.scrollWidth <= document.documentElement.clientWidth')
        , 'the full 255-character note is shown, wrapped inside a 360 px screen');
    // ten-billion amounts (the largest a price can be) are wider than what is left of a 360 px screen: there the table box
    // scrolls sideways (Bootstrap .table-responsive), so every column stays reachable; on a computer screen it fits
    echo "  info  at 360 px with ₱9,999,999,999.99 amounts the table box scrolls sideways: ", $scrollingTables(), "\n";
    $b->viewport(1280, 800);
    $b->go("/prices/history.php?item=$long");
    T::check($scrollingTables() === '[]', 'at 1280 px the table with ten-billion amounts and the 255-character note fits its card', $scrollingTables());

    // ------------------------------------------------------------------------------------------------------------
    $disabled = array_filter(array_column($b->summary, 5), static fn($v) => $v !== null);
    echo "\nscreenshots: " . (count($b->summary) + 2) . " in $SHOTS\n";
    if ($disabled) {
        printf("inactive (disabled) items, exempt from WCAG contrast: lowest ratio %.2f:1\n", min($disabled));
    }
} catch (Throwable $e) {
    T::check(false, 'browser checks ran to the end', $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $b->close();
}
T::done();
