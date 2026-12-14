<?php
declare(strict_types=1);

/*
 * Phase 3, suite K (docs/PLAN.md Section 13 K): every Phase 3 page in a real browser (headless Chrome) at
 * 360, 768, 1280 and 1920 px wide, in dark and light mode. For every page, width and theme:
 *   - no sideways page scroll;
 *   - no console errors, script errors, failed loads or Content-Security-Policy violations;
 *   - text contrast at least WCAG AA (4.5:1, large text 3:1), computed from the real colours on screen,
 *     including semi-transparent colours and gradients (worst case); inactive (disabled) items are exempt
 *     in WCAG and are reported separately;
 *   - every form field has a label, every button and link has a name, one h1 per page.
 * Screenshots go to <run results folder>/screenshots/.
 *
 * Run through tests/phase3-web.sh (temporary Apache in test mode) on a freshly installed test database.
 * Chrome runs with its own profile inside the run's temporary folder and is closed at the end (only the
 * processes it started, recognised by that profile folder, are ever stopped).
 */

require __DIR__ . '/lib.php';

use App\Core\Database;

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
$WIDTHS = [360 => 740, 768 => 1024, 1280 => 800, 1920 => 1080];   // width => window height
$THEMES = ['dark', 'light'];

require __DIR__ . '/browser-lib.php';   // Cdp, chrome_processes(), browser_check_js()
$CHECK_JS = browser_check_js();

// ------------------------------------------------------------------------------------------------ Chrome
$chromeExe = null;
foreach (['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe',
          'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', 'C:/Program Files/Microsoft/Edge/Application/msedge.exe'] as $exe) {
    if (is_file($exe)) {
        $chromeExe = $exe;
        break;
    }
}
if ($chromeExe === null) {
    T::check(false, 'Chrome or Edge is installed (needed for the browser checks)');
    T::done();
}
$profile = "$TDIR/browser-profile";
mkdir($profile);
$proc = proc_open([$chromeExe, '--headless=new', '--remote-debugging-port=0', "--user-data-dir=$profile", '--no-first-run', '--no-default-browser-check',
                   '--disable-extensions', '--disable-background-networking', '--disable-sync', '--disable-component-update', '--disable-default-apps',
                   '--disable-client-side-phishing-detection', '--disable-features=Translate,OptimizationHints,MediaRouter', '--no-pings',
                   '--hide-scrollbars', '--mute-audio', '--force-color-profile=srgb', 'about:blank'],
    [0 => ['file', 'NUL', 'r'], 1 => ['file', "$TDIR/browser.out", 'w'], 2 => ['file', "$TDIR/browser.err", 'w']], $pipes);
$chromePid = is_resource($proc) ? (int) proc_get_status($proc)['pid'] : 0;
$portFile = "$profile/DevToolsActivePort";
for ($i = 0; $i < 100 && !is_file($portFile); $i++) {
    usleep(200000);
}
$lines = is_file($portFile) ? file($portFile, FILE_IGNORE_NEW_LINES) : [];
echo 'browser: ' . basename($chromeExe) . " (pid $chromePid), own profile in the run's temporary folder\n";

$fails = 0;
$closeChrome = static function () use (&$cdp, $proc, $profile, $chromePid): void {
    try {
        $cdp?->send('Browser.close', [], null, 5);
    } catch (Throwable) {
        // the connection closes as Chrome exits
    }
    for ($i = 0; $i < 75 && is_resource($proc) && proc_get_status($proc)['running']; $i++) {
        usleep(200000);
    }
    for ($i = 0; $i < 25 && chrome_processes($profile) !== []; $i++) {
        usleep(200000);
    }
    $left = chrome_processes($profile);
    foreach ($left as $pid) {   // only processes started with this run's own profile folder
        run_cmd(['taskkill', '/PID', (string) $pid, '/T', '/F']);
    }
    T::check($left === [], 'Chrome closed by itself, with all its helper processes', $left === [] ? '' : 'had to stop: ' . implode(', ', $left));
    if (is_resource($proc)) {
        proc_close($proc);
    }
};

try {
    if (count($lines) < 2) {
        throw new RuntimeException('Chrome did not start (no DevToolsActivePort)');
    }
    $cdp = new Cdp((int) $lines[0], $lines[1]);
    $target = $cdp->send('Target.createTarget', ['url' => 'about:blank'])['targetId'];
    $S = $cdp->send('Target.attachToTarget', ['targetId' => $target, 'flatten' => true])['sessionId'];
    foreach (['Page.enable', 'Runtime.enable', 'Log.enable'] as $m) {
        $cdp->send($m, [], $S);
    }
    // CSP violations are reported as console errors (this runs outside the page's own scripts and CSP).
    $cdp->send('Page.addScriptToEvaluateOnNewDocument', ['source' =>
        "document.addEventListener('securitypolicyviolation', e => console.error('CSP violation: ' + e.violatedDirective + ' ' + e.blockedURI));"], $S);

    $js = static function (string $expr, bool $await = false) use ($cdp, $S): mixed {
        $r = $cdp->send('Runtime.evaluate', ['expression' => $expr, 'returnByValue' => true, 'awaitPromise' => $await], $S);
        if (isset($r['exceptionDetails'])) {
            throw new RuntimeException('page script failed: ' . json_encode($r['exceptionDetails']));
        }
        return $r['result']['value'] ?? null;
    };
    $settle = static function () use ($js): void {
        $js('document.fonts.ready.then(() => new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r))))', true);
        // colours are measured only after CSS transitions (e.g. 0.15 s colour fades) have finished
        $js("new Promise(r => { const t0 = performance.now(); (function w() { const busy = document.getAnimations().some(a => a.playState === 'running' && a.effect && a.effect.getTiming().iterations !== Infinity); if (!busy || performance.now() - t0 > 3000) r(); else requestAnimationFrame(w); })(); })", true);
    };
    $load = static function (callable $action) use ($cdp, $settle): void {   // runs $action, waits for the next page load
        $cdp->events = array_values(array_filter($cdp->events, static fn($e) => $e['method'] !== 'Page.loadEventFired'));
        $action();
        $cdp->wait('Page.loadEventFired', 30);
        $settle();
    };
    $go = static fn(string $path) => $load(static fn() => $cdp->send('Page.navigate', ['url' => $BASE . $path], $S));
    $viewport = static function (int $w, int $h) use ($cdp, $S): void {
        $cdp->send('Emulation.setDeviceMetricsOverride', ['width' => $w, 'height' => $h, 'deviceScaleFactor' => 1, 'mobile' => $w < 992], $S);
    };
    $theme = static function (string $want) use ($js, $load, $cdp, $S): void {   // the page's own switch (app.js), like a click; then reloaded as served
        if ($js('document.documentElement.dataset.bsTheme') === $want) {
            return;
        }
        $js("document.querySelector('form[data-theme-form] button[type=submit]').click()");
        for ($i = 0; $i < 50 && $js('document.documentElement.dataset.bsTheme') !== $want; $i++) {
            usleep(100000);
        }
        $load(static fn() => $cdp->send('Page.reload', [], $S));
    };
    /** Problems the browser reported since the last call (console errors, script errors, failed loads, CSP). */
    $problems = static function (string $docUrl = "") use ($cdp): array {
        $p = [];
        foreach ($cdp->events as $e) {
            $m = $e['method'];
            $a = $e['params'] ?? [];
            if ($m === 'Runtime.exceptionThrown') {
                $p[] = 'script error: ' . ($a['exceptionDetails']['exception']['description'] ?? $a['exceptionDetails']['text'] ?? '?');
            } elseif ($m === 'Runtime.consoleAPICalled' && in_array($a['type'] ?? '', ['error', 'assert'], true)) {
                $p[] = 'console: ' . implode(' ', array_map(static fn($x) => (string) ($x['value'] ?? $x['description'] ?? ''), $a['args'] ?? []));
            } elseif ($m === 'Log.entryAdded' && ($a['entry']['level'] ?? '') === 'error'
                      // the page itself answering 401/422/503 on purpose (suite W checks those codes); its files must still load
                      && !(($a['entry']['source'] ?? '') === 'network' && ($a['entry']['url'] ?? '') === $docUrl)) {
                $p[] = 'log: ' . ($a['entry']['text'] ?? '') . ' ' . ($a['entry']['url'] ?? '');
            }
        }
        $cdp->events = [];
        return $p;
    };
    $shot = static function (string $file, bool $fullPage, int $w, int $h) use ($cdp, $S, $viewport, $settle): void {
        if ($fullPage) {
            $m = $cdp->send('Page.getLayoutMetrics', [], $S);
            $ch = (int) ceil($m['cssContentSize']['height'] ?? $h);
            if ($ch > $h) {
                $viewport($w, min($ch, 12000));
                $settle();
            }
        }
        $png = $cdp->send('Page.captureScreenshot', ['format' => 'png'], $S)['data'];
        file_put_contents($file, base64_decode($png));
        if ($fullPage) {
            $viewport($w, $h);
            $settle();
        }
    };
    $summary = [];
    /** Checks the current page and saves a screenshot. */
    $inspect = static function (string $name, int $w, int $h, string $th, bool $fullPage = true) use ($js, $problems, $shot, $CHECK_JS, $SHOTS, &$summary): void {
        $r = json_decode((string) $js($CHECK_JS), true);
        $p = $problems((string) $js('location.href'));
        $file = sprintf('%s/%s-%04d-%s.png', $SHOTS, $name, $w, $th);
        $shot($file, $fullPage, $w, $h);
        $label = sprintf('%-22s %4d px %-5s', $name, $w, $th);
        $ok = T::check($r['theme'] === $th && $r['overflow'] === null && $p === [] && $r['contrast'] === [] && $r['labels'] === [] && $r['unnamed'] === []
                && $r['noAlt'] === 0 && $r['h1'] === 1 && $r['lang'] === 'en' && $r['unknown'] === [],
            "$label  no sideways scroll, no browser errors, contrast AA ({$r['checked']} texts), labels/names, one h1",
            json_encode(array_filter(['theme' => $r['theme'] === $th ? null : $r['theme'], 'overflow' => $r['overflow'], 'browser' => $p, 'contrast' => $r['contrast'],
                'labels' => $r['labels'], 'unnamed' => $r['unnamed'], 'noAlt' => $r['noAlt'] ?: null, 'h1' => $r['h1'] === 1 ? null : $r['h1'], 'unknown' => $r['unknown']]),
                JSON_UNESCAPED_SLASHES));
        $summary[] = [$name, $w, $th, $ok, $r['checked'], $r['disabledMin'], basename($file)];
    };
    /** Every width and theme of a page that can simply be reloaded. */
    $everyView = static function (string $name, string $path, ?callable $prepare = null, array $widths = []) use ($go, $viewport, $theme, $inspect, $WIDTHS, $THEMES, $cdp, $S, $load): void {
        foreach ($THEMES as $th) {
            foreach ($widths ?: array_keys($WIDTHS) as $w) {
                $viewport($w, $WIDTHS[$w]);
                $go($path);
                $theme($th);
                if ($prepare !== null) {
                    $prepare($w);
                }
                $inspect($name, $w, $WIDTHS[$w], $th, $prepare === null);
            }
        }
    };

    // ------------------------------------------------------------------------------------------ pages
    T::section('K1 first-run setup page');
    $everyView('setup', '/setup.php');

    T::section('K2 setting up in the browser (fills the form, presses the button)');
    $viewport(1280, 800);
    $go('/setup.php');
    $js("(() => { const f = document.querySelector('form[action$=\"setup.php\"]');
        f.full_name.value = 'Rencille Owner'; f.username.value = 'owner'; f.password.value = '" . test_password() . "'; f.password_confirm.value = '" . test_password() . "'; })()");
    $load(static fn() => $js("document.querySelector('form[action$=\"setup.php\"] button[type=submit]').click()"));
    T::check(str_ends_with((string) $js('location.pathname'), '/index.php') && str_contains((string) $js('document.body.innerText'), 'Your administrator account is ready'),
        'the setup form, sent from the browser, opens the dashboard with the welcome message', (string) $js('location.pathname'));
    $problems();

    T::section('K3 dashboard, empty');
    $everyView('dashboard-empty', '/index.php');

    T::section('K4 dashboard with sample stock');
    $app = Database::app();
    $uid = (int) $app->query('SELECT id FROM users')->fetchColumn();
    $sub = static function (string $cat, string $name) use ($app): int {
        $st = $app->prepare('SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = ? AND s.name = ?');
        $st->execute([$cat, $name]);
        return (int) $st->fetchColumn();
    };
    $samples = [   // code, name, category, subcategory, capital, retail, opening qty, low level, then stock-outs [reason, qty, price]
        ['CP-00001', 'iPhone 11 LCD Screen (OLED)', 'CP', 'LCD / Display', '1200.00', '1800.00', 5, null, [['sold', 2, '1850.00'], ['used_in_repair', 1, '1800.00']]],
        ['CP-00002', 'Samsung Galaxy A12 Battery', 'CP', 'Battery', '350.50', '600.00', 3, 2, [['sold', 2, '600.00']]],
        ['CP-00003', 'Type-C Charging Flex (Oppo A5s)', 'CP', 'Charging Flex', '45.25', '120.00', 10, null, [['used_in_repair', 10, '150.00']]],
        ['PC-00001', 'Kingston 8GB DDR4 2666MHz RAM', 'PC', 'RAM', '950.00', '1350.00', 6, null, [['sold', 1, '1350.00']]],
        ['PC-00002', 'Crucial 500GB NVMe SSD', 'PC', 'SSD / HDD', '1650.00', '2300.00', 4, 1, []],
        ['CCTV-00001', 'Hikvision 2MP Turret Camera', 'CCTV', 'CCTV Cameras', '1100.00', '1650.00', 8, null, [['sold', 3, '1600.00']]],
        ['PW-00001', 'TP-Link CPE210 Outdoor Antenna', 'PW', 'Network and Antenna', '1450.00', '1900.00', 2, 3, []],
    ];
    foreach ($samples as [$code, $name, $cat, $subName, $cap, $ret, $qty, $level, $outs]) {
        $sid = $sub($cat, $subName) ?: (int) $app->query("SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = '$cat' ORDER BY s.id LIMIT 1")->fetchColumn();
        $app->prepare('INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, capital_price, retail_price, quantity, low_stock_level) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?)')
            ->execute([$code, $name, preg_replace('/[^a-z0-9]/', '', strtolower($name)), hash('sha256', $code), $sid, $cap, $ret, $level]);
        $id = (int) $app->lastInsertId();
        $app->prepare("INSERT INTO price_history (item_id, new_capital_price, new_retail_price, source, user_id) VALUES (?, ?, ?, 'initial', ?)")->execute([$id, $cap, $ret, $uid]);
        $q = 0;
        foreach (array_merge([['initial_stock', $qty, null]], $outs) as [$reason, $n, $price]) {
            $chg = $reason === 'initial_stock' ? $n : -$n;
            $app->prepare('INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, unit_price, movement_date, user_id)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?)')
                ->execute([$id, $reason === 'initial_stock' ? 'opening' : 'stock_out', $reason, $chg, $q, $q + $chg, $cap, $price, $uid]);
            $q += $chg;
        }
        $app->prepare('UPDATE inventory_items SET quantity = ? WHERE id = ?')->execute([$q, $id]);
    }
    echo "(sample stock: " . count($samples) . " items with opening stock and sales, as the stock pages of Phases 4-7 will record them)\n";
    $everyView('dashboard', '/index.php');

    T::section('K5 menu on phones and tablets (opened with the menu button)');
    $everyView('menu-open', '/index.php', static function (int $w) use ($js, $settle): void {
        // the menu button (the sidebar's own close button, earlier in the page, has the same target)
        $js("document.querySelector('[data-bs-toggle=\"offcanvas\"][data-bs-target=\"#sidebar\"]').click()");
        for ($i = 0; $i < 30 && !$js("document.querySelector('#sidebar').classList.contains('show') && !document.querySelector('#sidebar.showing')"); $i++) {
            usleep(100000);
        }
        $settle();
        T::check((bool) $js("document.querySelector('#sidebar').classList.contains('show') && getComputedStyle(document.querySelector('#sidebar')).visibility === 'visible' && !!document.querySelector('.offcanvas-backdrop.show')"),
            "$w px: the menu button opens the menu (with a backdrop)");
    }, [360, 768]);

    T::section('K6 settings, account and password pages');
    $everyView('settings-business', '/settings/index.php?tab=business');
    $everyView('settings-security', '/settings/index.php?tab=security', null, [360, 1280]);
    $everyView('settings-account', '/settings/account.php');
    $everyView('settings-password', '/settings/password.php');
    $viewport(360, $WIDTHS[360]);
    $go('/settings/password.php');
    T::check((bool) $js("(() => { const n = document.querySelector('.settings-tabs'), a = n.querySelector('.nav-link.active').getBoundingClientRect(), r = n.getBoundingClientRect();
                         return n.scrollWidth > n.clientWidth && a.left >= r.left - 1 && a.right <= r.right + 1; })()"),
        '360 px: the tabs scroll sideways and the current tab (Password, the last) is scrolled into view');

    T::section('K7 a form with errors (the messages and marked fields)');
    foreach ($THEMES as $th) {
        foreach ([360, 1280] as $w) {
            $viewport($w, $WIDTHS[$w]);
            $go('/settings/password.php');
            $theme($th);
            $js("(() => { const f = document.querySelector('main form'); f.current_password.value = '" . test_password('wrong') . "'; f.new_password.value = '" . str_repeat('x', 7) . "'; f.new_password_confirm.value = '" . test_password('other') . "'; })()");
            $load(static fn() => $js("document.querySelector('main form button[type=submit]').click()"));
            $inspect('password-errors', $w, $WIDTHS[$w], $th);
        }
    }

    T::section('K8 login page (after logging out with the menu)');
    $viewport(1280, 800);
    $go('/index.php');
    $load(static fn() => $js("document.querySelector('form[action$=\"logout.php\"]').requestSubmit()"));
    T::check(str_ends_with((string) $js('location.pathname'), '/login.php') && str_contains((string) $js('document.body.innerText'), 'You have logged out.'), 'logging out from the menu opens the login page');
    $problems();
    $everyView('login', '/login.php');
    foreach ($THEMES as $th) {
        foreach ([360, 1280] as $w) {
            $viewport($w, $WIDTHS[$w]);
            $go('/login.php');
            $theme($th);
            $js("(() => { const f = document.querySelector('main form'); f.username.value = 'owner'; f.password.value = '" . test_password('wrong') . "'; })()");
            $load(static fn() => $js("document.querySelector('main form button[type=submit]').click()"));
            $inspect('login-error', $w, $WIDTHS[$w], $th);
        }
    }

    T::section('K9 "not set up yet" page (normal mode)');
    $cdp->send('Network.enable', [], $S);
    $cdp->send('Network.setExtraHTTPHeaders', ['headers' => ['X-Rencille-Normal-Mode' => '1']], $S);
    foreach ($THEMES as $th) {
        $cdp->send('Network.setCookie', ['name' => 'rencille_theme', 'value' => $th, 'url' => "$BASE/", 'path' => (string) parse_url($BASE, PHP_URL_PATH) . '/', 'httpOnly' => true, 'sameSite' => 'Strict'], $S);
        foreach ([360, 1280] as $w) {
            $viewport($w, $WIDTHS[$w]);
            $go('/index.php');
            $inspect('not-installed', $w, $WIDTHS[$w], $th);
        }
    }
    $cdp->send('Network.setExtraHTTPHeaders', ['headers' => (object) []], $S);

    // ------------------------------------------------------------------------------------------ summary
    $disabled = array_filter(array_column($summary, 5), static fn($v) => $v !== null);
    echo "\nscreenshots: " . count($summary) . " in $SHOTS\n";
    if ($disabled) {
        printf("inactive (disabled) items, exempt from WCAG contrast: lowest ratio %.2f:1\n", min($disabled));
    }
} catch (Throwable $e) {
    T::check(false, 'browser checks ran to the end', $e->getMessage());
} finally {
    $closeChrome();
}
T::done();
