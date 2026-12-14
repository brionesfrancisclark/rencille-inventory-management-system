#!/usr/bin/env bash
# Proves docs/design-tests/run-db-tests.sh decides correctly: exit 0 only when everything holds, non-zero
# in each failure case. Uses a copy of the script with stand-in suites (tiny PHP files).
# Its stand-in databases/accounts must not exist beforehand (else it stops, deleting nothing), and it
# removes only what it created. It never creates or restores an 'unrelated_guard_fixture' database.
set -u
SRC="$(cd "$(dirname "$0")" && pwd)/run-db-tests.sh"
W=$(mktemp -d)
MYSQL=C:/xampp/mysql/bin/mysql.exe
q() { "$MYSQL" -u root -N -e "$1" | tr -d '\r'; }
MADE=()   # names this script owns: db:<name> or user:<name>
cleanup() {
    local m
    for m in "${MADE[@]}"; do
        case "$m" in
            db:*)   "$MYSQL" -u root -e "DROP DATABASE IF EXISTS \`${m#db:}\`" ;;
            user:*) "$MYSQL" -u root -e "DROP USER IF EXISTS '${m#user:}'@'localhost'" ;;
        esac
    done
    rm -rf "${W:?}"
}
trap cleanup EXIT
for n in rencille_trgcheck rencille_trgguard rencille_ddlcheck2 rencille_rtest; do
    [ "$(q "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '$n'")" = "0" ] || { echo "REFUSED: database $n already exists and was not created by this script. Nothing was changed."; exit 3; }
done
[ "$(q "SELECT COUNT(*) FROM mysql.user WHERE User IN ('rencille_rt_leftover', 'rencille_rt_app')")" = "0" ] || { echo "REFUSED: account rencille_rt_leftover or rencille_rt_app already exists. Nothing was changed."; exit 3; }
DT="$(dirname "$SRC")"
[ -e "$DT/mut" ] && { echo "REFUSED: $DT/mut already exists. Nothing was changed."; exit 3; }
MADE+=(db:rencille_trgcheck db:rencille_trgguard db:rencille_ddlcheck2 db:rencille_rtest user:rencille_rt_leftover user:rencille_rt_app)   # all absent now: from here on, these names are ours

setup() {   # setup <ddl exit> <restore exit> <mutations exit> [mode]
    rm -rf "${W:?}"/*
    cp "$SRC" "$W/run-db-tests.sh"
    local action=''
    case "${4:-}" in
        guard-create) action='$r->exec("CREATE DATABASE rencille_trgguard");' ;;
        guard-modify) action='$r->exec("INSERT INTO rencille_trgguard.t VALUES (99)");' ;;
        guard-drop)   action='$r->exec("DROP DATABASE rencille_trgguard");' ;;
    esac
    printf '<?php $r = new PDO("mysql:host=127.0.0.1", "root", "", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); %s echo "PASSED 1  FAILED %d\\n"; exit(%d);\n' "$action" "$1" "$1" > "$W/ddl-check.php"
    echo "<?php echo \"PASSED 1  FAILED $2\\n\"; exit($2);" > "$W/restore-proto.php"
    echo "<?php echo \"mutations caught: x\\n\"; exit($3);" > "$W/mutations.php"
    if [ "${4:-}" = "changing-state" ]; then   # the guarded database reads differently before and after
        sed -i 's#^guard_state() {   \# prints .*#guard_state() { echo "present $(date +%s%N)"; return 0;#' "$W/run-db-tests.sh"
        grep -q 'date +%s%N' "$W/run-db-tests.sh" || { echo "could not apply the guard stand-in"; exit 1; }
    fi
}
expect() {  # expect <wanted exit> <label> <text that must appear> [env assignments...]
    local want=$1 label=$2 needle=$3; shift 3
    env "$@" bash "$W/run-db-tests.sh" > "$W/out.txt" 2>&1; local rc=$?
    local verdict; verdict=$(grep -E "^GATE:" "$W/out.txt")
    if [ "$rc" -eq "$want" ] && grep -qF -- "$needle" "$W/out.txt"; then echo "  ok    $label -> exit $rc, $verdict"
    else echo "  FAIL  $label -> exit $rc (wanted $want and '$needle')"; cat "$W/out.txt"; fi
}

echo "== gate logic of run-db-tests.sh"
setup 0 0 0;                expect 0 "control: all suites pass, nothing changed, nothing left" "GATE: PASS"
setup 1 0 0;                expect 1 "suite 1 fails" "GATE: FAIL"
setup 0 1 0;                expect 1 "suite 2 fails" "GATE: FAIL"
setup 0 0 1;                expect 1 "suite 3 fails" "GATE: FAIL"
echo "== the guarded database (default unrelated_guard_fixture, absent on this server; a stand-in for the other cases)"
setup 0 0 0;                expect 0 "unrelated_guard_fixture absent before -> still absent after" "unrelated_guard_fixture: absent before and after (not created)"
setup 0 0 0;                expect 0 "stand-in absent before -> still absent after" "rencille_trgguard: absent before and after" RENCILLE_GUARD_DB=rencille_trgguard
setup 0 0 0 guard-create;   expect 1 "stand-in absent before, created during the run" "rencille_trgguard did not exist before the run, but exists now" RENCILLE_GUARD_DB=rencille_trgguard
"$MYSQL" -u root -e "DROP DATABASE rencille_trgguard; CREATE DATABASE rencille_trgguard; CREATE TABLE rencille_trgguard.t (id INT PRIMARY KEY); INSERT INTO rencille_trgguard.t VALUES (1)"
setup 0 0 0;                expect 0 "stand-in present before -> unchanged after" "rencille_trgguard: present and UNCHANGED" RENCILLE_GUARD_DB=rencille_trgguard
setup 0 0 0 guard-modify;   expect 1 "stand-in present before, modified during the run" "rencille_trgguard CHANGED during the run" RENCILLE_GUARD_DB=rencille_trgguard
setup 0 0 0 guard-drop;     expect 1 "stand-in present before, dropped during the run" "rencille_trgguard existed before the run, but is gone now" RENCILLE_GUARD_DB=rencille_trgguard
setup 0 0 0 changing-state; expect 1 "guarded database reads differently before/after" "CHANGED during the run"
echo "== leftovers"
"$MYSQL" -u root -e "CREATE DATABASE rencille_trgcheck"
setup 0 0 0;                expect 1 "a temporary test database is left over" "leftover temporary test databases/accounts: 1"
"$MYSQL" -u root -e "DROP DATABASE rencille_trgcheck; CREATE USER 'rencille_rt_leftover'@'localhost'"
setup 0 0 0;                expect 1 "a temporary test account is left over" "leftover temporary test databases/accounts: 1"
"$MYSQL" -u root -e "DROP USER 'rencille_rt_leftover'@'localhost'"
setup 0 0 0;                expect 0 "control again after removing the leftovers" "GATE: PASS"

echo "== the real suites refuse a name that already exists, deleting nothing"
collide() {  # collide <label> <script> <check-sql that must return 'intact'>
    local out rc; out=$(C:/xampp/php/php.exe "$DT/$2" 2>&1); rc=$?
    if [ "$rc" -eq 3 ] && grep -q "NAME COLLISION" <<<"$out" && [ "$(q "$3")" = "intact" ]; then echo "  ok    $1 -> exit 3, nothing deleted"
    else echo "  FAIL  $1 -> exit $rc"; echo "$out" | head -5; fi
}
"$MYSQL" -u root -e "CREATE DATABASE rencille_ddlcheck2; CREATE TABLE rencille_ddlcheck2.t (id INT PRIMARY KEY); INSERT INTO rencille_ddlcheck2.t VALUES (7)"
collide "ddl-check.php with an existing database rencille_ddlcheck2 (with data)" ddl-check.php "SELECT IF(COUNT(*) = 1, 'intact', 'changed') FROM rencille_ddlcheck2.t WHERE id = 7"
"$MYSQL" -u root -e "DROP DATABASE rencille_ddlcheck2; CREATE USER 'rencille_rt_app'@'localhost'"
collide "restore-proto.php with an existing account rencille_rt_app" restore-proto.php "SELECT IF(COUNT(*) = 1, 'intact', 'changed') FROM mysql.user WHERE User = 'rencille_rt_app'"
[ "$(q "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = 'rencille_rtest'")" = "0" ] && echo "  ok    restore-proto.php created nothing" || echo "  FAIL  restore-proto.php created its database despite the collision"
"$MYSQL" -u root -e "DROP USER 'rencille_rt_app'@'localhost'"
mkdir "$DT/mut" && echo "someone else's file" > "$DT/mut/keep.txt"
out=$(C:/xampp/php/php.exe "$DT/mutations.php" 2>&1); rc=$?
if [ "$rc" -eq 3 ] && [ "$(cat "$DT/mut/keep.txt")" = "someone else's file" ]; then echo "  ok    mutations.php with an existing mut/ folder -> exit 3, its content untouched"; else echo "  FAIL  mutations.php with an existing mut/ folder -> exit $rc"; fi
rm -f "$DT/mut/keep.txt"; rmdir "$DT/mut"   # created by this script
