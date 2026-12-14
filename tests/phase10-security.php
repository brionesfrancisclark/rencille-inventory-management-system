<?php
declare(strict_types=1);

/*
 * Phase 10, suite SEC: the final security review as tests, over EVERY address of the system, plus the Check data page and
 * the page times. tests/phase3-web.sh starts a TEMPORARY Apache on 127.0.0.1:8099 in test mode and runs this.
 *
 *   SEC1  the source: no dangerous functions, no outside addresses, every page checks the login itself
 *   SEC2  every page without a login                    SEC3  every page with a missing, wrong or foreign form token
 *   SEC4  security headers on every answer              SEC5  hostile texts stored in every text column, shown by every page
 *   SEC6  hostile values in every address parameter     SEC7  hostile values in every field of every form
 *   SEC8  private files, hidden folders, other spellings SEC9  sessions          SEC10  upload of things that are not backups
 *   SEC11 Settings -> Check data: good data, and every kind of damage done from outside
 *   SEC12 every page with 10,000 items, 100,000 movements, 50,000 price rows, 2,000 phone models and 40,000 links,
 *         under 1 second
 *
 * The list of pages is read from the folder, so a page added later is tested too. Needs a freshly installed rencille_test.
 */

require __DIR__ . '/lib.php';
require __DIR__ . '/web-lib.php';   // Resp, Client

use App\Core\Database;
use App\Core\Validator;
use App\Services\BackupService;
use App\Services\CompatibilityService;
use App\Services\DataCheckService;
use App\Services\InventoryService;
use App\Services\ItemService;
use App\Services\PriceService;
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
$PRIVATE = ['app', 'database', 'docs', 'storage', 'tests', 'tools'];
$root = root_pdo($DB);
$one = static function (string $sql, array $p = []) use ($root): mixed { $st = $root->prepare($sql); $st->execute($p); return $st->fetchColumn(); };
$print = static fn(): array => db_fingerprint($root, $DB);
$text = static fn(Resp $r): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode((string) preg_replace('/<[^>]*>/', ' ', $r->body), ENT_QUOTES)));
// the server's PHP log without the lines this system writes on purpose when it refuses a form token
$phpLog = static fn(): string => is_file("$TDIR/php-errors.log")
    ? (string) preg_replace('/^.*RENCILLE: refused a POST without a valid CSRF token: .*\R/m', '', (string) file_get_contents("$TDIR/php-errors.log")) : '';

// every .php file the web server can reach
$PAGES = [];
$SOURCE = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($PROJECT, FilesystemIterator::SKIP_DOTS)) as $f) {
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($PROJECT) + 1));
    $top = explode('/', $rel)[0];
    if (str_ends_with($rel, '.php') && !in_array($top, ['docs', 'storage', 'tests'], true)) {
        $SOURCE[$rel] = (string) file_get_contents($f->getPathname());
        if (!in_array($top, $PRIVATE, true)) {
            $PAGES[] = $rel;
        }
    }
}
sort($PAGES);
$JSON = ['compatibility/api-models.php', 'items/api-similar.php', 'stock/items.php'];
$OPEN = ['login.php', 'logout.php', 'setup.php', 'theme.php'];
echo count($PAGES) . ' pages, ' . count($SOURCE) . " PHP files of the system\n";

// ------------------------------------------------------------------------------------------------------------
T::section('SEC1 the source');
$bad = [];
foreach ($SOURCE as $rel => $src) {
    $code = '';
    $names = [];
    $tokens = token_get_all($src);
    foreach ($tokens as $k => $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $code .= is_array($t) ? $t[1] : $t;
        if (is_array($t) && in_array($t[0], [T_EVAL, T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
            $prev = $tokens[$k - 1] ?? null;
            $member = is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NULLSAFE_OBJECT_OPERATOR], true);
            $next = $tokens[$k + 1] ?? null;
            if (!$member && $next === '(') {
                $names[] = strtolower(ltrim($t[1], '\\'));
            }
        } elseif ($t === '`') {
            $names[] = 'backtick command';
        }
    }
    $never = array_intersect($names, ['eval', 'exec', 'shell_exec', 'system', 'passthru', 'popen', 'proc_open', 'pcntl_exec', 'assert', 'create_function',
        'unserialize', 'parse_str', 'md5', 'sha1', 'rand', 'mt_rand', 'uniqid', 'phpinfo', 'var_dump', 'print_r', 'curl_init', 'fsockopen', 'mail', 'backtick command']);
    if ($never !== []) {
        $bad[] = "$rel: " . implode(', ', array_unique($never));
    }
    if (preg_match('/\$_(GET|POST|REQUEST|COOKIE|SERVER)\b[^;]*(->query|->exec)\(|(->query|->exec)\([^;]*\$_(GET|POST|REQUEST|COOKIE|SERVER)\b/', $code)) {
        $bad[] = "$rel: request value in a query";
    }
    if (str_contains($code, '$_REQUEST')) {
        $bad[] = "$rel: \$_REQUEST";
    }
    if (preg_match('#(src|href|action)="https?://#i', $code)) {
        $bad[] = "$rel: outside address";
    }
}
T::check($bad === [], 'no code or command execution, unserialize, weak random numbers or hashes, request values in queries, outside addresses', implode("\n", $bad));
$noLogin = array_values(array_filter($PAGES, static fn(string $p): bool => !str_contains($SOURCE[$p], 'Auth::requireLogin(')));
T::check($noLogin === array_values(array_intersect($PAGES, array_merge($JSON, $OPEN))), 'every page asks for the login itself, except login, logout, setup, theme and the 3 JSON answers (checked below)', implode(', ', $noLogin));
$bad = [];
foreach (glob("$PROJECT/assets/{css,js}/*", GLOB_BRACE) as $f) {
    $s = (string) file_get_contents($f);
    if (preg_match('#innerHTML|outerHTML|insertAdjacentHTML|document\.write|\beval\(|new Function|https?://(?!www\.w3\.org)#', $s, $m)) {
        $bad[] = basename($f) . ': ' . $m[0];
    }
}
T::check($bad === [], 'the own scripts and styles build no HTML from text and load nothing from outside', implode(', ', $bad));

// ------------------------------------------------------------------------------------------------------------
// The owner and one record of every kind.
$app = Database::app();
$uid = (int) (new UserService($app))->create('Rencille Owner', 'owner', test_password())['id'];
$items = new ItemService($app);
$subId = static fn(string $cat): int => (int) $one('SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = ? ORDER BY s.sort_order LIMIT 1', [$cat]);
$add = static function (string $name, string $cat, int $qty, int $level = 3) use ($items, $uid, $subId): int {
    $v = new Validator(['name' => $name, 'subcategory_id' => (string) $subId($cat), 'item_code' => '', 'brand' => 'Samsung', 'model_number' => 'A-1', 'unit' => 'pc', 'capital_price' => '100',
        'retail_price' => '150', 'opening_qty' => (string) $qty, 'low_stock_level' => (string) $level, 'description' => 'New', 'specifications' => $cat === 'CP' ? '' : '8 GB',
        'compatibility_notes' => $cat === 'CP' ? '' : 'Any', 'confirm_different' => '1']);
    return (int) $items->create(ItemService::readForm($v, true), $uid)['id'];
};
$cats = $root->query('SELECT code FROM categories ORDER BY sort_order')->fetchAll(PDO::FETCH_COLUMN);
$part = $add('LCD for A12', 'CP', 5);
$low = $add('RAM 8 GB', $cats[1], 2);
$out = $add('Camera 2 MP', $cats[2], 0);
$gone = $add('Old charger', 'CP', 0);
$items->archive($gone);
$compat = new CompatibilityService($app);
$brand = $compat->saveBrand(null, 'Samsung');
$model = $compat->saveModel(null, $brand, 'Galaxy A12', 'SM-A125F');
$other = $compat->saveModel(null, $brand, 'Galaxy A13', null);
$compat->addLinks($part, [$model], 'Incell only');

$login = static function () use ($BASE): Client {
    $cl = new Client($BASE);
    $cl->post('/login.php', ['_csrf' => $cl->get('/login.php')->token(), 'username' => 'owner', 'password' => test_password()]);
    return $cl;
};
$c = $login();
$forms = static fn(Resp $r): array => post_forms($r, $PATH);
$send = static function (string $page, array $changes) use (&$c, $forms): Resp {   // the first form of the page that has these fields
    foreach ($forms($c->get($page)) as [$action, $fields]) {
        if (array_diff_key($changes, $fields) === []) {
            return $c->post($action, $changes + $fields);
        }
    }
    throw new RuntimeException("no form with " . implode(', ', array_keys($changes)) . " on $page");
};
$r = [$send("/stock/in.php?item=$part", ['quantity' => '4', 'unit_cost' => '110', 'reference' => 'DR-1']), $sell = $send("/stock/out.php?item=$part", ['quantity' => '1', 'notes' => 'Walk-in']),
    $send("/items/price.php?id=$low", ['retail_price' => '175'])];
$review = array_values(array_filter($forms($sell), static fn(array $f): bool => isset($f[1]['step'])))[0];   // a sale is confirmed on a second page
$r[] = $c->post($review[0], $review[1]);
T::check(array_map(static fn(Resp $x): int => $x->status, $r) === [303, 200, 303, 303] && (int) $one('SELECT COUNT(*) FROM stock_movements') >= 4 && (int) $one("SELECT COUNT(*) FROM price_history WHERE source <> 'initial'") === 2,
    'the test data: 4 items, a stock-in, a sale, a price change, a phone model linked to a part', json_encode(array_map(static fn(Resp $x): array => [$x->status, $x->location()], $r)));

// every address with something to show
$VIEWS = ['/index.php', '/alerts/index.php?tab=out', '/alerts/index.php?tab=low', '/backup/index.php', '/categories/index.php', '/categories/category-edit.php', "/categories/category-edit.php?id={$one("SELECT id FROM categories WHERE code = 'CP'")}",
    "/categories/subcategory-edit.php?category={$one("SELECT id FROM categories WHERE code = 'CP'")}", "/categories/subcategory-edit.php?id={$subId('CP')}", "/categories/delete.php?subcategory={$subId('CP')}", "/categories/delete.php?category={$one("SELECT id FROM categories WHERE code = 'CP'")}",
    '/compatibility/brands.php', "/compatibility/brands.php?brand=$brand", '/compatibility/brand-edit.php', "/compatibility/brand-edit.php?id=$brand", "/compatibility/brand-delete.php?id=$brand", '/compatibility/index.php', '/compatibility/index.php?q=a1', "/compatibility/index.php?model=$model",
    "/compatibility/link.php?item=$part&model=$model&do=edit", "/compatibility/link.php?item=$part&model=$model&do=remove", "/compatibility/link.php?do=add&item=$part&model=$other", "/compatibility/link.php?item=$part&mq=a1", "/compatibility/model-edit.php?brand=$brand", "/compatibility/model-edit.php?id=$model", "/compatibility/model-delete.php?id=$model",
    '/compatibility/api-models.php?q=a1', '/items/index.php', '/items/index.php?archived=1', '/items/create.php', "/items/edit.php?id=$part", "/items/edit.php?id=$low", "/items/price.php?id=$part", "/items/view.php?id=$part", "/items/view.php?id=$low", "/items/view.php?id=$gone", "/items/archive.php?id=$out",
    "/items/delete.php?id=$out", "/items/delete.php?id=$part", "/items/api-similar.php?name=lcd&subcategory_id={$subId('CP')}", '/prices/history.php', "/prices/history.php?item=$part", '/reports/index.php', '/reports/stock-status.php', '/reports/reorder.php', '/reports/valuation.php', '/reports/movements.php', '/reports/prices.php', '/reports/parts-profit.php',
    '/reports/compatibility.php', '/reports/compatibility.php?show=without', '/settings/index.php?tab=business', '/settings/index.php?tab=inventory', '/settings/index.php?tab=security', '/settings/index.php?tab=backup', '/settings/account.php', '/settings/password.php', '/settings/check.php', '/stock/in.php', "/stock/in.php?item=$part",
    "/stock/out.php?item=$part", "/stock/adjust.php?item=$part", '/stock/in.php?find=lcd', '/stock/items.php?q=lcd', '/stock/movements.php', "/stock/movements.php?item=$part"];
$seen = [];
$status = [];
foreach ($VIEWS as $p) {
    $r = $c->get($p);
    $seen[substr(strtok($p, '?'), 1)] = true;
    if ($r->status !== 200) {
        $status[] = "$p $r->status " . $r->location();
    }
}
$unseen = array_values(array_diff($PAGES, array_keys($seen), $OPEN, ['items/restore.php', 'backup/create.php', 'backup/delete.php', 'backup/download.php', 'backup/restore.php']));
T::check($status === [] && $unseen === [], count($VIEWS) . ' addresses cover every page and answer 200 (restoring an archived item and the 4 backup actions are forms: below and in suite G)', json_encode([$status, $unseen]));

// ------------------------------------------------------------------------------------------------------------
T::section('SEC2 every page without a login');
$before = $print();
$bad = [];
foreach ($PAGES as $p) {
    $anon = new Client($BASE);   // a new browser each time
    $r = $anon->get("/$p?id=$part&item=$part&file=x");
    $ok = match (true) {
        in_array($p, $JSON, true) => $r->status === 401 && json_decode($r->body, true) === ['error' => 'Please log in again.'],
        $p === 'login.php' => $r->status === 200,
        $p === 'setup.php' => $r->status === 403,
        in_array($p, ['theme.php', 'logout.php'], true) => $r->status === 303 && str_ends_with($r->location(), '/index.php'),
        default => $r->status === 303 && str_contains($r->location(), '/login.php'),
    };
    $post = $anon->post("/$p", ['_csrf' => $anon->get('/login.php')->token(), 'id' => $part, 'confirm' => 'RESTORE', 'full_name' => 'Evil', 'username' => 'evil', 'password' => test_password('evil'), 'password_confirm' => test_password('evil')]);
    $okPost = in_array($p, $JSON, true) ? $post->status === 401 : ($p === 'login.php' ? $post->status === 401 : ($p === 'setup.php' ? $post->status === 403 : $post->status === 303));
    if (!$ok || !$okPost || str_contains($r->body . $post->body, 'LCD for A12')) {
        $bad[] = "$p $r->status/$post->status " . $r->location();
    }
}
$after = $print();
$diff = array_keys(array_filter($before, static fn($v, $k): bool => ($after[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
T::check($bad === [], 'all ' . count($PAGES) . ' pages, read and sent to: login page, 401, or "already set up"; nothing of the shop is shown', implode("\n", $bad));
T::check((int) $one('SELECT COUNT(*) FROM users') === 1 && (int) $one('SELECT COUNT(*) FROM inventory_items') === 4 && (int) $one('SELECT COUNT(*) FROM login_attempts WHERE succeeded = 0') === 1,
    'nothing was changed; the one wrong login was recorded', implode(', ', $diff));
$root->exec('DELETE FROM login_attempts WHERE succeeded = 0');

// ------------------------------------------------------------------------------------------------------------
T::section('SEC3 every page, logged in, with a missing, wrong or foreign form token');
$tok = $c->get('/index.php')->token();
$before = $print();
$bad = [];
foreach ($PAGES as $p) {
    $f = ['id' => $part, 'item' => $part, 'section' => 'business', 'business_name' => 'Evil', 'confirm' => 'RESTORE', 'theme' => 'light', 'name' => 'Evil'];
    foreach (['no token' => [$f, []], 'wrong token' => [$f + ['_csrf' => str_repeat('0', 64)], []], 'token as a list' => [$f + ['_csrf' => [$tok]], []],
              'from another site' => [$f + ['_csrf' => $tok], ['Origin: http://evil.example']], 'cross-site' => [$f + ['_csrf' => $tok], ['Sec-Fetch-Site: cross-site']]] as $what => [$fields, $headers]) {
        $r = $c->post("/$p", $fields, $headers);
        if ($r->status !== 403) {
            $bad[] = "$p, $what: $r->status";
        }
    }
}
T::check($bad === [], count($PAGES) . ' pages × 5 bad requests: all refused (403)', implode("\n", $bad));
T::check($print() === $before && $c->get('/index.php')->status === 200, 'nothing was changed and the login still works');

// ------------------------------------------------------------------------------------------------------------
T::section('SEC4 security headers on every answer');
$want = ['x-frame-options' => 'DENY', 'x-content-type-options' => 'nosniff', 'referrer-policy' => 'same-origin', 'cross-origin-opener-policy' => 'same-origin', 'cache-control' => 'no-store'];
$bad = [];
$answers = array_map(static fn(string $p): array => [$p, $c->get($p)], $VIEWS);
$anon = new Client($BASE);
array_push($answers, ['login', $anon->get('/login.php')], ['setup closed', $anon->get('/setup.php')], ['no token', $anon->post('/login.php', [])], ['redirect', $anon->get('/items/index.php')], ['401', $anon->get('/stock/items.php?q=a')],
    ['404', $c->get('/items/view.php?id=999999')], ['not set up', (new Client($BASE))->get('/index.php', ['X-Rencille-Normal-Mode: 1'])]);
foreach ($answers as [$p, $r]) {
    foreach ($want as $h => $v) {
        if ($r->header($h) !== $v) {
            $bad[] = "$p: $h = " . var_export($r->header($h), true);
        }
    }
    $csp = (string) $r->header('content-security-policy');
    if (!str_contains($csp, "default-src 'self'") || !str_contains($csp, "frame-ancestors 'none'") || !str_contains($csp, "form-action 'self'") || !str_contains($csp, "object-src 'none'")
        || preg_match('/unsafe|\*|https?:/', $csp) || $r->header('x-powered-by') !== null) {
        $bad[] = "$p: " . $csp . ' ' . $r->header('x-powered-by');
    }
}
$codes = array_count_values(array_map(static fn(array $a): int => $a[1]->status, $answers));
ksort($codes);
T::check($bad === [], count($answers) . ' answers (status ' . implode(', ', array_map(static fn($k, $v): string => "$k × $v", array_keys($codes), $codes)) . ') have every header, and the content policy allows only this system', implode("\n", array_slice($bad, 0, 12)));

// ------------------------------------------------------------------------------------------------------------
T::section('SEC5 hostile texts stored in every text column (put there directly, past the forms)');
$X = '\'"><zqx zqy=\'"';   // would make an element or an attribute in any place that does not escape it
$root->exec('SET @x = ' . $root->quote($X));
foreach (["UPDATE users SET full_name = @x, username = LEFT(@x, 50)", "UPDATE categories SET name = CONCAT(@x, id), description = @x", "UPDATE subcategories SET name = CONCAT(@x, id)",
    "UPDATE inventory_items SET name = CONCAT('LCD ', @x, id), name_key = CONCAT('lcd', @x, id), brand = @x, model_number = @x, unit = @x, description = @x, specifications = @x, compatibility_notes = @x",
    "UPDATE phone_brands SET name = @x", "UPDATE phone_models SET name = CONCAT('a1', @x, id), other_names = @x", "UPDATE item_compatibility SET notes = @x",
    "UPDATE stock_movements SET reference = @x, notes = @x", "UPDATE price_history SET notes = @x",
    "UPDATE system_settings SET setting_value = @x WHERE setting_key LIKE 'business%'"] as $sql) {
    $root->exec($sql);
}
$raw = static function (string $body): ?string {   // what a browser would make of it
    if (stripos($body, '<zqx') !== false) {
        return 'element';
    }
    if (!str_contains($body, 'zqx')) {
        return null;
    }
    $d = new DOMDocument();
    @$d->loadHTML('<?xml encoding="UTF-8">' . $body);
    $x = new DOMXPath($d);
    return $x->query('//zqx|//*[@zqy]')->length > 0 ? 'attribute or element' : null;
};
$bad = [];
$shown = 0;
$c = $login();
T::check($c->get('/index.php')->status === 303, 'the changed username no longer logs in with the old one (expected)');
$root->exec("UPDATE users SET username = 'owner'");
$c = $login();
foreach ($VIEWS as $p) {
    $r = $c->get($p);
    $shown += str_contains($r->body, 'zqx') ? 1 : 0;
    $json = str_contains((string) $r->header('content-type'), 'json');
    if ($r->status !== 200 || (!$json && $raw($r->body) !== null) || ($json && json_decode($r->body) === null)) {
        $bad[] = "$p $r->status " . $raw($r->body);
    }
}
T::check($bad === [] && $shown >= 40, "shown as plain text everywhere ($shown of " . count($VIEWS) . ' addresses show such a text)', implode("\n", $bad) . " shown $shown");

// ------------------------------------------------------------------------------------------------------------
T::section('SEC6 hostile values in every address parameter of every page');
$PARAMS = ['id', 'item', 'model', 'brand', 'category', 'subcategory', 'subcategory_id', 'exclude', 'q', 'mq', 'find', 'name', 'model_number', 'type', 'reason', 'source', 'from', 'to', 'status', 'archived', 'sort', 'dir',
    'page', 'per_page', 'show', 'tab', 'do', 'file', 'made', 'added', 'return'];
$EVIL = [$X, "1' OR '1'='1' -- ", '1 OR SLEEP(3)', "1) UNION SELECT password_hash FROM users -- ", "\\", '-1', '99999999999999999999', "\xff\xfe", ['a' => ['b']]];
$before = $print();
$bad = [];
$n = 0;
$slowest = 0.0;
$read = array_values(array_diff($PAGES, ['logout.php', 'theme.php', 'login.php', 'setup.php']));
foreach ($read as $p) {
    $sets = [];
    foreach ($EVIL as $e) {
        foreach ($PARAMS as $name) {
            $sets[] = [$name => $e];
        }
        $sets[] = array_fill_keys($PARAMS, $e);
    }
    foreach ($sets as $set) {
        $t = microtime(true);
        $r = $c->get("/$p?" . http_build_query($set));
        $slowest = max($slowest, microtime(true) - $t);
        $n++;
        $json = str_contains((string) $r->header('content-type'), 'json');
        if ($r->status >= 500 || (!$json && $raw($r->body) !== null) || str_contains($r->body, '$2y$') || str_contains($r->body, 'SQLSTATE')) {
            $bad[] = "$p " . json_encode($set, JSON_INVALID_UTF8_SUBSTITUTE) . " $r->status";
        }
    }
}
T::check($bad === [], number_format($n) . ' requests: no server error, no database message, nothing injected into a page, no password hash shown', implode("\n", array_slice($bad, 0, 15)));
T::check($slowest < 2.5, sprintf('no value reached the database as a command (slowest answer %d ms; SLEEP(3) would take 3 s)', (int) round($slowest * 1000)));
T::check($print() === $before && trim($phpLog()) === '', 'reading changed nothing, and no PHP message was logged', substr($phpLog(), 0, 1200));

// ------------------------------------------------------------------------------------------------------------
T::section('SEC7 hostile values in every field of every form');
$hash = $one('SELECT password_hash FROM users');
$logBefore = strlen($phpLog());
$bad = [];
$n = 0;
$nf = [];
foreach ($VIEWS as $p) {
    $k = 0;
    while (true) {
        $all = array_values(array_filter($forms($c->get($p)), static fn(array $f): bool => !preg_match('#^/(logout|theme|backup/)#', $f[0])));
        if (!isset($all[$k])) {
            break;
        }
        foreach (array_keys($all[$k][1]) as $name) {
            if ($name === '_csrf') {
                continue;
            }
            foreach ([$X, "1' OR '1'='1' -- ", '1 OR SLEEP(3)', '-1', '99999999999999999999', "\xff\xfe", str_repeat('x', 70000), ['a' => ['b']], null] as $e) {
                $now = array_values(array_filter($forms($c->get($p)), static fn(array $f): bool => !preg_match('#^/(logout|theme|backup/)#', $f[0])));
                [$action, $fields] = $now[$k] ?? $all[$k];
                foreach (['name' => 'Fuzz ' . $n, 'quantity' => '1', 'capital_price' => '100', 'retail_price' => '150', 'unit_cost' => '100', 'unit_price' => '150', 'counted' => '3', 'notes' => 'Note', 'code' => 'ZQ'] as $key => $good) {
                    if (($fields[$key] ?? null) === '') {
                        $fields[$key] = $good;   // the rest of the form is good, so the hostile value gets as far as it can
                    }
                }
                if (isset($fields['step'])) {
                    $fields['step'] = $n % 2 === 0 ? 'confirm' : 'review';
                }
                $fields[$name] = $e;   // null = the field is not sent
                $r = $c->post($action, $fields);
                $n++;
                $nf[strtok($action, '?')] = true;
                $json = str_contains((string) $r->header('content-type'), 'json');
                if ($r->status >= 500 || (!$json && $raw($r->body) !== null) || str_contains($r->body, '$2y$') || str_contains($r->body, 'SQLSTATE')) {
                    $bad[] = "$p -> $action $name=" . substr((string) json_encode($e, JSON_INVALID_UTF8_SUBSTITUTE), 0, 40) . " $r->status " . $raw($r->body);
                }
                if ($r->status === 303 && str_contains($r->location(), '/login.php')) {
                    $c = $login();
                }
            }
        }
        $k++;
    }
}
T::check($bad === [] && count($nf) >= 18, number_format($n) . ' sent forms to ' . count($nf) . ' addresses: no server error, no database message, nothing injected', implode("\n", array_slice($bad, 0, 15)) . ' ' . implode(' ', array_keys($nf)));
T::check(substr($phpLog(), $logBefore) === '', 'no PHP message was logged', substr($phpLog(), $logBefore, 1500));
T::check((int) $one('SELECT COUNT(*) FROM users') === 1 && $one('SELECT password_hash FROM users') === $hash && $one('SELECT username FROM users') === 'owner', 'the administrator and the password are as before');
$check = (new DataCheckService($app))->run();
T::check($check['stock']['total'] + $check['prices']['total'] + $check['codes']['total'] === 0 && $check['triggers'] === [],
    'after all of it: every quantity equals its movements, every price its history, every code is registered, the 4 triggers are there (' . $check['items'] . ' items, ' . $one('SELECT COUNT(*) FROM stock_movements') . ' movements)', json_encode($check));

// ------------------------------------------------------------------------------------------------------------
T::section('SEC8 private files and hidden folders');
$bad = [];
$anon = new Client($BASE);
$private = ['/app/config.php', '/app/config.example.php', '/app/bootstrap.php', '/app/Core/Config.php', '/database/schema.sql', '/database/', '/docs/PLAN.md', '/docs/', '/storage/', '/storage/backups/', '/storage/logs/php-errors.log', '/storage/sessions/', "/storage/test-db/$DB.php",
    '/tests/lib.php', '/tests/', '/tools/install-db.php', '/tools/setup.bat', '/README.md', '/.htaccess', '/.gitignore', '/.git/config', '/.git/HEAD', '/.git/', '/%2egit/config', '/assets/.hidden/app.js', '/items/.git/config', '/.env',
    '/APP/CONFIG.PHP', '/app/config.php/', '/app/config.php%20', '/app/config.php.', '/app/config.php::$DATA', '/app::$INDEX_ALLOCATION/config.php', '/STORAG~1/backups/', '/README.md.', '/README.md::$DATA', '/%61pp/config.php', '/items/../app/config.php', '/items/%2e%2e/app/config.php', '/app%5cconfig.php'];
foreach ($private as $p) {
    foreach ([$anon, $c] as $who) {
        $r = $who->get($p);
        if (!in_array($r->status, [403, 404], true) || str_contains($r->body, '<?php') || str_contains($r->body, 'app_password')) {
            $bad[] = "$p $r->status";
        }
    }
}
$r = $anon->get('/.git/config');
T::check($bad === [], count($private) . ' private addresses and other spellings of them, with and without a login: all refused', implode("\n", array_unique($bad)));
T::check($r->status === 403, 'a .git folder would be refused (403) even if one were put here', (string) $r->status);
$listing = array_filter(['/assets/', '/assets/css/', '/assets/js/', '/assets/vendor/', '/items/', '/stock/', '/backup/'], static fn(string $p): bool => str_contains($c->get($p)->body, 'Index of'));
T::check($listing === [], 'no folder shows its contents', implode(', ', $listing));
$bad = [];
foreach (['../../app/config.php', '..\\..\\app\\config.php', '../logs/php-errors.log', '/etc/passwd', 'C:\\xampp\\htdocs\\rencille\\app\\config.php', 'rencille-backup-20260101-000000.sql/../../../app/config.php', "rencille-backup-20260101-000000.sql\0.php", 'php://filter/resource=x', '.htaccess'] as $f) {
    foreach (['download', 'restore', 'delete'] as $k) {
        $r = $c->get("/backup/$k.php?file=" . rawurlencode($f));
        if ($r->status === 200 && $k === 'download' || str_contains($r->body, '<?php') || str_contains($r->body, 'Require all')) {
            $bad[] = "$k $f $r->status";
        }
    }
}
T::check($bad === [], 'backup download, restore and delete open only files with a backup name in the backup folder', implode("\n", $bad));

// ------------------------------------------------------------------------------------------------------------
T::section('SEC9 sessions');
$f = new Client($BASE);
$f->setCookie('RENCILLE_SESSION', 'abcdefghijklmnopqrstuvwxyz012345');
$r = $f->get('/login.php');
$given = $f->cookie('RENCILLE_SESSION');
$set = (string) $r->setCookie('RENCILLE_SESSION');
T::check($given !== 'abcdefghijklmnopqrstuvwxyz012345' && $given !== null, 'a session ID chosen by someone else is replaced');
$r = $f->post('/login.php', ['_csrf' => $r->token(), 'username' => 'owner', 'password' => test_password()]);
$in = $f->cookie('RENCILLE_SESSION');
T::check($r->status === 303 && $in !== $given, 'logging in gives a new session ID');
$old = new Client($BASE);
$old->setCookie('RENCILLE_SESSION', (string) $given);
T::check($old->get('/index.php')->status === 303, 'the ID from before the login is worthless');
$cookie = (string) (array_values(array_filter($r->headers['set-cookie'] ?? [], static fn(string $s): bool => str_starts_with($s, 'RENCILLE_SESSION')))[0] ?? $set);
T::check(stripos($cookie, 'HttpOnly') !== false && stripos($cookie, 'SameSite=Strict') !== false && stripos($cookie, "path=$PATH/") !== false, 'the cookie is HttpOnly, SameSite=Strict and limited to this system', $cookie);
$copy = new Client($BASE);
$copy->setCookie('RENCILLE_SESSION', (string) $in);
$was = $copy->get('/index.php')->status;
$f->post('/logout.php', ['_csrf' => $f->get('/index.php')->token()]);
T::check($was === 200 && $copy->get('/index.php')->status === 303 && $f->get('/index.php')->status === 303, 'logging out ends the session on the server, also for a copy of the cookie');
T::check($c->get('/logout.php')->status === 303 && $c->get('/index.php')->status === 200, 'a link to the logout address does not log anybody out');

// ------------------------------------------------------------------------------------------------------------
T::section('SEC10 uploads that are not backups');
$dir = BackupService::dir();
$before = [$print(), scandir($dir)];
$bad = [];
$uploadForm = array_values(array_filter($forms($c->get('/backup/index.php')), static fn(array $x): bool => $x[2]))[0] ?? null;
T::check($uploadForm !== null, 'the upload form is there');
$i = 0;
foreach (['shell.php' => '<?php system($_GET["c"]);', 'rencille-backup-20260101-000000.sql' => "DROP TABLE users;\n", 'rencille-backup-20260101-000001.sql' => '<?php echo 1;', '../../shell.php' => '<?php echo 1;', 'x.php.sql' => "-- RENCILLE BACKUP\n", 'big.sql' => str_repeat("INSERT INTO users VALUES (1);\n", 20000), 'empty.sql' => ''] as $name => $content) {
    $tmp = "$TDIR/upload-" . $i++;
    file_put_contents($tmp, $content);
    $doc = new DOMDocument();
    @$doc->loadHTML($c->get('/backup/index.php')->body);
    $field = (new DOMXPath($doc))->query('//input[@type="file"]')->item(0)->getAttribute('name');
    $r = $c->postRaw($uploadForm[0], ['_csrf' => $c->get('/index.php')->token(), $field => new CURLFile($tmp, 'application/sql', $name), 'confirm' => 'RESTORE']);
    if (!in_array($r->status, [303, 422], true) || str_contains($r->location(), 'login')) {
        $bad[] = "$name $r->status " . $r->location();
    }
}
T::check($bad === [] && [$print(), scandir($dir)] === $before, '7 files (scripts, other SQL, empty, with a path in the name): refused, nothing kept, nothing changed', implode("\n", $bad));

// ------------------------------------------------------------------------------------------------------------
T::section('SEC11 Settings -> Check data');
$r = $c->get('/settings/check.php');
$ok = preg_match_all('/badge-ok/', $r->body);
T::check($r->status === 200 && $r->has('Everything matches.') && $ok === 4 && $r->has('aria-current="page"'), 'good data: 4 × OK');
$keep = $root->query("SELECT id, item_code, quantity, capital_price, retail_price FROM inventory_items WHERE is_archived = 0 AND quantity > 0 ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$state = $print();
$root->exec("UPDATE inventory_items SET quantity = quantity + 7 WHERE id = {$keep['id']}");
$r = $c->get('/settings/check.php');
T::check($r->has('Some checks found a problem.') && str_contains($text($r), '1 wrong') && str_contains($text($r), 'shows ' . ((int) $keep['quantity'] + 7) . ', the movements add up to ' . $keep['quantity']) && $r->has('items/view.php?id=' . $keep['id']),
    'a quantity changed in the database: named, with both numbers');
$root->exec("UPDATE inventory_items SET quantity = {$keep['quantity']}, retail_price = retail_price + 1 WHERE id = {$keep['id']}");
$r = $c->get('/settings/check.php');
T::check(preg_match_all('/badge-ok/', $r->body) === 3 && str_contains($text($r), 'the history says ' . peso($keep['capital_price']) . ' and ' . peso($keep['retail_price'])), 'a price changed in the database: named, with both prices');
$root->exec("UPDATE inventory_items SET retail_price = {$keep['retail_price']} WHERE id = {$keep['id']}");
$root->exec('DROP TRIGGER trg_item_codes_no_delete');
$root->exec('SET foreign_key_checks = 0');   // otherwise the database itself refuses this
$root->exec('DELETE FROM item_codes WHERE code = ' . $root->quote($keep['item_code']));
$root->exec('SET foreign_key_checks = 1');
$r = $c->get('/settings/check.php');
T::check(preg_match_all('/badge-ok/', $r->body) === 2 && str_contains($text($r), '1 missing') && $r->has('trg_item_codes_no_delete') && $r->has('setup.bat') && str_contains($text($r), '1 wrong'), 'a rule removed and a code taken out of the list: both named, with what to do');
$root->exec('INSERT INTO item_codes (code, first_item_name) SELECT item_code, name FROM inventory_items WHERE id = ' . (int) $keep['id']);
$root->exec('CREATE DEFINER = root@localhost TRIGGER trg_item_codes_no_delete BEFORE DELETE ON item_codes FOR EACH ROW SET @a = 1');
$r = $c->get('/settings/check.php');
T::check(preg_match_all('/badge-ok/', $r->body) === 3 && str_contains($text($r), '1 missing'), 'the rule replaced by one of another owner: noticed');
[$rc, $o] = run_installer($PROJECT, $DB);
$r = $c->get('/settings/check.php');
T::check($rc === 0 && $r->has('Everything matches.'), 'after setup as the page advises: everything matches again', $o);
T::check($c->post('/settings/check.php', ['_csrf' => $c->get('/index.php')->token(), 'fix' => '1'])->has('Everything matches.'), 'the page changes nothing: there is no button, and a sent form only shows it again');

// ------------------------------------------------------------------------------------------------------------
T::section('SEC12 page times with 10,000 items, 100,000 movements, 50,000 price rows, 2,000 phone models and 40,000 links');
$t0 = microtime(true);
$root->exec("UPDATE system_settings SET setting_value = 'Rencille' WHERE setting_key LIKE 'business%'");
$subs = $root->query('SELECT id FROM subcategories WHERE is_active = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$root->exec('CREATE TEMPORARY TABLE perf_subs (n INT PRIMARY KEY, sid INT UNSIGNED NOT NULL)');
foreach ($subs as $k => $sid) {
    $root->exec('INSERT INTO perf_subs VALUES (' . (int) $k . ', ' . (int) $sid . ')');
}
$ns = count($subs);
$root->exec("INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, brand, capital_price, retail_price, quantity, low_stock_level)
             SELECT CONCAT('PF-', LPAD(seq, 5, '0')), CONCAT('Perf item ', seq), CONCAT('perfitem', seq), SHA2(CONCAT('perf|', seq), 256), (SELECT sid FROM perf_subs WHERE n = seq % $ns),
                    ELT(1 + seq % 4, 'Samsung', 'Kingston', 'Hikvision', NULL), 100 + seq % 900, 150 + seq % 1200, 22, IF(seq % 3 = 0, 30, NULL) FROM seq_1_to_10000");
$root->exec("INSERT INTO price_history (item_id, new_capital_price, new_retail_price, source, user_id) SELECT id, capital_price, retail_price, 'initial', $uid FROM inventory_items WHERE item_code LIKE 'PF-%'");
$root->exec("INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, unit_price, reference, notes, movement_date, user_id)
             SELECT i.id, CASE WHEN s.seq = 1 THEN 'opening' WHEN s.seq = 10 THEN 'adjustment' WHEN s.seq % 2 = 0 THEN 'stock_in' ELSE 'stock_out' END,
                    CASE WHEN s.seq = 1 THEN 'initial_stock' WHEN s.seq = 10 THEN 'physical_count' WHEN s.seq % 2 = 0 THEN 'purchase' ELSE 'sold' END,
                    CASE WHEN s.seq = 1 THEN 20 WHEN s.seq = 10 THEN -2 WHEN s.seq % 2 = 0 THEN 3 ELSE -2 END,
                    CASE WHEN s.seq = 1 THEN 0 WHEN s.seq = 10 THEN 24 WHEN s.seq % 2 = 0 THEN 20 + (s.seq - 2) DIV 2 ELSE 23 + (s.seq - 3) DIV 2 END,
                    CASE WHEN s.seq = 1 THEN 20 WHEN s.seq = 10 THEN 22 WHEN s.seq % 2 = 0 THEN 23 + (s.seq - 2) DIV 2 ELSE 21 + (s.seq - 3) DIV 2 END,
                    i.capital_price, IF(s.seq % 2 = 1 AND s.seq > 1, i.retail_price, NULL), IF(s.seq % 2 = 0 AND s.seq < 10, CONCAT('DR-', i.id, '-', s.seq), NULL),
                    IF(s.seq = 10, 'Monthly count', NULL), CURDATE() - INTERVAL (10 - s.seq) DAY, $uid FROM inventory_items i JOIN seq_1_to_10 s WHERE i.item_code LIKE 'PF-%' ORDER BY s.seq, i.id");
// every delivery changed the average cost: 40,000 price changes; the last one gives the price of today
$root->exec("INSERT INTO price_history (item_id, old_capital_price, new_capital_price, old_retail_price, new_retail_price, source, stock_movement_id, user_id)
             SELECT i.id, i.capital_price + m.quantity_before % 2, i.capital_price + 1 - m.quantity_before % 2, i.retail_price, i.retail_price, 'stock_in', m.id, $uid
               FROM stock_movements m JOIN inventory_items i ON i.id = m.item_id WHERE m.movement_type = 'stock_in' AND i.item_code LIKE 'PF-%' ORDER BY m.id");
$root->exec("INSERT INTO phone_brands (name) SELECT CONCAT('Brand ', seq) FROM seq_1_to_20");
$root->exec("INSERT INTO phone_models (brand_id, name, other_names) SELECT (SELECT id FROM phone_brands WHERE name = CONCAT('Brand ', 1 + seq % 20)), CONCAT('Phone M', seq), CONCAT('SM-', 10000 + seq) FROM seq_1_to_2000");
$root->exec('CREATE TEMPORARY TABLE perf_parts (n INT AUTO_INCREMENT PRIMARY KEY, id INT UNSIGNED NOT NULL)');
$root->exec("INSERT INTO perf_parts (id) SELECT i.id FROM inventory_items i JOIN subcategories s ON s.id = i.subcategory_id JOIN categories c ON c.id = s.category_id WHERE c.detail_type = 'phone_compatibility' AND i.item_code LIKE 'PF-%' ORDER BY i.id");
$np = (int) $one('SELECT COUNT(*) FROM perf_parts');
$m0 = (int) $one("SELECT MIN(id) FROM phone_models WHERE name LIKE 'Phone M%'");
$root->exec("INSERT INTO item_compatibility (item_id, phone_model_id) SELECT (SELECT id FROM perf_parts WHERE n = 1 + (m.seq * 20 + k.seq) % $np), $m0 + m.seq - 1 FROM seq_1_to_2000 m JOIN seq_1_to_20 k");
$count = static fn(string $t): int => (int) $one("SELECT COUNT(*) FROM $t");
foreach (['inventory_items', 'stock_movements', 'price_history', 'phone_brands', 'phone_models', 'item_compatibility'] as $t) {
    $root->query("ANALYZE TABLE $t")->fetchAll();   // the database does this by itself soon after a large change; a test that just poured the rows in does not wait for it
}
printf("timing: test data added in %.1f s: %d items, %d movements, %d price rows, %d models, %d links\n", microtime(true) - $t0, $count('inventory_items'), $count('stock_movements'), $count('price_history'), $count('phone_models'), $count('item_compatibility'));
T::check($count('inventory_items') >= 10000 && $count('stock_movements') >= 100000 && $count('price_history') >= 50000 && $count('item_compatibility') >= 40000 && $np > 0, 'the test data is there');
$it = (int) $one('SELECT id FROM perf_parts WHERE n = 1');
$md = $m0 + 5;
$b2 = (int) $one('SELECT brand_id FROM phone_models WHERE id = ?', [$md]);
$cp = (int) $one("SELECT id FROM categories WHERE code = 'CP'");
$BIG = ['/index.php', '/alerts/index.php?tab=out', '/alerts/index.php?tab=low', '/alerts/index.php?tab=low&page=60', '/backup/index.php', '/categories/index.php', "/categories/category-edit.php?id=$cp", "/categories/delete.php?subcategory={$subId('CP')}", '/compatibility/brands.php', "/compatibility/brands.php?brand=$b2",
    "/compatibility/brand-delete.php?id=$b2", '/compatibility/index.php?q=m1', "/compatibility/index.php?model=$md", "/compatibility/model-delete.php?id=$md", '/compatibility/api-models.php?q=phone', '/items/index.php', '/items/index.php?q=perf+samsung+m1500', '/items/index.php?status=low&sort=name&per_page=100&page=20', '/items/create.php',
    "/items/edit.php?id=$it", "/items/price.php?id=$it", "/items/view.php?id=$it", "/items/delete.php?id=$it", "/items/api-similar.php?name=perf+item+50&subcategory_id={$subId('CP')}", '/prices/history.php', '/prices/history.php?q=perf', '/prices/history.php?q=perf&source=stock_in', "/prices/history.php?category=$cp&source=stock_in", '/prices/history.php?page=1500', "/stock/in.php?item=$it", "/stock/out.php?item=$it", "/stock/adjust.php?item=$it", '/stock/in.php?find=perf',
    '/stock/items.php?q=perf', '/stock/movements.php', '/stock/movements.php?q=perf', '/stock/movements.php?q=perf&type=stock_out', '/stock/movements.php?q=perf&reason=sold', '/stock/movements.php?q=PF-00077', "/stock/movements.php?category=$cp&type=stock_out", '/stock/movements.php?page=1500', '/reports/index.php', '/reports/stock-status.php', '/reports/reorder.php', '/reports/valuation.php', '/reports/movements.php?from=&to=', "/reports/movements.php?from=&to=&category=$cp&type=stock_out", '/reports/prices.php', '/reports/prices.php?from=&to=', "/reports/prices.php?from=&to=&category=$cp&source=stock_in", '/reports/parts-profit.php', '/reports/compatibility.php',
    '/reports/compatibility.php?show=without', '/settings/index.php', '/settings/account.php', '/settings/password.php', '/settings/check.php'];
$bad = [];
$worst = [];
foreach ($BIG as $p) {
    $c->get($p);
    $times = [];
    for ($k = 0; $k < 3; $k++) {
        $t = microtime(true);
        $r = $c->get($p);
        $times[] = microtime(true) - $t;
    }
    sort($times);
    $worst[$p] = $times[1];
    if ($r->status !== 200 || $times[1] >= 1.0) {
        $bad[] = sprintf('%s: %d, %d ms', $p, $r->status, (int) round($times[1] * 1000));
    }
}
arsort($worst);
foreach ($worst as $p => $s) {
    printf("timing: %-60s %4d ms\n", $p, (int) round($s * 1000));
}
T::check($bad === [], sprintf('%d addresses, middle of 3 tries: all under 1 second, the slowest %d ms (%s)', count($BIG), (int) round(reset($worst) * 1000), array_key_first($worst)), implode("\n", $bad));
T::check($c->get('/settings/check.php')->has('Everything matches.'), 'Check data at this size: ' . number_format($count('inventory_items')) . ' items match ' . number_format($count('stock_movements')) . ' movements');

T::section('nothing else');
T::check($PHP_ERRORS_IN_PAGES === [], 'no PHP warning or error appeared in any page', implode(', ', array_unique($PHP_ERRORS_IN_PAGES)));
T::done();
