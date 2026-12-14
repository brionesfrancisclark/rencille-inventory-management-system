#!/usr/bin/env bash
# Phase 7 test gate (stock management and history). Same frame as the Phase 2-6 gates (tests/run-phase6.sh):
#
#   0. new run registry; PREFLIGHT claims every fixed test name. A name collision stops the gate at once:
#      no suite runs, nothing is registered, nothing is deleted.
#   1. snapshot of the whole server (all other databases, all accounts and rights) and of $GUARD_DB
#   2. suites, each on a freshly installed test database (the real installer; only this run's resources):
#        S  stock through the services directly: checklists F1-F11 and G1-G5 against hand-computed values, the weighted
#           average of D2 (exact, also at the largest amounts), the price charged and parts profit of D3, Adjust (stale
#           forms, no change), form checks, archived and missing items, one-time tokens, two stock-outs of the last unit
#           at the same moment, the movement history and its filters, quantity = sum of movements for every item, one
#           gatekeeper for stock and prices (tests/phase7-unit.php, helper phase7-race.php)
#        J  the stock pages through a temporary web server in test mode: Stock In / Out / Adjust with their previews,
#           confirmation steps, errors and double submits, two tabs saving the last unit, Movement History, Alerts, the
#           sidebar badge, dashboard and item pages, login and CSRF protection, escaping, bad parameters, printing, page
#           and query times with 10,000 items and 100,000 movements (tests/phase7-web.php via tests/phase3-web.sh)
#        Z  the pages in a real browser (headless Chrome) at 360/768/1280/1920 px, dark and light: no sideways scroll,
#           no browser errors, contrast AA; the item type-ahead, the live previews while typing, saving, the print
#           layout; screenshots (tests/phase7-browser.php)
#   3. final cleanup of this run's registered resources, then a check that none remain
#   4. the server is compared with the snapshot; $GUARD_DB must be unchanged (or still absent);
#      app/config.php, storage/sessions and the app's error log must be as before
#
# Exit status 0 ONLY if every suite passed and every check in steps 3-4 holds.
# PHASE7_SUITES="S J" runs only some suites while developing: that is reported as a DEV RUN, never as a gate pass.
# Needs MariaDB running. Output: tests/results/runs/<run>/ (registry, snapshot, one file per suite, screenshots/).
set -u
P="$(cd "$(dirname "$0")/.." && pwd)"
PHP=C:/xampp/php/php.exe
BIN=C:/xampp/mysql/bin
GUARD_DB="${RENCILLE_GUARD_DB:-unrelated_guard_fixture}"
SUITES="${PHASE7_SUITES:-S J Z}"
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

if wants S; then
    install_fresh S || { echo "S: install failed"; status=1; }
    run S "stock services (F1-F11, G1-G5, weighted average, tokens, simultaneous stock-outs)" env RENCILLE_DB_NAME=rencille_test $PHP tests/phase7-unit.php
fi
if wants J; then
    install_fresh J || { echo "J: install failed"; status=1; }
    run J "stock pages through a temporary web server" env RENCILLE_DB_NAME=rencille_test bash tests/phase3-web.sh tests/phase7-web.php
fi
if wants Z; then
    install_fresh Z || { echo "Z: install failed"; status=1; }
    run Z "stock pages in a real browser: 4 widths x dark/light, type-ahead, live previews, print layout, screenshots" env RENCILLE_DB_NAME=rencille_test RENCILLE_TEST_OUT="$OUT" bash tests/phase3-web.sh tests/phase7-browser.php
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

if [ "$SUITES" != "S J Z" ]; then
    if [ "$status" -eq 0 ]; then echo "DEV RUN (suites: $SUITES): PASS - not a gate result"; else echo "DEV RUN (suites: $SUITES): FAIL"; fi
    exit 2
fi
if [ "$status" -eq 0 ]; then echo "GATE: PASS"; else echo "GATE: FAIL"; fi
exit "$status"
