#!/usr/bin/env bash
# Runs the three design-test suites (schema/constraints/allowlist, restore prototype, mutations) on
# throwaway databases and accounts, and guards an unrelated database with a fingerprint.
#
# Exit status is 0 ONLY if all of these hold, so the script can be used as a pass/fail gate:
#   1. all three suites passed;
#   2. the guarded database (default: unrelated_guard_fixture, a neutral name no project uses) is unchanged if it existed
#      before the run, and still absent if it did not (the tests never create or restore it);
#   3. no temporary database or account made by these suites is left over.
# The suites themselves refuse to start (exit 3, deleting nothing) if one of their names already exists.
set -u
DIR="$(cd "$(dirname "$0")" && pwd)"
BIN=C:/xampp/mysql/bin
PHP=C:/xampp/php/php.exe
GUARD_DB="${RENCILLE_GUARD_DB:-unrelated_guard_fixture}"   # overridable only for the gate's own negative tests
[[ "$GUARD_DB" =~ ^[A-Za-z0-9_]+$ ]] || { echo "bad RENCILLE_GUARD_DB"; echo "GATE: FAIL"; exit 1; }

guard_state() {   # prints "absent" or "present <sha1 of a full dump>"; fails if the server cannot be read
    local n out
    n=$("$BIN/mysql.exe" -u root -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '$GUARD_DB'") || return 1
    n=$(printf '%s' "$n" | tr -d '\r')
    if [ "$n" = "0" ]; then echo "absent"; return 0; fi
    out=$("$BIN/mysqldump.exe" -u root --skip-comments --skip-dump-date --routines --triggers "$GUARD_DB") || return 1
    echo "present $(printf '%s' "$out" | sha1sum | cut -d' ' -f1)"
}
# Exactly the names these suites create (ddl-check.php, restore-proto.php, mutations.php copies),
# so a real 'rencille' installation is never counted as a leftover.
leftovers() {
    "$BIN/mysql.exe" -u root -N -e "SELECT
        (SELECT COUNT(*) FROM information_schema.schemata
          WHERE schema_name IN ('rencille_ddlcheck2', 'rencille_rtest', 'rencille_trgcheck'))
      + (SELECT COUNT(*) FROM mysql.user
          WHERE User LIKE 'rencille\\_ddlchk\\_%' OR User LIKE 'rencille\\_rt\\_%' OR User LIKE 'rencille\\_trgchk\\_%')"
}

status=0
BEFORE=$(guard_state) || { echo "ERROR: could not read $GUARD_DB (is MariaDB running?)"; echo "GATE: FAIL"; exit 1; }
echo "$GUARD_DB before: $BEFORE"

echo "################ 1. schema, constraints, allowlist, reservation, app rights"
$PHP "$DIR/ddl-check.php" > "$DIR/ddl-check.out" 2>&1; R1=$?
grep -vE "^  refused" "$DIR/ddl-check.out"
echo "################ 2. restore prototype"
$PHP "$DIR/restore-proto.php" > "$DIR/restore-proto.out" 2>&1; R2=$?
grep -E "^==|FAIL|UNEXPECTED|PASSED|cleaned" "$DIR/restore-proto.out"
echo "################ 3. mutations (each must be caught)"
$PHP "$DIR/mutations.php" > "$DIR/mutations.out" 2>&1; R3=$?
cat "$DIR/mutations.out"

echo "################ gate"
echo "exit codes: constraints=$R1 restore=$R2 mutations=$R3"
for r in "$R1" "$R2" "$R3"; do [ "$r" -eq 0 ] || status=1; done

if AFTER=$(guard_state); then :; else AFTER="(could not read)"; status=1; fi
echo "$GUARD_DB after:  $AFTER"
if [ "$BEFORE" = "$AFTER" ]; then
    if [ "$BEFORE" = "absent" ]; then echo "$GUARD_DB: absent before and after (not created)"; else echo "$GUARD_DB: present and UNCHANGED"; fi
else
    case "$BEFORE|$AFTER" in
        absent\|*) echo "!!! $GUARD_DB did not exist before the run, but exists now" ;;
        *\|absent) echo "!!! $GUARD_DB existed before the run, but is gone now" ;;
        *)         echo "!!! $GUARD_DB CHANGED during the run" ;;
    esac
    status=1
fi

if LEFT=$(leftovers); then LEFT=$(printf '%s' "$LEFT" | tr -d '\r'); else LEFT="(query failed)"; fi
echo "leftover temporary test databases/accounts: $LEFT"
[ "$LEFT" = "0" ] || status=1

if [ "$status" -eq 0 ]; then echo "GATE: PASS"; else echo "GATE: FAIL"; fi
exit "$status"
