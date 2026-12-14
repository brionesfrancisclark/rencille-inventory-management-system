<?php
declare(strict_types=1);

/*
 * Phase 5, suite P: cellphone compatibility through the services directly (no web server), on a freshly installed
 * test database, connected as the test database's daily account (the same rights as rencille_app).
 * Covers docs/PLAN.md Section 13 D1-D9, decisions D1, D8, D9, the rules of Section 7 and M5, invalid input, duplicate
 * links (also two saves at the same moment), the "never assumed" rule, and that the Phase 4 protections still hold
 * now that links can really be made. Needs RENCILLE_DB_NAME=rencille_test (the runner installs it first).
 * P19-P21 are the regression tests of the Phase 5 corrections (independent audit, findings F-02, F-01, F-03).
 */

require __DIR__ . '/lib.php';

use App\Core\Database;
use App\Core\Validator;
use App\Core\Web;
use App\Services\CategoryService;
use App\Services\CompatibilityService as C;
use App\Services\ItemService;
use App\Services\Refused;
use App\Services\UserService;

$DB = require_test_mode();
$root = root_pdo($DB);
$app = Database::app();
$items = new ItemService($app);
$cats = new CategoryService($app);
$cs = new C($app);
$uid = (int) (new UserService($app))->create('Rencille Owner', 'owner', test_password())['id'];
$one = static function (string $sql, array $p = []) use ($root): mixed {
    $st = $root->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
};
$count = static fn(string $table, string $where = '1', array $p = []) => (int) $one("SELECT COUNT(*) FROM $table WHERE $where", $p);
$sub = static fn(string $cat, string $name): int => (int) $one(
    'SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = ? AND s.name = ?', [$cat, $name]);
$add = static function (array $f) use ($items, $uid): array {
    $v = new Validator($f + ['name' => 'Test item', 'subcategory_id' => '', 'item_code' => '', 'brand' => '', 'model_number' => '', 'unit' => 'pc',
        'capital_price' => '100', 'retail_price' => '150', 'opening_qty' => '0', 'low_stock_level' => '', 'description' => '',
        'specifications' => '', 'compatibility_notes' => '']);
    $d = ItemService::readForm($v, true);
    if ($v->errors() !== []) {
        throw new RuntimeException('test item not valid: ' . json_encode($v->errors()));
    }
    return $items->create($d, $uid) + ['data' => $d];
};
$refused = static function (callable $fn, string $what, ?string $contains = null, ?string $field = null): ?Refused {
    try {
        $fn();
        T::check(false, $what, 'it was NOT refused');
        return null;
    } catch (Refused $r) {
        T::check(($contains === null || str_contains($r->getMessage(), $contains)) && ($field === null || $r->field === $field),
            $what, "[{$r->field}] {$r->getMessage()}");
        return $r;
    }
};
$denied = static function (PDO $db, string $sql, array $codes, string $what): void {
    try {
        $db->exec($sql);
        T::check(false, $what, 'it was accepted');
    } catch (PDOException $e) {
        T::check(in_array((int) ($e->errorInfo[1] ?? 0), $codes, true), $what, ($e->errorInfo[1] ?? '?') . ' ' . $e->getMessage());
    }
};
$linkedIds = static fn(int $item): array => array_map(static fn($l) => (int) $l['model_id'], $cs->linksOfItem($item));
$partIds = static fn(int $model): array => array_map(static fn($p) => (int) $p['id'], $cs->linkedParts($model, 3));
$links = static fn(): int => $count('item_compatibility');

$LCD = $sub('CP', 'LCD / Display');
$BAT = $sub('CP', 'Battery');
$RAM = $sub('PC', 'RAM');
T::check($LCD > 0 && $BAT > 0 && $RAM > 0, 'seeded subcategories found (LCD / Display, Battery, RAM)');

// ------------------------------------------------------------------------------------------------------------
T::section('P1 decision D9: brands, models and links start empty; nothing is pre-filled');
T::check($count('phone_brands') === 0 && $count('phone_models') === 0 && $links() === 0, 'a new installation has 0 brands, 0 models, 0 links');
T::check($cs->brands() === [] && $cs->searchModels('iPhone', null)['rows'] === [], 'the lists and the search are empty');

// ------------------------------------------------------------------------------------------------------------
T::section('P2 names: cleaning, other names (decision D8), whole-word mentions');
T::check(C::cleanName("  iPhone \t 11   Pro ") === 'iPhone 11 Pro' && C::cleanName("Galaxy\u{00A0}A12") === 'Galaxy A12', 'spaces at both ends removed, runs of white space made one (also no-break spaces)');
T::check(C::cleanOtherNames(' SM-A125F ,A125;; sm-a125f , ,Galaxy A12', 'Galaxy A12') === 'SM-A125F, A125', 'other names: split at , and ;, empty and repeated entries (capitals ignored) and the model name itself dropped');
T::check(C::cleanOtherNames("A2221\nA2111\r\nA2223", 'iPhone 11') === 'A2221, A2111, A2223' && C::cleanOtherNames(' , ; ', 'x') === null && C::cleanOtherNames(null) === null,
    'line breaks separate too; nothing left = null');
T::check(C::otherNameList('SM-A125F, A125') === ['SM-A125F', 'A125'] && C::otherNameList(null) === [], 'other names as a list');
$m = static fn(string $text, string $phrase): bool => C::mentions($text, [$phrase]);
T::check($m('iPhone 11 LCD', 'iPhone 11') && $m('LCD for IPHONE 11', 'iphone 11') && $m('iPhone11 LCD', 'iPhone 11') && $m('iPhone-11 frame', 'iPhone 11'),
    '"iPhone 11" is found in "iPhone 11 LCD", in capitals, and as "iPhone11" / "iPhone-11"');
T::check($m('iPhone 11 Pro LCD', 'iPhone 11') && !$m('iPhone 12 Battery', 'iPhone 1') && !$m('iPhone 110', 'iPhone 11') && !$m('XiPhone 11', 'iPhone 11'),
    'whole words only: "iPhone 1" is not in "iPhone 12 Battery", "iPhone 11" not in "iPhone 110" or "XiPhone 11" (it is in "iPhone 11 Pro LCD": a suggestion only)');
T::check($m('LCD SM-A125F OEM', 'SM-A125F') && $m('LCD sm a125f', 'SM-A125F') && !$m('Galaxy A125 LCD', 'A12') && $m('Ñandú 3 screen', 'ñandú 3'),
    'model codes with a hyphen; "A12" is not in "A125"; letters outside A-Z work');
T::check(C::phrasePattern('---') === null && !C::mentions('anything', ['---', '']) && !C::mentions(null, ['x']) && !C::mentions('abc', ['.*', '(', '\\'])
    && C::mentions('Cover A(1)/B case', ['A (1) B']) && C::mentions('x [*] y? 5', ['5']),
    'a name without letters or digits matches nothing; punctuation and regular-expression characters are only separators, never patterns');

// ------------------------------------------------------------------------------------------------------------
T::section('P3 D1 brands: add, duplicate refused (capitals and spaces ignored), rename, invalid names');
$apple = $cs->saveBrand(null, '  Apple ');
$samsung = $cs->saveBrand(null, 'Samsung');
T::check($apple > 0 && $one('SELECT name FROM phone_brands WHERE id = ?', [$apple]) === 'Apple', 'D1 brand "Apple" added (stored cleaned)');
$refused(fn() => $cs->saveBrand(null, 'APPLE'), 'D1 "APPLE" refused: a brand named "Apple" already exists', 'A brand named "Apple" already exists.', 'name');
$refused(fn() => $cs->saveBrand(null, " apple\t"), 'D1 " apple<tab>" refused too', 'already exists', 'name');
$refused(fn() => $cs->saveBrand(null, '   '), 'empty brand name refused', 'Brand name is required.', 'name');
$refused(fn() => $cs->saveBrand(null, str_repeat('x', C::BRAND_MAX + 1)), '61 characters refused', 'at most 60 characters', 'name');
$refused(fn() => $cs->saveBrand(null, "Bad\x07name"), 'a control character refused', 'one line', 'name');
T::check($cs->saveBrand(null, str_repeat('é', C::BRAND_MAX)) > 0, '60 characters (non-ASCII) accepted');
$root->exec("DELETE FROM phone_brands WHERE name = '" . str_repeat('é', 60) . "'");
$xiaomi = $cs->saveBrand(null, 'Xiaomee');
T::check($cs->saveBrand($xiaomi, 'Xiaomi') === $xiaomi && $one('SELECT name FROM phone_brands WHERE id = ?', [$xiaomi]) === 'Xiaomi', 'brand renamed');
$refused(fn() => $cs->saveBrand($xiaomi, 'samsung'), 'rename to an existing brand refused', 'A brand named "Samsung" already exists.', 'name');
T::check($cs->saveBrand($xiaomi, 'Xiaomi') === $xiaomi, 'saving the same name again is fine');
$refused(fn() => $cs->saveBrand(999999, 'Ghost'), 'renaming a brand that does not exist refused', 'no longer exists');
T::check(array_column($cs->brands(), 'name') === ['Apple', 'Samsung', 'Xiaomi'], 'brands listed by name');

// ------------------------------------------------------------------------------------------------------------
T::section('P4 D1 models: add, duplicate in the same brand refused, same name in another brand allowed, edit, move');
$i11 = $cs->saveModel(null, $apple, 'iPhone 11', 'A2221, A2111');
$i11p = $cs->saveModel(null, $apple, 'iPhone  11 Pro', null);
$i12 = $cs->saveModel(null, $apple, 'iPhone 12', null);
$i8 = $cs->saveModel(null, $apple, 'iPhone 8', null);
$a12 = $cs->saveModel(null, $samsung, 'Galaxy A12', ' SM-A125F , A125 ');
T::check($i11 > 0 && $one('SELECT other_names FROM phone_models WHERE id = ?', [$a12]) === 'SM-A125F, A125'
    && $one('SELECT name FROM phone_models WHERE id = ?', [$i11p]) === 'iPhone 11 Pro', 'D1 models added; names and other names stored cleaned');
$refused(fn() => $cs->saveModel(null, $apple, 'IPHONE 11', null), 'D1 duplicate model in the same brand refused', 'Apple already has a model named "iPhone 11".', 'name');
$refused(fn() => $cs->saveModel(null, $apple, ' iphone   11 ', null), 'D1 the same with extra spaces refused', 'already has a model named', 'name');
$x11 = $cs->saveModel(null, $xiaomi, 'iPhone 11', null);
T::check($x11 > 0, 'the same model name under another brand is allowed (unique per brand)');
$refused(fn() => $cs->saveModel(null, 999999, 'Nope', null), 'a brand that does not exist refused', 'Choose a brand.', 'brand_id');
$refused(fn() => $cs->saveModel(null, $apple, '', null), 'empty model name refused', 'Model name is required.', 'name');
$refused(fn() => $cs->saveModel(null, $apple, str_repeat('m', C::MODEL_MAX + 1), null), '101 characters refused', 'at most 100', 'name');
$refused(fn() => $cs->saveModel(null, $apple, 'Long codes', implode(', ', array_map(static fn($i) => "CODE$i", range(1, 40)))),
    'other names over 255 characters in total refused', 'at most 255', 'other_names');
T::check(array_column($cs->modelsOfBrand($apple), 'name') === ['iPhone 8', 'iPhone 11', 'iPhone 11 Pro', 'iPhone 12'], 'models listed in natural order (iPhone 8 before iPhone 11)');
$refused(fn() => $cs->saveModel($x11, $apple, 'iPhone 11', null), 'moving a model into a brand that already has that name refused', 'already has a model named', 'name');
T::check($cs->saveModel($x11, $xiaomi, 'Redmi Note 11', 'Note 11, 2201117TG') === $x11 && $one('SELECT name FROM phone_models WHERE id = ?', [$x11]) === 'Redmi Note 11',
    'model edited (name and other names)');
$refused(fn() => $cs->saveModel(999999, $apple, 'Ghost', null), 'editing a model that does not exist refused', 'no longer exists');
$tmpBrand = $cs->saveBrand(null, 'Temp Brand');
$moved = $cs->saveModel(null, $tmpBrand, 'Moved Model', null);
T::check($cs->saveModel($moved, $xiaomi, 'Moved Model', null) === $moved && (int) $one('SELECT brand_id FROM phone_models WHERE id = ?', [$moved]) === $xiaomi,
    'a model can be moved to another brand');

// ------------------------------------------------------------------------------------------------------------
T::section('P5 D2 one part linked to several models; FR-09 note; ItemService sees the links');
$lcd = $add(['name' => 'LCD iPhone 11 OLED', 'subcategory_id' => (string) $LCD, 'brand' => 'OEM']);
$before = $links();
$r = $cs->addLinks($lcd['id'], [$i11, (string) $i11p], 'Same screen size; check the connector');
T::check(array_column($r, 'name') === ['iPhone 11', 'iPhone 11 Pro'] && $links() === $before + 2, 'D2 LCD linked to iPhone 11 and iPhone 11 Pro in one save');
T::check($linkedIds($lcd['id']) === [$i11, $i11p] && $cs->linksOfItem($lcd['id'])[0]['notes'] === 'Same screen size; check the connector'
    && $cs->linksOfItem($lcd['id'])[0]['brand_name'] === 'Apple', 'D2 both are listed on the item, with brand and note');
T::check((int) $items->find($lcd['id'])['links'] === 2 && (int) $cs->findModel($i11)['parts'] === 1, 'the item shows 2 links; the model 1 part');

// ------------------------------------------------------------------------------------------------------------
T::section('P6 D3 the same pair again is refused ("already registered"); a mixed save links nothing');
$n = $links();
$refused(fn() => $cs->addLinks($lcd['id'], [$i11], null), 'D3 LCD + iPhone 11 again: refused', 'Apple iPhone 11 is already registered as compatible with this part.', 'model_ids');
$refused(fn() => $cs->addLinks($lcd['id'], [$i12, $i11, $i11p], 'x'), 'iPhone 12 + two already linked: refused, naming both',
    'Apple iPhone 11 and Apple iPhone 11 Pro are already registered');
T::check($links() === $n && !in_array($i12, $linkedIds($lcd['id']), true), 'nothing was linked (all or nothing: iPhone 12 not linked either)');
$denied($app, "INSERT INTO item_compatibility (item_id, phone_model_id) VALUES ({$lcd['id']}, $i11)", [1062], 'the database itself refuses the duplicate pair (primary key, 1062)');
T::check(count($cs->addLinks($lcd['id'], [$i12, $i12, (string) $i12], null)) === 1 && $links() === $n + 1, 'the same model ticked twice in one save is linked once');
$cs->removeLink($lcd['id'], $i12);

// ------------------------------------------------------------------------------------------------------------
T::section('P7 invalid link requests');
$refused(fn() => $cs->addLinks($lcd['id'], [], null), 'no model ticked refused', 'Tick at least one phone model', 'model_ids');
$refused(fn() => $cs->addLinks($lcd['id'], ['abc'], null), 'a non-number id refused', 'Tick at least one phone model', 'model_ids');
$refused(fn() => $cs->addLinks($lcd['id'], [999999], null), 'a model that does not exist refused', 'no longer exists', 'model_ids');
$refused(fn() => $cs->addLinks($lcd['id'], [$i12, 999998, 999999], null), 'two missing models among three refused; nothing linked', '2 of the chosen phone models no longer exist', 'model_ids');
$refused(fn() => $cs->addLinks($lcd['id'], range(1, C::LINK_MAX + 1), null), 'more than 50 models at once refused', 'at most 50', 'model_ids');
$refused(fn() => $cs->addLinks(999999, [$i12], null), 'a part that does not exist refused', 'This part no longer exists.');
$refused(fn() => $cs->addLinks($lcd['id'], [$i12], str_repeat('n', 256)), 'a 256-character note refused', 'at most 255', 'notes');
$refused(fn() => $cs->addLinks($lcd['id'], [$i12], "two\nlines"), 'a note with a line break refused', 'one line', 'notes');
T::check(!in_array($i12, $linkedIds($lcd['id']), true) && $links() === $n, 'nothing was linked by any of these');
T::check(count($cs->addLinks($lcd['id'], [$i12], '  ')) === 1 && $cs->findLink($lcd['id'], $i12)['notes'] === null, 'a note of only spaces is saved as no note');
$cs->removeLink($lcd['id'], $i12);

// ------------------------------------------------------------------------------------------------------------
T::section('P8 D4 two parts linked to iPhone 11: the model lists both (many-to-many)');
$lcd2 = $add(['name' => 'iPhone 11 LCD Incell', 'subcategory_id' => (string) $LCD, 'retail_price' => '1800', 'opening_qty' => '3']);
$cs->addLinks($lcd2['id'], [$i11], null);
$parts = $cs->linkedParts($i11, 3);
T::check($partIds($i11) === [$lcd2['id'], $lcd['id']] || $partIds($i11) === [$lcd['id'], $lcd2['id']], 'D4 both parts are listed for iPhone 11');
$p2 = array_values(array_filter($parts, static fn($p) => (int) $p['id'] === $lcd2['id']))[0];
T::check($p2['subcategory_name'] === 'LCD / Display' && (int) $p2['quantity'] === 3 && $p2['retail_price'] === '1800.00' && (int) $p2['is_archived'] === 0,
    'with subcategory, stock and retail price');
T::check((int) $cs->findModel($i11)['parts'] === 2 && (int) $cs->findModel($i11p)['parts'] === 1, 'the models count their parts');

// ------------------------------------------------------------------------------------------------------------
T::section('P9 D5 edit the note, clear it, remove the link: part and model are kept');
$m = $cs->updateNote($lcd['id'], $i11, 'Original quality only');
T::check($m['name'] === 'iPhone 11' && $cs->findLink($lcd['id'], $i11)['notes'] === 'Original quality only', 'D5 note changed');
$cs->updateNote($lcd['id'], $i11, null);
T::check($cs->findLink($lcd['id'], $i11)['notes'] === null, 'note cleared');
$refused(fn() => $cs->updateNote($lcd['id'], $i11, str_repeat('n', 256)), 'a too long note refused on edit', 'at most 255', 'notes');
$refused(fn() => $cs->updateNote($lcd['id'], $i12, 'x'), 'editing a pair that is not linked refused', 'not linked to that phone model');
$cs->removeLink($lcd['id'], $i11p);
T::check($cs->findLink($lcd['id'], $i11p) === null && $items->find($lcd['id']) !== null && $cs->findModel($i11p) !== null, 'D5 link removed; the part and the model are kept');
$refused(fn() => $cs->removeLink($lcd['id'], $i11p), 'removing it again refused', 'may have been removed already');
$refused(fn() => $cs->removeLink(999999, $i11p), 'removing for a part that does not exist refused', 'This part no longer exists.');

// ------------------------------------------------------------------------------------------------------------
T::section('P10 D6 specification-category items (RAM) are refused; archived parts too; nothing is left behind');
$ram = $add(['name' => 'Kingston 8GB DDR4', 'subcategory_id' => (string) $RAM, 'specifications' => 'DDR4 2666']);
$ramItem = $items->find($ram['id']);
T::check(C::linkBlocker($ramItem) !== null && str_contains((string) C::linkBlocker($ramItem), 'Only cellphone parts can be linked'), 'the RAM item is not linkable (D1)');
$nb = $count('phone_brands');
$nm = $count('phone_models');
$n = $links();
$refused(fn() => $cs->addLinks($ram['id'], [$i11], null), 'D6 linking a RAM item refused', 'Only cellphone parts can be linked to phone models');
$refused(fn() => $cs->addModelAndLink($ram['id'], null, 'Brand From RAM', 'Model From RAM', null, null), 'adding a new brand and model from a RAM item refused', 'Only cellphone parts');
T::check($links() === $n && $count('phone_brands') === $nb && $count('phone_models') === $nm, 'no link, no brand, no model was created');
$refused(fn() => $cs->updateNote($ram['id'], $i11, 'x'), 'editing a note for a RAM item refused', 'Only cellphone parts');
$bat0 = $add(['name' => 'Battery to archive', 'subcategory_id' => (string) $BAT]);
$cs->addLinks($bat0['id'], [$i8], 'old');
$items->archive($bat0['id']);
$refused(fn() => $cs->addLinks($bat0['id'], [$i11], null), 'linking an archived part refused', 'archived');
$refused(fn() => $cs->updateNote($bat0['id'], $i8, 'new'), 'changing its note refused', 'archived');
$refused(fn() => $cs->removeLink($bat0['id'], $i8), 'removing its link refused', 'Restore it first');
T::check($cs->findLink($bat0['id'], $i8)['notes'] === 'old' && in_array($bat0['id'], $partIds($i8), true), 'its existing link is kept and still listed for the model');
$items->restore($bat0['id']);
T::check(count($cs->addLinks($bat0['id'], [$i11], null)) === 1, 'after Restore it can be linked again');

// ------------------------------------------------------------------------------------------------------------
T::section('P11 D7 never assumed: "iPhone 12 Battery" is only a suggestion');
$bat12 = $add(['name' => 'iPhone 12 Battery', 'subcategory_id' => (string) $BAT, 'retail_price' => '950', 'opening_qty' => '4']);
$pmax = $add(['name' => 'Back glass for IPHONE12 Pro', 'subcategory_id' => (string) $BAT]);
$bymodel = $add(['name' => 'Charging flex', 'subcategory_id' => (string) $BAT, 'model_number' => 'iPhone 12 / A2403']);
$other = $add(['name' => 'iPhone 1 frame', 'subcategory_id' => (string) $BAT]);
$archived12 = $add(['name' => 'iPhone 12 old battery', 'subcategory_id' => (string) $BAT]);
$items->archive($archived12['id']);
$ram12 = $add(['name' => 'RAM tray iPhone 12', 'subcategory_id' => (string) $RAM]);
$n = $links();
$model12 = $cs->findModel($i12);
T::check($cs->linkedParts($i12, 3) === [], 'D7 nothing is registered for iPhone 12');
$sug = array_map(static fn($p) => (int) $p['id'], $cs->unregisteredForModel($model12, 3));
T::check(in_array($bat12['id'], $sug, true), 'D7 "iPhone 12 Battery" appears under "not registered"', json_encode($sug));
T::check(in_array($pmax['id'], $sug, true) && in_array($bymodel['id'], $sug, true), '"IPHONE12 Pro" and a part number "iPhone 12 / A2403" are suggested too');
T::check(!in_array($other['id'], $sug, true) && !in_array($archived12['id'], $sug, true) && !in_array($ram12['id'], $sug, true),
    'not suggested: "iPhone 1 frame", an archived part, a specifications-category item');
T::check($links() === $n, 'D7 searching and suggesting created no link');
$sugItem = array_map(static fn($m) => (int) $m['id'], $cs->unregisteredForItem($items->find($bat12['id'])));
T::check($sugItem === [$i12], 'the battery\'s page suggests iPhone 12 only (not iPhone 11, 8, Galaxy A12)', json_encode($sugItem));
T::check($cs->unregisteredForItem($items->find($ram12['id'])) === [], 'no suggestions for a specifications item');
$cs->addLinks($bat12['id'], [$i12], null);
T::check(!in_array($bat12['id'], array_map(static fn($p) => (int) $p['id'], $cs->unregisteredForModel($model12, 3)), true)
    && $partIds($i12) === [$bat12['id']] && $cs->unregisteredForItem($items->find($bat12['id'])) === [],
    'once registered by the owner it moves from the suggestions to the registered list');
$other12 = $cs->saveModel(null, $samsung, 'Galaxy S12', 'S12');
T::check(!in_array($bat12['id'], array_map(static fn($p) => (int) $p['id'], $cs->unregisteredForModel($cs->findModel($other12), 3)), true),
    'a short other name ("S12") does not match inside "iPhone 12"');

// ------------------------------------------------------------------------------------------------------------
T::section('P12 D9 search by name, other name and brand');
$ids = static fn(array $r): array => array_map(static fn($m) => (int) $m['id'], $r['rows']);
T::check($ids($cs->searchModels('SM-A125F', null)) === [$a12] && $ids($cs->searchModels('sm-a125f', null)) === [$a12] && $ids($cs->searchModels('A125', null)) === [$a12],
    'D9 "SM-A125F" (any capitals) and "A125" find Galaxy A12');
T::check($ids($cs->searchModels('samsung a12', null)) === [$a12] && $ids($cs->searchModels('apple a12', null)) === [], 'several words: each must match the brand, name or other names');
$r11 = $ids($cs->searchModels('11', null));
T::check(in_array($i11, $r11, true) && in_array($i11p, $r11, true) && in_array($x11, $r11, true), '"11" finds iPhone 11, iPhone 11 Pro and Redmi Note 11');
T::check($ids($cs->searchModels('iphone 11', null))[0] === $i11, 'the exact name comes first');
T::check($ids($cs->searchModels('11', $xiaomi)) === [$x11], 'the brand filter narrows the result');
T::check($ids($cs->searchModels('', $apple)) === [$i8, $i11, $i11p, $i12], 'a brand alone lists its models');
T::check($ids($cs->searchModels('%', null)) === [] && $ids($cs->searchModels('_', null)) === [] && $ids($cs->searchModels("' OR 1=1 -- ", null)) === [],
    '% and _ are not wildcards; SQL-like text is just text');
$f = $cs->searchModels('iPhone', null, 2, $lcd['id']);
T::check(count($f['rows']) === 2 && $f['more'] === true, 'with a limit of 2: at most 2 models, "more" when there are more');
$f = $cs->searchModels('iPhone 11', null, 30, $lcd['id']);
$flag = array_column($f['rows'], 'linked', 'id');
T::check((int) $flag[$i11] === 1 && (int) $flag[$i11p] === 0, 'with a part: the models already linked to it are marked');

// ------------------------------------------------------------------------------------------------------------
T::section('P13 add a model right from the part (decision D9: added inline): new brand + model + link in one save');
$bat2 = $add(['name' => 'Battery BN56', 'subcategory_id' => (string) $BAT]);
$r = $cs->addModelAndLink($bat2['id'], null, ' Redmi ', 'Redmi 9A', 'M2006C3LG,  M2006C3LI', 'BN56');
$rb = (int) $one("SELECT id FROM phone_brands WHERE name = 'Redmi'");
T::check($r['brand_name'] === 'Redmi' && $rb > 0 && $cs->findModel($r['model_id'])['other_names'] === 'M2006C3LG, M2006C3LI'
    && $cs->findLink($bat2['id'], $r['model_id'])['notes'] === 'BN56', 'new brand "Redmi", model "Redmi 9A" with codes, linked with the note');
$r2 = $cs->addModelAndLink($bat2['id'], $rb, null, 'Redmi 9C', null, null);
T::check($linkedIds($bat2['id']) === [$r['model_id'], $r2['model_id']], 'another model of the existing brand added and linked');
$nb = $count('phone_brands');
$nm = $count('phone_models');
$n = $links();
$refused(fn() => $cs->addModelAndLink($bat2['id'], null, 'apple', 'iPhone 99', null, null), 'a "new" brand that exists refused', 'A brand named "Apple" already exists. Choose it in the brand list.', 'new_brand');
$refused(fn() => $cs->addModelAndLink($bat2['id'], $apple, null, 'iphone 12', null, null), 'a model that exists refused, pointing to the search', 'Apple already has a model named "iPhone 12". Search for it above and link it.', 'name');
$refused(fn() => $cs->addModelAndLink($bat2['id'], null, '', 'X', null, null), 'an empty new brand refused', 'New brand name is required.', 'new_brand');
$refused(fn() => $cs->addModelAndLink($bat2['id'], 999999, null, 'X', null, null), 'a brand that does not exist refused', 'Choose a brand.', 'brand_id');
$refused(fn() => $cs->addModelAndLink($bat2['id'], null, 'Brand Z', 'Model Z', null, str_repeat('n', 300)), 'a too long note refused before anything is saved', 'at most 255', 'notes');
$refused(fn() => $cs->addModelAndLink(999999, null, 'Brand Y', 'Model Y', null, null), 'a part that does not exist refused', 'This part no longer exists.');
T::check($count('phone_brands') === $nb && $count('phone_models') === $nm && $links() === $n, 'none of these left a brand, a model or a link behind');

// ------------------------------------------------------------------------------------------------------------
T::section('P14 D8 deleting: a model with links needs the confirmed list; a brand with models is refused');
$seen = $partIds($i11);
sort($seen);
$nItems = $count('inventory_items');
$r = $refused(fn() => $cs->deleteModel($i11, [$lcd['id']]), 'D8 delete with an outdated list of parts refused', 'changed since this page was opened');
T::check(($r?->data['changed'] ?? false) === true && $cs->findModel($i11) !== null && count($partIds($i11)) === count($seen), 'nothing was deleted');
$refused(fn() => $cs->deleteModel($i11, []), 'delete without listing the parts refused', 'changed since');
$res = $cs->deleteModel($i11, array_reverse($seen));
T::check($res['links'] === count($seen) && $cs->findModel($i11) === null && $count('item_compatibility', 'phone_model_id = ?', [$i11]) === 0
    && $count('inventory_items') === $nItems && $items->find($lcd['id']) !== null && $items->find($lcd2['id']) !== null,
    'D8 with the confirmed list: its links, then the model, were deleted; the parts are kept');
$refused(fn() => $cs->deleteModel($i11, []), 'deleting it again refused', 'no longer exists');
T::check($cs->deleteModel($i8, $partIds($i8))['links'] === 1, 'a model linked to an archived-then-restored part is deleted with its link');
$refused(fn() => $cs->deleteBrand($apple), 'D8 deleting a brand with models refused', 'Apple still has 2 phone models');
T::check($cs->findBrand($apple) !== null, 'the brand is kept');
$cs->deleteModel($moved, []);
$tb = $cs->deleteBrand($tmpBrand);
T::check($tb['name'] === 'Temp Brand' && $cs->findBrand($tmpBrand) === null, 'a brand without models is deleted');
$refused(fn() => $cs->deleteBrand($tmpBrand), 'deleting it again refused', 'no longer exists');
$denied($app, "DELETE FROM phone_models WHERE id = $i12", [1451], 'the database itself refuses deleting a model that still has links (1451)');
$denied($app, "DELETE FROM phone_brands WHERE id = $apple", [1451], 'and a brand that still has models (1451)');
$denied($app, "INSERT INTO phone_brands (name) VALUES ('   ')", [4025], 'and an empty brand name (CHECK, 4025)');

// ------------------------------------------------------------------------------------------------------------
T::section('P15 Phase 4 protections hold with real links');
$cpId = (int) $one("SELECT id FROM categories WHERE code = 'CP'");
$cp = $cats->findCategory($cpId);
$refused(fn() => $cats->saveCategory($cpId, ['name' => $cp['name'], 'code' => $cp['code'], 'detail_type' => 'specifications', 'description' => $cp['description'],
    'sort_order' => (int) $cp['sort_order'], 'is_active' => true]), 'the cellphone category\'s detail type cannot change while its items have links', 'link', 'detail_type');
$specSub = $cats->saveSubcategory(null, (int) $one("SELECT id FROM categories WHERE code = 'PC'"), 'Phase5 spec sub', 0, true);
$refused(fn() => $cats->moveItems($BAT, $specSub), 'moving linked parts into a specifications subcategory is refused', 'Remove the links first');
$cur = $items->find($bat12['id']);
$d = ['name' => $cur['name'], 'subcategory_id' => $specSub, 'brand' => null, 'model_number' => null, 'unit' => 'pc', 'low_stock_level' => null,
    'description' => null, 'specifications' => null, 'compatibility_notes' => null];
T::check(isset($items->check($d, $cur)['errors']['subcategory_id']), 'the item form check refuses moving a linked part into a specifications subcategory');
$refused(fn() => $items->update($bat12['id'], $d), 'and the save itself refuses it (checked inside the transaction, e.g. after a stale form check)', 'Remove the links first', 'subcategory_id');
T::check((int) $items->find($bat12['id'])['subcategory_id'] === $BAT, 'the part stayed in its subcategory');
$cs->removeLink($bat12['id'], $i12);
$items->update($bat12['id'], $d);
T::check((int) $items->find($bat12['id'])['subcategory_id'] === $specSub, 'without links the move is allowed');
$refused(fn() => $cs->addLinks($bat12['id'], [$i12], null), 'and then the part cannot be linked any more', 'Only cellphone parts');

// ------------------------------------------------------------------------------------------------------------
T::section('P16 deleting a part removes its links (FK cascade); the models stay');
$tmpPart = $add(['name' => 'Temp part to delete', 'subcategory_id' => (string) $LCD]);
$cs->addLinks($tmpPart['id'], [$i12, $a12], null);
$items->delete($tmpPart['id']);
T::check($count('item_compatibility', 'item_id = ?', [$tmpPart['id']]) === 0 && $cs->findModel($i12) !== null && $cs->findModel($a12) !== null,
    'the deleted part\'s 2 links are gone; the models are kept');

// ------------------------------------------------------------------------------------------------------------
T::section('P17 two changes at the same moment');
$race = static function (array $a, array $b): array {
    $start = sprintf('%.6f', microtime(true) + 1.5);
    $procs = [];
    $pipes = [];
    foreach ([$a, $b] as $k => $args) {
        $procs[$k] = proc_open(array_merge([PHP_BINARY, __DIR__ . '/phase5-race.php', $start], array_map('strval', $args)), [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes[$k]);
    }
    $out = [];
    foreach ($procs as $k => $p) {
        $out[$k] = json_decode(trim((string) stream_get_contents($pipes[$k][1])), true) ?? ['error' => 'no answer'];
        fclose($pipes[$k][1]);
        proc_close($p);
    }
    return $out;
};
$racePart = $add(['name' => 'Race LCD', 'subcategory_id' => (string) $LCD]);
$res = $race(['link', $racePart['id'], $a12], ['link', $racePart['id'], $a12]);
$oks = array_filter($res, static fn($r) => ($r['ok'] ?? false) === true);
$ref = array_values(array_filter($res, static fn($r) => isset($r['refused'])));
T::check(count($oks) === 1 && count($ref) === 1 && str_contains($ref[0]['refused'], 'already registered'), 'the same pair linked twice at once: one link, the other "already registered"', json_encode($res));
T::check($count('item_compatibility', 'item_id = ? AND phone_model_id = ?', [$racePart['id'], $a12]) === 1, 'exactly one row');
$raceModel = $cs->saveModel(null, $samsung, 'Race Model', null);
$res = $race(['link', $racePart['id'], $raceModel], ['delete', 0, $raceModel, '']);
$linkOk = ($res[0]['ok'] ?? false) === true;
$delOk = ($res[1]['ok'] ?? false) === true;
$exists = $cs->findModel($raceModel) !== null;
$state = $count('item_compatibility', 'phone_model_id = ?', [$raceModel]);
T::check(($linkOk xor $delOk) && ($linkOk ? ($exists && $state === 1 && str_contains((string) ($res[1]['refused'] ?? ''), 'changed since'))
    : (!$exists && $state === 0 && str_contains((string) ($res[0]['refused'] ?? ''), 'no longer exist'))),
    'link and model delete at once: exactly one wins; a link is never left without its model, and no model is deleted with an unconfirmed link', json_encode($res));
if ($exists) {
    $cs->deleteModel($raceModel, $partIds($raceModel));
}
$orph = (int) $one('SELECT COUNT(*) FROM item_compatibility l LEFT JOIN phone_models m ON m.id = l.phone_model_id LEFT JOIN inventory_items i ON i.id = l.item_id
                     WHERE m.id IS NULL OR i.id IS NULL');
T::check($orph === 0, 'no link without its part or model anywhere');

// ------------------------------------------------------------------------------------------------------------
T::section('P18 never assumed: the links in the database are exactly the ones this test made on purpose');
$now = $root->query("SELECT CONCAT(i.name, ' = ', m.name) FROM item_compatibility l JOIN inventory_items i ON i.id = l.item_id
                     JOIN phone_models m ON m.id = l.phone_model_id ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
$expect = ['Battery BN56 = Redmi 9A', 'Battery BN56 = Redmi 9C', 'Race LCD = Galaxy A12'];
T::check($now === $expect, '3 links, each created by an explicit call (P13, P17); none from names, searches or suggestions', json_encode($now));

// ------------------------------------------------------------------------------------------------------------
T::section('P19 Phase 5 corrections, F-02: return addresses with percent-escapes in the path, or ".." before "?" / "#", are refused');
foreach ([
    '/rencille/%2e%2e/phpmyadmin/' => false, '/rencille/%2E%2E/phpmyadmin/' => false, '/rencille/.%2e/x' => false, '/rencille/%2e./x' => false,
    '/rencille/%2e%2e' => false, '/rencille/%2f%2fevil.example/' => false, '/rencille/%5c%5cevil.example' => false, '/rencille/%252e%252e/x' => false,
    '/rencille/..?x=1' => false, '/rencille/..#top' => false, '/rencille/.?x' => false, '/rencille/items/..?x' => false,
    // still kept: this system's own addresses, also with escapes in the query part (search texts) or in the fragment
    '/rencille/compatibility/index.php?model=3' => true, '/rencille/items/view.php?id=4#compat' => true,
    '/rencille/compatibility/index.php?q=iphone%2011&brand=2' => true, '/rencille/items/index.php?q=50%25%20off' => true,
] as $ret => $ok) {
    $got = Web::safeReturn($ret, 'items/view.php?id=1#compat');
    T::check(($got === $ret) === $ok && ($ok || $got === '/rencille/items/view.php?id=1#compat'),
        'return address ' . json_encode($ret, JSON_UNESCAPED_SLASHES) . ($ok ? ' kept' : ' replaced by the default page'), $got);
}

// ------------------------------------------------------------------------------------------------------------
T::section('P20 Phase 5 corrections, F-01: Edit Item and a link save of the same part, forced to overlap');
// Each case starts two real saves in separate processes (tests/phase5-race.php, start time 0 = at once) and holds one row
// lock with the root connection of the TEST database for a moment, so the saves overlap in a chosen order instead of by luck.
// A save that waits for a row lock is seen in the process list: a statement of the test database's daily account running
// for 300 ms or more (MariaDB 10.11 waits for these locks in the state "Statistics" and does not list them in INNODB_TRX).
$procs = [];
$launch = static function (string $key, array $args) use (&$procs): void {
    $p = proc_open(array_merge([PHP_BINARY, __DIR__ . '/phase5-race.php', '0'], array_map('strval', $args)), [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $procs[$key] = [$p, $pipes[1]];
};
$result = static function (string $key) use (&$procs): array {
    [$p, $out] = $procs[$key];
    $txt = trim((string) stream_get_contents($out));
    fclose($out);
    proc_close($p);
    unset($procs[$key]);
    $j = json_decode((string) preg_replace('/^.*\n/s', '', $txt), true);
    return is_array($j) ? $j : ['error' => 'no answer: ' . $txt];
};
$finished = static function (string $key) use (&$procs): bool {
    return !proc_get_status($procs[$key][0])['running'];
};
$waiting = static fn(): int => (int) $one("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER = ? AND COMMAND IN ('Execute', 'Query') AND TIME_MS >= 300",
    [$DB . '_app']);
$until = static function (callable $cond): bool {
    for ($t = 0; $t < 200; $t++) {
        if ($cond()) {
            return true;
        }
        usleep(50000);
    }
    return false;
};
$show = static fn(array $r): string => isset($r['ok']) ? 'saved' : (isset($r['refused']) ? 'refused: ' . $r['refused']
    : (isset($r['pdo']) ? 'DATABASE ERROR ' . $r['pdo'] : 'ERROR ' . ($r['error'] ?? '?')));
$clean = static fn(array $r): bool => isset($r['ok']) || isset($r['refused']);
$subOf = static fn(int $item): int => (int) $one('SELECT subcategory_id FROM inventory_items WHERE id = ?', [$item]);
$fb = $cs->saveBrand(null, 'F01 Brand');
$fm = $cs->saveModel(null, $fb, 'F01 Phone', null);
for ($k = 1; $k <= 3; $k++) {
    // the order that deadlocked before the correction: the edit holds the part and waits for "Battery"; the link holds the
    // category (shared) and waits for the part; then the edit needs the category exclusively
    $X = $add(['name' => "F01 edit race $k", 'subcategory_id' => (string) $LCD])['id'];
    $root->beginTransaction();
    $root->query("SELECT id FROM subcategories WHERE id = $BAT FOR UPDATE")->fetchAll();
    $launch('E', ['move', $X, $BAT]);
    $w1 = $until(static fn() => $waiting() >= 1);
    $launch('L', ['link', $X, $fm]);
    $until(static fn() => $finished('L') || $waiting() >= 2);
    $root->commit();
    [$e, $l] = [$result('E'), $result('L')];
    T::check($w1 && $clean($e) && $clean($l), "run $k, edit held at the new subcategory: both saves end with \"saved\" or a message, never a database error",
        'edit ' . $show($e) . ' | link ' . $show($l));
    T::check(isset($e['ok'], $l['ok']) && $subOf($X) === $BAT && $count('item_compatibility', 'item_id = ? AND phone_model_id = ?', [$X, $fm]) === 1,
        "run $k: both saved (the part is in Battery and linked)");
}
for ($k = 1; $k <= 3; $k++) {
    // the part itself held: the link waits for the part (holding the category shared); the edit, which now locks the
    // category first, waits behind the link instead of holding the part
    $X = $add(['name' => "F01 lock race $k", 'subcategory_id' => (string) $LCD])['id'];
    $root->beginTransaction();
    $root->query("SELECT id FROM inventory_items WHERE id = $X FOR UPDATE")->fetchAll();
    $launch('L', ['link', $X, $fm]);
    $w1 = $until(static fn() => $waiting() >= 1);
    $launch('E', ['move', $X, $BAT]);
    $w2 = $until(static fn() => $waiting() >= 2);
    $root->commit();
    [$l, $e] = [$result('L'), $result('E')];
    T::check($w1 && $w2 && $clean($e) && $clean($l), "run $k, part held: both saves end with \"saved\" or a message, never a database error",
        'link ' . $show($l) . ' | edit ' . $show($e));
    T::check(isset($e['ok'], $l['ok']) && $subOf($X) === $BAT && $count('item_compatibility', 'item_id = ? AND phone_model_id = ?', [$X, $fm]) === 1,
        "run $k: both saved (the part is in Battery and linked)");
}
// moving to a specifications category (RAM) at the same moment as a link: never a RAM item with a link
$X = $add(['name' => 'F01 specs race', 'subcategory_id' => (string) $LCD])['id'];
$root->beginTransaction();
$root->query("SELECT id FROM inventory_items WHERE id = $X FOR UPDATE")->fetchAll();
$launch('L', ['link', $X, $fm]);
$w1 = $until(static fn() => $waiting() >= 1);
$launch('E', ['move', $X, $RAM]);
$w2 = $until(static fn() => $waiting() >= 2);
$root->commit();
[$l, $e] = [$result('L'), $result('E')];
$nowRam = $subOf($X) === $RAM;
$nLinks = $count('item_compatibility', 'item_id = ?', [$X]);
T::check($w1 && $w2 && $clean($e) && $clean($l) && (isset($e['ok']) xor isset($l['ok'])) && !($nowRam && $nLinks > 0),
    'edit to RAM and a link at the same moment: exactly one is saved, the other refused with a message; never a RAM item with a link',
    'link ' . $show($l) . ' | edit ' . $show($e) . ' | part in ' . ($nowRam ? 'RAM' : 'LCD / Display') . ", links $nLinks");
// a lock wait that times out (error 1205) is reported as a message, and nothing is saved
$X = $add(['name' => 'F01 timeout race', 'subcategory_id' => (string) $LCD])['id'];
$root->beginTransaction();
$root->query("SELECT id FROM subcategories WHERE id = $BAT FOR UPDATE")->fetchAll();
$launch('E', ['move', $X, $BAT, 1]);   // this save waits at most 1 second for a lock
$until(static fn() => $finished('E'));
$root->commit();
$e = $result('E');
T::check(str_contains((string) ($e['refused'] ?? ''), 'Another change was being saved at the same moment') && $subOf($X) === $LCD,
    'a lock wait timeout during Edit Item is refused with "Another change was being saved at the same moment … try again"; the part is unchanged', $show($e));
$orph = (int) $one("SELECT COUNT(*) FROM item_compatibility l JOIN inventory_items i ON i.id = l.item_id JOIN subcategories s ON s.id = i.subcategory_id
                     JOIN categories c ON c.id = s.category_id WHERE c.detail_type <> 'phone_compatibility'");
T::check($orph === 0, 'no link on a specifications-category item anywhere');

// ------------------------------------------------------------------------------------------------------------
T::section('P21 Phase 5 corrections, F-03: "mentioned but not registered" checks every candidate, not only the first 2,000');
$a1 = $cs->saveModel(null, $cs->saveBrand(null, 'F03 Brand'), 'A1', null);
$OTHER = $sub('CP', 'Other Cellphone Parts');
$root->exec("INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, capital_price, retail_price, quantity)
             SELECT CONCAT('DEC-', LPAD(seq, 5, '0')), CONCAT('A10 decoy part ', LPAD(seq, 5, '0')), CONCAT('a10decoypart', LPAD(seq, 5, '0')),
                    SHA2(CONCAT('decoy|', seq), 256), $OTHER, 10, 20, 0 FROM seq_1_to_4100");
$add(['name' => 'A1 back glass', 'subcategory_id' => (string) $OTHER]);        // sorts before every "A10 …" part
$add(['name' => 'Zebra case for A1', 'subcategory_id' => (string) $OTHER]);    // sorts after all of them (3rd batch of 2,000)
$cand = (int) $one("SELECT COUNT(*) FROM inventory_items WHERE is_archived = 0 AND (name LIKE '%A1%' OR model_number LIKE '%A1%')");
$t = microtime(true);
$names = array_column($cs->unregisteredForModel($cs->findModel($a1), 3), 'name');
$ms = (int) round((microtime(true) - $t) * 1000);
T::check($cand > 4000 && $names === ['A1 back glass', 'Zebra case for A1'],
    "$cand candidates contain \"A1\": exactly the 2 real mentions are suggested, the first and the last by name ($ms ms)", json_encode($names));
$root->exec("INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, capital_price, retail_price, quantity)
             SELECT CONCAT('F03R-', LPAD(seq, 3, '0')), CONCAT('Zz case for A1 no ', LPAD(seq, 3, '0')), CONCAT('zzcasefora1no', LPAD(seq, 3, '0')),
                    SHA2(CONCAT('f03r|', seq), 256), $OTHER, 10, 20, 0 FROM seq_1_to_60");
$names = array_column($cs->unregisteredForModel($cs->findModel($a1), 3), 'name');
T::check(count($names) === C::SUGGEST_LIMIT && $names[0] === 'A1 back glass' && $names[1] === 'Zebra case for A1' && !preg_grep('/^A10 /', $names),
    'with 62 real mentions the list still stops at ' . C::SUGGEST_LIMIT . ' (the page then says "Only the first 50 are shown")', count($names) . ' ' . json_encode(array_slice($names, 0, 3)));
T::done();
