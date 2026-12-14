#!/usr/bin/env bash
# Phase 3: runs a PHP test script (tests/web-test.php, tests/browser-test.php) against a TEMPORARY Apache
# from XAMPP on 127.0.0.1:8099 in TEST MODE:
#   - every request uses the test database named by RENCILLE_DB_NAME (its own accounts, never app/config.php),
#     except requests with the header "X-Rencille-Normal-Mode: 1" (to see the "not set up yet" page);
#   - sessions and the app's PHP error log go to a temporary folder of this test run (RENCILLE_TEST_DIR),
#     never to storage/ (app/Core/Web.php refuses test mode without that folder);
#   - Apache's config copy, logs and pid file are in that folder too; XAMPP's logs and port 80 are untouched.
# The folder is created as a resource of this test run and removed with everything in it at the end.
# Usage: RENCILLE_DB_NAME=rencille_test bash tests/phase3-web.sh tests/web-test.php
set -u
P="$(cd "$(dirname "$0")/.." && pwd)"
PW="$(cygpath -m "$P")"   # the same folder as C:/... for Apache
PHP=C:/xampp/php/php.exe
RUN=("$PHP" "$P/tests/test-run.php")   # creates and removes ONLY what this test run can prove it created (tests/lib.php)
PORT=8099
SCRIPT="${1:?usage: phase3-web.sh <test script.php>}"
DB="${RENCILLE_DB_NAME:?set RENCILLE_DB_NAME to the installed test database}"
[[ "$DB" =~ ^rencille_test(_[a-z0-9]{1,12})?$ ]] || { echo "RENCILLE_DB_NAME must be a rencille_test database"; exit 1; }
TDIR_CREATED=0
WTMP="$(cygpath -m "$($PHP -r 'echo sys_get_temp_dir();')")/rencille-test-web-$RANDOM$RANDOM"
"${RUN[@]}" create-dir "$WTMP" > /dev/null || { echo "REFUSED: could not create the temporary folder $WTMP as a new folder of this test run"; exit 3; }
TDIR_CREATED=1
TDIR=$(cygpath -u "$WTMP")
mkdir "$TDIR/sessions" || exit 1
cleanup() {
    local rc=$? pid out i
    if [ -f "$TDIR/httpd.pid" ]; then
        pid=$(tr -d '\r\n ' < "$TDIR/httpd.pid")
        taskkill //PID "$pid" //T //F > /dev/null 2>&1   # only the test Apache started below (its pid file), and its child
        for i in $(seq 1 20); do tasklist //FI "PID eq $pid" 2>/dev/null | grep -q " $pid " || break; timeout 0.25 tail -f /dev/null 2>/dev/null; done
    fi
    if [ "$TDIR_CREATED" = "1" ]; then out=$("${RUN[@]}" release dir "$WTMP") || { echo "!!! FAIL the temporary folder was not removed: $out"; rc=1; }; fi
    exit "$rc"
}
trap cleanup EXIT

if netstat -ano | grep "LISTENING" | grep -q ":$PORT "; then
    echo "port $PORT is in use; cannot run the web test"; exit 1
fi
sed -e "s#^Listen 80\$#Listen 127.0.0.1:$PORT#" \
    -e "s#^ServerName localhost:80\$#ServerName localhost:$PORT#" \
    -e "s#^Include conf/extra/httpd-ssl.conf#\# (ssl disabled for the test) &#" \
    -e "s#^ErrorLog \"logs/error.log\"#ErrorLog \"$WTMP/error.log\"#" \
    -e "s#^    CustomLog \"logs/access.log\" combined#    CustomLog \"$WTMP/access.log\" combined#" \
    C:/xampp/apache/conf/httpd.conf > "$TDIR/httpd.conf"
cat >> "$TDIR/httpd.conf" <<EOF

PidFile "$WTMP/httpd.pid"
# RENCILLE Phase 3 test mode (see tests/phase3-web.sh)
SetEnvIf Request_URI "." RENCILLE_DB_NAME=$DB
SetEnvIf X-Rencille-Normal-Mode "^1\$" !RENCILLE_DB_NAME
SetEnv RENCILLE_TEST_DIR "$WTMP"
# /rencille is the project this script belongs to (Phase 5 corrections): for the installed project that is the same folder
# XAMPP serves anyway; for a copy elsewhere (e.g. a review copy) the test server uses the copy, never the installed project.
# The same options as XAMPP's htdocs, so the project's own .htaccess files decide what is refused, as on the real server.
Alias /rencille "$PW"
<Directory "$PW">
    Options Indexes FollowSymLinks Includes ExecCGI
    AllowOverride All
    Require all granted
</Directory>
EOF
grep -q "Listen 127.0.0.1:$PORT" "$TDIR/httpd.conf" && grep -q "$WTMP/error.log" "$TDIR/httpd.conf" || { echo "could not prepare the Apache test config"; exit 1; }

# Apache gets the test database name only per request (above), never from this shell: PHP's getenv() falls back to
# the process environment, which would make the normal-mode requests test-mode ones too.
env -u RENCILLE_DB_NAME -u RENCILLE_TEST_REGISTRY -u RENCILLE_TEST_DIR C:/xampp/apache/bin/httpd.exe -f "$WTMP/httpd.conf" > "$TDIR/httpd.out" 2>&1 &
for i in $(seq 1 40); do curl -s -o /dev/null "http://127.0.0.1:$PORT/" && break; timeout 0.5 tail -f /dev/null 2>/dev/null; done
curl -s -o /dev/null "http://127.0.0.1:$PORT/" || { echo "test Apache did not start:"; cat "$TDIR/httpd.out" "$TDIR/error.log" 2>/dev/null; exit 1; }
echo "test Apache running on 127.0.0.1:$PORT in test mode ($DB; sessions and logs in a temporary folder)"

RENCILLE_TEST_BASE="http://127.0.0.1:$PORT/rencille" RENCILLE_TEST_DIR="$WTMP" "$PHP" "$SCRIPT"
rc=$?
# XAMPP's php.ini enables the curl extension, which Apache cannot load on this computer (XAMPP's own Apache log has the
# same startup warning; this system does not use curl): that startup line is not counted.
# Suite G (Phase 9) sends a file larger than PHP's limit on purpose: PHP reports that before any page of this system runs.
LIMIT_MSG="no such message"
[ "$(basename "$SCRIPT")" = "phase9-web.php" ] && LIMIT_MSG="PHP Request Startup: POST Content-Length of [0-9]+ bytes exceeds the limit"
PHPMSG=$(grep -iE "PHP (Warning|Fatal|Parse|Notice|Deprecated)" "$TDIR/error.log" 2>/dev/null | grep -vE "PHP Startup: Unable to load dynamic library 'curl'|$LIMIT_MSG")
if [ -n "$PHPMSG" ]; then
    echo "!!! FAIL PHP messages in the test Apache error log:"; echo "$PHPMSG" | head -20; rc=1
fi
exit "$rc"
