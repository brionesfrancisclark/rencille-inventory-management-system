<?php
declare(strict_types=1);

/*
 * Phase 3, suite W: the pages through a real web server, like a browser would use them (cookies, forms,
 * redirects). tests/phase3-web.sh starts a TEMPORARY Apache on 127.0.0.1:8099 in test mode and runs this.
 * Covers docs/PLAN.md Section 13 A1-A13, the security headers and cookie flags, settings, account and theme.
 * Needs a freshly installed rencille_test without an administrator.
 *
 * Environment: RENCILLE_DB_NAME (test database), RENCILLE_TEST_BASE (http://127.0.0.1:<port>/rencille),
 * RENCILLE_TEST_DIR (the run's temporary folder; the web server keeps its sessions and PHP error log there).
 */

require __DIR__ . '/lib.php';

use App\Core\Web;

$DB = require_test_mode();
$BASE = rtrim((string) getenv('RENCILLE_TEST_BASE'), '/');
$TDIR = (string) getenv('RENCILLE_TEST_DIR');
if (!preg_match('#^http://127\.0\.0\.1:\d+/rencille$#', $BASE) || !str_starts_with(basename($TDIR), 'rencille-test-') || !is_dir("$TDIR/sessions")) {
    fwrite(STDERR, "Run through tests/phase3-web.sh (needs RENCILLE_TEST_BASE and RENCILLE_TEST_DIR).\n");
    exit(1);
}
$PATH = (string) parse_url($BASE, PHP_URL_PATH);            // /rencille
$ORIGIN = substr($BASE, 0, -strlen($PATH));                   // http://127.0.0.1:8099
$PROJECT = dirname(__DIR__);
$root = root_pdo($DB);
$q = static fn(string $sql) => $root->query($sql)->fetchColumn();
$PHP_ERRORS_IN_PAGES = [];

require __DIR__ . '/web-lib.php';   // Resp, Client

/** Runs a command with $input on its standard input (the reset tool asks "Type YES"). */
function run_input(array $cmd, string $input, array $env): array
{
    $full = getenv();
    foreach ($env as $k => $v) {
        $full[$k] = $v;
    }
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, dirname(__DIR__), $full);
    if (!is_resource($p)) {
        return [255, 'could not start ' . implode(' ', $cmd)];
    }
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($p), str_replace("\r\n", "\n", (string) $out)];
}

/** Logs a new client in and returns it (expects success). */
$login = static function (string $username, string $password) use ($BASE): Client {
    $c = new Client($BASE);
    $c->post('/login.php', ['_csrf' => $c->get('/login.php')->token(), 'username' => $username, 'password' => $password]);
    return $c;
};
$sessionFile = static fn(Client $c): string => "$TDIR/sessions/sess_" . $c->cookie('RENCILLE_SESSION');
/** Pretends the client's last click was $secondsAgo ago (edits its session file on the test server). */
$lastClick = static function (Client $c, int $secondsAgo) use ($sessionFile): bool {
    $f = $sessionFile($c);
    $s = (string) @file_get_contents($f);
    $s = preg_replace('/seen\|i:\d+;/', 'seen|i:' . (time() - $secondsAgo) . ';', $s, 1, $n);
    return $n === 1 && file_put_contents($f, $s) !== false;
};
$hash = static fn() => (string) $root->query('SELECT password_hash FROM users')->fetchColumn();
$setting = static function (string $key) use ($root): ?string {
    $st = $root->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string) $v;
};
$csrfRefusals = 0;
$sessionsBefore = scandir("$PROJECT/storage/sessions");

// ------------------------------------------------------------------------------------------------------------
T::section('W1 not set up yet (normal mode, no app/config.php): a clear page, no session, nothing written');
if (is_file("$PROJECT/app/config.php")) {
    T::check(false, 'app/config.php exists on this computer, so the not-installed page cannot be checked here');
} else {
    $n = new Client($BASE);
    foreach (['/', '/index.php', '/login.php', '/setup.php', '/settings/index.php'] as $p) {
        $r = $n->get($p, ['X-Rencille-Normal-Mode: 1']);
        T::check($r->status === 503 && $r->has('Not set up yet') && $r->has('tools\setup.bat') && $r->cookies === [] && $r->header('content-security-policy') === Web::CSP,
            "$p -> 503 \"Not set up yet\" with the setup steps, security headers, and no session cookie", "$r->status " . json_encode($r->cookies));
    }
    $r = $n->post('/setup.php', ['full_name' => 'X', 'username' => 'xyz', 'password' => test_password('any'), 'password_confirm' => test_password('any')], ['X-Rencille-Normal-Mode: 1']);
    T::check($r->status === 503, 'a POST in normal mode is answered with the same page (nothing to change)', (string) $r->status);
}

// ------------------------------------------------------------------------------------------------------------
T::section('W2 security headers, session cookie, static files');
$c = new Client($BASE);
$r = $c->get('/login.php');
T::check($r->status === 303 && $r->location() === "$PATH/setup.php", 'no administrator yet: the login page sends to first-run setup', "$r->status {$r->location()}");
$cookie = (string) $r->setCookie('RENCILLE_SESSION');
T::check(str_contains($cookie, 'HttpOnly') && str_contains($cookie, 'SameSite=Strict') && str_contains($cookie, "path=$PATH/") && !preg_match('/expires|max-age/i', $cookie),
    'session cookie: HttpOnly, SameSite=Strict, only for this system\'s path, ends when the browser closes', $cookie);
$r = $c->get('/setup.php');
$want = [
    'content-security-policy' => Web::CSP, 'x-frame-options' => 'DENY', 'x-content-type-options' => 'nosniff',
    'referrer-policy' => 'same-origin', 'cross-origin-opener-policy' => 'same-origin',
];
foreach ($want as $h => $v) {
    T::check($r->header($h) === $v, "$h: $v", (string) $r->header($h));
}
T::check(str_contains((string) $r->header('cache-control'), 'no-store') && $r->header('x-powered-by') === null, 'pages are not cached (no-store); no X-Powered-By (PHP version hidden)');
T::check(!preg_match('/<script(?![^>]*\ssrc=)[^>]*>/i', $r->body) && !preg_match('/\sstyle="|\son[a-z]+="/i', $r->body),
    'no inline scripts, inline styles or event attributes (the CSP would block them)');
foreach (['/assets/css/app.css' => 'text/css', '/assets/js/app.js' => 'javascript', '/assets/img/logo.svg' => 'image/svg+xml',
          '/assets/vendor/bootstrap-5.3.9/css/bootstrap.min.css' => 'text/css', '/assets/vendor/bootstrap-5.3.9/js/bootstrap.bundle.min.js' => 'javascript',
          '/assets/vendor/bootstrap-icons-1.13.2/fonts/bootstrap-icons.woff2' => 'font/woff2'] as $p => $type) {
    $s = $c->get($p);
    T::check($s->status === 200 && str_contains((string) $s->header('content-type'), $type) && $s->header('x-content-type-options') === 'nosniff' && $s->header('x-frame-options') === 'DENY',
        "$p: 200 $type, nosniff, not frameable", "$s->status " . $s->header('content-type'));
}
$forged = str_repeat('a', 26) . 'attacker';
$f = new Client($BASE);
$f->setCookie('RENCILLE_SESSION', $forged);
$f->get('/setup.php');
T::check($f->cookie('RENCILLE_SESSION') !== $forged && !is_file("$TDIR/sessions/sess_$forged"), 'a session ID chosen by someone else is not accepted (strict mode): a new one is issued');

// ------------------------------------------------------------------------------------------------------------
T::section('A1 first-run setup creates the administrator and logs in');
$r = (new Client($BASE))->get('/');
T::check($r->status === 303 && $r->location() === "$PATH/setup.php", 'the first visit to /rencille/ opens first-run setup', "$r->status {$r->location()}");
$r = $c->get('/setup.php');
T::check($r->status === 200 && $r->has('First-time setup') && $r->token() !== '', 'setup page with its form');
$tok = $r->token();
$r = $c->post('/setup.php', ['_csrf' => $tok, 'full_name' => '', 'username' => 'a b', 'password' => str_repeat('x', 7), 'password_confirm' => str_repeat('x', 7)]);
T::check($r->status === 422 && $r->has('Full name is required.') && $r->has('Username may contain only letters') && $r->has('Password must be at least 8 characters.')
    && (int) $q('SELECT COUNT(*) FROM users') === 0, 'missing name, bad username, short password: 422 with a message per field, nothing created', (string) $r->status);
T::check(substr_count($r->body, 'is-invalid') === 3 && substr_count($r->body, 'aria-invalid="true"') === 3, 'the 3 wrong fields are marked (visually and for screen readers)');
$r = $c->post('/setup.php', ['_csrf' => $tok, 'full_name' => 'Rencille Owner', 'username' => 'owner', 'password' => test_password(), 'password_confirm' => test_password('other')]);
T::check($r->status === 422 && $r->has('The two passwords are not the same.') && $r->has('value="Rencille Owner"') && (int) $q('SELECT COUNT(*) FROM users') === 0,
    'passwords that differ: refused, the typed name is kept', (string) $r->status);
$sidBefore = $c->cookie('RENCILLE_SESSION');
$r = $c->post('/setup.php', ['_csrf' => $tok, 'full_name' => '<script>alert(1)</script> Owner', 'username' => 'owner', 'password' => test_password(), 'password_confirm' => test_password()]);
T::check($r->status === 303 && $r->location() === "$PATH/index.php" && $c->cookie('RENCILLE_SESSION') !== $sidBefore,
    'valid details: administrator created, logged in with a NEW session ID, sent to the dashboard', "$r->status {$r->location()}");
$u = $root->query('SELECT * FROM users')->fetch();
T::check((int) $q('SELECT COUNT(*) FROM users') === 1 && $u['username'] === 'owner' && str_starts_with($u['password_hash'], '$2y$') && password_verify(test_password(), $u['password_hash'])
    && !str_contains(implode('|', array_map('strval', $u)), test_password()), 'one user row; only a bcrypt hash of the password is stored');
$r = $c->get('/index.php');
T::check($r->status === 200 && $r->has('Your administrator account is ready.') && $r->has('Dashboard'), 'dashboard opens with the welcome message', (string) $r->status);
T::check($r->has('&lt;script&gt;alert(1)&lt;/script&gt; Owner') && !$r->has('<script>alert(1)'), 'A12: a name with <script> is shown as text, never run');

// ------------------------------------------------------------------------------------------------------------
T::section('A2 setup is closed once the administrator exists');
$tok = $r->token();
$r = $c->get('/setup.php');
T::check($r->status === 403 && $r->has('Already set up'), 'setup.php again: 403 "Already set up"', (string) $r->status);
$r = $c->post('/setup.php', ['_csrf' => $tok, 'full_name' => 'Second', 'username' => 'second', 'password' => test_password('second'), 'password_confirm' => test_password('second')]);
T::check($r->status === 403 && (int) $q('SELECT COUNT(*) FROM users') === 1, 'a setup form sent anyway: 403, still one administrator', (string) $r->status);
$r = (new Client($BASE))->get('/setup.php');
T::check($r->status === 403, 'also for a new visitor');
T::check(true, '(a second user row through SQL is refused by the database: suite U3)');

// ------------------------------------------------------------------------------------------------------------
T::section('A6 logout (POST only), then Back / an old session cookie');
$oldSid = $c->cookie('RENCILLE_SESSION');
$r = $c->get('/logout.php');
T::check($r->status === 303 && $r->location() === "$PATH/index.php" && $c->get('/index.php')->status === 200, 'opening logout.php by link does NOT log out (it is a form button, POST with token)');
$r = $c->post('/logout.php', ['_csrf' => $c->get('/index.php')->token()]);
T::check($r->status === 303 && $r->location() === "$PATH/login.php", 'logout: back to the login page', "$r->status {$r->location()}");
T::check($c->get('/login.php')->has('You have logged out.'), 'with the message "You have logged out."');
$r = $c->get('/index.php');
T::check($r->status === 303 && $r->location() === "$PATH/login.php", 'the dashboard after logout: login page');
$b = new Client($BASE);
$b->setCookie('RENCILLE_SESSION', $oldSid);
$r = $b->get('/index.php');
T::check($r->status === 303 && $r->location() === "$PATH/login.php" && !is_file("$TDIR/sessions/sess_$oldSid"), 'the old session (Back button, copied cookie): ended and its file deleted');

// ------------------------------------------------------------------------------------------------------------
T::section('A7 every page while logged out: login page, no data');
$anon = new Client($BASE);
foreach (['/', '/index.php', '/settings/index.php', '/settings/index.php?tab=security', '/settings/account.php', '/settings/password.php'] as $p) {
    $r = $anon->get($p);
    T::check($r->status === 303 && $r->location() === "$PATH/login.php" && trim($r->body) === '' && str_contains((string) $r->header('cache-control'), 'no-store'),
        "GET $p -> login page, empty body, not cached", "$r->status {$r->location()}");
}
$tok = $anon->get('/login.php')->token();
$nameBefore = $setting('business_name');
$hashBefore = $hash();
foreach (['/settings/index.php' => ['section' => 'business', 'business_name' => 'CHANGED BY STRANGER'],
          '/settings/password.php' => ['current_password' => 'x', 'new_password' => test_password('stranger'), 'new_password_confirm' => test_password('stranger')],
          '/settings/account.php' => ['full_name' => 'Stranger', 'username' => 'stranger', 'current_password' => 'x']] as $p => $fields) {
    $r = $anon->post($p, ['_csrf' => $tok] + $fields);
    T::check($r->status === 303 && $r->location() === "$PATH/login.php", "POST $p (with a valid token of a logged-out visitor) -> login page", "$r->status {$r->location()}");
}
T::check($setting('business_name') === $nameBefore && $hash() === $hashBefore && $q('SELECT username FROM users') === 'owner', '... and nothing was changed');
$r = $anon->post('/theme.php', ['_csrf' => $tok, 'theme' => 'light']);
T::check($q('SELECT theme FROM users') === 'dark', 'a logged-out theme switch changes only that browser\'s cookie, not the account');

// ------------------------------------------------------------------------------------------------------------
T::section('A3 login with the right details (and back to the page that was asked for)');
$c = new Client($BASE);
$c->get('/settings/account.php');
$lp = $c->get('/login.php');
T::check($lp->status === 200 && $lp->has('Log in') && $lp->has('reset-password.bat'), 'login page, with the hint about tools\reset-password.bat');
$sidBefore = $c->cookie('RENCILLE_SESSION');
$r = $c->post('/login.php', ['_csrf' => $lp->token(), 'username' => 'owner', 'password' => test_password()]);
T::check($r->status === 303 && $r->location() === "$PATH/settings/account.php" && $c->cookie('RENCILLE_SESSION') !== $sidBefore,
    'right details: logged in with a new session ID, sent to the page that was asked for', "$r->status {$r->location()}");
T::check($c->get('/settings/account.php')->has('My account') && $q('SELECT last_login_at FROM users') !== null
    && (int) $q("SELECT COUNT(*) FROM login_attempts WHERE succeeded = 1 AND username = 'owner'") === 1, 'the page opens; last login time and a successful attempt recorded');
$r = $c->get('/login.php');
T::check($r->status === 303 && $r->location() === "$PATH/index.php", 'the login page while logged in: dashboard');
$r = (new Client($BASE))->post('/login.php', ['username' => 'owner', 'password' => test_password()]);
T::check($r->status === 403 && $r->has('This form has expired'), 'a login form without the CSRF token is refused (no login CSRF)', (string) $r->status);
$csrfRefusals++;

// ------------------------------------------------------------------------------------------------------------
T::section('A4 a wrong password and an unknown username get the same answer');
$x = new Client($BASE);
$tok = $x->get('/login.php')->token();
$alert = static fn(Resp $r): string => preg_match('/<div[^>]*id="login-error"[^>]*>(.*?)<\/div>/s', $r->body, $m) ? trim(strip_tags($m[1])) : '';
$wrongPw = $x->post('/login.php', ['_csrf' => $tok, 'username' => 'owner', 'password' => test_password('wrong 1')]);
$unknown = $x->post('/login.php', ['_csrf' => $tok, 'username' => 'nobody', 'password' => test_password()]);
T::check($wrongPw->status === 401 && $unknown->status === 401 && $alert($wrongPw) === 'Wrong username or password.' && $alert($unknown) === $alert($wrongPw),
    'both: 401 "Wrong username or password."', $alert($wrongPw) . ' | ' . $alert($unknown));
T::check(str_replace('value="owner"', 'value="nobody"', $wrongPw->body) === $unknown->body, 'the two pages are identical apart from the typed username');
$inj = $x->post('/login.php', ['_csrf' => $tok, 'username' => "' OR 1=1 --", 'password' => "' OR '1'='1"]);
T::check($inj->status === 401 && $alert($inj) === 'Wrong username or password.' && $x->get('/index.php')->status === 303, "A12: username ' OR 1=1 -- : the same refusal, not logged in");
$empty = $x->post('/login.php', ['_csrf' => $tok, 'username' => '', 'password' => '']);
T::check($empty->status === 422 && $alert($empty) === 'Enter your username and password.', 'empty fields: "Enter your username and password." (not counted as a failure)');
T::check((int) $q('SELECT COUNT(*) FROM login_attempts WHERE succeeded = 0') === 3, '3 failures recorded so far');

// ------------------------------------------------------------------------------------------------------------
T::section('A5 5 failures lock logging in for 15 minutes, even with the right password');
$r4 = $x->post('/login.php', ['_csrf' => $tok, 'username' => 'owner', 'password' => test_password('wrong 4')]);
$r5 = $x->post('/login.php', ['_csrf' => $tok, 'username' => 'owner', 'password' => test_password('wrong 5')]);
T::check($r4->status === 401 && $r5->status === 429 && $alert($r5) === 'Too many failed login attempts. Try again in 15 minutes.', '4th: wrong; 5th: 429 "Too many failed login attempts. Try again in 15 minutes."', "$r4->status $r5->status " . $alert($r5));
$r = $x->post('/login.php', ['_csrf' => $tok, 'username' => 'owner', 'password' => test_password()]);
T::check($r->status === 429 && $x->get('/index.php')->status === 303, 'the RIGHT password while locked: still refused, not logged in');
$y = new Client($BASE);
$r = $y->post('/login.php', ['_csrf' => $y->get('/login.php')->token(), 'username' => 'owner', 'password' => test_password()]);
T::check($r->status === 429, 'also from a new browser session (the lock is per computer address, not per session)');
T::check((int) $q('SELECT COUNT(*) FROM login_attempts WHERE succeeded = 0') === 5 && (int) $q('SELECT COUNT(*) FROM login_attempts WHERE succeeded = 1') === 1,
    'attempts while locked are neither checked nor recorded');
T::check($c->get('/index.php')->status === 200, 'a login that was already open keeps working');

// ------------------------------------------------------------------------------------------------------------
T::section('A13 tools\reset-password.bat: a temporary password that must be changed (also lifts the lock)');
$env = ['RENCILLE_DB_NAME' => $DB, 'RENCILLE_NO_PAUSE' => '1'];
[$rc, $out] = run_input([PHP_BINARY, 'tools/reset-password.php'], "no\n", $env);
T::check($rc === 1 && str_contains($out, 'Administrator: <script>alert(1)</script> Owner (username: owner)') && str_contains($out, 'Cancelled. Nothing was changed.') && $hash() === $hashBefore,
    'answering anything but YES: "Cancelled. Nothing was changed." (exit 1)', "exit $rc");
[$rc, $out] = run_input([PHP_BINARY, 'tools/reset-password.php'], '', $env);
T::check($rc === 1 && $hash() === $hashBefore, 'no answer at all (input closed): cancelled');
[$rc, $out] = run_input(['cmd.exe', '/d', '/c', 'tools\\reset-password.bat'], "YES\n", $env);
$temp = preg_match('/Temporary password:\s+([a-z2-9]{4}-[a-z2-9]{4}-[a-z2-9]{4})\s/', $out, $m) ? $m[1] : '';
T::check($rc === 0 && $temp !== '' && str_contains($out, 'Username:            owner') && $hash() !== $hashBefore && $setting('password_reset_pending') === '1',
    "the .bat, answered YES: exit 0, prints the username and a temporary password ($temp)", "exit $rc " . substr($out, 0, 300));
$r = $c->get('/index.php');
T::check($r->status === 303 && $r->location() === "$PATH/login.php" && $c->get('/login.php')->has('Your password was changed, so this login has ended.'),
    'the login that was open has ended ("Your password was changed ...")');
$r = $x->post('/login.php', ['_csrf' => $x->get('/login.php')->token(), 'username' => 'owner', 'password' => test_password()]);
T::check($r->status === 401, 'the old password stops working (401, no longer 429: the reset lifted the lock)', (string) $r->status);
$t = new Client($BASE);
$r = $t->post('/login.php', ['_csrf' => $t->get('/login.php')->token(), 'username' => 'owner', 'password' => $temp]);
T::check($r->status === 303, 'the temporary password logs in');
$r = $t->get('/index.php');
T::check($r->status === 303 && $r->location() === "$PATH/settings/password.php", 'but every page sends to "Choose a new password" first');
foreach (['/settings/index.php', '/settings/account.php', '/settings/index.php?tab=backup'] as $p) {
    $r = $t->get($p);
    T::check($r->status === 303 && $r->location() === "$PATH/settings/password.php", "  $p -> password page");
}
$pp = $t->get('/settings/password.php');
T::check($pp->status === 200 && $pp->has('Choose a new password') && $pp->has('You logged in with a temporary password') && $pp->has('Temporary password'),
    'the password page explains it and asks for the temporary password');

// ------------------------------------------------------------------------------------------------------------
T::section('A10 change password: wrong current / too short / mismatch / same / ok; other logins end');
$o = $login('owner', $temp);   // a second open login, which must end when the password changes
T::check($o->get('/settings/password.php')->status === 200, 'a second login (another browser) is open');
$tok = $pp->token();
$hashBefore = $hash();
$cases = [
    'wrong current' => [['current_password' => test_password('wrong'), 'new_password' => test_password('new'), 'new_password_confirm' => test_password('new')], 'The temporary password is not correct.'],
    'too short' => [['current_password' => $temp, 'new_password' => str_repeat('x', 7), 'new_password_confirm' => str_repeat('x', 7)], 'New password must be at least 8 characters.'],
    'mismatch' => [['current_password' => $temp, 'new_password' => test_password('new'), 'new_password_confirm' => test_password('other')], 'The two new passwords are not the same.'],
    'same as the temporary one' => [['current_password' => $temp, 'new_password' => $temp, 'new_password_confirm' => $temp], 'Choose a password different from the temporary one.'],
];
foreach ($cases as $what => [$fields, $msg]) {
    $r = $t->post('/settings/password.php', ['_csrf' => $tok] + $fields);
    T::check($r->status === 422 && $r->has($msg) && $hash() === $hashBefore, "$what: 422 \"$msg\", nothing changed", (string) $r->status);
}
$sidBefore = $t->cookie('RENCILLE_SESSION');
$r = $t->post('/settings/password.php', ['_csrf' => $tok, 'current_password' => $temp, 'new_password' => test_password('new'), 'new_password_confirm' => test_password('new')]);
T::check($r->status === 303 && $r->location() === "$PATH/index.php" && $t->cookie('RENCILLE_SESSION') !== $sidBefore && $hash() !== $hashBefore,
    'ok: changed, this login continues with a new session ID', "$r->status {$r->location()}");
$r = $t->get('/index.php');
T::check($r->status === 200 && $r->has('Your password was changed.') && $setting('password_reset_pending') === '', 'dashboard with "Your password was changed."; the "must change" mark is cleared');
T::check($t->get('/settings/index.php')->status === 200, 'other pages open again');
$r = $o->get('/settings/password.php');
T::check($r->status === 303 && $r->location() === "$PATH/login.php" && $o->get('/login.php')->has('Your password was changed, so this login has ended.'), 'the other open login has ended');
$z = new Client($BASE);
$r = $z->post('/login.php', ['_csrf' => $z->get('/login.php')->token(), 'username' => 'owner', 'password' => $temp]);
T::check($r->status === 401, 'the temporary password no longer works');
$z = $login('owner', test_password('new'));
T::check($z->get('/index.php')->status === 200, 'the new password works');
$pp = $t->get('/settings/password.php');
$r = $t->post('/settings/password.php', ['_csrf' => $pp->token(), 'current_password' => test_password(), 'new_password' => test_password('another'), 'new_password_confirm' => test_password('another')]);
T::check($pp->has('Change password') && $r->status === 422 && $r->has('The current password is not correct.'), 'a normal change asks for the CURRENT password ("The current password is not correct.")');

// ------------------------------------------------------------------------------------------------------------
T::section('A8 idle logout after the limit from Settings');
$i = $login('owner', test_password('new'));
T::check($lastClick($i, 29 * 60) && $i->get('/index.php')->status === 200, 'last click 29 minutes ago (limit 30): still logged in');
T::check($lastClick($i, 31 * 60), 'last click 31 minutes ago ...');
$r = $i->get('/index.php');
T::check($r->status === 303 && $r->location() === "$PATH/login.php" && $i->get('/login.php')->has('You were logged out after 30 minutes without activity.'),
    '... logged out on the next click, with the reason', "$r->status {$r->location()}");

// ------------------------------------------------------------------------------------------------------------
T::section('A9 CSRF: a POST without the session\'s token, or from another site, is refused and changes nothing');
$tok = $t->get('/settings/index.php')->token();
$otherTok = $z->get('/settings/index.php')->token();
$nameBefore = $setting('business_name');
$fields = ['section' => 'business', 'business_name' => 'CHANGED BY CSRF', 'business_address' => '', 'business_contact' => ''];
$attacks = [
    'no token' => [[], []],
    'empty token' => [['_csrf' => ''], []],
    'wrong token' => [['_csrf' => str_repeat('0', 64)], []],
    'token as a list' => [['_csrf' => [$tok]], []],
    'token of another login (session)' => [['_csrf' => $otherTok], []],
    'right token, sent from another site (Origin)' => [['_csrf' => $tok], ['Origin: http://evil.example']],
    'right token, Origin "null" (sandboxed page)' => [['_csrf' => $tok], ['Origin: null']],
    'right token, browser says cross-site (Sec-Fetch-Site)' => [['_csrf' => $tok], ['Sec-Fetch-Site: cross-site']],
    'right token, browser says same-site but another origin' => [['_csrf' => $tok], ['Sec-Fetch-Site: same-site']],
];
foreach ($attacks as $what => [$extra, $headers]) {
    $r = $t->post('/settings/index.php', $extra + $fields, $headers);
    $csrfRefusals++;
    T::check($r->status === 403 && $r->has('This form has expired') && $r->has('Nothing was changed.') && $setting('business_name') === $nameBefore, "$what: 403, nothing changed", (string) $r->status);
}
$r = $t->post('/logout.php', []);
$csrfRefusals++;
T::check($r->status === 403 && $t->get('/index.php')->status === 200, 'logout without the token: refused, still logged in');
$r = $t->post('/theme.php', ['theme' => 'light']);
$csrfRefusals++;
T::check($r->status === 403 && $q('SELECT theme FROM users') === 'dark', 'theme switch without the token: refused');
$r = $t->post('/settings/index.php', ['_csrf' => $tok] + ['business_name' => 'RENCILLE Repair Shop'] + $fields, ["Origin: $ORIGIN", 'Sec-Fetch-Site: same-origin']);
T::check($r->status === 303 && $setting('business_name') === 'RENCILLE Repair Shop', 'the right token from this system (same origin): saved');

// ------------------------------------------------------------------------------------------------------------
T::section('W3 settings: every tab, server-side checks, saved values');
foreach (['business' => 'Business name', 'inventory' => 'Default low-stock level', 'security' => 'idle minutes', 'backup' => 'back up after'] as $tab => $label) {
    $r = $t->get("/settings/index.php?tab=$tab");
    T::check($r->status === 200 && $r->has($label) && $r->has("class=\"nav-link active\" href=\"$PATH/settings/index.php?tab=$tab\" aria-current=\"page\""),
        "tab $tab: 200, its field and the active tab marked", (string) $r->status);
}
T::check(str_contains($t->get('/settings/index.php?tab=../../etc')->body, 'Business name'), 'an unknown tab shows the first tab');
$tok = $t->get('/settings/index.php?tab=security')->token();
$r = $t->post('/settings/index.php', ['_csrf' => $tok, 'section' => 'security', 'session_idle_minutes' => '4']);
T::check($r->status === 422 && $r->has('must be a whole number from 5 to 240') && $r->has('value="4"') && $r->has('aria-invalid="true"') && $setting('session_idle_minutes') === '30',
    'idle minutes 4: 422, the message, the typed value kept and marked, nothing saved', (string) $r->status);
$r = $t->post('/settings/index.php', ['_csrf' => $tok, 'section' => 'security', 'session_idle_minutes' => '10']);
T::check($r->status === 303 && $r->location() === "$PATH/settings/index.php?tab=security" && $setting('session_idle_minutes') === '10' && $t->get('/settings/index.php?tab=security')->has('Settings saved.'),
    'idle minutes 10: saved, "Settings saved."');
T::check($lastClick($i = $login('owner', test_password('new')), 11 * 60) && $i->get('/index.php')->status === 303, 'the new limit applies at once: 11 idle minutes now log out');
foreach ([['inventory', 'low_stock_default', 'abc', '5'], ['inventory', 'low_stock_default', '-1', '5'], ['backup', 'backup_reminder_days', '0', '7'], ['backup', 'backup_reminder_days', '366', '7']] as [$sec, $key, $bad, $keep]) {
    $r = $t->post('/settings/index.php', ['_csrf' => $tok, 'section' => $sec, $key => $bad]);
    T::check($r->status === 422 && $setting($key) === $keep, "$key = '$bad': refused", (string) $r->status);
}
$r = $t->post('/settings/index.php', ['_csrf' => $tok, 'section' => 'backup', 'backup_reminder_days' => '14']);
T::check($r->status === 303 && $setting('backup_reminder_days') === '14', 'backup reminder 14 days: saved');
$r = $t->post('/settings/index.php', ['_csrf' => $tok, 'section' => 'business', 'business_name' => '', 'business_address' => str_repeat('x', 256), 'business_contact' => '']);
T::check($r->status === 422 && $r->has('Business name is required.') && $r->has('Address must be at most 255 characters.'), 'empty business name, 256-character address: refused');
$r = $t->post('/settings/index.php', ['_csrf' => $tok, 'section' => 'business', 'business_name' => '<script>alert(1)</script> Repair', 'business_address' => 'Brgy. San Isidro', 'business_contact' => '0917 123 4567']);
$d = $t->get('/index.php');
T::check($r->status === 303 && $d->has('&lt;script&gt;alert(1)&lt;/script&gt; Repair') && !$d->has('<script>alert(1)'), 'A12: business name with <script> saved and shown on the dashboard as text');
$r = $t->post('/settings/index.php', ['_csrf' => $tok, 'section' => 'nonsense', 'x' => '1']);
T::check($r->status === 303 && $t->get('/settings/index.php')->has('Unknown settings section. Nothing was saved.'), 'an unknown section: "Nothing was saved."');
$t->post('/settings/index.php', ['_csrf' => $tok, 'section' => 'business', 'business_name' => 'RENCILLE COMPUTER AND CELLPHONE REPAIR', 'business_address' => '', 'business_contact' => '']);

// ------------------------------------------------------------------------------------------------------------
T::section('W4 my account: name and username, the current password required');
$ap = $t->get('/settings/account.php');
$tok = $ap->token();
$r = $t->post('/settings/account.php', ['_csrf' => $tok, 'full_name' => 'Ren Owner', 'username' => 'ren.owner', 'current_password' => test_password('wrong 1')]);
T::check($r->status === 422 && $r->has('The current password is not correct.') && $q('SELECT username FROM users') === 'owner', 'wrong current password: refused');
$r = $t->post('/settings/account.php', ['_csrf' => $tok, 'full_name' => 'Ren Owner', 'username' => 'ren owner!', 'current_password' => test_password('new')]);
T::check($r->status === 422 && $r->has('Username may contain only letters'), 'invalid username: refused');
$r = $t->post('/settings/account.php', ['_csrf' => $tok, 'full_name' => 'Ren Owner', 'username' => 'ren.owner', 'current_password' => test_password('new')]);
T::check($r->status === 303 && $q('SELECT username FROM users') === 'ren.owner' && $q('SELECT full_name FROM users') === 'Ren Owner' && $t->get('/index.php')->has('Ren Owner'),
    'saved; the top bar shows the new name');
T::check($login('ren.owner', test_password('new'))->get('/index.php')->status === 200, 'logging in with the new username works');

// ------------------------------------------------------------------------------------------------------------
T::section('W5 dark and light mode: saved on the account and in a cookie, so the login page matches');
T::check($t->get('/index.php')->theme() === 'dark', 'dark by default');
$tok = $t->get('/index.php')->token();
$r = $t->post('/theme.php', ['_csrf' => $tok, 'theme' => 'light'], ['Accept: application/json']);
$tc = (string) $r->setCookie('rencille_theme');
T::check($r->status === 200 && $r->body === '{"theme":"light"}' && str_contains((string) $r->header('content-type'), 'application/json'), 'the switch (as app.js sends it): JSON {"theme":"light"}', "$r->status $r->body");
T::check(str_starts_with($tc, 'rencille_theme=light;') && str_contains($tc, 'HttpOnly') && str_contains($tc, 'SameSite=Strict') && str_contains($tc, "path=$PATH/") && preg_match('/expires=/i', $tc) === 1,
    'theme cookie: lasts a year, HttpOnly, SameSite=Strict, this system only', $tc);
T::check($q('SELECT theme FROM users') === 'light' && $t->get('/index.php')->theme() === 'light', 'saved on the account; pages are light');
$t->post('/logout.php', ['_csrf' => $t->get('/index.php')->token()]);
T::check($t->get('/login.php')->theme() === 'light', 'after logout the login page is light too (cookie)');
T::check((new Client($BASE))->get('/login.php')->theme() === 'dark', 'a browser without the cookie sees dark');
$l = $login('ren.owner', test_password('new'));
T::check($l->get('/index.php')->theme() === 'light', 'another browser, after logging in: light (the account\'s choice wins)');
$tok = $l->get('/index.php')->token();
$r = $l->post('/theme.php', ['_csrf' => $tok, 'theme' => 'purple', 'return' => "$PATH/settings/index.php?tab=backup"]);
T::check($r->status === 303 && $r->location() === "$PATH/settings/index.php?tab=backup" && $q('SELECT theme FROM users') === 'dark', 'without JavaScript: back to the same page; an unknown theme means dark');
foreach (['https://evil.example/', '//evil.example/x', "$PATH/../phpmyadmin/", '/elsewhere/'] as $ret) {
    $r = $l->post('/theme.php', ['_csrf' => $tok, 'theme' => 'dark', 'return' => $ret]);
    T::check($r->status === 303 && $r->location() === "$PATH/index.php", "return address $ret: refused (dashboard instead)", $r->location());
}
$r = $l->post('/theme.php', ['theme' => 'light'], ['Accept: application/json', "X-CSRF-Token: $tok"]);
T::check($r->status === 200 && $q('SELECT theme FROM users') === 'light', 'the token may also come in the X-CSRF-Token header');
T::check($l->get('/theme.php')->status === 303, 'GET theme.php changes nothing (redirect)');

// ------------------------------------------------------------------------------------------------------------
T::section('A11 private files and folders are refused by the web server');
foreach (['/app/config.php', '/app/config.example.php', '/app/bootstrap.php', '/app/Core/Auth.php', '/app/Services/UserService.php', '/app/Views/layout.php',
          '/storage/backups/', '/storage/sessions/', '/storage/logs/', '/storage/test-db/rencille_test.php', '/database/schema.sql',
          '/tools/reset-password.php', '/tools/reset-password.bat', '/tests/web-test.php', '/docs/PLAN.md', '/README.md'] as $p) {
    $r = $l->get($p);
    T::check($r->status === 403, "$p: 403", (string) $r->status);
}
T::check($l->get('/no-such-page.php')->status === 404, 'an unknown page: 404');

// ------------------------------------------------------------------------------------------------------------
T::section('W6 nothing else: no PHP errors, no files outside the test folder');
T::check($PHP_ERRORS_IN_PAGES === [], 'no PHP warning or error appeared in any page', implode(', ', array_unique($PHP_ERRORS_IN_PAGES)));
$log = is_file("$TDIR/php-errors.log") ? (string) file_get_contents("$TDIR/php-errors.log") : '';
$entries = preg_split('/\R(?=\[)/', trim($log), -1, PREG_SPLIT_NO_EMPTY);
$others = array_values(array_filter($entries, static fn(string $l): bool => !str_contains($l, 'RENCILLE: refused a POST without a valid CSRF token')));
T::check($others === [], "the test web server's PHP error log has nothing but the refused CSRF posts", substr(implode("\n", $others), 0, 1500));
T::check(count($entries) === $csrfRefusals, "each refused CSRF post was logged ($csrfRefusals)", (string) count($entries));
T::check(scandir("$PROJECT/storage/sessions") === $sessionsBefore, 'storage/sessions unchanged (test sessions live in the test folder)');
T::check(count(glob("$TDIR/sessions/sess_*")) > 0, 'the test sessions were written to the test folder');

T::done();
