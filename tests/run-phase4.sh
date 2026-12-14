#!/usr/bin/env bash
# Phase 4 test gate (inventory and categories). Same frame as the Phase 2 and Phase 3 gates (tests/run-phase3.sh):
#
#   0. new run registry; PREFLIGHT claims every fixed test name. A name collision stops the gate at once:
#      no suite runs, nothing is registered, nothing is deleted.
#   1. snapshot of the whole server (all other databases, all accounts and rights) and of $GUARD_DB
#   2. suites, each on a freshly installed test database (the real installer; only this run's resources):
#        I  the inventory and category services directly: B1-B8 (B3a-B3j), C1-C4, peso parsing, D4/D5 rules,
#           search/filters/sorting, simultaneous saves (tests/phase4-unit.php)
#        V  the inventory and category pages through a temporary web server in test mode: every form, its errors,
#           login and CSRF protection, escaping, the JSON endpoint, and page times with 10,000 items and
#           100,000 movements (tests/phase4-web.php via tests/phase3-web.sh)
#        B  the pages in a real browser (headless Chrome) at 360/768/1280/1920 px, dark and light: no sideways
#           scroll, no browser errors, contrast AA; the form's live profit, field toggles and similar-items
#           warning; screenshots (tests/phase4-browser.php)
#   3. final cleanup of this run's registered resources, then a check that none remain
#   4. the server is compared with the snapshot; $GUARD_DB must be unchanged (or still absent);
#      app/config.php, storage/sessions and the app's error log must be as before
#
# Exit status 0 ONLY if every suite passed and every check in steps 3-4 holds.
# PHASE4_SUITES="I V" runs only some suites while developing: that is reported as a DEV RUN, never as a gate pass.
# Needs MariaDB running. Output: tests/results/runs/<run>/ (registry, snapshot, one file per suite, screenshots/).
set -u
P="$(cd "$(dirname "$0")/.." && pwd)"
PHP=C:/xampp/php/php.exe
BIN=C:/xampp/mysql/bin
GUARD_DB="${RENCILLE_GUARD_DB:-unrelated_guard_fixture}"
SUITES="${PHASE4_SUITES:-I V B}"
cd "$P" || exit 1
unset RENCILLE_DB_NAME

"$BIN/mysqladmin.exe" -u root ping > /dev/null 2>&1 || { echo "MariaDB is not running."; echo "GATE: FAIL"; exit 1; }

file_state() { [ -e "$1" ] && stat -c '%s %Y' "$1" || echo "absent"; }
config_state() { [ -f app/config.php ] && sha1sum app/config.php | cut -d' ' -f1 || echo "no-config"; }
dir_state() { ls -A "$1" 2>/dev/null | tr '\n' ' '; }
httpd_count() { tasklist //FI "IMAGENAME eq httpd.exe" 2>/dev/null | grep -ci httpd; }
wants() { [[ " $SUITES " == *" $1 "* ]]; }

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
SESSIONS_BEFORE=$(dir_state storage/sessions)

# ---- 2. suites
install_fresh() {   # removes this run's resources, then installs rencille_test with the real installer
    $PHP tests/cleanup.php > /dev/null && $PHP tests/test-run.php install rencille_test > "$OUT/$1-install.out" 2>&1
}
run() {   # run <letter> <title> <command...>
    local letter=$1 title=$2; shift 2
    echo "################ $letter. $title"
    "$@" > "$OUT/$letter.out" 2>&1
    local rc=$?
    grep -E "^== |FAIL|ERROR|^PASSED|^screenshots:|^inactive|^timing" "$OUT/$letter.out"
    echo "($letter exit $rc; full output $OUT/$letter.out)"
    [ "$rc" -eq 0 ] || status=1
}

if wants I; then
    install_fresh I || { echo "I: install failed"; status=1; }
    run I "inventory and category services (B1-B8, B3a-B3j, C1-C4, pesos, search)" env RENCILLE_DB_NAME=rencille_test $PHP tests/phase4-unit.php
fi
if wants V; then
    install_fresh V || { echo "V: install failed"; status=1; }
    run V "inventory and category pages through a temporary web server" env RENCILLE_DB_NAME=rencille_test bash tests/phase3-web.sh tests/phase4-web.php
fi
if wants B; then
    install_fresh B || { echo "B: install failed"; status=1; }
    run B "inventory pages in a real browser: 4 widths x dark/light, live form checks, screenshots" env RENCILLE_DB_NAME=rencille_test RENCILLE_TEST_OUT="$OUT" bash tests/phase3-web.sh tests/phase4-browser.php
fi

# ---- 3. cleanup of this run's resources only, then verify
echo "################ gate"
$PHP tests/cleanup.php > "$OUT/cleanup.out" 2>&1
$PHP tests/cleanup.php --check > "$OUT/cleanup-check.out" 2>&1
CHECK_RC=$?
echo "resources created by this run still present after cleanup: $(grep -o 'remaining=[0-9]*' "$OUT/cleanup-check.out" | cut -d= -f2)"
[ "$CHECK_RC" -eq 0 ] || { grep -E "still exists|ERROR|REFUSED|OWNERSHIP|  - " "$OUT/cleanup-check.out" "$OUT/cleanup.out"; status=1; }
$PHP tests/test-run.php close > /dev/null || { echo "!!! could not close the run registry"; status=1; }

# ---- 4. nothing else changed
$PHP tests/server-guard.php compare-db "$GUARD_DB" "$GUARD_BEFORE" || status=1
$PHP tests/server-guard.php compare "$OUT/server-before.json" || status=1
if [ "$(config_state)" = "$CONFIG_BEFORE" ]; then echo "app/config.php: as before ($CONFIG_BEFORE)"; else echo "!!! app/config.php CHANGED"; status=1; fi
if [ "$(file_state storage/logs/php-errors.log)" = "$APPLOG_BEFORE" ]; then echo "app error log: untouched"; else echo "!!! storage/logs/php-errors.log CHANGED"; status=1; fi
if [ "$(dir_state storage/sessions)" = "$SESSIONS_BEFORE" ]; then echo "storage/sessions: as before"; else echo "!!! storage/sessions CHANGED"; status=1; fi
[ "$(httpd_count)" = "$HTTPD_BEFORE" ] || { echo "!!! the number of Apache processes changed (test Apache left running?)"; status=1; }
echo "screenshots: $(ls "$OUT/screenshots" 2>/dev/null | wc -l) in $OUT/screenshots"

if [ "$SUITES" != "I V B" ]; then
    if [ "$status" -eq 0 ]; then echo "DEV RUN (suites: $SUITES): PASS - not a gate result"; else echo "DEV RUN (suites: $SUITES): FAIL"; fi
    exit 2
fi
if [ "$status" -eq 0 ]; then echo "GATE: PASS"; else echo "GATE: FAIL"; fi
exit "$status"
