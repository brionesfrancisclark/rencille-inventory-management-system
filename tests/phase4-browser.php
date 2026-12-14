<?php
declare(strict_types=1);

/*
 * Phase 4, suite B: the inventory and category pages in a real browser (headless Chrome) at 360, 768, 1280
 * and 1920 px wide, dark and light. Every page view gets the checks of Phase 3 suite K (tests/browser-lib.php):
 * no sideways scroll, no console/script/load/CSP errors, contrast WCAG AA from the real colours, labels and
 * names, one h1; a screenshot of each goes to <run results folder>/screenshots/.
 * It also drives the forms like a person: the Add Item form's category list, field toggles, live profit,
 * code upper-casing and live similar-items warning (assets/js/item-form.js), saving an item, the history tabs,
 * the list filter, archiving, deleting, adding a subcategory.
 *
 * Run through tests/phase3-web.sh (temporary Apache in test mode) on a freshly installed test database, with
 * RENCILLE_TEST_OUT set to the run's results folder. Chrome runs with its own profile inside the run's
 * temporary folder and is closed at the end (only the processes it started are ever stopped).
 */

require __DIR__ . '/lib.php';
require __DIR__ . '/browser-lib.php';   // Cdp, BrowserSession

use App\Core\Database;
use App\Core\Validator;
use App\Services\ItemService;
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
$catId = static fn(string $code): int => (int) $one('SELECT id FROM categories WHERE code = ?', [$code]);
$catName = static fn(string $code): string => (string) $one('SELECT name FROM categories WHERE code = ?', [$code]);
$sub = static fn(string $cat, string $name): int => (int) $one(
    'SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = ? AND s.name = ?', [$cat, $name]);
$itemId = static fn(string $name): int => (int) $one('SELECT id FROM inventory_items WHERE name = ?', [$name]);

$app = Database::app();
$items = new ItemService($app);
$uid = (int) (new UserService($app))->create('Rencille Owner', 'owner', test_password())['id'];
/** Adds an item the way the Add form does (no errors, no exact duplicate expected). */
$add = static function (array $f) use ($items, $uid): int {
    $v = new Validator($f + ['item_code' => '', 'brand' => '', 'model_number' => '', 'unit' => 'pc', 'opening_qty' => '0', 'low_stock_level' => '',
        'description' => '', 'specifications' => '', 'compatibility_notes' => '']);
    $d = ItemService::readForm($v, true);
    $c = $v->errors() === [] ? $items->check($d) : ['errors' => [], 'duplicate' => null];
    if ($v->errors() !== [] || $c['errors'] !== [] || $c['duplicate'] !== null) {
        throw new RuntimeException('test item not valid: ' . json_encode([$v->errors(), $c['errors'], $c['duplicate']]));
    }
    return $items->create($d, $uid)['id'];
};

$b = new BrowserSession($BASE, $TDIR, $SHOTS);
/** Sets a field like typing/choosing does (value, then the input or change event). */
$set = static function (string $id, string $value, string $event = 'input') use ($b): void {
    $b->js('(() => { const el = document.getElementById(' . json_encode($id) . '); el.value = ' . json_encode($value)
        . '; el.dispatchEvent(new Event(' . json_encode($event) . ', {bubbles: true})); })()');
};
$text = static fn(string $sel): string => (string) $b->js('(document.querySelector(' . json_encode($sel) . ') || {}).textContent || ""');
$isHidden = static fn(string $sel): bool => (bool) $b->js('(() => { const el = document.querySelector(' . json_encode($sel) . '); return !el || el.hidden || el.closest("[hidden]") !== null || getComputedStyle(el).display === "none"; })()');
$body = static fn(): string => (string) $b->js('document.body.innerText');
$path = static fn(): string => (string) $b->js('location.pathname + location.search');
/** Waits (up to 5 s) until a JS condition is true. */
$until = static function (string $cond) use ($b): bool {
    for ($i = 0; $i < 50; $i++) {
        if ($b->js($cond)) {
            return true;
        }
        usleep(100000);
    }
    return false;
};

try {
    $b->start();

    // ------------------------------------------------------------------------------------------------------------
    T::section('W1 logging in in the browser; the item list with no items yet');
    $b->viewport(1280, 800);
    $b->go('/login.php');
    $set('username', 'owner');
    $set('password', test_password());
    $b->submit('form button[type=submit]');
    T::check(str_ends_with($path(), '/index.php'), 'the login form, sent from the browser, opens the dashboard', $path());
    $b->problems();
    $b->everyView('items-empty', '/items/index.php');

    // ------------------------------------------------------------------------------------------------------------
    T::section('W2 the Add Item form, empty');
    $b->everyView('item-add', '/items/create.php');

    // ------------------------------------------------------------------------------------------------------------
    T::section('W3 the Add Item form while typing (assets/js/item-form.js)');
    $b->viewport(1280, 800);
    $b->go('/items/create.php');
    $b->theme('dark');
    $groups = 'Array.from(document.querySelectorAll("#subcategory_id optgroup")).filter(g => !g.hidden && !g.disabled).map(g => g.label)';
    T::check(count((array) $b->js($groups)) === 4 && $b->js('document.getElementById("item_code").placeholder') === 'Automatic',
        'no main category chosen: every subcategory group is offered, the code hint says "Automatic"');
    $set('category_pick', (string) $catId('PC'), 'change');
    T::check($b->js($groups) === [$catName('PC')] && $b->js('document.getElementById("item_code").placeholder') === 'Automatic: PC-00001',
        'choosing "Computer Parts and Hardware" leaves only its subcategories and shows the next code PC-00001', json_encode($b->js($groups)));
    $set('subcategory_id', (string) $sub('PC', 'RAM'), 'change');
    T::check(!$isHidden('[data-detail-section="specifications"]') && $isHidden('[data-detail-section="phone_compatibility"]'),
        'a specification subcategory (RAM): Specifications and Compatibility notes are shown, the phone note is not');
    $set('category_pick', (string) $catId('CP'), 'change');
    T::check($b->js('document.getElementById("subcategory_id").value') === '' && $b->js('document.getElementById("item_code").placeholder') === 'Automatic: CP-00001',
        'switching to "Cellphone Replacement Parts" clears the RAM choice (it belongs elsewhere) and shows CP-00001');
    $set('subcategory_id', (string) $sub('CP', 'LCD / Display'), 'change');
    T::check($isHidden('[data-detail-section="specifications"]') && !$isHidden('[data-detail-section="phone_compatibility"]'),
        'a cellphone part: Specifications are hidden, the note about phone models (Phase 6) is shown');
    $set('specifications', 'typed before switching');
    T::check(!$isHidden('[data-detail-section="specifications"]') && !$isHidden('[data-spec-warning]'),
        'text already typed in Specifications stays visible, with a warning that cellphone parts do not keep it (the server refuses it)');
    $set('specifications', '');
    T::check($isHidden('[data-detail-section="specifications"]'), 'cleared: the section hides again');
    $set('subcategory_id', (string) $sub('PC', 'SSD / HDD'), 'change');
    T::check($b->js('document.getElementById("category_pick").value') === (string) $catId('PC'), 'choosing a subcategory directly also sets its main category');

    $profit = static function (string $capital, string $retail) use ($set, $text): string {
        $set('capital_price', $capital);
        $set('retail_price', $retail);
        return $text('#profit-preview');
    };
    T::check($profit('1,500.00', '1,800.50') === '₱300.50', 'live profit: 1,500.00 and 1,800.50 give ₱300.50', $text('#profit-preview'));
    T::check($profit('PHP 1,000', '₱1,250.5') === '₱250.50', 'live profit understands "PHP 1,000" and "₱1,250.5" like the server', $text('#profit-preview'));
    T::check($profit('1,50', '1800') === '—', 'live profit: "1,50" (misplaced comma, refused by the server) gives no figure', $text('#profit-preview'));
    T::check($profit('12.345', '1800') === '—' && $profit('-5', '10') === '—' && $profit('abc', '10') === '—',
        'three decimals, a negative and text: no figure');
    $neg = $profit('2,000', '1500');
    $red = (array) $b->js('getComputedStyle(document.getElementById("profit-preview")).color.match(/\d+/g).map(Number)');
    T::check($neg === "\u{2212}₱500.00" && $b->js('document.querySelector("[data-profit-box]").classList.contains("is-negative")') && !$isHidden('[data-profit-warning]')
        && ($red[0] ?? 0) > ($red[1] ?? 0) + 60,
        'retail below capital: −₱500.00 in red, with the warning "selling below capital"', $neg . ' ' . json_encode($red));
    $b->inspect('item-add-negative', 1280, 'dark', false);
    T::check($profit('1650', '2300') === '₱650.00' && $isHidden('[data-profit-warning]'), 'fixed: the warning goes away');
    $set('item_code', 'pc-test-1');
    T::check($b->js('document.getElementById("item_code").value') === 'PC-TEST-1', 'a typed item code is shown in capitals');
    $set('item_code', '');

    // ------------------------------------------------------------------------------------------------------------
    T::section('W4 B1, B2 saving an item from the browser');
    $set('name', 'Crucial 500GB NVMe SSD');
    $set('brand', 'Crucial');
    $set('model_number', 'CT500P3SSD8');
    $set('specifications', "Capacity: 500GB\nInterface: NVMe PCIe 3.0 x4");
    $set('opening_qty', '4');
    $set('low_stock_level', '1');
    $b->submit('#item-form button[type=submit]');
    $ssd = $itemId('Crucial 500GB NVMe SSD');
    T::check($ssd > 0 && $path() === "/rencille/items/view.php?id=$ssd&added=1"
        && str_contains($body(), 'Item PC-00001 "Crucial 500GB NVMe SSD" was added with an opening stock of 4 pc.'),
        'Save item opens the new item\'s page with "Item PC-00001 … was added with an opening stock of 4 pc."', $path());
    T::check((int) $one('SELECT quantity FROM inventory_items WHERE id = ?', [$ssd]) === 4
        && (int) $one("SELECT COUNT(*) FROM stock_movements WHERE item_id = ? AND movement_type = 'opening' AND quantity_change = 4", [$ssd]) === 1
        && (int) $one("SELECT COUNT(*) FROM price_history WHERE item_id = ? AND source = 'initial' AND new_capital_price = 1650 AND new_retail_price = 2300", [$ssd]) === 1,
        'saved with quantity 4, its opening movement and its initial price');
    $b->inspect('item-added', 1280, 'dark');

    // ------------------------------------------------------------------------------------------------------------
    T::section('W5 sample stock for the remaining pages');
    $kingston = $add(['name' => 'Kingston 8GB DDR4 2666MHz RAM', 'subcategory_id' => (string) $sub('PC', 'RAM'), 'brand' => 'Kingston', 'model_number' => 'KVR26N19S8/8',
        'capital_price' => '950', 'retail_price' => '1,350', 'opening_qty' => '6', 'low_stock_level' => '2',
        'description' => 'Desktop memory, single stick.', 'specifications' => "Capacity: 8GB\nSpeed: 2666MHz\nType: DDR4 DIMM, 288-pin",
        'compatibility_notes' => 'Desktop motherboards with DDR4 slots. Not for laptops (SO-DIMM).']);
    $iphone = $add(['name' => 'iPhone 11 LCD Screen (Incell)', 'subcategory_id' => (string) $sub('CP', 'LCD / Display'), 'brand' => 'Generic',
        'capital_price' => '1200', 'retail_price' => '1800', 'opening_qty' => '5', 'description' => 'Incell panel with frame.']);
    $add(['name' => 'Samsung Galaxy A12 Battery', 'subcategory_id' => (string) $sub('CP', 'Battery'), 'brand' => 'Samsung', 'model_number' => 'EB-BA217ABY',
        'capital_price' => '350.50', 'retail_price' => '600', 'opening_qty' => '3', 'low_stock_level' => '5']);
    $flex = $add(['name' => 'Type-C Charging Flex (Oppo A5s)', 'subcategory_id' => (string) $sub('CP', 'Charging Flex'),
        'capital_price' => '150', 'retail_price' => '120', 'opening_qty' => '10']);
    $camera = $add(['name' => 'Hikvision 2MP Turret Camera (old model)', 'subcategory_id' => (string) $sub('CCTV', 'CCTV Cameras'), 'brand' => 'Hikvision',
        'model_number' => 'DS-2CE56D0T-IRPF', 'capital_price' => '1100', 'retail_price' => '1650', 'specifications' => "Resolution: 2MP 1080p\nLens: 2.8mm"]);
    $xss = '<b>Bold</b> & "quoted" <script>alert(1)</script> item';
    $add(['name' => $xss, 'subcategory_id' => (string) $sub('PW', 'Access Points'), 'capital_price' => '10', 'retail_price' => '20']);
    $add(['name' => 'Ubiquiti NanoStation locoM5 Outdoor airMAX CPE 5GHz 13dBi Antenna with PoE Adapter and Pole Mounting Kit',
        'subcategory_id' => (string) $sub('PW', 'Access Points'), 'brand' => 'Ubiquiti Networks', 'model_number' => 'LOCOM5-NANOSTATION-5GHZ-KIT',
        'capital_price' => '3,250.75', 'retail_price' => '4,100', 'opening_qty' => '2', 'low_stock_level' => '3',
        'specifications' => "Frequency: 5GHz\nGain: 13dBi\nPoE: 24V passive, adapter included"]);
    $doomed = $add(['name' => 'Test item to delete', 'subcategory_id' => (string) $sub('PW', 'LAN Cables'), 'capital_price' => '5', 'retail_price' => '8']);
    // one sale of the RAM (as Phase 5 will record it), so its history has more than the opening stock
    $app->prepare("INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, unit_price, movement_date, user_id)
                   VALUES (?, 'stock_out', 'sold', -1, 6, 5, 950, 1350, CURDATE(), ?)")->execute([$kingston, $uid]);
    $app->prepare('UPDATE inventory_items SET quantity = 5 WHERE id = ?')->execute([$kingston]);
    T::check((int) $one('SELECT COUNT(*) FROM inventory_items') === 9, 'nine items (one saved from the browser, eight here, one with a sale)');

    // ------------------------------------------------------------------------------------------------------------
    T::section('W6 the item list with items; the category filter narrows the subcategory filter (app.js)');
    $b->everyView('items-list', '/items/index.php');
    $b->viewport(1280, 800);
    $b->go('/items/index.php');
    T::check(str_contains($body(), $xss) && (int) $b->js('Array.from(document.querySelectorAll("main b, main script")).filter(e => /Bold|alert/.test(e.textContent)).length') === 0,
        'a name with <b> and <script> is shown as text in the list, not as markup');
    $set('f-category', (string) $catId('CCTV'), 'change');
    T::check($b->js('Array.from(document.querySelectorAll("#f-subcategory optgroup")).filter(g => !g.hidden).map(g => g.label)') === [$catName('CCTV')],
        'choosing a main category in the filters leaves only its subcategories');
    $b->submit('.filter-bar button[type=submit]');
    T::check(str_contains($body(), 'Hikvision 2MP Turret Camera') && !str_contains($body(), 'Kingston 8GB'), 'the filtered list shows only CCTV items', $path());
    $b->everyView('items-none-found', '/items/index.php?q=nothing+like+this', null, [360, 1280]);
    $b->everyView('items-low-stock', '/items/index.php?status=low', null, [360, 1280]);

    // ------------------------------------------------------------------------------------------------------------
    T::section('W7 item pages; the history tabs');
    $b->everyView('item-view-specs', "/items/view.php?id=$kingston");
    $b->viewport(1280, 800);
    $b->go("/items/view.php?id=$kingston");
    T::check(!$isHidden('#tab-prices') && $isHidden('#pane-prices') && !$isHidden('#pane-moves') && (bool) $b->js('document.querySelector("#pane-moves .pane-title").classList.contains("visually-hidden")'),
        'with JavaScript: tabs are shown, Movements first, Price history behind its tab');
    $b->js('document.getElementById("tab-prices").click()');
    T::check($until('getComputedStyle(document.getElementById("pane-prices")).display !== "none" && getComputedStyle(document.getElementById("pane-moves")).display === "none"'),
        'the Price history tab shows the price history');
    $b->settle();
    $b->problems();
    $b->everyView('item-view-phone', "/items/view.php?id=$iphone");
    $b->everyView('item-view-negative', "/items/view.php?id=$flex", null, [360, 1280]);

    // ------------------------------------------------------------------------------------------------------------
    T::section('W8 the similar-items warning while typing, and the server\'s duplicate refusal');
    $similar = static function (string $subcategory, string $name) use ($set, $until): bool {
        $set('subcategory_id', $subcategory, 'change');
        $set('name', $name);
        return $until('!document.getElementById("similar-box").hidden && document.querySelectorAll("[data-similar-list] li").length > 0');
    };
    $b->viewport(1280, 800);
    $b->go('/items/create.php');
    T::check($similar((string) $sub('PC', 'RAM'), 'Kingston 8GB DDR4 2666MHz Ram') && str_contains($text('[data-similar-list]'), 'Kingston 8GB DDR4 2666MHz RAM')
        && str_ends_with((string) $b->js('document.querySelector("[data-similar-list] a").href'), "/items/view.php?id=$kingston"),
        'typing a name like an existing item shows it under "Similar items already exist", linked to its page', $text('[data-similar-list]'));
    $set('name', 'x');
    T::check($until('document.getElementById("similar-box").hidden'), 'a name too short to compare hides the warning again');
    T::check($similar((string) $sub('PW', 'Access Points'), '<b>bold</b> & "quoted" <script>alert(1)</script> ITEM')
        && str_contains($text('[data-similar-list]'), $xss) && (int) $b->js('document.querySelectorAll("[data-similar-list] b, [data-similar-list] script").length') === 0,
        'a similar name containing <b> and <script> is listed as text (inserted with textContent)', $text('[data-similar-list]'));
    $b->problems();
    $b->everyView('item-add-similar', '/items/create.php', static function (int $w, string $th) use ($similar, $sub): void {
        T::check($similar((string) $sub('PC', 'RAM'), 'Kingston 8GB DDR4-2666MHz RAM'), "$w px $th: the similar-items warning appears while typing");
    }, [], true);
    $b->everyView('item-add-errors', '/items/create.php', static function () use ($b): void {
        $b->submit('#item-form button[type=submit]');
    }, [], true);
    T::check(str_contains($body(), 'The item was not saved.') && str_contains($body(), 'Name is required.'), 'sending the empty form shows the errors on the form');
    $b->everyView('item-add-duplicate', '/items/create.php', static function () use ($b, $set, $sub): void {
        $set('subcategory_id', (string) $sub('CP', 'LCD / Display'), 'change');
        $set('name', 'iPhone 11 LCD Screen (Incell)');
        $set('brand', 'Generic');
        $set('capital_price', '1200');
        $set('retail_price', '1800');
        $b->submit('#item-form button[type=submit]');
    }, [360, 768, 1280], true);
    T::check(!$isHidden('#duplicate-alert') && str_contains($text('#duplicate-alert'), 'This item already exists: CP-00001 "iPhone 11 LCD Screen (Incell)"')
        && (int) $one('SELECT COUNT(*) FROM inventory_items WHERE name = ?', ['iPhone 11 LCD Screen (Incell)']) === 1,
        'an exact duplicate sent from the browser: refused with the existing item named, nothing saved', $text('#duplicate-alert'));

    // ------------------------------------------------------------------------------------------------------------
    T::section('W9 B6 the edit form');
    $b->everyView('item-edit', "/items/edit.php?id=$kingston");
    $b->viewport(1280, 800);
    $b->go("/items/edit.php?id=$kingston");
    T::check((bool) $b->js('!document.querySelector("#item-form [name=capital_price], #item-form [name=retail_price], #item-form [name=opening_qty], #item-form [name=item_code]")'),
        'the edit form has no code, price or quantity fields (those change only through their own records)');
    $set('description', 'Desktop memory, single stick. Edited in the browser.');
    $b->submit('#item-form button[type=submit]');
    T::check($path() === "/rencille/items/view.php?id=$kingston" && $one('SELECT description FROM inventory_items WHERE id = ?', [$kingston]) === 'Desktop memory, single stick. Edited in the browser.',
        'Save changes stores the edit and returns to the item page', $path());
    $b->problems();

    // ------------------------------------------------------------------------------------------------------------
    T::section('W10 B7 archive and restore, B8 delete, in the browser');
    $b->everyView('item-archive', "/items/archive.php?id=$camera", null, [360, 1280]);
    $b->everyView('item-archive-blocked', "/items/archive.php?id=$kingston", null, [360, 1280]);
    T::check(str_contains($body(), 'It still has 5 pc in stock.') && (bool) $b->js('!document.querySelector("form[action$=\'items/archive.php\'] button[type=submit]")'),
        'an item with stock: the reason is shown and there is no Archive button');
    $b->viewport(1280, 800);
    $b->go("/items/archive.php?id=$camera");
    $b->submit("form[action$='items/archive.php'] button[type=submit]");
    T::check($path() === "/rencille/items/view.php?id=$camera" && (int) $one('SELECT is_archived FROM inventory_items WHERE id = ?', [$camera]) === 1 && str_contains($body(), 'Archived'),
        'Archive this item archives it and shows its page marked Archived', $path());
    $b->problems();
    $b->everyView('item-view-archived', "/items/view.php?id=$camera", null, [360, 1280]);
    $b->viewport(1280, 800);
    $b->go("/items/view.php?id=$camera");
    $b->submit("form[action$='items/restore.php'] button[type=submit]");
    T::check((int) $one('SELECT is_archived FROM inventory_items WHERE id = ?', [$camera]) === 0, 'Restore brings it back');
    $b->problems();
    $b->everyView('item-delete', "/items/delete.php?id=$doomed", null, [360, 1280]);
    $b->everyView('item-delete-blocked', "/items/delete.php?id=$kingston", null, [360, 1280]);
    T::check((bool) $b->js('!document.querySelector("form[action$=\'items/delete.php\'] button[type=submit]")'), 'an item with a sale cannot be deleted: no Delete button');
    $b->viewport(1280, 800);
    $b->go("/items/delete.php?id=$doomed");
    $b->submit("form[action$='items/delete.php'] button[type=submit]");
    T::check(str_starts_with($path(), '/rencille/items/index.php') && (int) $one('SELECT COUNT(*) FROM inventory_items WHERE id = ?', [$doomed]) === 0
        && (int) $one("SELECT COUNT(*) FROM item_codes WHERE code = 'PW-00003'") === 1,
        'Delete permanently removes it and returns to the list; its code PW-00003 stays reserved', $path());
    $b->problems();
    $b->everyView('not-found', '/items/view.php?id=999999', null, [360, 1280]);

    // ------------------------------------------------------------------------------------------------------------
    T::section('W11 categories (C1-C4)');
    $b->everyView('categories', '/categories/index.php');
    $b->everyView('category-add', '/categories/category-edit.php');
    $b->everyView('category-edit', '/categories/category-edit.php?id=' . $catId('PC'), null, [360, 1280]);
    $b->everyView('subcategory-add', '/categories/subcategory-edit.php?category=' . $catId('CP'), null, [360, 1280]);
    $b->everyView('subcategory-move', '/categories/delete.php?subcategory=' . $sub('CP', 'LCD / Display'));
    $b->viewport(1280, 800);
    $b->go('/categories/subcategory-edit.php?category=' . $catId('CP'));
    $set('name', 'Housing and Frame');
    $b->submit('main form[data-once] button[type=submit]');
    T::check($sub('CP', 'Housing and Frame') > 0 && str_starts_with($path(), '/rencille/categories/index.php') && str_contains($body(), 'Housing and Frame'),
        'a subcategory added from the browser appears in the category list', $path());
    $b->problems();
    $b->everyView('dashboard-with-items', '/index.php', null, [360, 1280]);
    T::check((bool) $b->js('!!document.querySelector("main a[href*=\'items/view.php?id=\']")'), 'the dashboard links items to their pages');

    // ------------------------------------------------------------------------------------------------------------
    $disabled = array_filter(array_column($b->summary, 5), static fn($v) => $v !== null);
    echo "\nscreenshots: " . count($b->summary) . " in $SHOTS\n";
    if ($disabled) {
        printf("inactive (disabled) items, exempt from WCAG contrast: lowest ratio %.2f:1\n", min($disabled));
    }
} catch (Throwable $e) {
    T::check(false, 'browser checks ran to the end', $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $b->close();
}
T::done();
