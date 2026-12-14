<?php
declare(strict_types=1);

/*
 * Phase 5, suite X: the compatibility pages in a real browser (headless Chrome) at 360, 768, 1280 and 1920 px wide,
 * dark and light. Every page view gets the checks of Phase 3 suite K (tests/browser-lib.php): no sideways scroll,
 * no console/script/load/CSP errors, contrast WCAG AA from the real colours, labels and names, one h1; a screenshot
 * of each goes to <run results folder>/screenshots/.
 * It also uses the pages like a person: brands and models added through the forms, the item page's model search
 * while typing (assets/js/compatibility.js), ticking several models across searches, "New brand…", linking,
 * the Search by Phone Model page's results while typing, Register, Edit note, Remove, deleting a model.
 * X8 is the regression test of the Phase 5 corrections, finding F-04: the longest names the forms accept, typed
 * without spaces, on every compatibility page at 360/768/1280 px (no sideways scroll).
 *
 * Run through tests/phase3-web.sh (temporary Apache in test mode) on a freshly installed test database, with
 * RENCILLE_TEST_OUT set to the run's results folder. Chrome runs with its own profile inside the run's temporary
 * folder and is closed at the end (only the processes it started are ever stopped).
 */

require __DIR__ . '/lib.php';
require __DIR__ . '/browser-lib.php';   // Cdp, BrowserSession

use App\Core\Database;
use App\Core\Validator;
use App\Services\CompatibilityService;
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
$sub = static fn(string $cat, string $name): int => (int) $one(
    'SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = ? AND s.name = ?', [$cat, $name]);
$brandId = static fn(string $name): int => (int) $one('SELECT id FROM phone_brands WHERE name = ?', [$name]);
$modelId = static fn(string $name): int => (int) $one('SELECT id FROM phone_models WHERE name = ?', [$name]);
$linked = static fn(int $item, int $model): bool => (int) $one('SELECT COUNT(*) FROM item_compatibility WHERE item_id = ? AND phone_model_id = ?', [$item, $model]) === 1;
$links = static fn(): int => (int) $one('SELECT COUNT(*) FROM item_compatibility');

$app = Database::app();
$items = new ItemService($app);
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

$b = new BrowserSession($BASE, $TDIR, $SHOTS);
$set = static function (string $id, string $value, string $event = 'input') use ($b): void {
    $b->js('(() => { const el = document.getElementById(' . json_encode($id) . '); el.value = ' . json_encode($value)
        . '; el.dispatchEvent(new Event(' . json_encode($event) . ', {bubbles: true})); })()');
};
$text = static fn(string $sel): string => (string) $b->js('(document.querySelector(' . json_encode($sel) . ') || {}).textContent || ""');
$isHidden = static fn(string $sel): bool => (bool) $b->js('(() => { const el = document.querySelector(' . json_encode($sel) . '); return !el || el.hidden || el.closest("[hidden]") !== null || getComputedStyle(el).display === "none"; })()');
$body = static fn(): string => (string) $b->js('document.body.innerText');
$path = static fn(): string => (string) $b->js('location.pathname + location.search');
$click = static fn(string $sel) => $b->js('document.querySelector(' . json_encode($sel) . ').click()');
$until = static function (string $cond) use ($b): bool {
    for ($i = 0; $i < 50; $i++) {
        if ($b->js($cond)) {
            return true;
        }
        usleep(100000);
    }
    return false;
};
$LCD = $sub('CP', 'LCD / Display');
$BAT = $sub('CP', 'Battery');

try {
    $b->start();

    // ------------------------------------------------------------------------------------------------------------
    T::section('X1 logging in; the compatibility pages while everything is empty (decision D9)');
    $b->viewport(1280, 800);
    $b->go('/login.php');
    $set('username', 'owner');
    $set('password', test_password());
    $b->submit('form button[type=submit]');
    T::check(str_ends_with($path(), '/index.php'), 'logged in', $path());
    $b->problems();
    $b->everyView('compat-search-empty', '/compatibility/index.php', null, [360, 1280]);
    $b->everyView('brands-empty', '/compatibility/brands.php', null, [360, 1280]);

    // ------------------------------------------------------------------------------------------------------------
    T::section('X2 Brands & Models through the browser forms');
    $b->viewport(1280, 800);
    $b->go('/compatibility/brands.php');
    foreach (['Apple', 'Samsung', 'Xiaomi'] as $name) {
        $set('new-brand', $name);
        $b->submit('form[action$="brand-edit.php"] button[type=submit]');
    }
    $apple = $brandId('Apple');
    $samsung = $brandId('Samsung');
    T::check($apple > 0 && $samsung > 0 && $brandId('Xiaomi') > 0 && str_contains($body(), 'Brand "Xiaomi" was added.'), 'three brands added from the page');
    foreach ([[$apple, 'iPhone 11', 'A2221, A2111'], [$apple, 'iPhone 11 Pro', ''], [$apple, 'iPhone 12', ''], [$apple, 'iPhone 8', ''],
              [$samsung, 'Galaxy A12', 'SM-A125F, A125'], [$samsung, 'Galaxy A52', 'SM-A525F']] as [$bid, $name, $other]) {
        $b->go("/compatibility/brands.php?brand=$bid");
        $set('am-name', $name);
        $set('am-other', $other);
        $b->submit('form.add-model-form button[type=submit]');
    }
    T::check($modelId('Galaxy A52') > 0 && str_contains($path(), "brands.php?brand=$samsung") && str_contains($body(), 'SM-A525F'), 'six models added; the page shows the brand\'s models');
    $b->go("/compatibility/brands.php?brand=$apple");
    $set('am-name', 'iphone 11');
    $b->submit('form.add-model-form button[type=submit]');
    T::check(str_contains($body(), 'Apple already has a model named "iPhone 11".') && str_contains($path(), 'model-edit.php'), 'a duplicate model is refused with the message on the form');
    $b->problems();
    $b->everyView('brands', "/compatibility/brands.php?brand=$apple");
    $b->everyView('model-add-error', '/compatibility/model-edit.php', function () use ($b, $set, $apple): void {
        $set('brand_id', (string) $apple, 'change');
        $set('name', 'iPhone 12');
        $b->submit('main form[data-once] button[type=submit]');
    }, [360, 1280], true);

    // ------------------------------------------------------------------------------------------------------------
    T::section('X3 D2 the item page: search while typing, tick models across searches, link');
    $lcd = $add(['name' => 'LCD iPhone 11 OLED', 'subcategory_id' => (string) $LCD, 'retail_price' => '2500', 'opening_qty' => '3']);
    $bat12 = $add(['name' => 'iPhone 12 Battery', 'subcategory_id' => (string) $BAT, 'retail_price' => '950', 'opening_qty' => '1', 'low_stock_level' => '2']);
    $b->viewport(1280, 900);
    $b->go("/items/view.php?id=$lcd&added=1");
    T::check(!$isHidden('#model-find') && $isHidden('#model-chosen') && str_contains($body(), 'Next step: add the phone models this part fits.'), 'the panel offers the model search');
    $set('model-find', '11');
    T::check($until('document.querySelectorAll("#model-results input[type=checkbox]").length === 2'), 'typing "11": iPhone 11 and iPhone 11 Pro appear without reloading',
        (string) $b->js('document.getElementById("model-results").innerText'));
    $click('#pick-' . $modelId('iPhone 11'));
    $click('#pick-' . $modelId('iPhone 11 Pro'));
    T::check(!$isHidden('#model-chosen') && (int) $b->js('document.querySelectorAll("#model-chosen input[name=\'model_ids[]\']").length') === 2, 'ticked: two models "to link"');
    $set('model-find', 'sm-a12');
    T::check($until('document.querySelectorAll("#model-results input[type=checkbox]").length === 1 && document.getElementById("model-results").innerText.includes("Galaxy A12")'),
        'typing "sm-a12" (an other name): Galaxy A12');
    T::check((int) $b->js('document.querySelectorAll("#model-chosen input[name=\'model_ids[]\']").length') === 2, 'the two ticked iPhones stay chosen while searching again');
    $click('#pick-' . $modelId('Galaxy A12'));
    T::check((int) $b->js('document.querySelectorAll("#model-chosen .chosen-chip").length') === 3, 'three chosen');
    $b->js('document.querySelector("#model-chosen .chosen-chip:last-child .btn-chip-remove").click()');
    T::check((int) $b->js('document.querySelectorAll("#model-chosen .chosen-chip").length') === 2 && !$b->js('document.getElementById("pick-' . $modelId('Galaxy A12') . '").checked'),
        '"Do not link" on a chip removes it again (and unticks it)');
    $set('model-find', 'zzz-nothing');
    T::check($until('document.getElementById("model-results").innerText.includes("No phone model matches")'), 'no match: says so and points to "Model not in the list?"');
    $n = $links();
    T::check($links() === $n && !$linked($lcd, $modelId('iPhone 11')), 'searching and ticking linked nothing yet');
    $b->problems();
    $b->everyView('item-compat-picking', "/items/view.php?id=$lcd", function () use ($set, $until, $click, $modelId): void {
        $set('model-find', 'iphone');
        $until('document.querySelectorAll("#model-results input[type=checkbox]").length === 4');
        $click('#pick-' . $modelId('iPhone 11'));
        $click('#pick-' . $modelId('iPhone 11 Pro'));
        $set('link-notes', 'Same panel as 11 Pro');
    }, [], true);
    $b->viewport(1280, 900);
    $b->go("/items/view.php?id=$lcd");
    $set('model-find', 'iphone 11');
    $until('document.querySelectorAll("#model-results input[type=checkbox]").length === 2');
    $click('#pick-' . $modelId('iPhone 11'));
    $click('#pick-' . $modelId('iPhone 11 Pro'));
    $set('link-notes', 'Same panel');
    $b->submit('form.compat-link-form button[type=submit]');
    T::check($linked($lcd, $modelId('iPhone 11')) && $linked($lcd, $modelId('iPhone 11 Pro')) && $links() === $n + 2 && str_contains($path(), "/items/view.php?id=$lcd")
        && str_contains($body(), 'is now registered as compatible with Apple iPhone 11 and Apple iPhone 11 Pro.'), 'D2 Link: both registered; back on the item page with the message', $path());
    $set('model-find', '11');
    T::check($until('document.querySelectorAll("#model-results input[disabled]").length === 2') && str_contains((string) $b->js('document.getElementById("model-results").innerText'), 'Already linked'),
        'searching again: the linked ones are marked "Already linked" and cannot be ticked');
    $b->problems();

    // ------------------------------------------------------------------------------------------------------------
    T::section('X4 "Model not in the list?": New brand… and add-and-link');
    $b->go("/items/view.php?id=$bat12");
    $b->js('document.querySelector("details.compat-new").open = true');
    T::check($isHidden('[data-new-brand-field]'), 'the new-brand field is hidden while an existing brand is to be chosen');
    $set('nm-brand', 'new', 'change');
    T::check(!$isHidden('[data-new-brand-field]') && $b->js('document.activeElement.id') === 'nm-new-brand', 'choosing "New brand…" shows its field and puts the cursor in it');
    $set('nm-brand', (string) $apple, 'change');
    T::check($isHidden('[data-new-brand-field]'), 'choosing Apple hides it again');
    $set('nm-brand', 'new', 'change');
    $set('nm-new-brand', 'Realme');
    $set('nm-name', 'Realme C11');
    $set('nm-other', 'RMX2185');
    $set('nm-notes', 'Checked with the shop phone');
    $b->submit('details.compat-new form button[type=submit]');
    $rc11 = $modelId('Realme C11');
    T::check($rc11 > 0 && $brandId('Realme') > 0 && $linked($bat12, $rc11) && str_contains($body(), 'was added (with the new brand Realme)'), 'new brand, model and link in one save');
    $b->js('document.querySelector("details.compat-new").open = true');
    $set('nm-brand', (string) $apple, 'change');
    $set('nm-name', 'IPHONE 12');
    $b->submit('details.compat-new form button[type=submit]');
    T::check(str_contains($body(), 'Apple already has a model named "iPhone 12". Search for it above and link it.') && (bool) $b->js('document.querySelector("details.compat-new").open')
        && $b->js('document.getElementById("nm-name").value') === 'IPHONE 12', 'a model that exists: refused, the form stays open with what was typed');
    $b->problems();
    $b->everyView('link-add-error', "/compatibility/link.php?item=$bat12", function () use ($b, $set, $apple): void {
        $b->js('document.querySelector("details.compat-new").open = true');
        $set('nm-brand', (string) $apple, 'change');
        $set('nm-name', 'iPhone 12');
        $b->submit('details.compat-new form button[type=submit]');
    }, [360, 1280], true);

    // ------------------------------------------------------------------------------------------------------------
    T::section('X5 D7/D9 Search by Phone Model: results while typing, model page, "not registered", Register');
    $b->viewport(1280, 900);
    $b->go('/compatibility/index.php');
    $set('s-q', 'SM-A12');
    T::check($until('!document.getElementById("live-models").hidden && document.getElementById("live-models").innerText.includes("Galaxy A12")'),
        'typing "SM-A12" lists Galaxy A12 while typing', (string) $b->js('document.getElementById("live-models").innerText'));
    $set('s-q', 'iphone');
    $until('document.querySelectorAll("#live-models .live-model").length === 4');
    $set('s-brand', (string) $samsung, 'change');
    T::check($until('document.getElementById("live-models").innerText.includes("No phone model matches")'), 'choosing Samsung narrows the live list (no Samsung iPhone)');
    $set('s-brand', '', 'change');
    $set('s-q', 'iphone 12');
    $until('document.querySelectorAll("#live-models .live-model").length === 1');
    $b->load(fn() => $click('#live-models .live-model'));
    $i12 = $modelId('iPhone 12');
    T::check(str_ends_with($path(), "/compatibility/index.php?model=$i12"), 'choosing it opens the model page', $path());
    T::check(str_contains($body(), 'No parts are registered as compatible with Apple iPhone 12 yet.') && str_contains($text('#suggest-title'), 'Mentioned but not registered')
        && str_contains((string) $b->js('document.querySelector(".card-suggest").innerText'), 'iPhone 12 Battery'), 'D7 "iPhone 12 Battery" is only under "Mentioned but not registered"');
    $n = $links();
    $b->load(fn() => $click('.card-suggest a.btn'));
    T::check(str_contains($path(), 'link.php?do=add') && $links() === $n, 'Register opens the confirmation page; nothing linked yet', $path());
    $b->problems();
    $b->everyView('link-register', substr($path(), strlen('/rencille')), null, [360, 1280]);
    $b->viewport(1280, 900);
    $set('notes', 'Checked: same connector');
    $b->submit('main form[data-once] button[type=submit]');
    T::check($linked($bat12, $i12) && str_ends_with($path(), "/compatibility/index.php?model=$i12") && str_contains($text('#parts-title'), 'Registered compatible parts')
        && str_contains((string) $b->js('document.querySelector(".parts-table").innerText'), 'iPhone 12 Battery'), 'confirmed: registered, listed under the model\'s parts');
    $b->problems();
    $b->everyView('compat-search', '/compatibility/index.php');
    $b->everyView('compat-results', '/compatibility/index.php?q=11');
    $b->everyView('compat-model', '/compatibility/index.php?model=' . $modelId('iPhone 11'));
    $bat11 = $add(['name' => 'Battery for iPhone11 (A2221)', 'subcategory_id' => (string) $BAT, 'retail_price' => '890', 'opening_qty' => '5']);
    $b->everyView('compat-model-suggest', '/compatibility/index.php?model=' . $modelId('iPhone 11'), null, [360, 768]);
    $b->everyView('compat-search-typing', '/compatibility/index.php', function () use ($set, $until): void {
        $set('s-q', 'galaxy');
        $until('document.querySelectorAll("#live-models .live-model").length === 2');
    }, [360, 1280]);

    // ------------------------------------------------------------------------------------------------------------
    T::section('X6 the item page with links and suggestions; Edit note; Remove');
    $b->everyView('item-compat', "/items/view.php?id=$bat11");
    $b->everyView('item-compat-linked', "/items/view.php?id=$lcd");
    $b->viewport(1280, 900);
    $b->go("/items/view.php?id=$lcd");
    $b->load(fn() => $click('.compat-actions a[href*="do=edit"]'));
    $b->problems();
    $b->everyView('link-edit', substr($path(), strlen('/rencille')), null, [360, 1280]);
    $b->viewport(1280, 900);
    $set('notes', 'Original quality only');
    $b->submit('main form[data-once] button[type=submit]');
    T::check(str_contains($body(), 'Original quality only') && str_contains($path(), "/items/view.php?id=$lcd"), 'D5 note changed from the browser');
    $b->load(fn() => $click('.compat-actions a[href*="do=remove"]'));
    $b->problems();
    $b->everyView('link-remove', substr($path(), strlen('/rencille')), null, [360, 1280]);
    $b->viewport(1280, 900);
    $n = $links();
    $b->submit('main form[data-once] button[type=submit]');
    T::check($links() === $n - 1 && str_contains($body(), 'was removed. The part and the phone model are kept.'), 'D5 link removed after its confirmation page');
    $b->problems();

    // ------------------------------------------------------------------------------------------------------------
    T::section('X7 D8 deleting a model with links; brand pages; forms');
    $a12 = $modelId('Galaxy A12');
    $b->go("/items/view.php?id=$bat11");
    $b->js('document.querySelector("details.compat-new").open = false');
    $set('model-find', 'a12');
    $until('document.querySelectorAll("#model-results input[type=checkbox]").length === 1');
    $click("#pick-$a12");
    $b->submit('form.compat-link-form button[type=submit]');
    $b->everyView('model-delete', "/compatibility/model-delete.php?id=$a12");
    $b->viewport(1280, 900);
    $b->go("/compatibility/model-delete.php?id=$a12");
    $b->submit('main form[data-once] button[type=submit]');
    T::check($modelId('Galaxy A12') === 0 && (int) $one('SELECT COUNT(*) FROM inventory_items WHERE id = ?', [$bat11]) === 1
        && str_contains($body(), 'was deleted, with its 1 link to parts. The parts themselves were kept.'), 'D8 the model and its link deleted after the confirmation; the part kept');
    $b->problems();
    $b->everyView('brand-delete-refused', "/compatibility/brand-delete.php?id=$apple", null, [360, 1280]);
    $b->everyView('brand-edit', "/compatibility/brand-edit.php?id=$samsung", null, [360, 1280]);
    $b->everyView('model-edit', '/compatibility/model-edit.php?id=' . $modelId('iPhone 11'), null, [360, 1280]);
    $b->everyView('dashboard', '/index.php', null, [360, 1280]);
    T::check((bool) $b->js('!!document.querySelector("a.nav-link[href$=\'compatibility/index.php\']") && !!document.querySelector("a.nav-link[href$=\'compatibility/brands.php\']")'),
        'the sidebar entries are active links');

    // ------------------------------------------------------------------------------------------------------------
    T::section('X8 Phase 5 corrections (F-04): names without spaces at their full length never widen the page');
    // The longest values the forms accept, typed without a single space: brand 60, model 100, other names 255,
    // part name 150, model/part number 80, link note 255 characters. Every view must pass the usual checks,
    // in particular "no sideways scroll" (before the correction 56 of these 76 views scrolled sideways).
    $cs = new CompatibilityService($app);
    $wb = $cs->saveBrand(null, str_repeat('W', 60));
    $wm = $cs->saveModel(null, $wb, 'M' . str_repeat('W', 99), 'SM-' . str_repeat('X', 122) . ', ' . str_repeat('Y', 125));
    $wm2 = $cs->saveModel(null, $wb, 'M' . str_repeat('W', 98) . '2', null);
    $wp = $add(['name' => str_repeat('P', 150), 'subcategory_id' => (string) $LCD, 'model_number' => str_repeat('Q', 80)]);
    $wp2 = $add(['name' => 'Case M' . str_repeat('W', 99), 'subcategory_id' => (string) $LCD]);   // mentions the long model: a suggestion
    $cs->addLinks($wp, [$wm, $wm2], str_repeat('N', 255));
    foreach ([
        'long-model-page' => "/compatibility/index.php?model=$wm",
        'long-search-list' => '/compatibility/index.php?q=MWWWWWWWWW',
        'long-brand-models' => "/compatibility/brands.php?brand=$wb",
        'long-item-compat' => "/items/view.php?id=$wp",
        'long-item-suggest' => "/items/view.php?id=$wp2",
        'long-link-edit' => "/compatibility/link.php?do=edit&item=$wp&model=$wm",
        'long-link-remove' => "/compatibility/link.php?do=remove&item=$wp&model=$wm",
        'long-register' => "/compatibility/link.php?do=add&item=$wp2&model=$wm",
        'long-link-add-find' => "/compatibility/link.php?item=$wp2&find=MWWWWWWWWW",
        'long-model-delete' => "/compatibility/model-delete.php?id=$wm",
        'long-brand-delete' => "/compatibility/brand-delete.php?id=$wb",
        'long-model-edit' => "/compatibility/model-edit.php?id=$wm",
    ] as $name => $view) {
        $b->everyView($name, $view, null, [360, 768, 1280]);
    }
    $b->everyView('long-live-search', '/compatibility/index.php', static function () use ($b, $set): void {
        $set('s-q', 'MWWWW');
        for ($i = 0; $i < 50 && (bool) $b->js('document.getElementById("live-models").hidden'); $i++) {
            usleep(100000);
        }
        usleep(300000);   // the brand chips and the live list are both on screen
    }, [360, 768]);
    $b->viewport(360, 800);
    $b->go("/compatibility/index.php?model=$wm");
    T::check((bool) $b->js('(() => { const h = document.querySelector("h1.page-title"); return h.textContent.includes("M" + "W".repeat(99))'
        . ' && h.getBoundingClientRect().right <= document.documentElement.clientWidth; })()'), 'the full 100-character model name is shown, wrapped inside a 360 px screen');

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
