<?php
declare(strict_types=1);

/*
 * Phase 8, suite O: the search results and the report pages in a real browser (headless Chrome) at 360, 768, 1280 and
 * 1920 px wide, dark and light. Every page view gets the checks of Phase 3 suite K (tests/browser-lib.php): no sideways
 * scroll, no console/script/load/CSP errors, contrast WCAG AA from the real colours, labels and names, one h1; and no
 * table is cut off or needs scrolling.
 * It also searches from the top bar like a person, uses the report filters, and checks every report's printout from
 * dark mode (checklist I5): white paper, the business header with filters and date, every column, within A4 margins,
 * readable texts, and a real A4 PDF made by Chrome. Then the longest names, notes and amounts the forms accept.
 *
 * Run through tests/phase3-web.sh (temporary Apache in test mode) on a freshly installed test database, with
 * RENCILLE_TEST_OUT set to the run's results folder. Chrome runs with its own profile inside the run's temporary
 * folder and is closed at the end (only the processes it started are ever stopped). Screenshots of views that passed
 * are kept only when named in $KEEP; a view that fails always keeps its screenshot.
 */

require __DIR__ . '/lib.php';
require __DIR__ . '/browser-lib.php';   // Cdp, BrowserSession

use App\Core\Database;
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
$body = static fn(): string => (string) $b->js('document.body.innerText');
$path = static fn(): string => (string) $b->js('location.pathname + location.search + location.hash');
$scrollingTables = static fn(): string => (string) $b->js('JSON.stringify([...document.querySelectorAll(".table-responsive")].filter(e => e.offsetParent !== null && e.scrollWidth > e.clientWidth + 1).map(e => (e.closest("[id]") || {}).id + ": " + e.scrollWidth + " > " + e.clientWidth))');
$waitFor = static fn(string $cond, int $ms = 5000): bool => (bool) $b->js('new Promise(r => { const t0 = performance.now(); (function w() { let ok = false; try { ok = !!(' . $cond
    . '); } catch (e) {} if (ok) r(true); else if (performance.now() - t0 > ' . $ms . ') r(false); else setTimeout(w, 50); })(); })', true);
$LCD = $sub('CP', 'LCD / Display');
$BAT = $sub('CP', 'Battery');
$RAM = $sub('PC', 'RAM');
$SSD = $sub('PC', 'SSD / HDD');
$KEEP = ['search-0360-dark', 'search-1280-light', 'reports-1280-dark', 'valuation-1280-light', 'movements-1280-dark', 'movements-0360-light', 'reorder-0360-dark', 'parts-profit-1280-light', 'compatibility-0768-dark'];
$REPORTS = ['valuation' => 'Inventory Valuation', 'stock-status' => 'Stock Status', 'reorder' => 'Reorder List', 'movements' => 'Stock Movements',
    'prices' => 'Price Changes', 'parts-profit' => 'Recorded Parts Profit', 'compatibility' => 'Phone Compatibility'];

// Sample stock: LCDs and a battery registered for phone models, RAM with specifications, an item sold below capital, an
// empty SSD, a name with HTML in it, price changes, and movements in this month and the one before.
$cs = new CompatibilityService($app);
$samsung = $cs->saveBrand(null, 'Samsung');
$apple = $cs->saveBrand(null, 'Apple');
$a12 = $cs->saveModel(null, $samsung, 'Galaxy A12', 'SM-A125F, SM-A127F');
$m12 = $cs->saveModel(null, $samsung, 'Galaxy M12', 'SM-M127F');
$cs->saveModel(null, $samsung, 'Galaxy S21 Ultra', 'SM-G998B');
$ip11 = $cs->saveModel(null, $apple, 'iPhone 11', 'A2221');
$L = $add(['name' => 'LCD Incell A12/M12 with frame', 'subcategory_id' => (string) $LCD, 'brand' => 'OEM', 'model_number' => 'LX-125', 'capital_price' => '700', 'retail_price' => '1100', 'opening_qty' => '9', 'low_stock_level' => '8']);
$cs->addLinks($L, [$a12, $m12], 'Remove the old frame first');
$I = $add(['name' => 'LCD iPhone 11 Incell', 'subcategory_id' => (string) $LCD, 'capital_price' => '1200', 'retail_price' => '1800', 'opening_qty' => '3']);
$cs->addLinks($I, [$ip11], '');
$W = $add(['name' => 'Battery Samsung A12', 'subcategory_id' => (string) $BAT, 'capital_price' => '450', 'retail_price' => '750', 'opening_qty' => '8']);
$R = $add(['name' => 'Kingston Fury Beast', 'subcategory_id' => (string) $RAM, 'brand' => 'Kingston', 'model_number' => 'KF426C16BB/8', 'capital_price' => '850.50', 'retail_price' => '1200', 'opening_qty' => '27', 'specifications' => '8GB DDR4 2666MHz, 1.2V, black heat spreader']);
$E = $add(['name' => 'SSD 240GB Kingston A400', 'subcategory_id' => (string) $SSD, 'capital_price' => '1100', 'retail_price' => '990']);
$add(['name' => 'LCD <img src=x onerror="window.__xss=1"> test', 'subcategory_id' => (string) $LCD, 'capital_price' => '10', 'retail_price' => '20', 'opening_qty' => '1', 'specifications' => 'samsung <script>window.__xss=1</script> a12']);
$move('in', $I, ['quantity' => 5, 'unit_cost' => '1320.00', 'reason' => 'purchase', 'reference' => 'DR-1001']);
$move('out', $L, ['quantity' => 2, 'reason' => 'sold', 'unit_price' => '1100.00', 'reference' => 'OR-2231']);
$move('out', $W, ['quantity' => 1, 'reason' => 'used_in_repair', 'unit_price' => '800.00', 'reference' => 'JO-0044', 'notes' => 'Galaxy A12, no power']);
$move('out', $R, ['quantity' => 1, 'reason' => 'sold', 'unit_price' => '800.00', 'notes' => 'Last of the old stock, below capital']);
$move('out', $W, ['quantity' => 5, 'reason' => 'defective', 'movement_date' => date('Y-m-20', strtotime('first day of last month'))]);
$move('adjust', $R, ['counted' => 25, 'reason' => 'physical_count', 'notes' => 'Monthly count']);

try {
    $b->start();

    // ------------------------------------------------------------------------------------------------------------
    T::section('O1 the search from the top bar; results with their reason at every width');
    $b->viewport(1280, 800);
    $b->go('/login.php');
    $set('username', 'owner');
    $set('password', test_password());
    $b->submit('form button[type=submit]');
    T::check(str_ends_with($path(), '/index.php'), 'logged in', $path());
    $b->problems();
    $b->js('document.querySelector(".topbar-search input[name=q]").value = "samsung a12 lcd"');
    $b->load(static fn() => $b->js('document.querySelector(".topbar-search").requestSubmit()'));
    T::check(str_contains($path(), '/items/index.php?q=samsung+a12+lcd') && str_contains($body(), '2 items found')
        && preg_match('/Compatible with Samsung Galaxy A12\s+— registered/u', $body()) === 1, 'H2, H3 "samsung a12 lcd" in the top bar: the LCD registered for the A12, with the reason', $path());
    T::check(str_contains($body(), 'samsung <script>window.__xss=1</script> a12') && (bool) $b->js('window.__xss === undefined && document.querySelector("main img") === null'),
        'a found text with HTML in it is shown as text (nothing runs)');
    $noScroll = static function (string $what) use ($b, $scrollingTables): callable {
        return static function (int $w, string $th) use ($b, $scrollingTables, $what): void {
            if ($th === 'dark') {
                T::check($scrollingTables() === '[]', "$what at $w px: no table is cut off or needs scrolling", $scrollingTables());
            }
        };
    };
    $b->everyView('search', '/items/index.php?q=samsung+a12', static function (int $w, string $th) use ($b): void {
        if ($th === 'dark') {
            $width = static fn(): int => (int) $b->js('document.querySelector(".items-table").parentNode.scrollWidth');
            $with = $width();
            $b->js('document.querySelectorAll(".match-note").forEach(e => { e.style.display = "none"; })');
            $without = $width();
            $b->js('document.querySelectorAll(".match-note").forEach(e => { e.style.display = ""; })');
            T::check($with === $without && (int) $b->js('document.querySelectorAll(".match-note").length') > 0, "the reasons do not make the item list wider at $w px", "$with, without them $without");
        }
    }, [], true);
    $b->everyView('search-empty', '/items/index.php?q=zzz+phone&status=low', null, [360, 1280]);
    T::check(str_contains($body(), 'No items match these filters. Nothing was found for “zzz phone”'), 'H5 nothing found: a friendly message');

    // ------------------------------------------------------------------------------------------------------------
    T::section('O2 the Reports page and R1-R7 at every width, dark and light');
    $b->everyView('reports', '/reports/index.php');
    foreach ($REPORTS as $k => $title) {
        $b->everyView($k, "/reports/$k.php", $noScroll($title), [], true);
    }
    T::check($b->js('window.__xss === undefined') === true, 'names with HTML in them are shown as text');

    // ------------------------------------------------------------------------------------------------------------
    T::section('O3 the filters, used like a person');
    $b->viewport(1280, 800);
    $b->go('/reports/index.php');
    $b->load(static fn() => $b->js('document.querySelector("a[href$=\'reports/movements.php\'].stretched-link").click()'));
    T::check(str_contains($path(), '/reports/movements.php') && $b->js('document.getElementById("f-from").value') === date('Y-m-01') && $b->js('document.getElementById("f-to").value') === $TODAY,
        'a card opens its report; R4 starts with this month', $path());
    $set('f-category', (string) $one("SELECT id FROM categories WHERE code = 'PC'"), 'change');
    $open = json_decode((string) $b->js('JSON.stringify([...document.querySelectorAll("#f-subcategory optgroup")].filter(g => !g.hidden && !g.disabled).map(g => g.label))'), true);
    T::check(count($open) === 1, 'choosing a category leaves only its subcategories to choose from', json_encode($open));
    $set('f-subcategory', (string) $RAM, 'change');
    $set('f-reason', 'sold', 'change');
    $b->submit('form.filter-bar button[type=submit]');
    T::check(str_contains($text('.print-header'), 'RAM') && str_contains($text('.print-header'), 'Reason Sold') && str_contains($body(), 'Kingston Fury Beast') && !str_contains($body(), 'Battery Samsung'),
        'R4 for RAM, sold: only that movement; the print header names the filters', trim($text('.print-header')));
    $b->load(static fn() => $b->js('[...document.querySelectorAll("form.filter-bar a")].find(a => a.textContent.trim() === "Clear").click()'));
    T::check(str_ends_with($path(), '/reports/movements.php') && str_contains($body(), 'LCD Incell A12/M12'), 'Clear: this month, every item again', $path());

    // ------------------------------------------------------------------------------------------------------------
    T::section('O4 checklist I5: every report printed from dark mode');
    $vis = static fn(string $sel): bool => (bool) $b->js('(() => { const el = document.querySelector(' . json_encode($sel) . '); return !!el && getComputedStyle(el).display !== "none"; })()');
    $tooWide = static fn(): string => (string) $b->js('JSON.stringify([...document.querySelectorAll("table")].map(t => t.getBoundingClientRect()).filter(r => r.right > innerWidth + 1 || r.width > innerWidth).map(r => r.width + " > " + innerWidth)'
        . '.concat([...document.querySelectorAll("th, td")].filter(c => c.offsetParent !== null && c.scrollWidth > c.clientWidth + 1).map(c => "cell: " + c.textContent.trim().slice(0, 40))))');
    $hiddenCols = static fn(): int => (int) $b->js('[...document.querySelectorAll("thead th")].filter(th => getComputedStyle(th).display === "none").length');
    $checkJs = browser_check_js();
    /** The printed page as it is now: light, header, every column, A4 width, readable. */
    $printed = static function (string $k, string $title) use ($b, $vis, $text, $tooWide, $hiddenCols, $checkJs): void {
        $head = trim((string) preg_replace('/\s+/u', ' ', $text('.print-header')));
        T::check($b->js('document.documentElement.getAttribute("data-bs-theme")') === 'dark' && $b->js('getComputedStyle(document.body).backgroundColor') === 'rgb(255, 255, 255)',
            "$title: dark mode on, the paper is white");
        T::check($vis('.print-header') && str_starts_with($head, "RENCILLE COMPUTER AND CELLPHONE REPAIR $title") && str_contains($head, 'Filters: ') && str_contains($head, 'Printed ' . date('M j, Y'))
            && !$vis('.page-head') && !$vis('.filter-bar') && !$vis('.app-sidebar') && !$vis('.app-topbar') && !$vis('[data-print]'),
            '  the business header with title, filters and print date; no menus, filters or buttons', $head);
        T::check($hiddenCols() === 0 && !$vis('tbody .print-hide') && $tooWide() === '[]', '  every column, within A4 margins (717 px), nothing cut off', $hiddenCols() . ' hidden; ' . $tooWide());
        $r = json_decode((string) $b->js($checkJs), true);
        T::check($r['contrast'] === [] && $r['overflow'] === null && $r['unknown'] === [], "  every text is readable on paper ({$r['checked']} texts)", json_encode([$r['contrast'], $r['overflow'], $r['unknown']], JSON_UNESCAPED_SLASHES));
    };
    foreach ($REPORTS as $k => $title) {
        $b->viewport(1280, 800);
        $b->go("/reports/$k.php");
        $b->theme('dark');
        $b->js('window.__printed = 0; window.print = function () { window.__printed++; };');
        $b->js('document.querySelector("[data-print]").click()');
        $clicks = (int) $b->js('window.__printed');
        $b->viewport(717, 1046);   // A4 portrait without Chrome's default margins, at 96 dpi
        $b->cdp->send('Emulation.setEmulatedMedia', ['media' => 'print'], $b->S);
        $b->settle();
        $printed($k, $title);
        $b->shot("$SHOTS/print-$k.png", true, 717, 1046);
        $b->cdp->send('Emulation.setEmulatedMedia', ['media' => ''], $b->S);
        $pdf = base64_decode((string) $b->cdp->send('Page.printToPDF', ['paperWidth' => 8.27, 'paperHeight' => 11.69, 'printBackground' => false], $b->S)['data']);
        T::check($clicks === 1 && str_starts_with($pdf, '%PDF-') && preg_match_all('#/Type\s*/Page\b#', $pdf) >= 1, '  the Print button opens the print dialog; Chrome prints it to an A4 PDF (' . preg_match_all('#/Type\s*/Page\b#', $pdf) . ' page(s))');
        $b->problems();
    }

    foreach (['Movement History (Phase 7)' => '/stock/movements.php', 'Price History (Phase 6)' => '/prices/history.php', 'a report with a notice' => '/reports/movements.php?from=2026-02-31&to='] as $what => $view) {
        $b->go($view);
        $b->theme('dark');
        $b->cdp->send('Emulation.setEmulatedMedia', ['media' => 'print'], $b->S);
        $b->settle();
        $r = json_decode((string) $b->js($checkJs), true);
        T::check($r['contrast'] === [] && $r['checked'] > 20, "$what printed from dark mode: every text is readable on paper ({$r['checked']} texts)", json_encode($r['contrast'], JSON_UNESCAPED_SLASHES));
        $b->cdp->send('Emulation.setEmulatedMedia', ['media' => ''], $b->S);
    }
    $b->problems();

    // ------------------------------------------------------------------------------------------------------------
    T::section('O5 the longest names, notes and amounts the forms accept');
    $long = $add(['name' => 'L' . str_repeat('W', 149), 'subcategory_id' => (string) $LCD, 'capital_price' => '9,999,999,999.99', 'retail_price' => '9,999,999,999.99', 'opening_qty' => '999990']);
    $move('in', $long, ['quantity' => 9, 'unit_cost' => '9999999999.99', 'reason' => 'other', 'reference' => str_repeat('R', 100), 'notes' => str_repeat('N', 255)]);
    $move('out', $long, ['quantity' => 999999, 'reason' => 'sold', 'unit_price' => '9999999999.99', 'reference' => str_repeat('S', 100), 'notes' => str_repeat('M', 255)]);
    $move('in', $long, ['quantity' => 999999, 'unit_cost' => '9999999999.99', 'reason' => 'other', 'notes' => 'back']);
    $cs->addLinks($long, [$a12], str_repeat('K', 255));
    $b->everyView('long-search', '/items/index.php?q=' . str_repeat('W', 100), null, [360, 1280]);
    foreach ($REPORTS as $k => $title) {
        $b->everyView("long-$k", "/reports/$k.php", $k === 'reorder' ? $noScroll("$title, longest values,") : null, [360, 1280], true);
        $b->viewport(717, 1046);
        $b->cdp->send('Emulation.setEmulatedMedia', ['media' => 'print'], $b->S);
        $b->go("/reports/$k.php");
        T::check($tooWide() === '[]', "$title with the longest values: still fits the paper", $tooWide());
        if (in_array($k, ['valuation', 'parts-profit', 'movements'], true)) {
            $b->shot("$SHOTS/long-print-$k.png", true, 717, 1046);
        }
        $b->cdp->send('Emulation.setEmulatedMedia', ['media' => ''], $b->S);
    }

    // ------------------------------------------------------------------------------------------------------------
    foreach ($b->summary as [$name, $w, $th, $ok, , , $file]) {   // only this run's own files, in its own folder
        if ($ok && !in_array(basename($file, '.png'), $KEEP, true)) {
            unlink("$SHOTS/$file");
        }
    }
    echo "\nscreenshots: " . count(glob("$SHOTS/*.png")) . ' kept of ' . count($b->summary) . " page views and the printouts in $SHOTS\n";
    $bad = (int) $one('SELECT COUNT(*) FROM inventory_items i LEFT JOIN (SELECT item_id, SUM(quantity_change) AS s FROM stock_movements GROUP BY item_id) m ON m.item_id = i.id
                        WHERE i.quantity <> COALESCE(m.s, 0)');
    T::check($bad === 0, 'each item\'s stock still equals the sum of its movements');
} catch (Throwable $e) {
    T::check(false, 'browser checks ran to the end', $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $b->close();
}
T::done();
