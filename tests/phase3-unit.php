<?php
declare(strict_types=1);

/*
 * Phase 3, suite U: the authentication, settings and dashboard classes, directly (no web server), on a
 * freshly installed test database, through the real daily-account connection (Database::app()).
 * Needs RENCILLE_DB_NAME=rencille_test (the runner installs it first). Creates no other resources.
 */

require __DIR__ . '/lib.php';

use App\Core\Csrf;
use App\Core\Database;
use App\Core\Money;
use App\Core\Validator;
use App\Core\Web;
use App\Services\AlreadySetUp;
use App\Services\DashboardService;
use App\Services\SettingsService;
use App\Services\UserService;

$DB = require_test_mode();
$root = root_pdo($DB);
$app = Database::app();
$users = new UserService($app);
$settings = new SettingsService($app);

T::section('U1 Money: pesos are formatted digit by digit (no floating point)');
foreach ([['0', '₱0.00'], ['1234.5', '₱1,234.50'], ['1234567.89', '₱1,234,567.89'], ['-20', "\u{2212}₱20.00"], ['999.995', '₱1,000.00'],
          ['0.004', '₱0.00'], ['-0.001', '₱0.00'], ['12345678901.25', '₱12,345,678,901.25'], [null, '₱0.00'], [7, '₱7.00']] as [$in, $want]) {
    T::check(Money::format($in) === $want, 'Money::format(' . var_export($in, true) . ") = $want", Money::format($in));
}
try {
    Money::format('12abc');
    T::check(false, 'Money::format refuses text that is not an amount');
} catch (InvalidArgumentException) {
    T::check(true, 'Money::format refuses text that is not an amount');
}

T::section('U2 Validator: server-side rules for every field');
$v = new Validator(['n' => '  Juan  ', 'e' => '', 'l' => str_repeat('a', 101), 'c' => "two\nlines", 'arr' => ['x'], 'bad' => "\xC3\x28"]);
T::check($v->text('n', 'Name', 1, 100) === 'Juan' && !$v->has('n'), 'text is trimmed');
$v->text('e', 'Name', 1, 100);
$v->text('l', 'Name', 1, 100);
$v->text('c', 'Name', 1, 100);
$v->text('arr', 'Name', 1, 100);
$v->text('bad', 'Name', 1, 100);
$v->text('missing', 'Name', 1, 100);
T::check($v->errors() === ['e' => 'Name is required.', 'l' => 'Name must be at most 100 characters.', 'c' => 'Name must be a single line of text.',
                           'arr' => 'Name is not valid text.', 'bad' => 'Name is not valid text.', 'missing' => 'Name is required.'],
    'empty, too long, multi-line, array, invalid UTF-8 and missing values are refused', json_encode($v->errors()));
foreach (['ab' => false, 'abc' => true, 'Owner.Rencille_1-2' => true, 'with space' => false, "o'reilly" => false, 'ñandu' => false, str_repeat('x', 51) => false] as $u => $ok) {
    $v = new Validator(['u' => $u]);
    $v->username('u');
    T::check($v->ok() === $ok, "username '" . (strlen($u) > 20 ? substr($u, 0, 8) . '...' : $u) . "' " . ($ok ? 'accepted' : 'refused'));
}
// pairs, not keys: PHP turns numeric string keys into integers
foreach ([[str_repeat('1', 7), false], [str_repeat('1', 8), true], [' spaces  ', true], [str_repeat('a', 72), true], [str_repeat('a', 73), false],
          [str_repeat('ñ', 36), true], [str_repeat('ñ', 37), false], ["abc\0defgh", false]] as [$p, $ok]) {
    $v = new Validator(['p' => $p]);
    $v->newPassword('p');
    T::check($v->ok() === $ok, 'new password of ' . mb_strlen($p) . ' characters / ' . strlen($p) . ' bytes ' . ($ok ? 'accepted' : 'refused'));
}
foreach ([['5', true], ['240', true], ['4', false], ['241', false], ['abc', false], ['5.5', false], ['-5', false], ['', false], [' 30 ', true]] as [$i, $ok]) {
    $v = new Validator(['i' => $i]);
    $v->int('i', 'Idle minutes', 5, 240);
    T::check($v->ok() === $ok, "whole number '$i' in 5..240 " . ($ok ? 'accepted' : 'refused'));
}

T::section('U3 first-run setup: one administrator, enforced by the database');
T::check(!$users->exists() && $users->admin() === null, 'a fresh installation has no administrator');
$admin = $users->create('Rencille Owner', 'owner', test_password());
T::check($admin['username'] === 'owner' && password_verify(test_password(), $admin['password_hash']) && str_starts_with($admin['password_hash'], '$2y$'),
    'create() stores a bcrypt hash, never the password', substr($admin['password_hash'], 0, 7));
try {
    $users->create('Someone Else', 'other', test_password('second'));
    T::check(false, 'a second create() is refused');
} catch (AlreadySetUp) {
    T::check((int) $root->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1, 'a second create() is refused (AlreadySetUp), still 1 administrator');
}
try {
    $app->exec("INSERT INTO users (username, full_name, password_hash) VALUES ('intruder', 'X', 'x')");
    T::check(false, 'the database refuses a second user row (A2, direct SQL)');
} catch (PDOException $e) {
    T::check((int) $e->errorInfo[1] === 1062, 'the database refuses a second user row (A2, direct SQL): duplicate singleton', $e->getMessage());
}

T::section('U4 password check: the same answer for a wrong username and a wrong password');
T::check(($users->checkPassword('owner', test_password())['id'] ?? null) === $admin['id'], 'right username and password: the administrator');
T::check($users->checkPassword('OWNER', test_password()) !== null, 'the username is not case-sensitive (database collation)');
T::check($users->checkPassword('owner', strtolower(test_password())) === null, 'the password is case-sensitive');
T::check($users->checkPassword('nobody', test_password()) === null && $users->checkPassword("' OR 1=1 --", 'x') === null, "unknown username and ' OR 1=1 -- : no match");
$t0 = hrtime(true);
$users->checkPassword('owner', test_password('wrong'));
$tWrong = (hrtime(true) - $t0) / 1e6;
$t0 = hrtime(true);
$users->checkPassword('nobody-at-all', test_password('wrong'));
$tUnknown = (hrtime(true) - $t0) / 1e6;
T::check($tUnknown > $tWrong * 0.5 && $tUnknown < $tWrong * 2, sprintf('an unknown username takes as long as a wrong password (a full bcrypt check): %.0f ms vs %.0f ms', $tUnknown, $tWrong));
$old = $root->query('SELECT password_hash FROM users')->fetchColumn();
$root->exec("UPDATE users SET password_hash = '" . password_hash(test_password(), PASSWORD_BCRYPT, ['cost' => 10]) . "'");
$users->checkPassword('owner', test_password());
$new = (string) $root->query('SELECT password_hash FROM users')->fetchColumn();
T::check(str_starts_with($new, '$2y$12$') && password_verify(test_password(), $new), 'an outdated hash (cost 10) is rehashed at login (password_needs_rehash)', substr($new, 0, 7));

T::section('U5 login throttling: 5 failures within 15 minutes lock logging in for 15 minutes');
// The account was created seconds ago, and failures before the last password change do not count:
// move that change back a day so the backdated failures below count.
$root->exec('UPDATE users SET password_changed_at = NOW() - INTERVAL 1 DAY');
$ip = '127.0.0.1';
$clear =static fn() => $root->exec('DELETE FROM login_attempts');
$fail = static function (int $minutesAgo, string $who = '127.0.0.1') use ($root): void {
    $st = $root->prepare('INSERT INTO login_attempts (username, ip_address, succeeded, attempted_at) VALUES (?, ?, 0, NOW() - INTERVAL ? SECOND)');
    $st->execute(['owner', $who, $minutesAgo * 60]);
};
$clear();
for ($i = 0; $i < 4; $i++) {
    $users->recordAttempt('owner', $ip, false);
}
T::check($users->lockedSeconds($ip) === 0, '4 failures: not locked');
$users->recordAttempt('owner', $ip, false);
$lock = $users->lockedSeconds($ip);
T::check($lock > 890 && $lock <= 900, "5th failure: locked for 15 minutes ($lock s)");
T::check($users->lockedSeconds('::1') === 0, 'another address is not locked');
$clear();
foreach ([28, 14, 13, 12, 11] as $m) {
    $fail($m);
}
T::check($users->lockedSeconds($ip) === 0, 'failures 28, 14, 13, 12, 11 minutes ago: the last 5 span 17 minutes -> not locked');
$clear();
foreach ([16, 15, 14, 13, 12] as $m) {
    $fail($m);
}
$lock = $users->lockedSeconds($ip);
T::check($lock > 170 && $lock <= 180, "5 failures 16..12 minutes ago: locked until 15 minutes after the last ($lock s left)");
$clear();
foreach ([30, 29, 28, 27, 16] as $m) {
    $fail($m);
}
T::check($users->lockedSeconds($ip) === 0, 'the lock ends 15 minutes after the last failure');
$clear();
foreach ([5, 4, 3, 2] as $m) {
    $fail($m);
}
$users->recordAttempt('owner', $ip, true);
$users->recordAttempt('owner', $ip, false);
T::check($users->lockedSeconds($ip) === 0, 'failures before a successful login do not count');
$clear();
foreach ([5, 4, 3, 2, 1] as $m) {
    $fail($m);
}
T::check($users->lockedSeconds($ip) > 0, 'locked before a password reset ...');
sleep(1);   // the reset's time must be after the failures' (whole seconds)
$temp = $users->resetToTemporary((int) $admin['id']);
T::check($users->lockedSeconds($ip) === 0, '... and not locked after it (failures before the reset do not count)');
$clear();
// Found in Phase 4: times have whole seconds, so a failure in the same second as a password change was not
// counted (the Phase 3 web test A5 failed once on a fast run). The order is now decided by the attempt number.
for ($i = 0; $i < 3; $i++) {
    $users->recordAttempt('owner', $ip, false);   // before the reset
}
$temp = $users->resetToTemporary((int) $admin['id']);
for ($i = 0; $i < 5; $i++) {
    $users->recordAttempt('owner', $ip, false);   // after it
}
$root->exec('UPDATE login_attempts SET attempted_at = (SELECT password_changed_at FROM users ORDER BY id LIMIT 1)');   // all in the reset's second
T::check($users->lockedSeconds($ip) > 0, 'the same second as a password reset: 5 failures recorded after it count (locked)');
$root->exec('DELETE FROM login_attempts ORDER BY id DESC LIMIT 2');
T::check($users->lockedSeconds($ip) === 0, 'the same second: 3 failures before the reset and 3 after it are 3, not 6 (not locked)');
$clear();

T::section('U6 password change and reset');
T::check(preg_match('/^[a-z2-9]{4}-[a-z2-9]{4}-[a-z2-9]{4}$/', $temp) === 1 && !preg_match('/[01ilo]/', $temp), "temporary password: 12 characters without look-alikes ($temp)");
T::check($users->checkPassword('owner', $temp) !== null && $users->checkPassword('owner', test_password()) === null, 'after a reset the temporary password works and the old one does not');
T::check($settings->get(SettingsService::PASSWORD_RESET_PENDING) === '1', 'a reset marks "must choose a new password"');
$before = $users->find((int) $admin['id']);
sleep(1);
$after = $users->changePassword((int) $admin['id'], test_password('new'));
T::check($users->checkPassword('owner', test_password('new')) !== null && $users->checkPassword('owner', $temp) === null, 'changePassword(): the new password works, the temporary one does not');
T::check($after['password_changed_at'] > $before['password_changed_at'] && $after['password_hash'] !== $before['password_hash'], 'password_changed_at and the hash change (other logins end, Auth)');
T::check((new SettingsService($app))->get(SettingsService::PASSWORD_RESET_PENDING) === '', 'changing the password clears the "must choose" mark');
$users->updateAccount((int) $admin['id'], 'Owner Two', 'owner2');
T::check(($users->find((int) $admin['id'])['username'] ?? '') === 'owner2', 'account details can be changed');
$users->updateAccount((int) $admin['id'], 'Rencille Owner', 'owner');
$users->setTheme((int) $admin['id'], 'light');
T::check(($users->find((int) $admin['id'])['theme'] ?? '') === 'light', 'the theme choice is saved on the account');
try {
    $users->setTheme((int) $admin['id'], 'purple');
    T::check(false, 'an unknown theme is refused by the database');
} catch (PDOException) {
    T::check(true, 'an unknown theme is refused by the database (strict mode, ENUM)');
}

T::section('U7 settings: each section is checked and saved all together');
[$vals, $errs] = $settings->validate('security', ['session_idle_minutes' => '4']);
T::check(isset($errs['session_idle_minutes']), 'idle minutes 4: refused');
[$vals, $errs] = $settings->validate('business', ['business_name' => '', 'business_address' => str_repeat('a', 256), 'business_contact' => '0917 123 4567']);
T::check(array_keys($errs) === ['business_name', 'business_address'], 'empty business name and a 256-character address: refused', json_encode($errs));
[$vals, $errs] = $settings->validate('business', ['business_name' => '  RENCILLE "Main" <Shop>  ', 'business_address' => 'Brgy. 1, Manila', 'business_contact' => '']);
T::check($errs === [] && $vals['business_name'] === 'RENCILLE "Main" <Shop>', 'valid business details accepted (trimmed; stored as typed, escaped only when shown)');
$settings->save($vals);
T::check((new SettingsService($app))->get('business_name') === 'RENCILLE "Main" <Shop>', 'saved and read back');
try {
    $settings->validate('nonsense', []);
    T::check(false, 'an unknown section is refused');
} catch (InvalidArgumentException) {
    T::check(true, 'an unknown section is refused');
}
[$vals, $errs] = $settings->validate('inventory', ['low_stock_default' => '3']);
$settings->save($vals);

T::section('U8 dashboard figures (hand-computed) with sample data as the daily account');
$d0 = (new DashboardService($app, new SettingsService($app)))->summary();
T::check($d0['items'] === 0 && $d0['capital'] === '0.00' && $d0['low_list'] === [] && $d0['movements'] === [] && $d0['backup'] !== null && $d0['backup']['days'] === null,
    'empty database: zeros, empty lists, "no backup yet" reminder', json_encode([$d0['items'], $d0['capital'], $d0['backup']]));
$uid = (int) $admin['id'];
$sub = (int) $app->query("SELECT s.id FROM subcategories s JOIN categories c ON c.id = s.category_id WHERE c.code = 'CP' ORDER BY s.id LIMIT 1")->fetchColumn();
$item = static function (string $code, string $name, string $cap, string $ret, int $qty, ?int $level, int $archived = 0) use ($app, $sub, $uid): int {
    $app->prepare('INSERT INTO inventory_items (item_code, name, name_key, identity_hash, subcategory_id, capital_price, retail_price, quantity, low_stock_level, is_archived, archived_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$code, $name, preg_replace('/[^a-z0-9]/', '', strtolower($name)), hash('sha256', $code), $sub, $cap, $ret, $qty, $level, $archived, $archived ? date('Y-m-d H:i:s') : null]);
    $id = (int) $app->lastInsertId();
    $app->prepare("INSERT INTO price_history (item_id, new_capital_price, new_retail_price, source, user_id) VALUES (?, ?, ?, 'initial', ?)")->execute([$id, $cap, $ret, $uid]);
    return $id;
};
$a = $item('CP-90001', 'iPhone 11 LCD', '1200.00', '1800.00', 0, null);
$b = $item('CP-90002', 'Samsung A12 Battery', '350.50', '600.00', 0, 2);
$c = $item('CP-90003', 'Charging port', '45.25', '120.00', 0, null);
$item('CP-90004', 'Archived thing', '999.00', '1999.00', 0, null, 1);
$move = static function (int $id, string $type, string $reason, int $chg, int $before, string $cost, ?string $price, string $date) use ($app, $uid): void {
    $app->prepare('INSERT INTO stock_movements (item_id, movement_type, reason, quantity_change, quantity_before, quantity_after, unit_cost, unit_price, movement_date, user_id)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$id, $type, $reason, $chg, $before, $before + $chg, $cost, $price, $date, $uid]);
    $app->prepare('UPDATE inventory_items SET quantity = ? WHERE id = ?')->execute([$before + $chg, $id]);
};
$today = date('Y-m-d');
$lastMonth = date('Y-m-d', strtotime(date('Y-m-01') . ' -1 day'));
$move($a, 'opening', 'initial_stock', 5, 0, '1200.00', null, $today);
$move($a, 'stock_out', 'sold', -2, 5, '1200.00', '1850.00', $today);
$move($a, 'stock_out', 'used_in_repair', -1, 3, '1200.00', '1800.00', $today);
$move($b, 'opening', 'initial_stock', 3, 0, '350.50', null, $today);
$move($b, 'stock_out', 'sold', -1, 3, '350.50', '600.00', $lastMonth);
$move($b, 'stock_out', 'defective', -1, 2, '350.50', null, $today);
$move($c, 'opening', 'initial_stock', 10, 0, '45.25', null, $today);
// now: A 2 units (level default 3 -> low), B 1 unit (own level 2 -> low), C 10 units (ok); archived ignored
$d = (new DashboardService($app, new SettingsService($app)))->summary();
// capital: 2*1200 + 1*350.50 + 10*45.25 = 2400 + 350.50 + 452.50 = 3203.00 ; retail: 2*1800 + 600 + 1200 = 5400.00
T::check($d['items'] === 3 && $d['units'] === 13, 'active items 3 and units 13 (archived item ignored)', json_encode([$d['items'], $d['units']]));
T::check($d['capital'] === '3203.00' && $d['retail'] === '5400.00' && $d['potential_profit'] === '2197.00', 'capital ₱3,203.00, retail ₱5,400.00, potential profit ₱2,197.00', json_encode([$d['capital'], $d['retail'], $d['potential_profit']]));
// this month's sold/used: (1850-1200)*2 + (1800-1200)*1 = 1300 + 600 = 1900.00 (last month's sale and the defective one do not count)
T::check($d['parts_profit_month'] === '1900.00' && $d['parts_units_month'] === 3, 'recorded parts profit this month ₱1,900.00 on 3 units (last month and "defective" excluded)', json_encode([$d['parts_profit_month'], $d['parts_units_month']]));
T::check($d['low'] === 2 && $d['out'] === 0 && array_column($d['low_list'], 'item_code') === ['CP-90002', 'CP-90001'], 'low stock: B (1 <= its level 2) and A (2 <= default 3), lowest first; C not low', json_encode(array_column($d['low_list'], 'item_code')));
$move($c, 'stock_out', 'lost', -10, 10, '45.25', null, $today);
$d = (new DashboardService($app, new SettingsService($app)))->summary();
T::check($d['out'] === 1 && $d['low'] === 2 && $d['low_list'][0]['item_code'] === 'CP-90003' && (new DashboardService($app, new SettingsService($app)))->alertCount() === 3,
    'C at 0: out of stock, listed first; the sidebar badge counts low + out = 3');
T::check(count($d['movements']) === 8 && $d['movements'][0]['reason'] === 'lost' && count($d['prices']) === 4, 'recent movements (newest first) and price changes');
$settings->set('last_backup_at', date('Y-m-d H:i:s', time() - 2 * 86400));
T::check((new DashboardService($app, new SettingsService($app)))->summary()['backup'] === null, 'a backup 2 days ago with a 7-day reminder: no banner');
$settings->set('last_backup_at', date('Y-m-d H:i:s', time() - 9 * 86400));
T::check(((new DashboardService($app, new SettingsService($app)))->summary()['backup']['days'] ?? null) === 9, 'a backup 9 days ago: banner "9 days ago"');

T::section('U9 CSRF check and safe return addresses');
$_SESSION = [];
$tok = Csrf::token();
T::check(strlen($tok) === 64 && Csrf::token() === $tok, 'a 64-character token per session, stable until renewed');
$try = static function (array $post, array $server = []) use ($tok): bool {
    $_POST = $post;
    foreach (['HTTP_SEC_FETCH_SITE', 'HTTP_ORIGIN', 'HTTP_X_CSRF_TOKEN', 'HTTP_HOST'] as $k) {
        unset($_SERVER[$k]);
    }
    $_SERVER = $server + $_SERVER;
    return Csrf::check();
};
T::check($try(['_csrf' => $tok]), 'the right token: accepted');
T::check(!$try([]) && !$try(['_csrf' => '']) && !$try(['_csrf' => strrev($tok)]) && !$try(['_csrf' => [$tok]]), 'no token, empty, wrong or array token: refused');
T::check($try(['_csrf' => $tok], ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_HOST' => 'localhost', 'HTTP_SEC_FETCH_SITE' => 'same-origin']), 'same-origin request: accepted');
T::check(!$try(['_csrf' => $tok], ['HTTP_ORIGIN' => 'http://evil.example', 'HTTP_HOST' => 'localhost']), 'right token from another origin: refused');
T::check(!$try(['_csrf' => $tok], ['HTTP_SEC_FETCH_SITE' => 'cross-site']), 'right token in a cross-site request: refused');
Csrf::renew();
T::check(!$try(['_csrf' => $tok]), 'after renew() (at login) the old token is refused');
$_POST = [];
foreach (['/rencille/settings/index.php?tab=security' => true, '/rencille/index.php' => true, 'https://evil.example/' => false, '//evil.example/x' => false,
          '/rencille//evil.example' => false, '/rencille/../phpmyadmin/' => false, '/rencille\\..\\x' => false, '/other/' => false, "/rencille/x\r\nLocation: y" => false] as $ret => $ok) {
    $got = Web::safeReturn($ret);
    T::check(($got === $ret) === $ok && ($ok || $got === '/rencille/index.php'), 'return address ' . json_encode($ret) . ($ok ? ' kept' : ' replaced by the dashboard'));
}

T::done();
