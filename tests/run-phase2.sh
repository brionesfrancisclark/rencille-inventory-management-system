#!/usr/bin/env bash
# Phase 2 test gate.
#
#   0. new run registry; PREFLIGHT claims every fixed test name. If any of them already exists (a name
#      collision), the gate stops at once: no suite runs, nothing is registered, nothing is deleted.
#   1. snapshot of the whole server (all other databases, all accounts and rights) and of $GUARD_DB
#   2. suites, each on a clean state made by removing only this run's registered resources:
#        R  test-safety rules (registry, collisions, cleanup) with decoys that must survive untouched
#        A  installer      B  approved database cases      C  restore prototype
#        D  mutation check E  web server rules
#   3. final cleanup of this run's registered resources, then a check that none remain
#   4. the server is compared with the snapshot; $GUARD_DB (default unrelated_guard_fixture) must be unchanged if it
#      existed before the run, and still absent if it did not
#
# Exit status 0 ONLY if every suite passed and every check in steps 3-4 holds (plus: app/config.php,
# the app's error log and, when no Apache was running, XAMPP's Apache logs are as before).
# Needs MariaDB running. Output: tests/results/runs/<run>/ (registry, snapshot, one file per suite).
set -u
P="$(cd "$(dirname "$0")/.." && pwd)"
PHP=C:/xampp/php/php.exe
BIN=C:/xampp/mysql/bin
GUARD_DB="${RENCILLE_GUARD_DB:-unrelated_guard_fixture}"   # a neutral name no project uses; overridable for gate self-tests
cd "$P" || exit 1
unset RENCILLE_DB_NAME

"$BIN/mysqladmin.exe" -u root ping > /dev/null 2>&1 || { echo "MariaDB is not running."; echo "GATE: FAIL"; exit 1; }

file_state() { [ -e "$1" ] && stat -c '%s %Y' "$1" || echo "absent"; }
config_state() { [ -f app/config.php ] && sha1sum app/config.php | cut -d' ' -f1 || echo "no-config"; }
httpd_count() { tasklist //FI "IMAGENAME eq httpd.exe" 2>/dev/null | grep -ci httpd; }

# ---- 0. registry and preflight
REG=$($PHP tests/test-run.php new | tr -d '\r')
[ -n "$REG" ] && [ -f "$REG" ] || { echo "could not create a run registry"; echo "GATE: FAIL"; exit 1; }
export RENCILLE_TEST_REGISTRY="$REG"
OUT=$(dirname "$REG")
echo "run registry: $REG"
if ! $PHP tests/test-run.php preflight; then
    echo "GATE: FAIL - preflight refused (see above). No suite was run; nothing was registered or deleted."
    exit 1
fi

# ---- 1. snapshots
status=0
HTTPD_BEFORE=$(httpd_count)
$PHP tests/server-guard.php snapshot "$OUT/server-before.json" || { echo "GATE: FAIL - could not snapshot the server"; exit 1; }
GUARD_BEFORE=$($PHP tests/server-guard.php db-state "$GUARD_DB" | tr -d '\r') || { echo "GATE: FAIL - could not read $GUARD_DB"; exit 1; }
echo "$GUARD_DB before the run: ${GUARD_BEFORE%% *}"
CONFIG_BEFORE=$(config_state)
APPLOG_BEFORE=$(file_state storage/logs/php-errors.log)
XLOGS_BEFORE="$(file_state C:/xampp/apache/logs/error.log) $(file_state C:/xampp/apache/logs/access.log)"

# ---- 2. suites
clean_run() { $PHP tests/cleanup.php > /dev/null; }
install_fresh() {   # remove this run's resources, then install a test database with the real installer (what it
                   # reports creating, and was absent before, is recorded as this run's - tests/test-run.php install)
    clean_run && $PHP tests/test-run.php install rencille_test > "$OUT/$1-install.out" 2>&1
}
run() {   # run <letter> <title> <command...>
    local letter=$1 title=$2; shift 2
    echo "################ $letter. $title"
    "$@" > "$OUT/$letter.out" 2>&1
    local rc=$?
    grep -E "^== |FAIL|NOT REFUSED|UNEXPECTED|MISSED|REFUSED|COLLISION|^PASSED|caught:" "$OUT/$letter.out"
    echo "($letter exit $rc; full output $OUT/$letter.out)"
    [ "$rc" -eq 0 ] || status=1
}

run R "test-safety rules (registry, collisions, cleanup)" $PHP tests/registry-test.php
clean_run
run A "installer" $PHP tests/install-test.php
install_fresh B || { echo "B: install failed"; status=1; }
run B "approved database cases on the installed test database" env RENCILLE_DB_NAME=rencille_test $PHP tests/db-cases.php
install_fresh C || { echo "C: install failed"; status=1; }
run C "restore prototype on the installed test database" env RENCILLE_DB_NAME=rencille_test $PHP tests/restore-proto.php
clean_run
run D "mutation check (real installer and classes)" $PHP tests/mutations.php
install_fresh E || { echo "E: install failed"; status=1; }
run E "web server rules" bash tests/http-test.sh

# ---- 3. cleanup of this run's resources only, then verify
echo "################ gate"
$PHP tests/cleanup.php > "$OUT/cleanup.out" 2>&1
$PHP tests/cleanup.php --check > "$OUT/cleanup-check.out" 2>&1
CHECK_RC=$?
echo "resources created by this run still present after cleanup: $(grep -o 'remaining=[0-9]*' "$OUT/cleanup-check.out" | cut -d= -f2)"
[ "$CHECK_RC" -eq 0 ] || { grep -E "still exists|ERROR|REFUSED|OWNERSHIP|  - " "$OUT/cleanup-check.out" "$OUT/cleanup.out"; status=1; }
# seal the run: its registry then claims and records nothing more
$PHP tests/test-run.php close > /dev/null || { echo "!!! could not close the run registry"; status=1; }

# ---- 4. nothing else changed
$PHP tests/server-guard.php compare-db "$GUARD_DB" "$GUARD_BEFORE" || status=1
$PHP tests/server-guard.php compare "$OUT/server-before.json" || status=1
if [ "$(config_state)" = "$CONFIG_BEFORE" ]; then echo "app/config.php: as before ($CONFIG_BEFORE)"; else echo "!!! app/config.php CHANGED"; status=1; fi
if [ "$(file_state storage/logs/php-errors.log)" = "$APPLOG_BEFORE" ]; then echo "app error log: untouched"; else echo "!!! storage/logs/php-errors.log CHANGED"; status=1; fi
if [ "$HTTPD_BEFORE" -eq 0 ]; then
    if [ "$(file_state C:/xampp/apache/logs/error.log) $(file_state C:/xampp/apache/logs/access.log)" = "$XLOGS_BEFORE" ]; then echo "XAMPP Apache logs: untouched"; else echo "!!! XAMPP Apache logs CHANGED"; status=1; fi
else
    echo "XAMPP Apache logs: not compared (the owner's Apache is running and may write to them; the test Apache logs to a temporary folder)"
fi
[ "$(httpd_count)" = "$HTTPD_BEFORE" ] || { echo "!!! the number of Apache processes changed (test Apache left running?)"; status=1; }

if [ "$status" -eq 0 ]; then echo "GATE: PASS"; else echo "GATE: FAIL"; fi
exit "$status"
