#!/usr/bin/env bash
# shellcheck disable=SC2034
# shellcheck source-path=SCRIPTDIR/../../scripts
#   (SC2034: variables set here are read by the scripts it sources.)
#
# What is kept for years, and what is not, against a real MySQL (BAJAAPP-164).
#
# WHAT THIS CHECKS, IN PLAIN WORDS
#
# Some tables are about people. When somebody is erased, they must leave the
# backups too, and the backups in monthly/ and yearly/ are kept for years. So
# the nightly job makes TWO copies of baja_resultados:
#
#   complete   every row. Goes to daily/ alone, which is kept for 35 days.
#   reduced    the tables on the "daily only" list are there and empty. This is
#              the one in monthly/ and yearly/.
#
# This script makes both, with the backup's own code and its own restricted
# MySQL user, restores each with scripts/restore-db.sh, and checks that:
#
#   1. every table of the database, and every table that a migration creates,
#      is on exactly one list of scripts/backup-tables.sh. IF THIS FAILED, you probably made a table:
#      open that file, it says how to choose;
#   2. restoring the complete copy gives back every table exactly as it was:
#      the rows, the columns, the keys and the triggers;
#   3. restoring the reduced copy gives back every other table exactly as it
#      was, and every "daily only" table with its columns, keys and triggers,
#      and no row;
#   4. nothing that was in a "daily only" table is anywhere in the reduced
#      file. Shown with a word that this script writes in every one of them;
#   5. restore-db.sh says clearly that a reduced copy is one, and refuses to
#      put it over the live database unless told twice;
#   6. a table on no list is left EMPTY in the reduced copy, and the backup
#      reports an error;
#   7. when the backup cannot find out which tables to leave empty, it stops.
#
# Needs the same server, users and variables as dump-with-backup-user.sh (see
# there), and perl. It writes in baja_resultados, and at the end puts back the
# copy it took at the start. Never point this at production.

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPTS="$(cd "${HERE}/../../scripts" && pwd)"

MYSQL_HOST="${MYSQL_HOST:-127.0.0.1}"
MYSQL_PORT="${MYSQL_PORT:-3306}"
: "${MYSQL_ROOT_PASSWORD:?}" "${MYSQL_BACKUP_USER:?}" "${MYSQL_BACKUP_PASSWORD:?}"

fail() { echo "FAILED: $*" >&2; exit 1; }
ok()   { echo "  ok   $*"; }

SCRATCH=baja_restore_check       # where the copies are restored
MARK='MARCA-DE-TESTE-164'        # written in every "daily only" table

TMP="$(mktemp -d)"
LOG_PREFIX='test'
# shellcheck source=backup-lib.sh
source "${SCRIPTS}/backup-lib.sh"
write_defaults_file "${TMP}/backup.cnf" "$MYSQL_HOST" "$MYSQL_PORT" "$MYSQL_BACKUP_USER" "$MYSQL_BACKUP_PASSWORD"
write_defaults_file "${TMP}/root.cnf" "$MYSQL_HOST" "$MYSQL_PORT" root "$MYSQL_ROOT_PASSWORD"
as_root() { mysql --defaults-file="${TMP}/root.cnf" -BN "$@"; }
restore() { RESTORE_DEFAULTS_FILE="${TMP}/root.cnf" "${SCRIPTS}/restore-db.sh" "$@"; }

# shellcheck source=backup-db.sh
source "${SCRIPTS}/backup-db.sh"
MYSQL_DEFAULTS_FILE="${TMP}/backup.cnf"
RUN_DIR="${TMP}/run"
mkdir -p "$RUN_DIR"

# However this ends, the database goes back to how it was found.
put_back() {
    if [[ -s "${TMP}/start.sql" ]]; then as_root < "${TMP}/start.sql"; fi
    as_root -e "DROP DATABASE IF EXISTS ${SCRATCH}"
    rm -rf -- "$TMP"
}
trap put_back EXIT

echo
echo "what is kept for years, and what is not"
echo

mysqldump --defaults-file="${TMP}/root.cnf" --single-transaction --add-drop-database --triggers --routines --events \
    --no-tablespaces --set-gtid-purged=OFF --databases baja_resultados > "${TMP}/start.sql"

# ----- The tables that only the migrations create -----
#
# mysql/init/ does not have every table: some exist only after `propel
# migration:migrate`, which production ran and this database did not. They are
# made here from the migrations' own CREATE TABLE, and dropped at the end with
# the rest. (Without the columns that later migrations add, which change nothing
# in what is checked here.)
cat "${HERE}"/../../../baja-php/generated-migrations/*.php > "${TMP}/migrations.php"
as_root -e "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'baja_resultados'" > "${TMP}/from-init"
# perl, for a statement of many lines. In some files it is inside a PHP string
# with single quotes, where a quote of the SQL is written \'.
perl -0777 -ne '
    BEGIN { local $/ = "\n"; open(my $f, "<", shift @ARGV) or die; %have = map { chomp; $_ => 1 } <$f> }
    while (/^(CREATE TABLE (?:IF NOT EXISTS )?`(\w+)`\s*\(.*?;)\s*$/gms) {
        my ($sql, $table) = ($1, $2);
        $sql =~ s/\\\x27/\x27/g;
        print "$sql\n" unless $have{$table}++;
    }' "${TMP}/from-init" "${TMP}/migrations.php" > "${TMP}/only-in-migrations.sql"
grep -q 'CREATE TABLE' "${TMP}/only-in-migrations.sql" || fail "found no table that only a migration creates: did the files move, or change their form?"
{ echo "SET FOREIGN_KEY_CHECKS = 0;"; cat "${TMP}/only-in-migrations.sql"; } | as_root baja_resultados
# Every CREATE TABLE of the migrations must have been understood.
# shellcheck disable=SC2016  # the ` are MySQL's
while read -r t; do
    [[ -n "$(as_root -e "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'baja_resultados' AND TABLE_NAME = '${t}'")" ]] \
        || fail "a migration creates ${t}, and this test could not"
done < <(grep -oE 'CREATE TABLE (IF NOT EXISTS )?`[a-z_0-9]+`' "${TMP}/migrations.php" | grep -oE '`[a-z_0-9]+`' | tr -d '`' | sort -u)

# ----- 1. The lists -----

{ backup_every_tier_tables; backup_daily_only_tables; backup_excluded_tables baja_resultados; } | LC_ALL=C sort > "${TMP}/listed"
twice="$(uniq -d "${TMP}/listed")"
[[ -z "$twice" ]] || fail "on two lists of scripts/backup-tables.sh: ${twice//$'\n'/ }"

backup_existing_tables baja_resultados > "${TMP}/existing"
on_none="$(LC_ALL=C comm -13 "${TMP}/listed" "${TMP}/existing")"
[[ -z "$on_none" ]] \
    || fail "on NO list: ${on_none//$'\n'/ }. Is there a person in it? Then its rows must not be kept for years. Open scripts/backup-tables.sh, which says how to choose, and add it to a list"
gone="$(LC_ALL=C comm -23 "${TMP}/listed" "${TMP}/existing")"
[[ -z "$gone" ]] || fail "on a list of scripts/backup-tables.sh and not in the database: ${gone//$'\n'/ }"
ok "each of the $(wc -l < "${TMP}/existing") tables is on exactly one list"

# ----- A row in every "daily only" table -----

# row_for TABLE: an INSERT with a value in each column, made from the columns
# themselves, so that a new table needs nothing here. Every column that takes
# text gets the mark; numbers and dates grow from column to column, because a
# CHECK often wants the second bigger than the first. The values make no sense
# together, and the keys are switched off: what matters is only whether the row
# is in the file.
#
# "Check constraint ... is violated"? A table has a CHECK that needs more than
# that: add its column to the first lines of the CASE.
row_for() {
    as_root -e "SELECT CONCAT('INSERT INTO \`$1\` (', GROUP_CONCAT('\`', COLUMN_NAME, '\`' ORDER BY ORDINAL_POSITION), ') VALUES (',
        GROUP_CONCAT(CASE
            WHEN CONCAT(TABLE_NAME, '.', COLUMN_NAME) IN ('pessoa_relacao_restricao.atividade_catalogo_id',
                'voluntario_atividade.fila_id', 'voluntario_demanda.cargo_id') THEN 'NULL'
            WHEN COLUMN_NAME = 'precisa_avaliar' THEN '1'
            WHEN COLUMN_NAME = 'grupo_whatsapp' THEN '\\'https://chat.whatsapp.com/teste\\''
            WHEN CONCAT(TABLE_NAME, '.', COLUMN_NAME) = 'voluntario_presenca.marca' THEN '\\'veio\\''
            WHEN DATA_TYPE IN ('char','varchar','tinytext','text','mediumtext','longtext','binary','varbinary','tinyblob','blob','mediumblob','longblob')
                THEN QUOTE(LEFT('${MARK}', LEAST(COALESCE(CHARACTER_MAXIMUM_LENGTH, 99), 99)))
            WHEN DATA_TYPE = 'json' THEN '\\'\"${MARK}\"\\''
            WHEN DATA_TYPE IN ('date','datetime','timestamp') THEN QUOTE(DATE_ADD('2030-01-01', INTERVAL ORDINAL_POSITION DAY))
            WHEN DATA_TYPE = 'time' THEN QUOTE(MAKETIME(8, ORDINAL_POSITION, 0))
            WHEN DATA_TYPE IN ('enum','set') THEN '1'
            ELSE ORDINAL_POSITION END ORDER BY ORDINAL_POSITION), ');')
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = 'baja_resultados' AND TABLE_NAME = '$1' AND GENERATION_EXPRESSION = ''"
}
{
    echo "SET FOREIGN_KEY_CHECKS = 0, SESSION sql_mode = '';"
    for t in $(backup_daily_only_tables); do row_for "$t"; done
} > "${TMP}/rows.sql"
as_root baja_resultados < "${TMP}/rows.sql"
for t in $(backup_daily_only_tables); do
    [[ "$(as_root -e "SELECT COUNT(*) > 0 FROM baja_resultados.\`${t}\`")" == 1 ]] || fail "the test could not put a row in ${t}"
done

# ----- The two copies -----

dump_one baja_resultados > /dev/null
dump_one baja_resultados-reduced > /dev/null
complete="${RUN_DIR}/baja_resultados.sql"
reduced="${RUN_DIR}/baja_resultados-reduced.sql"
for name in baja_resultados baja_resultados-reduced; do
    jq --arg n "$name" '{artifacts: {($n): .}}' "${RUN_DIR}/dbmeta.${name}.json" > "${TMP}/manifest.${name}.json"
done

# What a database is, as text to compare: one line per table with the checksum
# of its rows, and every CREATE TABLE and CREATE TRIGGER.
rows_of() {
    local tables
    tables="$(as_root -e "SELECT GROUP_CONCAT('\`$1\`.\`', TABLE_NAME, '\`' ORDER BY TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$1'" --init-command="SET SESSION group_concat_max_len = 1000000")"
    as_root -e "CHECKSUM TABLE ${tables}" | sed "s/^$1\.//" | LC_ALL=C sort
}
# (After a restore MySQL also writes a column's character set beside its
# collation. The collation already says it, so it is left out here.)
structure_of() {
    mysqldump --defaults-file="${TMP}/root.cnf" --no-data --triggers --routines --events --skip-comments \
        --no-tablespaces --set-gtid-purged=OFF "$1" | sed 's/ CHARACTER SET [a-z0-9]* COLLATE / COLLATE /g'
}
# The food tables are in no copy, so they are left out of the comparison.
without() { LC_ALL=C awk -v names="$1" 'BEGIN { n = split(names, a, /[ \n]+/); for (i = 1; i <= n; i++) skip[a[i]] = 1 } !($1 in skip)'; }
never="$(backup_excluded_tables baja_resultados)"
daily_only="$(backup_daily_only_tables)"

rows_of baja_resultados > "${TMP}/rows.before"
structure_of baja_resultados > "${TMP}/structure.before"
grep -c 'TRIGGER' "${TMP}/structure.before" > /dev/null || fail "the database has no triggers to compare"

# ----- 2. The complete copy -----

restore "$complete" --into "$SCRATCH" --manifest "${TMP}/manifest.baja_resultados.json" > "${TMP}/out" 2>&1 \
    || { cat "${TMP}/out"; fail "restore-db.sh failed on the complete copy"; }
if grep -qE 'DIFFERS|REDUCED' "${TMP}/out"; then cat "${TMP}/out"; fail "the complete copy did not come back complete"; fi
diff <(without "$never" < "${TMP}/rows.before") <(rows_of "$SCRATCH" | without "$never") || fail "complete copy: rows differ after the restore"
diff "${TMP}/structure.before" <(structure_of "$SCRATCH") || fail "complete copy: tables or triggers differ after the restore"
ok "the complete copy brings back every table, row and trigger ($(wc -l < "${TMP}/rows.before") tables, $(as_root -e "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='${SCRATCH}'") triggers)"

# ----- 3. The reduced copy -----

restore "$reduced" --into "$SCRATCH" --manifest "${TMP}/manifest.baja_resultados-reduced.json" > "${TMP}/out" 2>&1 \
    || { cat "${TMP}/out"; fail "restore-db.sh failed on the reduced copy"; }
if grep -q 'DIFFERS' "${TMP}/out"; then cat "${TMP}/out"; fail "the reduced copy does not match its manifest"; fi
diff <(without "${never} ${daily_only}" < "${TMP}/rows.before") <(rows_of "$SCRATCH" | without "${never} ${daily_only}") \
    || fail "reduced copy: a table that is kept for years differs after the restore"
diff "${TMP}/structure.before" <(structure_of "$SCRATCH") || fail "reduced copy: tables or triggers differ after the restore"
for t in $daily_only; do
    # A table that is not there makes the query fail, and the test with it.
    rows="$(as_root -e "SELECT COUNT(*) FROM ${SCRATCH}.\`${t}\`")" || fail "reduced copy: ${t} does not exist after the restore"
    [[ "$rows" == 0 ]] || fail "reduced copy: ${t} has ${rows} rows"
done
ok "the reduced copy brings back the rest exactly, and $(wc -w <<< "$daily_only") tables empty, with their keys and triggers"

# ----- 4. Nothing of theirs in the file -----

[[ "$(grep -c "$MARK" "$complete")" -gt 0 ]] || fail "the mark is not even in the complete copy: this test proves nothing"
if grep -q "$MARK" "$reduced"; then fail "the reduced copy has the mark: $(grep -o "INSERT INTO \`[a-z_]*\`" <(grep "$MARK" "$reduced") | sort -u)"; fi
for t in $daily_only; do
    grep -q "^INSERT INTO \`${t}\`" "$complete" || fail "the complete copy has no row of ${t}"
    if grep -q "INSERT INTO \`${t}\`" "$reduced"; then fail "the reduced copy has rows of ${t}"; fi
done
ok "no row of theirs is anywhere in the reduced file"

# ----- 5. It says what it is -----

grep -q 'THIS IS A REDUCED COPY' "${TMP}/out" || fail "restore-db.sh did not say it was a reduced copy"
for t in $daily_only; do grep -qw "$t" "${TMP}/out" || fail "restore-db.sh did not name ${t}"; done
if restore "$reduced" --into baja_resultados --replace > "${TMP}/out" 2>&1; then
    fail "restore-db.sh emptied the live tables without --accept-empty-tables"
fi
grep -q -- '--accept-empty-tables' "${TMP}/out" || fail "the refusal does not say how to go on"
[[ "$(as_root -e "SELECT COUNT(*) FROM baja_resultados.pessoa")" -gt 0 ]] || fail "the refusal came too late: pessoa is empty"
ok "restore-db.sh says it is a reduced copy, and will not put it over the live one unless told twice"

# ----- 6. A table on no list -----

as_root baja_resultados -e "CREATE TABLE zz_on_no_list (x VARCHAR(40)); INSERT INTO zz_on_no_list VALUES ('${MARK}')"
dump_one baja_resultados > /dev/null
dump_one baja_resultados-reduced > /dev/null
grep -q "^INSERT INTO \`zz_on_no_list\`" "$complete" || fail "the complete copy must have the new table's rows"
if grep -q "$MARK" "$reduced"; then fail "the rows of a table on no list are in the copy that is kept for years"; fi
grep -q "CREATE TABLE \`zz_on_no_list\`" "$reduced" || fail "the new table's structure is not in the reduced copy"
jq -n --slurpfile m "${RUN_DIR}/dbmeta.baja_resultados-reduced.json" '{artifacts: {"baja_resultados-reduced": $m[0]}}' > "${RUN_DIR}/manifest.json"
if out="$( ( phase_report ) 2>&1 )"; then fail "a table on no list, and the backup reported success"; fi
grep -q 'zz_on_no_list' <<< "$out" || fail "the error does not name the table: ${out}"
ok "a table on no list is left empty in the reduced copy, and the backup reports an error"

# ----- 7. No answer from the database -----

if ( backup_existing_tables() { return 1; }; dump_one baja_resultados-reduced ) > /dev/null 2>&1; then
    fail "the backup went on without knowing which tables to leave empty"
fi
ok "the backup stops when it cannot find out which tables to leave empty"

echo
echo "all checks passed"
