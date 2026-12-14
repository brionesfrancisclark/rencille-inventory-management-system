#!/usr/bin/env bash
# Phase 2, suite E: what the web server serves (docs/PLAN.md D7, docs/DATABASE.md Section 9).
# Starts a TEMPORARY Apache from XAMPP on 127.0.0.1:8099 with its own config copy, logs and pid file in a
# temporary folder (XAMPP's own logs and the normal port 80 are not touched), checks the responses, and
# stops it again. Expects a test database to be installed (so storage/test-db holds a credential file).
set -u
P="$(cd "$(dirname "$0")/.." && pwd)"   # this project (served at /rencille by the test Apache, see below)
PHP=C:/xampp/php/php.exe
RUN=("$PHP" "$P/tests/test-run.php")   # creates and removes ONLY what this test run can prove it created (tests/lib.php)
PORT=8099
BASE="http://127.0.0.1:$PORT/rencille"
PROBE="$(cygpath -m "$P")/zz-http-probe.html"
PROBE_CREATED=0
TDIR_CREATED=0
pass=0; fail=0
# Never overwrite or delete a file this test did not create.
if [ -e "$PROBE" ]; then
    echo "REFUSED: $PROBE already exists and was not created by this test. Nothing was changed."
    exit 3
fi
WTMP="$(cygpath -m "$($PHP -r 'echo sys_get_temp_dir();')")/rencille-test-http-$RANDOM$RANDOM"   # Apache config, logs, pid file
"${RUN[@]}" create-dir "$WTMP" > /dev/null || { echo "REFUSED: could not create the temporary folder $WTMP as a new folder of this test run"; exit 3; }
TDIR_CREATED=1
TDIR=$(cygpath -u "$WTMP")   # not "TMP": that is the exported Windows temp variable, and every program started below would inherit it
check() {   # check <expected code> <path> [text that must NOT appear in the body]
    local code body
    body=$(curl -s -o - -w '\n%{http_code}' "$BASE$2")
    code=${body##*$'\n'}
    body=${body%$'\n'*}
    if [ "$code" = "$1" ] && { [ -z "${3:-}" ] || ! grep -qF -- "$3" <<<"$body"; }; then
        pass=$((pass+1)); echo "  ok    $code  $2"
    else
        fail=$((fail+1)); echo "  FAIL  $2 -> $code (expected $1)"
    fi
}
cleanup() {
    local rc=$? pid out i
    if [ -f "$TDIR/httpd.pid" ]; then
        pid=$(tr -d '\r\n ' < "$TDIR/httpd.pid")
        taskkill //PID "$pid" //T //F > /dev/null 2>&1
        for i in $(seq 1 20); do tasklist //FI "PID eq $pid" 2>/dev/null | grep -q " $pid " || break; timeout 0.25 tail -f /dev/null 2>/dev/null; done   # let it release its log files
    fi
    if [ "$PROBE_CREATED" = "1" ]; then out=$("${RUN[@]}" release file "$PROBE") || { echo "!!! FAIL the probe file was not removed: $out"; rc=1; }; fi
    if [ "$TDIR_CREATED" = "1" ]; then out=$("${RUN[@]}" release dir "$WTMP") || { echo "!!! FAIL the temporary folder was not removed: $out"; rc=1; }; fi
    exit "$rc"
}
trap cleanup EXIT

if netstat -ano | grep -q "LISTENING" && netstat -ano | grep "LISTENING" | grep -q ":$PORT "; then
    echo "port $PORT is in use; cannot run the web test"; exit 1
fi
sed -e "s#^Listen 80\$#Listen 127.0.0.1:$PORT#" \
    -e "s#^ServerName localhost:80\$#ServerName localhost:$PORT#" \
    -e "s#^Include conf/extra/httpd-ssl.conf#\# (ssl disabled for the test) &#" \
    -e "s#^ErrorLog \"logs/error.log\"#ErrorLog \"$WTMP/error.log\"#" \
    -e "s#^    CustomLog \"logs/access.log\" combined#    CustomLog \"$WTMP/access.log\" combined#" \
    C:/xampp/apache/conf/httpd.conf > "$TDIR/httpd.conf"
printf '\nPidFile "%s/httpd.pid"\n' "$WTMP" >> "$TDIR/httpd.conf"
# /rencille is the project this script belongs to (Phase 5 corrections): for the installed project that is the same folder
# XAMPP serves anyway; for a copy elsewhere (e.g. a review copy) the test server uses the copy, never the installed project.
# The same options as XAMPP's htdocs, so the project's own .htaccess files decide what is refused, as on the real server.
printf 'Alias /rencille "%s"\n<Directory "%s">\n    Options Indexes FollowSymLinks Includes ExecCGI\n    AllowOverride All\n    Require all granted\n</Directory>\n' "$(cygpath -m "$P")" "$(cygpath -m "$P")" >> "$TDIR/httpd.conf"
grep -q "Listen 127.0.0.1:$PORT" "$TDIR/httpd.conf" && grep -q "$WTMP/error.log" "$TDIR/httpd.conf" || { echo "could not prepare the Apache test config"; exit 1; }

"${RUN[@]}" create-file "$PROBE" '<!doctype html><title>probe</title>probe-ok' > /dev/null || { echo "REFUSED: could not create $PROBE as a new file of this test run"; exit 3; }
PROBE_CREATED=1
C:/xampp/apache/bin/httpd.exe -f "$WTMP/httpd.conf" > "$TDIR/httpd.out" 2>&1 &
for i in $(seq 1 40); do curl -s -o /dev/null "http://127.0.0.1:$PORT/" && break; timeout 0.5 tail -f /dev/null 2>/dev/null; done
curl -s -o /dev/null "http://127.0.0.1:$PORT/" || { echo "test Apache did not start:"; cat "$TDIR/httpd.out" "$TDIR/error.log" 2>/dev/null; exit 1; }
echo "test Apache running on 127.0.0.1:$PORT (logs in a temporary folder)"

echo "== E1 control: a normal file in the project is served to this computer (Require local allows it)"
check 200 /zz-http-probe.html
echo "== E2 no folder listings"
check 403 /assets/        # a folder without index.php (since Phase 3, / itself opens index.php: "not set up yet" in this normal-mode test)
check 503 / "Index of"
check 403 /app/
check 403 /storage/
echo "== E3 private folders are refused, whatever the file"
for path in /app/config.example.php /app/bootstrap.php /app/Core/Installer.php /app/Core/Database.php \
            /database/schema.sql /database/seed.sql /database/migrations/0001_initial.sql \
            /docs/PLAN.md /docs/DATABASE.md /docs/design-tests/restore-proto.php \
            /tools/install-db.php /tools/setup.bat \
            /storage/test-db/rencille_test.php /storage/logs/ /storage/backups/ /storage/sessions/ \
            /tests/run-phase2.sh /tests/lib.php /tests/install-test.php; do
    check 403 "$path" "CREATE TABLE"
done
echo "== E4 hidden files and documents are refused anywhere"
check 403 /README.md
check 403 /.gitignore
check 403 /.htaccess
echo "== E5 PHP in private folders never runs (refused before PHP starts)"
check 403 /tools/install-db.php "RENCILLE Inventory - database setup"

[ -s "$TDIR/error.log" ] && echo "(test Apache error log has $(wc -l < "$TDIR/error.log") line(s); it is discarded with the temporary folder)"
echo
echo "PASSED $pass  FAILED $fail"
[ "$fail" -eq 0 ]
