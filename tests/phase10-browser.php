<?php
declare(strict_types=1);

/*
 * Phase 10, suite SWEEP: every page of the finished system in real browsers (docs/PLAN.md Section 15, point 5).
 *
 *   Chrome          every page at 360, 768, 1280 and 1920 px, dark and light
 *   Microsoft Edge  every page at 360 and 1280 px, dark and light
 *   Chrome          the keyboard alone: every control of the main pages is reached with Tab and shows where it is; the menu on a
 *                   phone-sized window; logging in, a stock-in and a sale without touching the mouse
 *
 * Every page view gets the checks of Phase 3 suite K (tests/browser-lib.php): no sideways scroll, no console, script, load or
 * CSP errors (so nothing is loaded from outside this computer), contrast WCAG AA from the real colours, labels and names, one
 * h1. The data has long names and large amounts on purpose. Run through tests/phase3-web.sh on a freshly installed test
 * database with RENCILLE_TEST_OUT. Only the browsers started here are closed. Screenshots of views that passed are kept only
 * when named in $KEEP.
 */

require __DIR__ . '/lib.php';
require __DIR__ . '/browser-lib.php';   // Cdp, BrowserSession

use App\Core\Database;
use App\Core\Validator;
use App\Services\BackupService;
use App\Services\CompatibilityService;
use App\Services\InventoryService;
use App\Services\ItemService;
use App\Services\UserService;

$KEEP = ['dashboard-1280-dark', 'dashboard-0360-light', 'check-data-1280-dark', 'check-data-0360-light', 'check-data-wrong-1280-light', 'item-0360-dark', 'item-list-1280-light', 'edge-dashboard-1280-light', 'edge-item-list-0360-dark', 'keyboard-focus-1280-dark'];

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

// ---- the data of a small shop, with long names and large amounts
$root = root_pdo($DB);
$one = static fn(string $sql): int => (int) $root->query($sql)->fetchColumn();
$app = Database::app();
$items = new ItemService($app);
$uid = (int) (new UserService($app))->create('Rencille Owner', 'owner', test_password())['id'];
$codes = $root->query('SELECT code FROM categories ORDER BY sort_order')->fetchAll(PDO::FETCH_COLUMN);
$sub = static fn(int $k): string => (string) $one("SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = '{$codes[$k]}' ORDER BY s.sort_order LIMIT 1");
$add = static function (string $name, int $cat, int $qty, string $capital, string $retail, string $brand = '', string $more = '') use ($items, $uid, $sub): int {
    $v = new Validator(['name' => $name, 'subcategory_id' => $sub($cat), 'item_code' => '', 'brand' => $brand, 'model_number' => '', 'unit' => 'pc', 'capital_price' => $capital, 'retail_price' => $retail,
        'opening_qty' => (string) $qty, 'low_stock_level' => '3', 'description' => $more, 'specifications' => $cat === 0 ? '' : '8 GB DDR4 3200 MHz, 1.2 V', 'compatibility_notes' => $cat === 0 ? '' : 'Any board with DDR4 slots', 'confirm_different' => '1']);
    return (int) $items->create(ItemService::readForm($v, true), $uid)['id'];
};
$part = $add('LCD Samsung Galaxy A12 with frame and fingerprint flex, black', 0, 5, '1200', '1800', 'Samsung', 'Tested. Keep in the box.');
$long = $add(str_repeat('Original replacement assembly ', 5), 0, 2, '999999999.99', '9999999999.99', 'A brand with a rather long name');
$word = $add('SM-A125F/' . str_repeat('X', 90), 0, 0, '10', '8');
$ram = $add('RAM 8 GB', 1, 12, '900', '1350', 'Kingston');
$cam = $add('Dome camera 2 MP', 2, 1, '700', '1100', 'Hikvision');
$wifi = $add('Coin slot', 3, 999999, '350', '500');
$old = $add('Old charger', 0, 0, '50', '80');
$items->archive($old);
for ($i = 1; $i <= 24; $i++) {
    $add("Charging flex $i", 0, $i % 5, (string) (50 + $i), (string) (120 + $i));
}
$compat = new CompatibilityService($app);
$brand = $compat->saveBrand(null, 'Samsung');
$model = $compat->saveModel(null, $brand, 'Galaxy A12', 'SM-A125F, SM-A125M, SM-A125N');
$other = $compat->saveModel(null, $brand, 'Galaxy A12 Nacho with a longer name than usual', null);
$compat->addLinks($part, [$model], 'Incell only; the frame of the A12 Nacho is different');
$inv = new InventoryService($app);
$move = static function (string $how, int $item, array $f) use ($inv, $uid): void {
    $v = new Validator($f + ['movement_date' => date('Y-m-d'), 'reference' => '', 'notes' => '', 'unit_price' => '']);
    $how === 'in' ? $inv->stockIn($item, InventoryService::readStockIn($v), bin2hex(random_bytes(16)), $uid) : $inv->stockOut($item, InventoryService::readStockOut($v), bin2hex(random_bytes(16)), $uid);
};
$move('in', $part, ['quantity' => '5', 'unit_cost' => '1250', 'reference' => 'DR-0001', 'reason' => 'purchase']);
$move('out', $part, ['quantity' => '3', 'unit_price' => '1800', 'reason' => 'sold', 'reference' => 'Walk-in customer']);
$move('out', $ram, ['quantity' => '1', 'unit_price' => '1300', 'reason' => 'used_in_repair', 'reference' => 'JO-0042']);
$bk = new BackupService($app, BackupService::dir());
$file = $bk->create();
$cp = $one("SELECT id FROM categories WHERE code = '{$codes[0]}'");

$VIEWS = ['dashboard' => '/index.php', 'alerts-out' => '/alerts/index.php?tab=out', 'alerts-low' => '/alerts/index.php?tab=low', 'backup' => '/backup/index.php', 'backup-restore' => "/backup/restore.php?file=$file", 'backup-delete' => "/backup/delete.php?file=$file",
    'categories' => '/categories/index.php', 'category-new' => '/categories/category-edit.php', 'category-edit' => "/categories/category-edit.php?id=$cp", 'subcategory-new' => "/categories/subcategory-edit.php?category=$cp", 'subcategory-edit' => "/categories/subcategory-edit.php?id={$sub(0)}",
    'subcategory-delete' => "/categories/delete.php?subcategory={$sub(0)}", 'category-delete' => "/categories/delete.php?category=$cp", 'brands' => '/compatibility/brands.php', 'brand-models' => "/compatibility/brands.php?brand=$brand", 'brand-new' => '/compatibility/brand-edit.php',
    'brand-edit' => "/compatibility/brand-edit.php?id=$brand", 'brand-delete' => "/compatibility/brand-delete.php?id=$brand", 'phone-search' => '/compatibility/index.php', 'phone-found' => '/compatibility/index.php?q=a12', 'phone-model' => "/compatibility/index.php?model=$model",
    'link-note' => "/compatibility/link.php?item=$part&model=$model&do=edit", 'link-remove' => "/compatibility/link.php?item=$part&model=$model&do=remove", 'link-register' => "/compatibility/link.php?do=add&item=$part&model=$other", 'link-choose' => "/compatibility/link.php?item=$part&mq=a12", 'model-new' => "/compatibility/model-edit.php?brand=$brand",
    'model-edit' => "/compatibility/model-edit.php?id=$model", 'model-delete' => "/compatibility/model-delete.php?id=$model", 'item-list' => '/items/index.php', 'item-search' => '/items/index.php?q=a125', 'item-none' => '/items/index.php?q=nothing+here', 'item-archived' => '/items/index.php?archived=1',
    'item-new' => '/items/create.php', 'item-edit' => "/items/edit.php?id=$ram", 'item-price' => "/items/price.php?id=$part", 'item' => "/items/view.php?id=$part", 'item-long' => "/items/view.php?id=$long", 'item-word' => "/items/view.php?id=$word", 'item-old' => "/items/view.php?id=$old",
    'item-archive' => "/items/archive.php?id=$word", 'item-delete' => "/items/delete.php?id=$cam", 'price-history' => '/prices/history.php', 'reports' => '/reports/index.php', 'r-stock-status' => '/reports/stock-status.php', 'r-reorder' => '/reports/reorder.php', 'r-valuation' => '/reports/valuation.php',
    'r-movements' => '/reports/movements.php', 'r-prices' => '/reports/prices.php', 'r-profit' => '/reports/parts-profit.php', 'r-phones' => '/reports/compatibility.php', 'r-no-phones' => '/reports/compatibility.php?show=without', 'set-business' => '/settings/index.php?tab=business',
    'set-inventory' => '/settings/index.php?tab=inventory', 'set-security' => '/settings/index.php?tab=security', 'set-backup' => '/settings/index.php?tab=backup', 'set-account' => '/settings/account.php', 'set-password' => '/settings/password.php', 'check-data' => '/settings/check.php',
    'stock-in-find' => '/stock/in.php?find=flex', 'stock-in' => "/stock/in.php?item=$part", 'stock-out' => "/stock/out.php?item=$part", 'adjust' => "/stock/adjust.php?item=$part", 'movements' => '/stock/movements.php', 'not-found' => '/items/view.php?id=999999', 'already-set-up' => '/setup.php'];

// every page file that shows something is in the list
$PROJECT = dirname(__DIR__);
$shown = array_map(static fn(string $p): string => substr(strtok($p, '?'), 1), array_values($VIEWS));
$missing = [];
foreach (array_merge(glob("$PROJECT/*.php"), glob("$PROJECT/*/*.php")) as $f) {
    $rel = substr(str_replace('\\', '/', $f), strlen(str_replace('\\', '/', $PROJECT)) + 1);
    if (!preg_match('#^(app|database|docs|storage|tests|tools)/#', $rel) && !in_array($rel, $shown, true)
        && !in_array($rel, ['login.php', 'logout.php', 'theme.php', 'backup/create.php', 'backup/download.php', 'items/restore.php', 'compatibility/api-models.php', 'items/api-similar.php', 'stock/items.php'], true)) {
        $missing[] = $rel;
    }
}
T::section('the list of pages');
T::check($missing === [], count($VIEWS) . ' addresses cover every page (the others are the login page, seen below, and addresses that only save, send a file or answer JSON)', implode(', ', $missing));

$login = static function (BrowserSession $b): void {
    $b->go('/login.php');
    $b->js('document.getElementById("username").value = "owner"; document.getElementById("password").value = ' . json_encode(test_password()) . ';');
    $b->submit('form button[type=submit].btn-primary');
};
$sweep = static function (BrowserSession $b, string $prefix, array $widths) use ($VIEWS, $login): void {
    foreach (BrowserSession::THEMES as $th) {
        $b->viewport(1280, 800);
        $b->go('/login.php');
        $b->theme($th);
        foreach ($widths as $w) {
            $b->viewport($w, BrowserSession::WIDTHS[$w]);
            $b->go('/login.php');
            $b->inspect("{$prefix}login", $w, $th, false);
        }
        $login($b);
        $b->theme($th);
        foreach ($VIEWS as $name => $path) {
            foreach ($widths as $w) {
                $b->viewport($w, BrowserSession::WIDTHS[$w]);
                $b->go($path);
                $b->inspect($prefix . $name, $w, $th, $w < 1920);
            }
        }
        $b->viewport(1280, 800);
        $b->go('/index.php');
        $b->submit('form[action$="logout.php"] button');
    }
};

$browsers = [];
try {
    T::section('Chrome: every page at 4 widths, dark and light');
    $b = $browsers[] = new BrowserSession($BASE, $TDIR, $SHOTS);
    $b->start();
    $sweep($b, '', [360, 768, 1280, 1920]);

    // --------------------------------------------------------------------------------------------------------
    T::section('Check data with a problem');
    $login($b);
    $root->exec("UPDATE inventory_items SET quantity = quantity + 2 WHERE id = $part");
    $root->exec("UPDATE inventory_items SET retail_price = retail_price - 1 WHERE id = $long");
    foreach (['dark', 'light'] as $th) {
        $b->viewport(1280, 800);
        $b->go('/settings/check.php');
        $b->theme($th);
        foreach ([360, 1280] as $w) {
            $b->viewport($w, BrowserSession::WIDTHS[$w]);
            $b->go('/settings/check.php');
            $b->inspect('check-data-wrong', $w, $th);
        }
    }
    T::check(str_contains((string) $b->js('document.body.innerText'), 'Some checks found a problem'), 'the page says so');
    $root->exec("UPDATE inventory_items SET quantity = quantity - 2 WHERE id = $part");
    $root->exec("UPDATE inventory_items SET retail_price = retail_price + 1 WHERE id = $long");

    // --------------------------------------------------------------------------------------------------------
    T::section('Chrome: the keyboard alone');
    $b->cdp->send('Emulation.setFocusEmulationEnabled', ['enabled' => true], $b->S);
    $b->viewport(1280, 800);
    $b->go('/index.php');
    $b->theme('dark');
    // What has the focus: a number per element, whether it can be seen, and how the focus is shown.
    $focus = static fn(): array => json_decode((string) $b->js(<<<'JS'
        (() => {
          const el = document.activeElement;
          if (!el || el === document.body) return JSON.stringify({n: 0});
          window.__k = window.__k || new Map(); if (!window.__k.has(el)) window.__k.set(el, window.__k.size + 1);
          const r = el.getBoundingClientRect(), cs = getComputedStyle(el);
          const ring = s => (s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) > 0) || s.boxShadow !== 'none';
          return JSON.stringify({n: window.__k.get(el), tag: el.tagName, text: (el.innerText || el.getAttribute('aria-label') || el.name || el.id || '').trim().slice(0, 40),
            seen: r.width > 0 && r.height > 0 && r.bottom > 0 && r.top < innerHeight && r.right > 0 && r.left < innerWidth && cs.visibility === 'visible' && parseFloat(cs.opacity) > 0,
            ring: ring(cs) || (el.parentElement && ring(getComputedStyle(el.parentElement)))});
        })()
        JS), true);
    $controls = static fn(): int => (int) $b->js(<<<'JS'
        (() => {
          const radios = new Set(); let n = 0;
          for (const el of document.querySelectorAll('a[href], button, input:not([type=hidden]), select, textarea, summary, [tabindex="0"]')) {
            const r = el.getBoundingClientRect(), cs = getComputedStyle(el);
            if (el.disabled || el.tabIndex < 0 || r.width === 0 || r.height === 0 || cs.visibility !== 'visible' || el.closest('details:not([open]) > :not(summary)')) continue;
            if (el.type === 'radio') { if (radios.has(el.name)) continue; radios.add(el.name); }
            n++;
          }
          return n;
        })()
        JS);
    foreach (['/index.php', '/items/index.php', '/items/create.php', "/items/view.php?id=$part", "/stock/in.php?item=$part", "/stock/out.php?item=$part", '/compatibility/brands.php', '/reports/stock-status.php', '/backup/index.php', '/settings/check.php'] as $p) {
        $b->go($p);
        $want = $controls();
        $seen = [];
        $bad = [];
        $parts = 0;
        for ($i = 0; $i < $want + 15; $i++) {
            $b->key('Tab');
            $f = $focus();
            if ($f['n'] !== 0 && $f['n'] === array_key_last($seen) && ++$parts <= 5) {   // a date field: day, month, year and the calendar button
                $i--;
                continue;
            }
            $parts = 0;
            if ($f['n'] === 0 || isset($seen[$f['n']])) {
                break;   // once around
            }
            $seen[$f['n']] = true;
            if (!$f['seen'] || !$f['ring']) {   // something still moving (the skip link, scrolling) gets a moment
                usleep(250000);
                $f = $focus();
            }
            if (!$f['seen'] || !$f['ring']) {
                $bad[] = "$f[tag] \"$f[text]\"" . ($f['seen'] ? '' : ' not visible') . ($f['ring'] ? '' : ' no focus mark');
            }
        }
        T::check($bad === [] && count($seen) >= $want, "$p: Tab reaches all $want controls in order, each visible and marked, and gets out again", count($seen) . " reached\n" . implode("\n", array_slice($bad, 0, 10)));
        if ($p === '/items/index.php') {
            $b->go($p);
            for ($i = 0; $i < 6; $i++) {
                $b->key('Tab');
            }
            $b->settle();
            $b->shot("$SHOTS/keyboard-focus-1280-dark.png", false, 1280, 800);
        }
    }

    $b->go('/items/index.php');
    $b->key('Tab');
    $f = $focus();
    $b->key('Enter');
    $b->settle();
    $b->key('Tab');
    T::check(str_contains(strtolower($f['text']), 'skip') && $b->js('!!document.activeElement.closest("main")') === true, 'the first Tab offers "' . $f['text'] . '", and it jumps past the menu');

    $b->viewport(360, 740);
    $b->go('/index.php');
    $opened = false;
    for ($i = 0; $i < 6 && !$opened; $i++) {
        $b->key('Tab');
        $opened = $b->js('document.activeElement.getAttribute("data-bs-toggle") === "offcanvas"') === true;
    }
    $b->key('Enter');
    usleep(600000);
    $b->key('Tab');
    $inside = $b->js('!!document.querySelector("#sidebar.show") && !!document.activeElement.closest("#sidebar")');
    $b->key('Escape');
    usleep(600000);
    T::check($opened && $inside === true && $b->js('!document.querySelector("#sidebar.show") && document.activeElement.getAttribute("data-bs-toggle") === "offcanvas"') === true, 'phone-sized window: the menu opens with Enter, keeps the focus inside, closes with Esc, and the focus returns to the button', json_encode([$opened, $inside, $b->js('document.activeElement.outerHTML.slice(0, 200)')]));
    $b->problems();

    // A stock-in and a sale without the mouse
    $b->viewport(1280, 800);
    $b->go('/index.php');
    $b->submit('form[action$="logout.php"] button');
    $tabTo = static function (string $js) use ($b): bool {   // presses Tab until the condition on the focused element holds
        for ($i = 0; $i < 90; $i++) {
            if ($b->js("(el => !!($js))(document.activeElement)") === true) {
                return true;
            }
            $b->key('Tab');
        }
        return false;
    };
    $ok = [$tabTo('el.id === "username"')];
    $b->type('owner');
    $b->key('Tab');
    $b->type(test_password());
    $b->load(static fn() => $b->key('Enter'));
    T::check($ok === [true] && str_ends_with((string) $b->js('location.pathname'), '/index.php'), 'logging in: type, Tab, type, Enter');
    $q = $one("SELECT quantity FROM inventory_items WHERE id = $ram");
    $b->go("/items/view.php?id=$ram");
    $ok = [$tabTo('el.tagName === "A" && /stock\/in\.php\?item=/.test(el.href) && el.closest("main")')];
    $b->load(static fn() => $b->key('Enter'));
    $ok[] = $tabTo('el.id === "quantity"');
    $b->type('4');
    $ok[] = $tabTo('el.id === "unit_cost"');
    $b->js('document.activeElement.select()');
    $b->type('920');
    $b->load(static fn() => $b->key('Enter'));
    T::check($ok === [true, true, true] && $one("SELECT quantity FROM inventory_items WHERE id = $ram") === $q + 4, 'a stock-in of 4: from the item page with Tab, Enter and the number keys', json_encode($ok) . ' ' . $b->js('location.href'));
    $b->go("/stock/out.php?item=$ram");
    $ok = [$tabTo('el.id === "quantity"')];
    $b->type('1');
    $ok[] = $tabTo('el.name === "reason"');
    $b->type('s');   // Sold
    $b->key('Tab');
    $ok[] = $b->js('document.querySelector("[name=reason]").value') === 'sold';
    $ok[] = $tabTo('el.type === "submit" && el.closest("main")');
    $b->load(static fn() => $b->key('Enter'));
    $ok[] = $tabTo('el.type === "submit" && el.closest("main")');
    $b->load(static fn() => $b->key('Enter'));
    T::check($ok === [true, true, true, true, true] && $one("SELECT quantity FROM inventory_items WHERE id = $ram") === $q + 3, 'a sale of 1: quantity, reason, review, confirm', json_encode($ok) . ' ' . $b->js('location.href'));
    $p = $b->problems();
    T::check($p === [], 'no browser errors meanwhile', implode("\n", $p));
    $b->close();
    $browsers = [];

    // --------------------------------------------------------------------------------------------------------
    T::section('Microsoft Edge: every page at 360 and 1280 px, dark and light');
    // The folder's name must be unlike anything else: BrowserSession recognizes its own processes by it, and a folder named
    // just "edge" would match every Edge window of this computer.
    $edgeDir = "$TDIR/" . basename($TDIR) . '-edge';
    mkdir($edgeDir);
    $e = $browsers[] = new BrowserSession($BASE, $edgeDir, $SHOTS);
    $e->start('msedge.exe');
    $sweep($e, 'edge-', [360, 1280]);
    $e->close();
    $browsers = [];

    $n = 0;
    $failed = 0;
    foreach (array_merge($b->summary, $e->summary) as [$name, $w, $th, $ok, , , $file]) {   // only this run's own files, in its own folder
        $n++;
        $failed += $ok ? 0 : 1;
        if ($ok && !in_array(basename($file, '.png'), $KEEP, true)) {
            unlink("$SHOTS/$file");
        }
    }
    echo "\nscreenshots: " . count(glob("$SHOTS/*.png")) . " kept of $n page views ($failed with a problem) in $SHOTS\n";
} catch (Throwable $x) {
    T::check(false, 'browser checks ran to the end', $x->getMessage() . ' @ ' . basename($x->getFile()) . ':' . $x->getLine());
} finally {
    foreach ($browsers as $x) {
        $x->close();
    }
}
T::done();
