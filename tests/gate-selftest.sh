#!/usr/bin/env bash
# Self-test of the Phase 2 gate (tests/run-phase2.sh). Proves the gate's own pass/fail decisions:
#
#   Part 1 - a stubbed copy of the project (every suite replaced by a tiny script whose behaviour is
#            chosen by STUB_ACTION), run with a STAND-IN guard database instead of unrelated_guard_fixture:
#            guard absent before -> must stay absent; present before -> must stay unchanged;
#            created / modified / dropped during the run -> FAIL; an unrelated database changed -> FAIL;
#            a failing suite -> FAIL; a registered resource left after a (simulated) broken cleanup -> FAIL;
#            the default guard 'unrelated_guard_fixture' (absent on this server) -> absent before and after.
#   Part 2 - the REAL gate: a name collision on a database, an account or a credential file -> refused at
#            preflight, nothing deleted; and one complete real gate run with non-colliding decoys present
#            (names the old pattern cleanup would have deleted) -> PASS, decoys untouched.
#
# The self-test follows the same safety rule: it claims everything it creates in its own registry first,
# creates it through tests/test-run.php (which records each creation), and removes only what that
# registry proves it created. Its exit status is non-zero if a check fails OR its own cleanup leaves
# anything behind. Never creates or restores an 'unrelated_guard_fixture' database.
set -u
P="$(cd "$(dirname "$0")/.." && pwd)"
PHP=C:/xampp/php/php.exe
MYSQL=(C:/xampp/mysql/bin/mysql.exe -u root -N)
TMPD=$(cygpath -m "$($PHP -r 'echo sys_get_temp_dir();')")   # the temp folder PHP (and the registry rules) use
SR=$($PHP "$P/tests/test-run.php" new "$(cygpath -m "$P")/tests/results/selftests/$(date +%Y%m%d-%H%M%S)-$RANDOM" | tr -d '\r')
[ -f "$SR" ] || { echo "could not create the self-test registry"; exit 1; }
OUT=$(dirname "$SR")
echo "self-test registry: $SR"
pass=0; fail=0
ok()  { pass=$((pass+1)); echo "  ok    $*"; }
bad() { fail=$((fail+1)); echo "  FAIL  $*"; }
claim() { RENCILLE_TEST_REGISTRY="$SR" $PHP "$P/tests/test-run.php" claim "$@" > /dev/null || { echo "self-test: cannot claim $* (collision?) - stopping, nothing deleted"; exit 3; }; }
create() {   # create <create-dir|create-file|create-database|create-account> <name> [...]: new, and recorded in the self-test's registry
    local out; out=$(RENCILLE_TEST_REGISTRY="$SR" $PHP "$P/tests/test-run.php" "$@") || { echo "self-test: cannot $* - stopping, nothing deleted: $out"; exit 3; }
}
release() {   # release <type> <key> ...: only what the self-test's registry proves it created
    local out; out=$(RENCILLE_TEST_REGISTRY="$SR" $PHP "$P/tests/test-run.php" release "$@") || { bad "could not release $*: $out"; }
}
export SELFTEST_REGISTRY="$SR"   # the stub suite records the guard database it creates here
sql() { "${MYSQL[@]}" -e "$1"; }
finish() {   # removes what the self-test created; the self-test fails if anything of it is left
    local rc=$?
    RENCILLE_TEST_REGISTRY="$SR" $PHP "$P/tests/cleanup.php" > "$OUT/selftest-cleanup.out" 2>&1
    local crc=$?
    echo "self-test cleanup: $(grep -c '^removed:' "$OUT/selftest-cleanup.out") resource(s) it created removed, $(grep -o 'remaining=[0-9]*' "$OUT/selftest-cleanup.out")"
    grep -E "ERROR|REFUSED|OWNERSHIP|still exists" "$OUT/selftest-cleanup.out"
    RENCILLE_TEST_REGISTRY="$SR" $PHP "$P/tests/test-run.php" close > /dev/null
    if [ "$crc" -ne 0 ]; then echo "  FAIL  the self-test's own cleanup did not finish (exit $crc; see $OUT/selftest-cleanup.out)"; rc=1; fi
    exit "$rc"
}
trap finish EXIT

# gate <label> <expected exit> <output file> <must-contain> [env assignments...] -- runs a gate script
expect_gate() {
    local label=$1 want=$2 script=$3 needle=$4; shift 4
    local log="$OUT/$(printf '%s' "$label" | tr -c 'A-Za-z0-9' '_').out"
    env "$@" bash "$script" > "$log" 2>&1; local rc=$?
    if [ "$rc" -eq "$want" ] && grep -qF -- "$needle" "$log"; then ok "$label -> exit $rc, '$needle'"; else bad "$label -> exit $rc (wanted $want and '$needle'); see $log"; fi
}

# ------------------------------------------------------------------ Part 1: stubbed project copy
echo "== Part 1: gate decisions with stubbed suites"
COPY="$TMPD/rencille-test-selftest-$RANDOM$RANDOM"
create create-dir "$COPY"
mkdir -p "$COPY/tests"
cp -r "$P/app" "$P/database" "$P/tools" "$P/storage" "$P/.htaccess" "$COPY/"
cp "$P"/tests/*.php "$P"/tests/*.sh "$P"/tests/*.txt "$P"/tests/.htaccess "$COPY/tests/"
STUB_OK='<?php echo "PASSED 1  FAILED 0\n"; exit(0);'
for s in registry-test db-cases restore-proto mutations; do echo "$STUB_OK" > "$COPY/tests/$s.php"; done
printf '#!/usr/bin/env bash\necho "PASSED 1  FAILED 0"\n' > "$COPY/tests/http-test.sh"
echo '<?php exit(0);' > "$COPY/tools/install-db.php"
cat > "$COPY/tests/install-test.php" <<'PHP'
<?php
// Stub suite A: does what STUB_ACTION says to the STAND-IN guard database (never to unrelated_guard_fixture). Creates and
// removes only through the test-run registry (tests/lib.php): the guard database belongs to the self-test's
// registry (SELFTEST_REGISTRY), the leftover database to this gate run's own registry.
$a = getenv('STUB_ACTION') ?: 'none';
$g = getenv('RENCILLE_GUARD_DB') ?: 'unrelated_guard_fixture';
if ($a !== 'none' && $a !== 'fail' && $a !== 'leftover' && $a !== 'unrelated-modify' && !preg_match('/^rencille_test_guard$/', $g)) { echo "stub refuses to touch $g\n"; exit(1); }
require __DIR__ . '/lib.php';
$r = root_pdo();
$self = (string) getenv('SELFTEST_REGISTRY');
switch ($a) {
    case 'fail': echo "  FAIL  stub failure\nPASSED 0  FAILED 1\n"; exit(1);
    case 'guard-create': TestRun::createDatabase($r, $g, 'utf8mb4', 'utf8mb4_unicode_ci', [$self]); break;
    case 'guard-modify': $r->exec("INSERT INTO `$g`.t VALUES (99)"); break;
    case 'guard-drop': TestRun::release($r, [['database', $g]], $self); break;
    case 'unrelated-modify': $r->exec('INSERT INTO rencille_test_unrelated.t VALUES (99)'); break;
    case 'leftover': TestRun::createDatabase($r, 'rencille_test_leftover'); break;   // claimed and recorded by this gate run
}
echo "PASSED 1  FAILED 0\n";
exit(0);
PHP
GATE="$COPY/tests/run-phase2.sh"
claim database rencille_test_guard database rencille_test_unrelated
# rencille_test_leftover is created and recorded by a stubbed gate run in ITS OWN registry (the self-test
# never claims it, so it can never be asked to remove it); it must not exist beforehand
[ "$(sql "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='rencille_test_leftover'" | tr -d '\r')" = "0" ] \
    || { echo "self-test: database rencille_test_leftover already exists and is not the self-test's - stopping, nothing deleted"; exit 3; }

expect_gate "control, default guard unrelated_guard_fixture (absent on this server)" 0 "$GATE" "unrelated_guard_fixture: absent before and after the run (not created)"
expect_gate "guard absent before and after" 0 "$GATE" "rencille_test_guard: absent before and after the run" RENCILLE_GUARD_DB=rencille_test_guard
expect_gate "guard absent before, created during the run" 1 "$GATE" "rencille_test_guard: did not exist before the run, but exists now" RENCILLE_GUARD_DB=rencille_test_guard STUB_ACTION=guard-create
release database rencille_test_guard   # the stub recorded it in the self-test's registry
create create-database rencille_test_guard
sql "CREATE TABLE rencille_test_guard.t (id INT PRIMARY KEY); INSERT INTO rencille_test_guard.t VALUES (1)"
expect_gate "guard present before, unchanged" 0 "$GATE" "rencille_test_guard: present and unchanged" RENCILLE_GUARD_DB=rencille_test_guard
expect_gate "guard present before, modified during the run" 1 "$GATE" "rencille_test_guard: changed during the run" RENCILLE_GUARD_DB=rencille_test_guard STUB_ACTION=guard-modify
expect_gate "guard present before, dropped during the run" 1 "$GATE" "rencille_test_guard: existed before the run, but is gone now" RENCILLE_GUARD_DB=rencille_test_guard STUB_ACTION=guard-drop
create create-database rencille_test_unrelated
sql "CREATE TABLE rencille_test_unrelated.t (id INT PRIMARY KEY)"
expect_gate "an unrelated database changed during the run" 1 "$GATE" "database rencille_test_unrelated: changed" STUB_ACTION=unrelated-modify
expect_gate "a suite fails" 1 "$GATE" "GATE: FAIL" STUB_ACTION=fail
mv "$COPY/tests/cleanup.php" "$COPY/tests/cleanup.real.php"
cat > "$COPY/tests/cleanup.php" <<'PHP'
<?php
// Simulated broken cleanup: removes nothing. "--check" still runs the real check.
if (in_array('--check', $argv, true)) { require __DIR__ . '/cleanup.real.php'; }
echo "remaining=?\n";
exit(0);
PHP
expect_gate "a registered resource remains after a (broken) cleanup" 1 "$GATE" "resources created by this run still present after cleanup: 1" STUB_ACTION=leftover
LREG=$(grep -o 'run registry: .*' "$OUT/a_registered_resource_remains_after_a__broken__cleanup.out" | cut -d' ' -f3 | tr -d '\r')
mv "$COPY/tests/cleanup.real.php" "$COPY/tests/cleanup.php"
if $PHP "$COPY/tests/cleanup.php" "--registry=$LREG" | grep -q 'removed: database rencille_test_leftover' && [ "$(sql "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='rencille_test_leftover'" | tr -d '\r')" = "0" ]; then
    ok "the leftover is removed afterwards with that run's own registry and its project's cleanup.php (manual recovery path)"
else bad "could not remove the leftover with that run's registry ($LREG)"; fi

# ------------------------------------------------------------------ Part 2: the real gate
echo "== Part 2: the real gate"
REALGATE="$P/tests/run-phase2.sh"
create create-database rencille_test
sql "CREATE TABLE rencille_test.t (id INT PRIMARY KEY, note VARCHAR(40)); INSERT INTO rencille_test.t VALUES (1, 'someone else''s rencille_test')"
expect_gate "collision: database rencille_test already exists" 1 "$REALGATE" "preflight refused"
[ "$(sql "SELECT note FROM rencille_test.t WHERE id = 1" | tr -d '\r')" = "someone else's rencille_test" ] && ok "the colliding database and its data are untouched" || bad "the colliding database changed"
grep -q '^################ ' "$OUT/collision__database_rencille_test_already_exists.out" && bad "a suite ran despite the collision" || ok "no suite ran"
release database rencille_test   # created and recorded by this self-test

create create-account rencille_test_mut_maint@localhost
expect_gate "collision: account rencille_test_mut_maint@localhost already exists" 1 "$REALGATE" "account rencille_test_mut_maint@localhost"
[ "$(sql "SELECT COUNT(*) FROM mysql.user WHERE User='rencille_test_mut_maint'" | tr -d '\r')" = "1" ] && ok "the colliding account is untouched" || bad "the colliding account changed"
release account rencille_test_mut_maint@localhost   # created and recorded by this self-test

CRED="$(cygpath -m "$P")/storage/test-db/rencille_test.php"
create create-file "$CRED" "<?php // someone else's file"
H=$(sha1sum "$CRED" | cut -d' ' -f1)
expect_gate "collision: credential file storage/test-db/rencille_test.php already exists" 1 "$REALGATE" "file $CRED"
[ -f "$CRED" ] && [ "$(sha1sum "$CRED" | cut -d' ' -f1)" = "$H" ] && ok "the colliding file is untouched" || bad "the colliding file changed or vanished"
release file "$CRED"   # created and recorded by this self-test

# non-colliding decoys that the OLD pattern cleanup would have deleted, then a complete real gate run
KEEPDIR="$TMPD/rencille-test-keep-$RANDOM$RANDOM"
KEEPFILE="$(cygpath -m "$P")/storage/test-db/rencille_test_keep.php"
claim database rencille_test_keep account rencille_test_keep_app@localhost account rencille_test@% file "$KEEPFILE" dir "$KEEPDIR"
create create-database rencille_test_keep
sql "CREATE TABLE rencille_test_keep.t (id INT PRIMARY KEY, note VARCHAR(40)); INSERT INTO rencille_test_keep.t VALUES (1, 'keep me')"
create create-account rencille_test_keep_app@localhost
sql "GRANT SELECT ON rencille_test_keep.* TO 'rencille_test_keep_app'@'localhost'"
create create-account rencille_test@%
create create-file "$KEEPFILE" "<?php // keep me"
create create-dir "$KEEPDIR"
echo "keep me" > "$KEEPDIR/keep.txt"
decoys() {
    $PHP "$P/tests/server-guard.php" db-state rencille_test_keep
    sql "SHOW CREATE USER 'rencille_test_keep_app'@'localhost'; SHOW GRANTS FOR 'rencille_test_keep_app'@'localhost'; SHOW CREATE USER 'rencille_test'@'%'"
    sha1sum "$KEEPFILE" "$KEEPDIR/keep.txt"
}
BEFORE=$(decoys)
echo "   (complete real gate run with decoys present; takes a few minutes)"
expect_gate "complete real gate run with non-colliding decoys present" 0 "$REALGATE" "GATE: PASS"
[ "$(decoys)" = "$BEFORE" ] && ok "decoys untouched by the complete gate run (database + data, 2 accounts, file, folder)" || bad "decoys changed during the gate run"

echo
echo "PASSED $pass  FAILED $fail"
[ "$fail" -eq 0 ]
