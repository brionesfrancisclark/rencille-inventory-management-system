<?php
declare(strict_types=1);

/*
 * Phase 5, suite Q: the compatibility pages through a real web server, like a browser uses them (cookies, forms,
 * redirects). tests/phase3-web.sh starts a TEMPORARY Apache on 127.0.0.1:8099 in test mode and runs this.
 * Covers the D checklist through the pages (docs/PLAN.md Section 13), the confirmation pages, field errors, login
 * and CSRF protection of every new page, escaping, bad parameters, the JSON endpoint, and page times with 2,000
 * models and 40,000 links. Needs a freshly installed rencille_test.
 * Q17 is the regression test of the Phase 5 corrections through the pages (findings F-02, F-01, F-03).
 */

require __DIR__ . '/lib.php';
require __DIR__ . '/web-lib.php';   // Resp, Client

use App\Core\Database;
use App\Core\Session;
use App\Core\Validator;
use App\Services\CompatibilityService;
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
$brandId = static fn(string $name): int => (int) $one('SELECT id FROM phone_brands WHERE name = ?', [$name]);
$modelId = static fn(string $name): int => (int) $one('SELECT id FROM phone_models WHERE name = ?', [$name]);
$linked = static fn(int $item, int $model): bool => (int) $one('SELECT COUNT(*) FROM item_compatibility WHERE item_id = ? AND phone_model_id = ?', [$item, $model]) === 1;
$links = static fn(): int => $count('item_compatibility');
$csrfRefusals = 0;
$sessionsBefore = scandir("$PROJECT/storage/sessions");

$app = Database::app();
$uid = (int) (new UserService($app))->create('Rencille Owner', 'owner', test_password())['id'];
$itemsSvc = new ItemService($app);
$addItem = static function (array $f) use ($itemsSvc, $uid): int {
    $v = new Validator($f + ['item_code' => '', 'brand' => '', 'model_number' => '', 'unit' => 'pc', 'capital_price' => '100', 'retail_price' => '150',
        'opening_qty' => '0', 'low_stock_level' => '', 'description' => '', 'specifications' => '', 'compatibility_notes' => '']);
    $d = ItemService::readForm($v, true);
    if ($v->errors() !== []) {
        throw new RuntimeException('test item not valid: ' . json_encode($v->errors()));
    }
    return (int) $itemsSvc->create($d, $uid)['id'];
};
$c = new Client($BASE);
$c->post('/login.php', ['_csrf' => $c->get('/login.php')->token(), 'username' => 'owner', 'password' => test_password()]);
$tok = $c->get('/index.php')->token();
T::check(strlen($tok) === 64, 'logged in as the owner');
$follow = static fn(Client $cl, Resp $r): Resp => $cl->get(substr($r->location(), strlen($PATH)));
$LCD = $sub('CP', 'LCD / Display');
$BAT = $sub('CP', 'Battery');
$RAM = $sub('PC', 'RAM');

// ------------------------------------------------------------------------------------------------------------
T::section('Q1 every new page needs a login; the JSON endpoint answers 401');
$anon = new Client($BASE);
$pages = ['/compatibility/index.php', '/compatibility/index.php?model=1', '/compatibility/index.php?q=11', '/compatibility/brands.php', '/compatibility/brands.php?brand=1',
          '/compatibility/brand-edit.php', '/compatibility/brand-edit.php?id=1', '/compatibility/brand-delete.php?id=1', '/compatibility/model-edit.php?brand=1',
          '/compatibility/model-edit.php?id=1', '/compatibility/model-delete.php?id=1', '/compatibility/link.php?item=1', '/compatibility/link.php?do=add&item=1&model=1',
          '/compatibility/link.php?do=edit&item=1&model=1', '/compatibility/link.php?do=remove&item=1&model=1'];
foreach ($pages as $p) {
    $r = $anon->get($p);
    T::check($r->status === 303 && str_ends_with($r->location(), '/login.php') && !$r->has('<table'), "$p: to the login page, nothing shown", "$r->status {$r->location()}");
}
$r = $anon->get('/compatibility/api-models.php?q=11');
T::check($r->status === 401 && str_starts_with((string) $r->header('content-type'), 'application/json') && json_decode($r->body, true) === ['error' => 'Please log in again.'],
    'api-models.php without a login: 401 JSON, no data', "$r->status $r->body");
$anonTok = $anon->get('/login.php')->token();
foreach (['/compatibility/brand-edit.php', '/compatibility/brand-delete.php', '/compatibility/model-edit.php', '/compatibility/model-delete.php', '/compatibility/link.php'] as $p) {
    $r = $anon->post($p, ['_csrf' => $anonTok, 'id' => '1', 'name' => 'x', 'brand_id' => '1', 'item_id' => '1', 'action' => 'add', 'model_ids' => ['1']]);
    T::check($r->status === 303 && str_ends_with($r->location(), '/login.php'), "POST $p with a valid form token but no login: to the login page", (string) $r->status);
}
T::check($count('phone_brands') === 0 && $count('phone_models') === 0 && $links() === 0, 'nothing was changed');

// ------------------------------------------------------------------------------------------------------------
T::section('Q2 decision D9: everything starts empty; the menu entries work');
$r = $c->get('/compatibility/index.php');
T::check($r->status === 200 && $r->has('No phone brands or models yet') && $r->has('aria-current="page"') && $r->has('js/compatibility.js'), 'Search by Phone Model: empty, explains where models are added');
$r = $c->get('/compatibility/brands.php');
T::check($r->status === 200 && $r->has('No brands yet.') && $r->has('Add a brand first; its phone models are listed here.'), 'Brands & Models: empty lists');
$r = $c->get('/index.php');
T::check($r->has('href="/rencille/compatibility/index.php"') && $r->has('href="/rencille/compatibility/brands.php"') && !$r->has('Phase 5'),
    'sidebar and dashboard link to both pages; no "Phase 5" placeholder is left');
$r = $c->get('/items/create.php');
T::check($r->has('after saving, the page offers <strong>Add compatible models</strong>') && !$r->has('arrives in Phase 5'), 'the item form explains how parts are linked');

// ------------------------------------------------------------------------------------------------------------
T::section('Q3 every new form refuses a POST without the right CSRF token');
foreach (['/compatibility/brand-edit.php' => ['name' => 'CSRF brand'], '/compatibility/model-edit.php' => ['brand_id' => '1', 'name' => 'CSRF model'],
          '/compatibility/brand-delete.php' => ['id' => '1'], '/compatibility/model-delete.php' => ['id' => '1', 'seen' => ''],
          '/compatibility/link.php' => ['action' => 'add', 'item_id' => '1', 'model_ids' => ['1']]] as $p => $f) {
    foreach (['missing' => null, 'wrong' => str_repeat('0', 64)] as $how => $t) {
        $post = $f;
        if ($t !== null) {
            $post['_csrf'] = $t;
        }
        $r = $c->post($p, $post);
        $csrfRefusals++;
        T::check($r->status === 403 && $r->has('Form expired'), "$p, token $how: 403", (string) $r->status);
    }
}
T::check($count('phone_brands') === 0 && $links() === 0, 'nothing was changed');

// ------------------------------------------------------------------------------------------------------------
T::section('Q4 D1 brands through the forms: add, duplicate, invalid, rename');
$r = $c->post('/compatibility/brand-edit.php', ['_csrf' => $tok, 'name' => '  Apple ']);
$apple = $brandId('Apple');
T::check($r->status === 303 && str_ends_with($r->location(), "/compatibility/brands.php?brand=$apple") && $apple > 0, 'D1 "Apple" added; back to its models');
T::check($follow($c, $r)->has('Brand &quot;Apple&quot; was added. Add its models now.'), 'with a success message');
$r = $c->post('/compatibility/brand-edit.php', ['_csrf' => $tok, 'name' => 'APPLE']);
T::check($r->status === 422 && $r->has('A brand named &quot;Apple&quot; already exists.') && $r->has('value="APPLE"') && $r->has('aria-invalid="true"'),
    'D1 "APPLE" refused on the form (422), what was typed stays');
foreach ([['', 'Brand name is required.'], [str_repeat('x', 61), 'Brand name must be at most 60 characters.'], [['array'], 'Brand name is not valid text.'],
          ["Tab\x01", 'Brand name must be a single line of text.']] as [$in, $msg]) {
    $r = $c->post('/compatibility/brand-edit.php', ['_csrf' => $tok, 'name' => $in]);
    T::check($r->status === 422 && $r->has(e($msg)), 'refused: ' . $msg, (string) $r->status);
}
foreach (['Samsung', 'Xiaomee', 'Empty Brand'] as $b) {
    $c->post('/compatibility/brand-edit.php', ['_csrf' => $tok, 'name' => $b]);
}
$xiaomi = $brandId('Xiaomee');
$r = $c->get("/compatibility/brand-edit.php?id=$xiaomi");
T::check($r->status === 200 && $r->has('value="Xiaomee"') && $r->has('Save name'), 'the rename form shows the current name');
$r = $c->post("/compatibility/brand-edit.php?id=$xiaomi", ['_csrf' => $tok, 'name' => 'Xiaomi']);
T::check($r->status === 303 && $one('SELECT name FROM phone_brands WHERE id = ?', [$xiaomi]) === 'Xiaomi'
    && $follow($c, $r)->has('Brand &quot;Xiaomee&quot; was renamed to &quot;Xiaomi&quot;.'), 'renamed');
$r = $c->post("/compatibility/brand-edit.php?id=$xiaomi", ['_csrf' => $tok, 'name' => 'samsung']);
T::check($r->status === 422 && $r->has('A brand named &quot;Samsung&quot; already exists.'), 'rename to an existing brand refused (422)');
T::check($c->get('/compatibility/brand-edit.php?id=999999')->status === 404 && $c->get('/compatibility/brands.php?brand=999999')->status === 404, 'unknown brand: 404');
$samsung = $brandId('Samsung');

// ------------------------------------------------------------------------------------------------------------
T::section('Q5 D1 and decision D8: models through the forms: add with other names, duplicate, edit, move');
$r = $c->post('/compatibility/model-edit.php', ['_csrf' => $tok, 'brand_id' => (string) $apple, 'name' => 'iPhone 11', 'other_names' => 'A2221 ,A2111, a2221']);
$i11 = $modelId('iPhone 11');
T::check($r->status === 303 && str_ends_with($r->location(), "/compatibility/brands.php?brand=$apple") && $one('SELECT other_names FROM phone_models WHERE id = ?', [$i11]) === 'A2221, A2111',
    'D1 "iPhone 11" added under Apple; other names cleaned (repeat dropped)');
T::check($follow($c, $r)->has('Phone model &quot;Apple iPhone 11&quot; was added.'), 'success message');
foreach ([[$apple, 'iPhone 11 Pro', ''], [$apple, 'iPhone 12', ''], [$apple, 'iPhone 8', ''], [$samsung, 'Galaxy A12', 'SM-A125F, A125'], [$xiaomi, 'Redmi Note 11', '']] as [$b, $n, $o]) {
    $c->post('/compatibility/model-edit.php', ['_csrf' => $tok, 'brand_id' => (string) $b, 'name' => $n, 'other_names' => $o]);
}
[$i11p, $i12, $i8, $a12, $rn11] = [$modelId('iPhone 11 Pro'), $modelId('iPhone 12'), $modelId('iPhone 8'), $modelId('Galaxy A12'), $modelId('Redmi Note 11')];
T::check(min($i11p, $i12, $i8, $a12, $rn11) > 0, 'five more models added');
$r = $c->post('/compatibility/model-edit.php', ['_csrf' => $tok, 'brand_id' => (string) $apple, 'name' => ' iphone 11 ', 'other_names' => '']);
T::check($r->status === 422 && $r->has('Apple already has a model named &quot;iPhone 11&quot;.') && $r->has('value=" iphone 11 "'), 'D1 duplicate model in the same brand refused (422)');
$r = $c->post('/compatibility/model-edit.php', ['_csrf' => $tok, 'brand_id' => '', 'name' => '', 'other_names' => str_repeat('x', 256)]);
T::check($r->status === 422 && $r->has('Choose a brand.') && $r->has('Model name is required.') && $r->has('Other names / model codes must be at most 255 characters.'),
    'missing brand and name, too long other names: each message');
$r = $c->post('/compatibility/model-edit.php', ['_csrf' => $tok, 'brand_id' => '999999', 'name' => 'Ghost', 'other_names' => '']);
T::check($r->status === 422 && $r->has('Choose a brand.'), 'a brand that does not exist refused');
$r = $c->get("/compatibility/brands.php?brand=$apple");
T::check($r->has('>iPhone 8</a>') && strpos($r->body, '>iPhone 8</a>') < strpos($r->body, '>iPhone 11</a>') && $r->has('A2221, A2111') && $r->has('New Apple model') && $r->has('Apple models'), 'Brands & Models: the brand\'s models in natural order, with other names');
$r = $c->get("/compatibility/model-edit.php?id=$rn11&return=" . rawurlencode("$PATH/compatibility/index.php?model=$rn11"));
T::check($r->status === 200 && $r->has('value="Redmi Note 11"') && $r->has('name="return" value="/rencille/compatibility/index.php?model=' . $rn11 . '"'), 'the edit form keeps a safe return address');
$r = $c->post("/compatibility/model-edit.php?id=$rn11", ['_csrf' => $tok, 'brand_id' => (string) $xiaomi, 'name' => 'Redmi Note 11', 'other_names' => '2201117TG',
    'return' => "$PATH/compatibility/index.php?model=$rn11"]);
T::check($r->status === 303 && str_ends_with($r->location(), "/compatibility/index.php?model=$rn11") && $one('SELECT other_names FROM phone_models WHERE id = ?', [$rn11]) === '2201117TG',
    'edited; back to where it was opened');
foreach (['http://evil.example/x', '//evil.example/x', '/elsewhere/x', "$PATH/../x"] as $bad) {
    $r = $c->post("/compatibility/model-edit.php?id=$rn11", ['_csrf' => $tok, 'brand_id' => (string) $xiaomi, 'name' => 'Redmi Note 11', 'other_names' => '', 'return' => $bad]);
    T::check($r->status === 303 && str_starts_with($r->location(), "$PATH/compatibility/brands.php"), "return address \"$bad\" ignored", $r->location());
}
T::check($c->get('/compatibility/model-edit.php?id=999999')->status === 404, 'unknown model: 404');

// ------------------------------------------------------------------------------------------------------------
T::section('Q6 D2 the item page panel: search, tick two models, link; RAM items have no panel');
$lcd = $addItem(['name' => 'LCD iPhone 11 OLED', 'subcategory_id' => (string) $LCD, 'retail_price' => '2500', 'opening_qty' => '3']);
$ram = $addItem(['name' => 'Kingston 8GB DDR4', 'subcategory_id' => (string) $RAM, 'specifications' => 'DDR4 2666']);
$r = $c->get("/items/view.php?id=$lcd&added=1");
T::check($r->status === 200 && $r->has('id="compat"') && $r->has('Next step: add the phone models this part fits.') && $r->has('id="model-find"')
    && $r->has('Model not in the list? Add a new phone model') && $r->has('js/compatibility.js') && !$r->has('Phase 5'),
    'after saving a cellphone part its page offers Add compatible models (search, add a new model)');
$r = $c->get("/items/view.php?id=$ram");
T::check($r->status === 200 && $r->has('Specifications') && !$r->has('id="compat"') && !$r->has('model-find'), 'a RAM item shows Specifications, no compatibility panel');
$r = $c->get("/items/view.php?id=$lcd&find=11");
T::check($r->has('name="model_ids[]" value="' . $i11 . '"') && $r->has('name="model_ids[]" value="' . $i11p . '"') && $r->has('name="model_ids[]" value="' . $rn11 . '"')
    && !$r->has('value="' . $i12 . '" id="pick-'), 'search "11" (works without JavaScript): iPhone 11, iPhone 11 Pro, Redmi Note 11 as tick boxes; not iPhone 12');
$n = $links();
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'add', 'item_id' => (string) $lcd, 'model_ids' => [(string) $i11, (string) $i11p],
    'notes' => 'Same panel', 'return' => "$PATH/items/view.php?id=$lcd#compat"]);
T::check($r->status === 303 && str_ends_with($r->location(), "/items/view.php?id=$lcd#compat") && $links() === $n + 2 && $linked($lcd, $i11) && $linked($lcd, $i11p),
    'D2 linked to iPhone 11 and iPhone 11 Pro in one save');
$r = $follow($c, $r);
T::check($r->has('is now registered as compatible with Apple iPhone 11 and Apple iPhone 11 Pro.') && $r->has('Same panel')
    && $r->has('href="/rencille/compatibility/index.php?model=' . $i11 . '"') && $r->has('<span class="count-pill">2</span>'), 'D2 both are listed on the item, with the note');
$r = $c->get("/items/view.php?id=$lcd&find=iphone+11");
T::check(preg_match('#value="' . $i11 . '" id="pick-' . $i11 . '" disabled#', $r->body) === 1 && $r->has('Already linked'), 'searching again: the linked models are marked and cannot be ticked');

// ------------------------------------------------------------------------------------------------------------
T::section('Q7 D3 the same pair again is refused; invalid link requests');
$n = $links();
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'add', 'item_id' => (string) $lcd, 'model_ids' => [(string) $i11], 'notes' => '']);
T::check($r->status === 422 && $r->has('Apple iPhone 11 is already registered as compatible with this part. Nothing was linked.') && $links() === $n,
    'D3 refused: "already registered", shown on the Add compatible models page (422), nothing added');
foreach ([[['model_ids' => []], 'Tick at least one phone model to link.'], [['model_ids' => 'abc'], 'Choose the phone models from the list.'],
          [['model_ids' => [['x']]], 'Choose the phone models from the list.'], [['model_ids' => ['999999']], 'One of the chosen phone models no longer exists.'],
          [['model_ids' => [(string) $i12], 'notes' => str_repeat('n', 256)], 'Note must be at most 255 characters.']] as [$f, $msg]) {
    $r = $c->post('/compatibility/link.php', $f + ['_csrf' => $tok, 'action' => 'add', 'item_id' => (string) $lcd]);
    T::check($r->status === 422 && $r->has(e($msg)), "refused: $msg", (string) $r->status);
}
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'add', 'item_id' => '999999', 'model_ids' => [(string) $i12]]);
T::check($r->status === 303 && str_ends_with($r->location(), '/items/index.php') && $follow($c, $r)->has('Nothing was changed: this part no longer exists.'), 'a part that does not exist: message, nothing changed');
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'link-all', 'item_id' => (string) $lcd]);
T::check($r->status === 303 && $follow($c, $r)->has('Nothing was changed: unknown action.'), 'an unknown action changes nothing');
T::check($links() === $n, 'nothing was linked by any of these');

// ------------------------------------------------------------------------------------------------------------
T::section('Q8 D6 a RAM item cannot be linked, through any page');
$r = $c->get("/compatibility/link.php?item=$ram");
T::check($r->status === 200 && $r->has('Only cellphone parts can be linked to phone models.') && !$r->has('id="model-find"'), 'its Add compatible models page explains why, without the tools');
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'add', 'item_id' => (string) $ram, 'model_ids' => [(string) $i11]]);
T::check($r->status === 422 && $r->has('Only cellphone parts can be linked') && $count('item_compatibility', 'item_id = ?', [$ram]) === 0, 'D6 POST refused, nothing linked');
$nb = $count('phone_brands');
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'add-new', 'item_id' => (string) $ram, 'brand_id' => 'new', 'new_brand' => 'RAM Brand', 'name' => 'RAM Phone']);
T::check($r->status === 422 && $count('phone_brands') === $nb && $modelId('RAM Phone') === 0, 'adding a new brand and model from it is refused; nothing created');
$r = $c->get("/compatibility/link.php?do=add&item=$ram&model=$i11");
T::check($r->status === 200 && $r->has('Only cellphone parts') && !$r->has('Register as compatible</button>'), 'the Register page refuses it too');

// ------------------------------------------------------------------------------------------------------------
T::section('Q9 "Model not in the list?": add a model (and a new brand) and link it in one save');
$bat = $addItem(['name' => 'Battery BN56', 'subcategory_id' => (string) $BAT]);
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'add-new', 'item_id' => (string) $bat, 'brand_id' => 'new', 'new_brand' => ' Redmi ',
    'name' => 'Redmi 9A', 'other_names' => 'M2006C3LG', 'new_notes' => 'BN56', 'return' => "$PATH/items/view.php?id=$bat#compat"]);
$r9a = $modelId('Redmi 9A');
T::check($r->status === 303 && $brandId('Redmi') > 0 && $r9a > 0 && $linked($bat, $r9a), 'new brand Redmi, model Redmi 9A, linked');
T::check($follow($c, $r)->has('Phone model &quot;Redmi Redmi 9A&quot; was added (with the new brand Redmi) and CP-'), 'the message says what was added');
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'add-new', 'item_id' => (string) $bat, 'brand_id' => (string) $brandId('Redmi'), 'name' => 'Redmi 9C', 'other_names' => '', 'new_notes' => '']);
T::check($r->status === 303 && $linked($bat, $modelId('Redmi 9C')), 'a model of an existing brand added and linked');
$nb = $count('phone_brands');
$nm = $count('phone_models');
$n = $links();
foreach ([[['brand_id' => '', 'name' => 'X1'], 'Choose a brand, or &quot;New brand…&quot;.'], [['brand_id' => 'new', 'new_brand' => '', 'name' => 'X1'], 'New brand name is required.'],
          [['brand_id' => 'new', 'new_brand' => 'apple', 'name' => 'X1'], 'A brand named &quot;Apple&quot; already exists. Choose it in the brand list.'],
          [['brand_id' => (string) $apple, 'name' => 'IPHONE 12'], 'Apple already has a model named &quot;iPhone 12&quot;. Search for it above and link it.'],
          [['brand_id' => (string) $apple, 'name' => ''], 'Model name is required.'], [['brand_id' => (string) $apple, 'name' => 'X2', 'new_notes' => str_repeat('n', 256)], 'Note must be at most 255 characters.']] as [$f, $msg]) {
    $r = $c->post('/compatibility/link.php', $f + ['_csrf' => $tok, 'action' => 'add-new', 'item_id' => (string) $bat, 'other_names' => 'kept-value']);
    T::check($r->status === 422 && $r->has($msg) && $r->has('<details class="compat-new mt-3" open>') && $r->has('value="kept-value"'),
        'refused with the form open and the typed values kept: ' . html_entity_decode($msg), (string) $r->status);
}
T::check($count('phone_brands') === $nb && $count('phone_models') === $nm && $links() === $n, 'none of these created a brand, a model or a link');

// ------------------------------------------------------------------------------------------------------------
T::section('Q10 D5 edit the note, clear it; remove the link after its confirmation page');
$r = $c->get("/compatibility/link.php?do=edit&item=$lcd&model=$i11");
T::check($r->status === 200 && $r->has('value="Same panel"') && $r->has('Save note'), 'the Edit note page shows the current note');
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'edit', 'item_id' => (string) $lcd, 'model_id' => (string) $i11, 'notes' => 'Original only']);
T::check($r->status === 303 && $one('SELECT notes FROM item_compatibility WHERE item_id = ? AND phone_model_id = ?', [$lcd, $i11]) === 'Original only'
    && $follow($c, $r)->has('The note of the link to Apple iPhone 11 was saved.'), 'D5 note changed');
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'edit', 'item_id' => (string) $lcd, 'model_id' => (string) $i11, 'notes' => str_repeat('n', 256)]);
T::check($r->status === 422 && $r->has('Note must be at most 255 characters.') && $one('SELECT notes FROM item_compatibility WHERE item_id = ? AND phone_model_id = ?', [$lcd, $i11]) === 'Original only',
    'a too long note refused on its page (422), the old note kept');
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'edit', 'item_id' => (string) $lcd, 'model_id' => (string) $i11, 'notes' => '']);
T::check($r->status === 303 && $one('SELECT notes FROM item_compatibility WHERE item_id = ? AND phone_model_id = ?', [$lcd, $i11]) === null, 'note cleared');
$n = $links();
$r = $c->get("/compatibility/link.php?do=remove&item=$lcd&model=$i11p");
T::check($r->status === 200 && $r->has('Remove link</button>') && $r->has('The part (with its stock and history) and the phone model are kept') && $links() === $n,
    'the Remove page asks first; opening it changes nothing');
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'remove', 'item_id' => (string) $lcd, 'model_id' => (string) $i11p]);
T::check($r->status === 303 && !$linked($lcd, $i11p) && $count('inventory_items', 'id = ?', [$lcd]) === 1 && $count('phone_models', 'id = ?', [$i11p]) === 1,
    'D5 link removed; item and model kept');
T::check($follow($c, $r)->has('and Apple iPhone 11 Pro was removed. The part and the phone model are kept.'), 'success message');
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'remove', 'item_id' => (string) $lcd, 'model_id' => (string) $i11p]);
T::check($r->status === 303 && $follow($c, $r)->has('Not removed: This part is not linked to that phone model'), 'removing it again: a message, nothing else');
T::check($c->get("/compatibility/link.php?do=edit&item=$lcd&model=$i11p")->status === 404 && $c->get("/compatibility/link.php?do=remove&item=$lcd&model=999999")->status === 404
    && $c->get('/compatibility/link.php?do=edit&item=999999&model=1')->status === 404, 'edit / remove pages of a pair that is not linked: 404');

// ------------------------------------------------------------------------------------------------------------
T::section('Q11 D4, D7, D9 Search by Phone Model: registered parts, separate "not registered" list, Register asks first');
$lcd2 = $addItem(['name' => 'iPhone 11 LCD Incell', 'subcategory_id' => (string) $LCD, 'retail_price' => '1800', 'opening_qty' => '1', 'low_stock_level' => '2']);
$c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'add', 'item_id' => (string) $lcd2, 'model_ids' => [(string) $i11]]);
$r = $c->get("/compatibility/index.php?model=$i11");
T::check($r->status === 200 && $r->has('LCD iPhone 11 OLED') && $r->has('iPhone 11 LCD Incell') && $r->has('Registered compatible parts <span class="count-pill">2</span>')
    && $r->has('₱1,800.00') && $r->has('₱2,500.00') && $r->has('Low stock') && $r->has('LCD / Display'), 'D4 the model page lists both parts with subcategory, stock status and retail price');
$bat12 = $addItem(['name' => 'iPhone 12 Battery', 'subcategory_id' => (string) $BAT, 'retail_price' => '950']);
$n = $links();
$r = $c->get("/compatibility/index.php?model=$i12");
$regPart = substr($r->body, (int) strpos($r->body, 'id="parts-title"'), (int) strpos($r->body, 'id="suggest-title"') - (int) strpos($r->body, 'id="parts-title"'));
$sugPart = substr($r->body, (int) strpos($r->body, 'id="suggest-title"'));
T::check($r->has('No parts are registered as compatible with Apple iPhone 12 yet.') && !str_contains($regPart, 'iPhone 12 Battery') && str_contains($sugPart, 'iPhone 12 Battery')
    && $r->has('Mentioned but not registered <span class="count-pill">1</span>'), 'D7 "iPhone 12 Battery" appears only under "Mentioned but not registered"');
$reg = "/compatibility/link.php?do=add&item=$bat12&model=$i12&return=" . rawurlencode("$PATH/compatibility/index.php?model=$i12");
T::check($r->has(e($PATH . $reg)) && $links() === $n, 'its Register button opens a confirmation page; viewing the suggestions linked nothing');
$r = $c->get($reg);
T::check($r->status === 200 && $r->has('Register as compatible</button>') && $r->has('its name mentioning the model is not proof') && $links() === $n, 'the Register page asks first; nothing is linked yet');
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'add', 'from' => 'register', 'item_id' => (string) $bat12, 'model_ids' => [(string) $i12], 'notes' => 'checked',
    'return' => "$PATH/compatibility/index.php?model=$i12"]);
T::check($r->status === 303 && str_ends_with($r->location(), "/compatibility/index.php?model=$i12") && $linked($bat12, $i12), 'confirmed: registered; back to the model page');
$r = $follow($c, $r);
T::check($r->has('Registered compatible parts <span class="count-pill">1</span>') && $r->has('Mentioned but not registered <span class="count-pill">0</span>')
    && $r->has('No other cellphone part mentions this model.'), 'it moved from the suggestions to the registered list');
$r = $c->get($reg);
T::check($r->has('This part is already registered as compatible with Apple iPhone 12.') && !$r->has('Register as compatible</button>'), 'the Register page of a registered pair says so');
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'add', 'from' => 'register', 'item_id' => (string) $bat12, 'model_ids' => [(string) $i12], 'notes' => '']);
T::check($r->status === 422 && $r->has('already registered as compatible'), 'registering it twice is refused on the same page');
$r = $c->get('/compatibility/index.php?q=SM-A125F');
T::check($r->status === 200 && $r->has('One phone model matches “SM-A125F”') && $r->has('Samsung</span> Galaxy A12') && $r->has('Registered compatible parts'), 'D9 search "SM-A125F": Galaxy A12 with its parts');
$r = $c->get('/compatibility/index.php?q=11');
T::check($r->has('3 models match “11”') && $r->has('Apple</span> iPhone 11</a>') && $r->has('Xiaomi</span> Redmi Note 11</a>'), '"11": a list of the 3 matching models');
$r = $c->get("/compatibility/index.php?brand=$apple");
T::check($r->has('Apple: 4 models') && $r->has('iPhone 8') && !$r->has('Galaxy'), 'a brand alone lists its models');
$r = $c->get("/compatibility/index.php?brand=$xiaomi&q=iphone");
T::check($r->has('0 models match “iphone” in Xiaomi') && $r->has('No phone model matches.'), 'brand + text that do not match: an empty list');
T::check($c->get('/compatibility/index.php?model=999999')->status === 404 && $c->get('/compatibility/index.php?brand=999999')->status === 404, 'unknown model or brand: 404');

// ------------------------------------------------------------------------------------------------------------
T::section('Q12 D8 delete a model with links (confirmation lists the parts) and brands');
$r = $c->get("/compatibility/model-delete.php?id=$i11");
T::check($r->status === 200 && $r->has('2 parts are registered as compatible with this model.') && $r->has('LCD iPhone 11 OLED') && $r->has('iPhone 11 LCD Incell')
    && $r->has('Delete model and its 2 links'), 'D8 the confirmation lists both linked parts');
$seen = $lcd < $lcd2 ? "$lcd,$lcd2" : "$lcd2,$lcd";
$r = $c->post('/compatibility/model-delete.php', ['_csrf' => $tok, 'id' => (string) $i11, 'seen' => (string) $lcd]);
T::check($r->status === 303 && str_ends_with($r->location(), "/compatibility/model-delete.php?id=$i11") && $count('phone_models', 'id = ?', [$i11]) === 1
    && $follow($c, $r)->has('changed since this page was opened'), 'a list that does not match the links: refused, the page is shown again');
$r = $c->post('/compatibility/model-delete.php', ['_csrf' => $tok, 'id' => (string) $i11, 'seen' => 'x,1']);
T::check($r->status === 303 && $count('phone_models', 'id = ?', [$i11]) === 1, 'a malformed list: refused');
$r = $c->post('/compatibility/model-delete.php', ['_csrf' => $tok, 'id' => (string) $i11, 'seen' => $seen]);
T::check($r->status === 303 && $count('phone_models', 'id = ?', [$i11]) === 0 && $count('item_compatibility', 'phone_model_id = ?', [$i11]) === 0
    && $count('inventory_items', 'id IN (?, ?)', [$lcd, $lcd2]) === 2, 'D8 confirmed: links then model deleted; parts kept');
T::check($follow($c, $r)->has('Phone model &quot;Apple iPhone 11&quot; was deleted, with its 2 links to parts. The parts themselves were kept.'), 'the message says so');
$r = $c->get("/compatibility/brand-delete.php?id=$apple");
T::check($r->status === 200 && $r->has('Apple cannot be deleted: it still has 3 phone models.') && $r->has('iPhone 12') && !$r->has('Delete brand</button>'), 'D8 a brand with models: refused, its models listed');
$r = $c->post('/compatibility/brand-delete.php', ['_csrf' => $tok, 'id' => (string) $apple]);
T::check($r->status === 303 && $brandId('Apple') === $apple && $follow($c, $r)->has('Not deleted: Apple still has 3 phone models.'), 'POST refused too; the brand stays');
$empty = $brandId('Empty Brand');
$r = $c->get("/compatibility/brand-delete.php?id=$empty");
T::check($r->status === 200 && $r->has('Delete brand</button>'), 'a brand without models can be deleted');
$r = $c->post('/compatibility/brand-delete.php', ['_csrf' => $tok, 'id' => (string) $empty]);
T::check($r->status === 303 && $brandId('Empty Brand') === 0 && $follow($c, $r)->has('Brand &quot;Empty Brand&quot; was deleted.'), 'deleted');
T::check($c->get("/compatibility/brand-delete.php?id=$empty")->status === 404 && $c->get('/compatibility/model-delete.php?id=999999')->status === 404, 'deleted / unknown: 404');

// ------------------------------------------------------------------------------------------------------------
T::section('Q13 archived parts: links shown, not changeable');
$arch = $addItem(['name' => 'Battery to archive', 'subcategory_id' => (string) $BAT]);
$c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'add', 'item_id' => (string) $arch, 'model_ids' => [(string) $i8]]);
$itemsSvc->archive($arch);
$r = $c->get("/items/view.php?id=$arch");
T::check($r->has('Apple</span> iPhone 8') && $r->has('This part is archived, so its phone-model links cannot be changed. Restore it first.') && !$r->has('id="model-find"')
    && !$r->has('do=remove'), 'the archived part\'s page lists its link without change buttons');
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'remove', 'item_id' => (string) $arch, 'model_id' => (string) $i8]);
T::check($r->status === 303 && $linked($arch, $i8) && $follow($c, $r)->has('Not removed: This part is archived'), 'removing its link refused');
$r = $c->get("/compatibility/index.php?model=$i8");
T::check($r->has('Battery to archive') && $r->has('Archived'), 'the model page still lists it, marked Archived');

// ------------------------------------------------------------------------------------------------------------
T::section('Q14 escaping: names, other names and notes are shown as text everywhere');
$evilB = '<b>Brand</b> "&" \'q\'';
$evilM = '<script>alert(1)</script> X';
$evilO = '"><img src=x onerror=alert(2)>';
$evilN = '<i>note</i> & "quote"';
$c->post('/compatibility/brand-edit.php', ['_csrf' => $tok, 'name' => $evilB]);
$eb = $brandId($evilB);
$c->post('/compatibility/model-edit.php', ['_csrf' => $tok, 'brand_id' => (string) $eb, 'name' => $evilM, 'other_names' => $evilO]);
$em = $modelId($evilM);
$evilItem = $addItem(['name' => '<script>alert(3)</script> X part', 'subcategory_id' => (string) $LCD]);
$c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'add', 'item_id' => (string) $evilItem, 'model_ids' => [(string) $em], 'notes' => $evilN]);
T::check($eb > 0 && $em > 0 && $linked($evilItem, $em), 'brand, model, part and link with HTML in their names were saved as text');
foreach (["/compatibility/brands.php?brand=$eb", "/compatibility/index.php?model=$em", '/compatibility/index.php?q=' . rawurlencode('<script>'), "/items/view.php?id=$evilItem",
          "/compatibility/link.php?do=edit&item=$evilItem&model=$em", "/compatibility/link.php?do=remove&item=$evilItem&model=$em", "/compatibility/model-delete.php?id=$em",
          "/compatibility/brand-delete.php?id=$eb", "/compatibility/model-edit.php?id=$em", "/compatibility/brand-edit.php?id=$eb", "/compatibility/index.php?brand=$eb",
          "/items/view.php?id=$evilItem&find=" . rawurlencode('<script>')] as $p) {
    $r = $c->get($p);
    T::check($r->status === 200 && !$r->has('<script>alert') && !$r->has('<b>Brand</b>') && !$r->has('<img src=x') && !$r->has('<i>note</i>')
        && ($r->has('&lt;script&gt;alert(1)&lt;/script&gt;') || $r->has('&lt;b&gt;Brand&lt;/b&gt;')), "$p: escaped", (string) $r->status);
}
$r = $c->get('/compatibility/api-models.php?q=' . rawurlencode('<script>'));
$j = json_decode($r->body, true);
T::check($r->status === 200 && !str_contains($r->body, '<') && ($j['models'][0]['name'] ?? '') === $evilM && ($j['models'][0]['other_names'] ?? '') === $evilO,
    'the JSON has no raw "<" (written as \\u003C); the values are intact');

// ------------------------------------------------------------------------------------------------------------
T::section('Q15 the JSON endpoint and bad parameters');
$r = $c->get("/compatibility/api-models.php?q=iphone&item=$bat12");
$j = json_decode($r->body, true);
$byName = array_column($j['models'] ?? [], null, 'name');
T::check($r->status === 200 && str_starts_with((string) $r->header('content-type'), 'application/json') && $r->header('cache-control') === 'no-store'
    && isset($byName['iPhone 12'], $byName['iPhone 8']) && $byName['iPhone 12']['linked'] === true && $byName['iPhone 8']['linked'] === false
    && $byName['iPhone 12']['brand'] === 'Apple' && $byName['iPhone 12']['url'] === "$PATH/compatibility/index.php?model=$i12" && $j['more'] === false,
    'models with brand, other names, part count, "linked" for the given part and the model page address; not cached');
$j = json_decode($c->get("/compatibility/api-models.php?q=a&brand=$samsung")->body, true);
T::check(array_column($j['models'], 'name') === ['Galaxy A12'], 'brand filter');
foreach (['', '?q=', '?q[]=x', '?q=%FF%FE', '?brand=abc&item=-1&q=%00', '?q=' . str_repeat('a', 500)] as $qs) {
    $r = $c->get('/compatibility/api-models.php' . $qs);
    T::check($r->status === 200 && is_array(json_decode($r->body, true)['models'] ?? null), "api-models.php$qs: an answer, no error", "$r->status " . substr($r->body, 0, 100));
}
foreach (['/compatibility/index.php?q[]=x&brand[]=1', '/compatibility/index.php?q=%FF', '/compatibility/index.php?model=abc', '/compatibility/index.php?model=-5',
          '/compatibility/brands.php?brand=1e3', '/compatibility/brands.php?mq[]=x', "/items/view.php?id=$lcd&find[]=x", "/items/view.php?id=$lcd&find=%FF%FE",
          "/compatibility/link.php?item=$lcd&find=" . str_repeat('x', 300), '/compatibility/link.php?do=zap&item=' . $lcd] as $p) {
    $r = $c->get($p);
    T::check(in_array($r->status, [200, 404], true), "$p: $r->status, no error", (string) $r->status);
}
T::check($c->get('/compatibility/link.php?item=abc')->status === 404 && $c->get('/compatibility/link.php')->status === 404, 'link page without a valid part: 404');
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'remove', 'item_id' => (string) $bat12, 'model_id' => (string) $i12, 'return' => 'https://evil.example/']);
T::check($r->status === 303 && str_ends_with($r->location(), "/items/view.php?id=$bat12#compat") && !$linked($bat12, $i12), 'an outside return address is ignored (back to the part)');

// ------------------------------------------------------------------------------------------------------------
T::section('Q16 page times with about 2,000 models and 40,000 links (docs/PLAN.md Section 3: under 1 second)');
$t0 = microtime(true);
$root->exec("INSERT INTO phone_brands (name) SELECT CONCAT('PerfBrand ', seq) FROM seq_1_to_50");
$root->exec("INSERT INTO phone_models (brand_id, name, other_names)
             SELECT b.id, CONCAT('PerfModel ', b.id, '-', s.seq), CONCAT('PM', b.id, 'X', s.seq, ', CODE', s.seq)
               FROM phone_brands b JOIN seq_1_to_40 s WHERE b.name LIKE 'PerfBrand %'");
$pb = (int) $one("SELECT MIN(id) FROM phone_brands WHERE name LIKE 'PerfBrand %'");
$root->exec("INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, capital_price, retail_price, quantity)
             SELECT CONCAT('PF-', LPAD(seq, 5, '0')), CONCAT('Perf part ', seq, ' for PerfModel $pb-', seq % 40 + 1), CONCAT('perfpart', seq),
                    SHA2(CONCAT('perf|', seq), 256), IF(seq % 2 = 0, $LCD, $BAT), 100, 150, seq % 7
               FROM seq_1_to_5000");
$root->exec("INSERT INTO price_history (item_id, new_capital_price, new_retail_price, source, user_id)
             SELECT id, capital_price, retail_price, 'initial', $uid FROM inventory_items WHERE item_code LIKE 'PF-%'");
$root->exec("INSERT IGNORE INTO item_compatibility (item_id, phone_model_id)
             SELECT i.id, m.id FROM inventory_items i JOIN phone_models m
              WHERE i.item_code LIKE 'PF-%' AND m.name LIKE 'PerfModel %' AND (i.id * 7 + m.id * 13) % 500 < 2");
$big = (int) $one("SELECT phone_model_id FROM item_compatibility GROUP BY phone_model_id ORDER BY COUNT(*) DESC LIMIT 1");
$root->exec("INSERT IGNORE INTO item_compatibility (item_id, phone_model_id) SELECT id, $big FROM inventory_items WHERE item_code LIKE 'PF-%' AND id % 10 = 0");
$nModels = $count('phone_models');
$nLinks = $links();
$busyItem = (int) $one("SELECT item_id FROM item_compatibility GROUP BY item_id ORDER BY COUNT(*) DESC LIMIT 1");
printf("timing: test data added in %.1f s: %d models, %d links, %d items; model %d has %d parts, item %d has %d models\n", microtime(true) - $t0, $nModels, $nLinks,
    $count('inventory_items'), $big, $count('item_compatibility', 'phone_model_id = ?', [$big]), $busyItem, $count('item_compatibility', 'item_id = ?', [$busyItem]));
T::check($nModels >= 2000 && $nLinks >= 40000, "at least 2,000 models ($nModels) and 40,000 links ($nLinks)");
$perfBrand = $pb;
$p5 = $modelId("PerfModel $pb-3");
$pages = ['/compatibility/index.php', '/compatibility/index.php?q=perfmodel', '/compatibility/index.php?q=CODE17', "/compatibility/index.php?brand=$perfBrand",
          "/compatibility/index.php?model=$big", "/compatibility/index.php?model=$p5", '/compatibility/brands.php', "/compatibility/brands.php?brand=$perfBrand",
          "/compatibility/model-delete.php?id=$big", "/items/view.php?id=$busyItem", "/items/view.php?id=$busyItem&find=perf", "/compatibility/link.php?item=$busyItem&find=code1",
          '/compatibility/api-models.php?q=perfmodel+1', "/compatibility/api-models.php?q=code&item=$busyItem", '/index.php', '/items/index.php'];
foreach ($pages as $p) {
    $c->get($p);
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

// ------------------------------------------------------------------------------------------------------------
T::section('Q17 Phase 5 corrections through the pages (F-02 return addresses, F-01 Edit Item and Link at the same moment, F-03 suggestions)');
// F-02: return addresses that a browser would resolve outside /rencille/ are ignored; the system's own addresses still work
foreach (['/rencille/%2e%2e/phpmyadmin/', '/rencille/%2E%2E/phpmyadmin/', '/rencille/.%2e/phpmyadmin/', '/rencille/%2f%2fevil.example/',
          '/rencille/..?x=1', '/rencille/..#top'] as $ret) {
    $r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'remove', 'item_id' => (string) $bat12, 'model_id' => (string) $i12, 'return' => $ret]);
    T::check($r->status === 303 && str_ends_with($r->location(), "/items/view.php?id=$bat12#compat"),
        'F-02 return address ' . json_encode($ret, JSON_UNESCAPED_SLASHES) . ' ignored (back to the part)', "$r->status " . $r->location());
}
$own = "$PATH/compatibility/index.php?model=$i12&q=iphone%2012";
$r = $c->post('/compatibility/link.php', ['_csrf' => $tok, 'action' => 'remove', 'item_id' => (string) $bat12, 'model_id' => (string) $i12, 'return' => $own]);
T::check($r->status === 303 && $r->location() === $own, 'F-02 a return address of this system with an escaped search text is still used', "$r->status " . $r->location());
$r = $c->post('/theme.php', ['_csrf' => $tok, 'theme' => 'light', 'return' => '/rencille/%2e%2e/phpmyadmin/']);
$r2 = $c->post('/theme.php', ['_csrf' => $tok, 'theme' => 'dark', 'return' => "$PATH/items/index.php?q=phone%2012"]);
T::check($r->status === 303 && $r->location() === "$PATH/index.php" && $r2->status === 303 && $r2->location() === "$PATH/items/index.php?q=phone%2012",
    'F-02 the dark/light switch: an escaped ".." return goes to the dashboard; the item list with an escaped search text is kept', $r->location() . ' | ' . $r2->location());

// F-01: Edit Item moves a part to another Cellphone subcategory on one device while another device links the same part. A root
// lock on the new subcategory (test database only) holds the edit at its first lock, so both saves really overlap.
$wp = $addItem(['name' => 'Web race part', 'subcategory_id' => (string) $LCD]);
$c2 = new Client($BASE);   // a second device, logged in as the owner
$c2->post('/login.php', ['_csrf' => $c2->get('/login.php')->token(), 'username' => 'owner', 'password' => test_password()]);
$tok2 = $c2->get('/index.php')->token();
$mk = static function (Client $cl, string $path, array $fields) use ($BASE): CurlHandle {
    $h = curl_init($BASE . $path);
    curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => ['Cookie: ' . Session::NAME . '=' . $cl->cookie(Session::NAME)]]);
    return $h;
};
$waiting = static fn(): int => (int) $one("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER = ? AND COMMAND IN ('Execute', 'Query') AND TIME_MS >= 300", [$DB . '_app']);
$mh = curl_multi_init();
$done = [];
$pump = static function (callable $until, float $max) use ($mh, &$done): bool {
    $t0 = microtime(true);
    do {
        curl_multi_exec($mh, $running);
        while (($info = curl_multi_info_read($mh)) !== false) {
            $done[] = $info['handle'];
        }
        if ($until($running)) {
            return true;
        }
        curl_multi_select($mh, 0.05);
    } while (microtime(true) - $t0 < $max);
    return false;
};
$root->beginTransaction();
$root->query("SELECT id FROM subcategories WHERE id = $BAT FOR UPDATE")->fetchAll();
$hE = $mk($c, "/items/edit.php?id=$wp", ['_csrf' => $tok, 'id' => (string) $wp, 'name' => 'Web race part', 'subcategory_id' => (string) $BAT, 'brand' => '',
    'model_number' => '', 'unit' => 'pc', 'low_stock_level' => '', 'description' => '', 'specifications' => '', 'compatibility_notes' => '', 'different' => '1']);
curl_multi_add_handle($mh, $hE);
$w1 = $pump(static fn() => $waiting() >= 1, 15);                                   // the edit waits for the new subcategory
$hL = $mk($c2, '/compatibility/link.php', ['_csrf' => $tok2, 'action' => 'add', 'item_id' => (string) $wp, 'model_ids' => [(string) $i12], 'notes' => '']);
curl_multi_add_handle($mh, $hL);
$pump(static fn() => in_array($hL, $done, true) || $waiting() >= 2, 15);           // the link either finishes or waits as well
$root->commit();
$pump(static fn($running) => $running === 0, 90);
[$codeE, $codeL] = [(int) curl_getinfo($hE, CURLINFO_RESPONSE_CODE), (int) curl_getinfo($hL, CURLINFO_RESPONSE_CODE)];
$bodyE = (string) curl_multi_getcontent($hE);
curl_multi_close($mh);
$nowSub = (int) $one('SELECT subcategory_id FROM inventory_items WHERE id = ?', [$wp]);
T::check($w1 && in_array($codeE, [303, 422], true) && in_array($codeL, [303, 422], true) && !str_contains($bodyE, 'Something went wrong'),
    'F-01 Edit Item and Link of the same part at the same moment (two devices): both end with "saved" or a message, never the error page',
    "edit HTTP $codeE, link HTTP $codeL, part in " . ($nowSub === $BAT ? 'Battery' : 'LCD / Display') . ', links ' . $count('item_compatibility', 'item_id = ?', [$wp]));
T::check($codeE === 303 && $codeL === 303 && $nowSub === $BAT && $linked($wp, $i12), 'F-01 with the corrected lock order both saves succeed: the part is in Battery and linked to iPhone 12');

// F-03: more than 2,000 parts contain "A1" inside other words; the real mentions before and after them are both suggested
$cs = new CompatibilityService($app);
$a1 = $cs->saveModel(null, $cs->saveBrand(null, 'F03 Brand'), 'A1', null);
$OTHER = $sub('CP', 'Other Cellphone Parts');
$root->exec("INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, capital_price, retail_price, quantity)
             SELECT CONCAT('DEC-', LPAD(seq, 5, '0')), CONCAT('A10 decoy part ', LPAD(seq, 5, '0')), CONCAT('a10decoypart', LPAD(seq, 5, '0')),
                    SHA2(CONCAT('decoy|', seq), 256), $OTHER, 10, 20, 0 FROM seq_1_to_4100");
$first = $addItem(['name' => 'A1 back glass', 'subcategory_id' => (string) $OTHER]);
$last = $addItem(['name' => 'Zebra case for A1', 'subcategory_id' => (string) $OTHER]);
$cand = (int) $one("SELECT COUNT(*) FROM inventory_items WHERE is_archived = 0 AND (name LIKE '%A1%' OR model_number LIKE '%A1%')");
$c->get("/compatibility/index.php?model=$a1");
$times = [];
for ($k = 0; $k < 3; $k++) {
    $t = microtime(true);
    $r = $c->get("/compatibility/index.php?model=$a1");
    $times[] = microtime(true) - $t;
}
sort($times);
$sg = strpos($r->body, 'Mentioned but not registered');
$sec = $sg === false ? '' : substr($r->body, $sg);
printf("timing: %-60s %4d ms (median of 3)\n", "/compatibility/index.php?model=$a1 ($cand candidates)", (int) round($times[1] * 1000));
T::check($r->status === 200 && str_contains($sec, 'A1 back glass') && str_contains($sec, 'Zebra case for A1') && !str_contains($sec, 'A10 decoy part'),
    "F-03 model A1 with $cand pre-filter candidates: both real mentions (first and last by name) suggested, none of the 4,100 \"A10 …\" parts",
    "HTTP $r->status; section " . ($sg === false ? 'absent' : 'present'));
T::check($times[1] < 1.0, sprintf('F-03 the model page still opens in under 1 second while checking every candidate: %d ms', (int) round($times[1] * 1000)));

// ------------------------------------------------------------------------------------------------------------
T::section('Q18 nothing else: no PHP errors, no files outside the test folder');
T::check($PHP_ERRORS_IN_PAGES === [], 'no PHP warning or error appeared in any page', implode(', ', array_unique($PHP_ERRORS_IN_PAGES)));
$log = is_file("$TDIR/php-errors.log") ? (string) file_get_contents("$TDIR/php-errors.log") : '';
$entries = preg_split('/\R(?=\[)/', trim($log), -1, PREG_SPLIT_NO_EMPTY);
$others = array_values(array_filter($entries, static fn(string $l): bool => !str_contains($l, 'RENCILLE: refused a POST without a valid CSRF token')));
T::check($others === [], "the test web server's PHP error log has nothing but the refused CSRF posts", substr(implode("\n", $others), 0, 1500));
T::check(count($entries) === $csrfRefusals, "each refused CSRF post was logged ($csrfRefusals)", (string) count($entries));
T::check(scandir("$PROJECT/storage/sessions") === $sessionsBefore, 'storage/sessions unchanged (test sessions live in the test folder)');

T::done();
