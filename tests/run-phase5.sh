#!/usr/bin/env bash
# Phase 5 test gate (cellphone compatibility). Same frame as the Phase 2 and Phase 3 gates (tests/run-phase3.sh):
#
#   0. new run registry; PREFLIGHT claims every fixed test name. A name collision stops the gate at once:
#      no suite runs, nothing is registered, nothing is deleted.
#   1. snapshot of the whole server (all other databases, all accounts and rights) and of $GUARD_DB
#   2. suites, each on a freshly installed test database (the real installer; only this run's resources):
#        P  the compatibility service directly: checklist D1-D9, brands and models (decisions D8, D9), links (many-to-many, notes,
#           duplicates refused, also two at the same moment), specifications and archived items refused, the
#           "not registered" suggestions and that nothing is ever linked automatically, deletes with the
#           confirmed list, Phase 4 protections with real links (tests/phase5-unit.php, helper phase5-race.php)
#        Q  the compatibility pages through a temporary web server in test mode: every form and confirmation
#           page, errors, login and CSRF protection, escaping, bad parameters, the JSON endpoint, page times with
#           about 2,000 models and 40,000 links (tests/phase5-web.php via tests/phase3-web.sh)
#        X  the pages in a real browser (headless Chrome) at 360/768/1280/1920 px, dark and light: no sideways
#           scroll, no browser errors, contrast AA; search while typing, ticking several models, "New brand…";
#           screenshots (tests/phase5-browser.php)
#      Phase 5 corrections (independent audit F-01 to F-04): P19-P21, Q17 and X8 are their regression tests.
#   3. final cleanup of this run's registered resources, then a check that none remain
#   4. the server is compared with the snapshot; $GUARD_DB must be unchanged (or still absent);
#      app/config.php, storage/sessions and the app's error log must be as before
#
# Exit status 0 ONLY if every suite passed and every check in steps 3-4 holds.
# PHASE5_SUITES="P Q" runs only some suites while developing: that is reported as a DEV RUN, never as a gate pass.
# Needs MariaDB running. Output: tests/results/runs/<run>/ (registry, snapshot, one file per suite, screenshots/).
set -u
P="$(cd "$(dirname "$0")/.." && pwd)"
PHP=C:/xampp/php/php.exe
BIN=C:/xampp/mysql/bin
GUARD_DB="${RENCILLE_GUARD_DB:-unrelated_guard_fixture}"
SUITES="${PHASE5_SUITES:-P Q X}"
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

if wants P; then
    install_fresh P || { echo "P: install failed"; status=1; }
    run P "compatibility service (D1-D9, never assumed, simultaneous saves)" env RENCILLE_DB_NAME=rencille_test $PHP tests/phase5-unit.php
fi
if wants Q; then
    install_fresh Q || { echo "Q: install failed"; status=1; }
    run Q "compatibility pages through a temporary web server" env RENCILLE_DB_NAME=rencille_test bash tests/phase3-web.sh tests/phase5-web.php
fi
if wants X; then
    install_fresh X || { echo "X: install failed"; status=1; }
    run X "compatibility pages in a real browser: 4 widths x dark/light, live search, screenshots" env RENCILLE_DB_NAME=rencille_test RENCILLE_TEST_OUT="$OUT" bash tests/phase3-web.sh tests/phase5-browser.php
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

if [ "$SUITES" != "P Q X" ]; then
    if [ "$status" -eq 0 ]; then echo "DEV RUN (suites: $SUITES): PASS - not a gate result"; else echo "DEV RUN (suites: $SUITES): FAIL"; fi
    exit 2
fi
if [ "$status" -eq 0 ]; then echo "GATE: PASS"; else echo "GATE: FAIL"; fi
exit "$status"
