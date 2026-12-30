#!/usr/bin/env bash
# backup-db.sh — nightly encrypted backup of the three production
# databases, the files the stack keeps outside them, and the erasure log,
# to the SAE BRASIL `baja-backups` Google Shared Drive.
#
# Produces, per run, one artifact per database, one per file set (forum
# attachments and avatars of each forum, generated timer sounds — see
# BACKUP_FILE_SETS in backup-lib.sh), one for the erasure log, and ONE
# manifest covering all of them. baja_resultados is dumped twice: complete,
# for daily/ alone, and "reduced", with the tables whose rows must not be kept
# for years left empty, for monthly/ and yearly/ (backup-tables.sh). Each of
# the two works by itself. Databases are separate because retention differs per
# database (baja_resultados is the certificate archive and is kept far
# longer than forum history), because the realistic incident is one
# mangled forum rather than total loss, because one corrupt artifact then
# costs one database instead of three, and because a forum dump can be
# handed to a student contributor without also handing over every
# competitor's CPF.
#
# The accepted trade-off: separate invocations are snapshots seconds
# apart, not one atomic snapshot across all of them. baja_resultados.user
# rows correspond to phpBB user IDs, so a registration landing mid-run can
# end up on one side of the boundary, producing the known unprovisioned-user
# path (bounced to login; an admin adds the row). That is noise next to the
# hours of data already lost in any scenario where you are restoring at
# all. Do NOT "fix" it by dumping all three in one transaction and
# splitting the file on `-- Current Database:` markers — that puts
# dump-parsing on the critical path of recovery.
#
# Usage:
#   backup-db.sh run         # every phase; this is what cron invokes
#   backup-db.sh preflight   # checks only, writes nothing, uploads nothing
#   backup-db.sh -h | --help
#
# Invoked from the host as:
#   docker compose --profile tools run --rm backup
#
# Phases: preflight -> dump -> files -> encrypt -> manifest -> upload -> report
#
#   The work package sketches this as `... -> manifest -> encrypt -> ...`.
#   It is implemented the other way around for one unavoidable reason: the
#   manifest records each artifact's sha256 and byte size, and an artifact
#   does not exist until it has been encrypted. The database-side facts the
#   manifest carries (row counts, routine/trigger/event counts, the charset
#   canary) are still captured in the `dump` phase — see the comment there
#   for why their timing is load-bearing.
#
# Exit behaviour is the contract with Uptime Kuma: ANY failure exits
# non-zero WITHOUT pinging, and the monitor alerts on the missing
# heartbeat. Nothing in this script reports its own failure upstream,
# because a script that must succeed at reporting failure can fail at that
# too.
#
# Required environment (baja-infra/.env — see .env.example):
#   MYSQL_BACKUP_USER       restricted MySQL user (SELECT/LOCK TABLES/
#                           SHOW VIEW/TRIGGER/EVENT; no write grants)
#   MYSQL_BACKUP_PASSWORD
#   GDRIVE_SA_WRITER_JSON   path to the baja-backup-writer service-account
#                           key INSIDE this container (bind-mounted ro)
#   GDRIVE_SHARED_DRIVE_ID  ID of the `baja-backups` Shared Drive
#   AGE_RECIPIENT_ESCROW    age public key, escrow half (offline private
#                           key held by two maintainers, separately)
#   AGE_RECIPIENT_VERIFIER  age public key used by the weekly verify stack
#   KUMA_PUSH_URL_BACKUP    Uptime Kuma push URL for this job
#
# Optional:
#   MYSQL_HOST (default: mysql)      MYSQL_PORT (default: 3306)
#   BACKUP_WORK_DIR (default: /var/tmp/baja-backup)
#   BACKUP_DUMP_TIMEOUT  (default: 3600s) per-mysqldump ceiling
#   BACKUP_QUERY_TIMEOUT (default: 300s)  per-query ceiling
#   BACKUP_REMOTE   (default: gdrive:)  see the DEV-MODE note in preflight
#   BACKUP_RUN_ID   override the run id; the only way to exercise the
#                   first-of-month / first-of-year branches without waiting
#   BACKUP_STATE_DIR (default: /state) where compose mounts the file sets
#   ERASURE_LOG_PATH (default: /srv/baja/erasure/erasure-log.jsonl), mounted
#                   read-only; see erasure-log.sh
#   ENV_BACKUP_PATH (default: /run/secrets/stack.env) the stack's .env,
#                   mounted read-only; backed up encrypted to the escrow
#                   key only (see backup_env_stage in backup-lib.sh)
#   BACKUP_CODE_VERSION  `git describe --tags` of the deployed checkout,
#                   passed in by backup-run.sh; recorded in the manifest

set -euo pipefail

SCRIPT_VERSION="2.1.0"

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
LOG_PREFIX="backup"
# shellcheck source-path=SCRIPTDIR
# shellcheck source=./backup-lib.sh
source "$SCRIPT_DIR/backup-lib.sh"

# ----- Configuration -----
MYSQL_HOST="${MYSQL_HOST:-mysql}"
MYSQL_PORT="${MYSQL_PORT:-3306}"
BACKUP_WORK_DIR="${BACKUP_WORK_DIR:-/var/tmp/baja-backup}"
BACKUP_REMOTE="${BACKUP_REMOTE:-gdrive:}"
# Upper bound on a single mysqldump. Sized as "far longer than any real
# dump, far shorter than forever": at current sizes a dump takes seconds,
# so an hour means something is wrong, and hanging is the failure this
# prevents. Raise it if the databases ever grow into it.
BACKUP_DUMP_TIMEOUT="${BACKUP_DUMP_TIMEOUT:-3600s}"
ERASURE_LOG_PATH="${ERASURE_LOG_PATH:-/srv/baja/erasure/erasure-log.jsonl}"
BACKUP_CODE_VERSION="${BACKUP_CODE_VERSION:-unknown}"
ENV_BACKUP_PATH="${ENV_BACKUP_PATH:-/run/secrets/stack.env}"

# ----- Run state -----
RUN_ID=""
RUN_DIR=""
START_EPOCH=0
MYSQL_DEFAULTS_FILE=""
MYSQL_VERSION=""
declare -A DUMP_BYTES=()
declare -A ARTIFACT_BYTES=()
declare -A ARTIFACT_SHA=()
declare -A FILESET_BYTES=()
declare -A FILESET_SHA=()
ERASURE_ENTRIES=0
ERASURE_CHAIN_OK=false
ERASURE_BYTES=0
ERASURE_SHA=""

# ----- Cleanup -----
#
# The work directory holds PLAINTEXT dumps: every competitor CPF, every
# forum private message. It must not survive the process under any exit
# path, including a kill. Registered before the directory is created so
# there is no window where it exists untrapped.
cleanup() {
    local rc=$?
    if [[ -n "$RUN_DIR" && -d "$RUN_DIR" ]]; then
        rm -rf -- "$RUN_DIR"
    fi
    if (( rc != 0 )); then
        err "run failed (exit ${rc}) — NO Kuma heartbeat sent; the monitor will alert on silence"
    fi
    return 0
}
trap cleanup EXIT
trap 'exit 143' TERM
trap 'exit 130' INT

# ----- Phase: preflight -----
#
# Every human prerequisite this job depends on is something the script
# cannot create, so each one gets its own specific error. "Drive
# unreachable" and "service-account key missing" must never both surface
# as a generic rclone failure at 4am.
phase_preflight() {
    log "preflight: checking tools, configuration and connectivity"

    local tool
    for tool in mysql mysqldump age rclone curl jq gzip sha256sum tar; do
        command -v "$tool" >/dev/null 2>&1 || die "$tool not found in PATH (image built wrong?)"
    done

    local missing=() var
    for var in MYSQL_BACKUP_USER MYSQL_BACKUP_PASSWORD \
               AGE_RECIPIENT_ESCROW AGE_RECIPIENT_VERIFIER; do
        [[ -n "${!var:-}" ]] || missing+=("$var")
    done

    # DEV MODE. BACKUP_REMOTE exists so the upload, tiering and manifest
    # logic can be exercised against a local directory before the Shared
    # Drive and its service accounts exist, and so the acceptance tests in
    # docs/backup-restore.md can be run at all. Anything other than the
    # default is NOT the production destination and says so, loudly.
    if [[ "$BACKUP_REMOTE" == "gdrive:" ]]; then
        for var in GDRIVE_SA_WRITER_JSON GDRIVE_SHARED_DRIVE_ID; do
            [[ -n "${!var:-}" ]] || missing+=("$var")
        done
    else
        warn "BACKUP_REMOTE=${BACKUP_REMOTE} — this is NOT the production Shared Drive."
        warn "Nothing written by this run is a real backup. Unset BACKUP_REMOTE for production."
    fi

    (( ${#missing[@]} == 0 )) || die "required environment variables unset: ${missing[*]}"

    backup_check_recipients

    # Work directory, 0700, on a filesystem we then measure.
    RUN_DIR="${BACKUP_WORK_DIR}/run.$$"
    ( umask 077; mkdir -p "$RUN_DIR" )
    chmod 700 "$RUN_DIR"

    MYSQL_DEFAULTS_FILE="${RUN_DIR}/client.cnf"
    write_defaults_file "$MYSQL_DEFAULTS_FILE" \
        "$MYSQL_HOST" "$MYSQL_PORT" "$MYSQL_BACKUP_USER" "$MYSQL_BACKUP_PASSWORD"

    log "preflight: MySQL at ${MYSQL_HOST}:${MYSQL_PORT} as '${MYSQL_BACKUP_USER}'"
    db_query_nodb "SELECT 1" >/dev/null 2>&1 \
        || die "cannot connect to MySQL at ${MYSQL_HOST}:${MYSQL_PORT} as '${MYSQL_BACKUP_USER}'"

    # Recorded now, not at manifest time: this is the version the dump was
    # taken from, and by manifest time the server may be gone.
    MYSQL_VERSION="$(db_query_nodb "SELECT VERSION()")"
    log "preflight: server reports MySQL ${MYSQL_VERSION}"

    # Measured sizes, logged every run. These are what the retention tiers
    # were sized against; if they have grown by an order of magnitude the
    # tiers deserve a second look (see docs/backup-restore.md).
    local total_estimate=0 db estimate present
    for db in "${BACKUP_DATABASES[@]}"; do
        present="$(db_query_nodb "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='${db}'")"
        [[ "$present" == "1" ]] \
            || die "database '${db}' not visible to '${MYSQL_BACKUP_USER}' — missing GRANT, or wrong server"
        estimate="$(backup_estimated_bytes "$db")"
        total_estimate=$(( total_estimate + estimate ))
        log "preflight:   ${db} — $(human_bytes "$estimate") of table+index data"
    done
    log "preflight: total across all three — $(human_bytes "$total_estimate")"
    # The reduced dump shares the work folder with the complete one.
    total_estimate=$(( total_estimate + $(backup_estimated_bytes baja_resultados-reduced) ))

    # File sets: their folders must be mounted (a required set that is not
    # is a compose mistake, and fails here rather than as an empty archive),
    # and they count towards the space the run needs.
    local files_estimate=0 set root m bytes
    for set in "${BACKUP_FILE_SETS[@]}"; do
        root="$(backup_file_set_root "$set")"
        bytes=0
        while IFS= read -r m; do
            if [[ -d "${root}/${m}" ]]; then
                bytes=$(( bytes + $(du -sb "${root}/${m}" | cut -f1) ))
            elif backup_file_set_required "$set"; then
                die "${set}: ${root}/${m} is not mounted into the backup container — check the backup service's volumes"
            fi
        done < <(backup_file_set_members "$set")
        files_estimate=$(( files_estimate + bytes ))
        log "preflight:   ${set} — $(human_bytes "$bytes") of files"
    done

    # The erasure log's folder is mounted read-only from the host. The file
    # itself may not exist yet (no erasure recorded so far); the folder not
    # existing means the mount is missing, and a backup that silently
    # leaves the erasure log behind is how erased people come back.
    [[ -d "$(dirname "$ERASURE_LOG_PATH")" ]] \
        || die "erasure log folder $(dirname "$ERASURE_LOG_PATH") is not mounted — check ERASURE_LOG_DIR in .env and the backup service's volumes"

    # The .env copy is the one recovery path for every secret of the stack.
    [[ -f "$ENV_BACKUP_PATH" && -r "$ENV_BACKUP_PATH" ]] \
        || die "the stack's .env is not mounted at ${ENV_BACKUP_PATH} — check the backup service's volumes"

    # 3x headroom: the plaintext dump, plus its gzip, plus the age
    # artifact all coexist briefly. The dump is written to disk rather
    # than streamed precisely so a partial failure is visible, and that
    # costs space. File sets need 2x: the tarball and its age artifact.
    local need=$(( total_estimate * 3 + files_estimate * 2 )) avail_kb avail
    avail_kb="$(df -Pk "$RUN_DIR" | awk 'NR==2 {print $4}')"
    avail=$(( avail_kb * 1024 ))
    log "preflight: $(human_bytes "$avail") free on the work filesystem, need $(human_bytes "$need")"
    (( avail >= need )) || die "insufficient free disk: have $(human_bytes "$avail"), need 3x the estimated dump size plus 2x the files ($(human_bytes "$need"))"

    # Charset canary sanity: a canary over pure-ASCII rows cannot detect
    # the encoding fault it exists to detect. Soft, because an empty dev
    # database is a legitimate reason to see this.
    for db in "${BACKUP_DATABASES[@]}"; do
        local canary_sql
        canary_sql="$(backup_canary_sql "$db")"
        if ! db_query "$db" "$canary_sql" | LC_ALL=C grep -q '[^ -~]'; then
            warn "${db}: charset canary source contains no non-ASCII characters — the canary cannot prove accent fidelity for this database"
        fi
    done

    backup_configure_rclone_writer
    log "preflight: checking the Shared Drive is reachable and writable"
    rclone lsd "$BACKUP_REMOTE" >/dev/null \
        || die "cannot list ${BACKUP_REMOTE} — check GDRIVE_SA_WRITER_JSON, GDRIVE_SHARED_DRIVE_ID, and that baja-backup-writer is a Contributor on the Shared Drive"

    log "preflight: OK"
}

# ----- Phase: dump -----
#
# Per database: capture the manifest's database-side facts, then dump.
#
# The ORDER MATTERS and is the reason this is not in the manifest phase.
# `--single-transaction` snapshots at the instant mysqldump starts, so
# counts taken immediately BEFORE that instant describe very nearly the
# same data as the dump. Counts taken after the dump would be off by the
# entire dump duration — minutes, during which results are being entered
# live at an event. The residual window is the sub-second between the last
# count query and mysqldump's snapshot; `counts_taken_utc` records it so a
# spurious verification failure can be recognised as one. See the
# "Known limits" section of docs/backup-restore.md.
phase_dump() {
    log "dump: run_id=${RUN_ID}"

    local name
    for name in "${BACKUP_DUMPS[@]}"; do
        dump_one "$name"
    done

    log "dump: OK — ${#BACKUP_DUMPS[@]} dumps staged"
}

# dump_one NAME: NAME is one of BACKUP_DUMPS. A reduced dump is a mysqldump of
# its own that never reads the tables it leaves empty. It is not made by
# cutting the complete one: see the header.
dump_one() {
    local name="$1" db
    db="$(backup_dump_database "$name")"
    local sql="${RUN_DIR}/${name}.sql"
    local meta="${RUN_DIR}/dbmeta.${name}.json"

    log "dump: ${name} — capturing row counts and charset canary"

    local counts_taken canary counts_tsv objects
    counts_taken="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    counts_tsv="$(backup_table_counts "$db")"
    canary="$(backup_canary_hash "$db")"
    objects="$(backup_object_counts "$db")"

    local procedures functions triggers events
    IFS=$'\t' read -r procedures functions triggers events <<<"$objects"

    local -a excluded=()
    mapfile -t excluded < <(backup_excluded_tables "$db")

    local -a emptied=()
    local emptied_text unlisted=""
    emptied_text="$(backup_emptied_tables "$name")" \
        || die "could not list the tables that ${name} must leave empty"
    if [[ -n "$emptied_text" ]]; then mapfile -t emptied <<< "$emptied_text"; fi
    if backup_is_reduced_dump "$name"; then
        unlisted="$(backup_unlisted_tables)" || die "could not compare ${db} with the lists in backup-tables.sh"
    fi

    # jq builds the JSON so table names and counts can never produce
    # invalid output, and so the manifest cannot be corrupted by a table
    # named something unexpected.
    jq -n \
        --arg file "${name}.sql.gz.age" \
        --arg db "$db" \
        --arg counts_taken "$counts_taken" \
        --arg canary "$canary" \
        --argjson procedures "$procedures" \
        --argjson functions "$functions" \
        --argjson triggers "$triggers" \
        --argjson events "$events" \
        --argjson excluded "$(printf '%s\n' "${excluded[@]}" | jq -Rn '[inputs | select(length > 0)]')" \
        --argjson emptied "$(printf '%s\n' "$emptied_text" | jq -Rn '[inputs | select(length > 0)]')" \
        --argjson unlisted "$(printf '%s\n' "$unlisted" | jq -Rn '[inputs | select(length > 0)]')" \
        --argjson table_counts "$(printf '%s\n' "$counts_tsv" | jq -Rn '[inputs | select(length > 0) | split("\t") | {(.[0]): (.[1] | tonumber)}] | add // {}')" \
        '{
            file: $file,
            database: $db,
            counts_taken_utc: $counts_taken,
            table_counts: ($table_counts + ($emptied | map({(.): 0}) | add // {})),
            excluded_tables: $excluded,
            empty_tables: $emptied,
            unlisted_tables: $unlisted,
            routine_counts: { procedures: $procedures, functions: $functions },
            trigger_count: $triggers,
            event_count: $events,
            charset_canary_sha256: $canary
        }' > "$meta"

    log "dump: ${name} — mysqldump -> ${name}.sql"

    # --single-transaction  consistent InnoDB snapshot without blocking
    #                       writers; results are entered live during events.
    # --no-tablespaces      lets the restricted user work without PROCESS.
    # --set-gtid-purged=OFF avoids restore friction on a non-replica target.
    # --routines/--triggers/--events  the schema is not just tables.
    # --databases <name>    keeps CREATE DATABASE IF NOT EXISTS and USE in
    #                       the artifact, so a restore is one command
    #                       rather than a command plus a remembered step.
    # --add-drop-database   puts DROP DATABASE IF EXISTS before that, so a
    #                       restore REPLACES the database and can never merge
    #                       into one that is there: on a fresh server the
    #                       first MySQL boot has just loaded the dev seed
    #                       into all three. Tested by
    #                       tests/backup/dump-with-backup-user.sh in CI.
    # --default-character-set=utf8mb4  matches the rest of the stack (see
    #                       migrate.sh); several tables are still latin1 and
    #                       the connection charset is what decides whether
    #                       that round-trips or gets mangled.
    #
    # Written to a temp FILE, never piped straight to gzip/age/rclone:
    # a streaming pipeline reports success for a dump that died halfway.
    local -a opts=(
        --defaults-file="$MYSQL_DEFAULTS_FILE"
        --single-transaction
        --add-drop-database
        --routines --triggers --events
        --no-tablespaces
        --set-gtid-purged=OFF
        --default-character-set=utf8mb4
    )
    local -a base_opts=("${opts[@]}")
    local t
    for t in "${excluded[@]}" "${emptied[@]}"; do
        opts+=("--ignore-table=${db}.${t}")
    done

    # A reduced dump says so in its first line (backup-tables.sh).
    : > "$sql"
    if backup_is_reduced_dump "$name"; then
        printf '%s %s\n' "$BACKUP_REDUCED_MARK" "${emptied[*]}" > "$sql"
    fi

    # Wrapped in `timeout` because a MySQL client whose connection is
    # blackholed — a network partition, a container losing its network,
    # the host's conntrack table dropping the flow — blocks forever
    # rather than erroring. Without this, cron would pile up runs that
    # never end. --kill-after escalates if mysqldump ignores SIGTERM.
    timeout --kill-after=30s "$BACKUP_DUMP_TIMEOUT" \
        mysqldump "${opts[@]}" --databases "$db" >> "$sql" \
        || die "mysqldump of ${name} failed or exceeded BACKUP_DUMP_TIMEOUT=${BACKUP_DUMP_TIMEOUT}"

    [[ -s "$sql" ]] || die "dump of ${name} produced an empty file"

    # mysqldump's trailer is the only cheap proof the dump ran to
    # completion. Its absence means truncation even when the file is
    # otherwise well-formed SQL that imports without error.
    tail -c 4096 "$sql" | grep -q '^-- Dump completed' \
        || die "dump of ${name} has no '-- Dump completed' trailer — truncated"

    # --ignore-table leaves out the table itself, not only its rows, and the
    # code that uses it would then fail after a restore. So the structure of
    # every table left out (triggers included) goes at the end, into the database the dump is
    # already using. One that does not exist here (a migration not run yet)
    # is skipped.
    local names
    names="$(db_query_nodb "SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA='${db}' AND TABLE_NAME IN ('$(printf "%s','" "${excluded[@]}" "${emptied[@]}")') ORDER BY TABLE_NAME")" \
        || die "could not list the tables left out of ${name}"
    if [[ -n "$names" ]]; then
        local -a existing=()
        mapfile -t existing <<<"$names"
        timeout --kill-after=30s "$BACKUP_DUMP_TIMEOUT" \
            mysqldump "${base_opts[@]}" --no-data --skip-routines --skip-events "$db" "${existing[@]}" > "${sql}.structure" \
            || die "mysqldump of the structure of the tables left out of ${name} failed"
        tail -c 4096 "${sql}.structure" | grep -q '^-- Dump completed' \
            || die "the structure of the tables left out of ${name} has no '-- Dump completed' trailer — truncated"
        cat -- "${sql}.structure" >> "$sql"
        rm -f -- "${sql}.structure"
    fi

    if backup_is_reduced_dump "$name"; then check_reduced_dump "$sql"; fi

    DUMP_BYTES["$name"]="$(stat -c %s "$sql")"
    log "dump: ${name} — $(human_bytes "${DUMP_BYTES[$name]}") of SQL"
}

# Last look at a file that will be kept for years: it must have rows only for
# the tables of the "every tier" list. Read from the file itself, so it does
# not depend on what the steps above believed. mysqldump starts every line of
# rows with INSERT INTO `table`, and writes a line break inside a value as \n.
check_reduced_dump() {
    local sql="$1" with_rows wrong
    with_rows="$(LC_ALL=C awk -F'`' '/^INSERT INTO `/ { print $2 }' "$sql" | LC_ALL=C sort -u)"
    [[ -n "$with_rows" ]] || die "the reduced dump has no rows at all"
    wrong="$(LC_ALL=C comm -23 <(printf '%s\n' "$with_rows") <(backup_every_tier_tables | LC_ALL=C sort))"
    [[ -z "$wrong" ]] || die "the reduced dump has rows of: ${wrong//$'\n'/ } — nothing was uploaded"
}

# ----- Phase: files -----
#
# The file sets (backup-lib.sh, BACKUP_FILE_SETS) and the erasure log,
# staged into the run directory beside the dumps.
#
# After the dumps, not before: on results day the databases are what
# changes by the minute, so they get the earlier, tighter snapshot. Files
# are attachments and avatars, which are written once and rarely change.
phase_files() {
    local set
    for set in "${BACKUP_FILE_SETS[@]}"; do
        log "files: ${set} — archiving"
        backup_file_set_archive "$set" "$RUN_DIR"
        log "files: ${set} — $(jq -r '.file_count' "${RUN_DIR}/fileset.${set}.json") file(s), $(human_bytes "$(jq -r '.total_bytes' "${RUN_DIR}/fileset.${set}.json")")"
    done

    # The erasure log is copied first, so the entries counted, the chain
    # checked and the bytes encrypted are all the same bytes even if
    # someone records an erasure while this runs.
    local copy="${RUN_DIR}/erasure-log.jsonl"
    if [[ -f "$ERASURE_LOG_PATH" ]]; then
        cp -- "$ERASURE_LOG_PATH" "$copy"
    else
        warn "files: no erasure log at ${ERASURE_LOG_PATH} yet — backing up an empty one"
        : > "$copy"
    fi
    ERASURE_ENTRIES="$(wc -l < "$copy" | tr -d ' ')"

    # A broken chain is evidence that the log was edited, and a reason to
    # look — not a reason to stop backing it up. Recorded in the manifest;
    # the verifier reports it.
    if ERASURE_LOG_PATH="$copy" "${SCRIPT_DIR}/erasure-log.sh" verify >/dev/null 2>&1; then
        ERASURE_CHAIN_OK=true
    else
        ERASURE_CHAIN_OK=false
        warn "files: the erasure log's hash chain is BROKEN — a line was edited or removed. Run erasure-log.sh verify on the host."
    fi
    jq -n --argjson entries "$ERASURE_ENTRIES" --argjson chain "$ERASURE_CHAIN_OK" \
        '{ file: "erasure-log.jsonl.age", entries: $entries, chain_ok: $chain }' \
        > "${RUN_DIR}/erasure.json"
    log "files: erasure log — ${ERASURE_ENTRIES} entr$( (( ERASURE_ENTRIES == 1 )) && echo y || echo ies)"

    # The .env, escrow only, copied to secrets/ only when it changed.
    backup_env_stage "$ENV_BACKUP_PATH" "$RUN_DIR" "$RUN_ID"
    if [[ "$(jq -r .uploaded_this_run "${RUN_DIR}/env.manifest.json")" == "true" ]]; then
        log "files: .env changed since the last copy — a new one goes to $(jq -r .folder "${RUN_DIR}/env.manifest.json")/"
    else
        log "files: .env unchanged — the manifest points at $(jq -r .folder "${RUN_DIR}/env.manifest.json")/"
    fi

    log "files: OK"
}

# ----- Phase: encrypt -----
#
# gzip -9 for the dumps (the file sets are already gzipped tarballs), then
# age to BOTH recipients through backup_encrypt, always. Each artifact's
# facts go into artifact.<name>.json for the manifest.
phase_encrypt() {
    log "encrypt: age (escrow + verifier)"

    local db
    for db in "${BACKUP_DUMPS[@]}"; do
        local sql="${RUN_DIR}/${db}.sql"
        local gz="${sql}.gz"
        local artifact="${gz}.age"

        gzip -9 "$sql"
        gzip -t "$gz" || die "gzip of ${db} failed its own integrity test"

        ARTIFACT_SHA["$db"]="$(backup_encrypt "$gz" "$artifact")"
        rm -f -- "$gz"
        ARTIFACT_BYTES["$db"]="$(stat -c %s "$artifact")"
        jq -n --arg sha "${ARTIFACT_SHA[$db]}" \
              --argjson dump "${DUMP_BYTES[$db]}" --argjson bytes "${ARTIFACT_BYTES[$db]}" \
              '{ sha256: $sha, dump_bytes: $dump, artifact_bytes: $bytes }' \
              > "${RUN_DIR}/artifact.${db}.json"

        log "encrypt: ${db} — $(human_bytes "${ARTIFACT_BYTES[$db]}") encrypted"
    done

    local set
    for set in "${BACKUP_FILE_SETS[@]}"; do
        local tarball="${RUN_DIR}/${set}.tar.gz"
        FILESET_SHA["$set"]="$(backup_encrypt "$tarball" "${tarball}.age")"
        rm -f -- "$tarball"
        FILESET_BYTES["$set"]="$(stat -c %s "${tarball}.age")"
        jq -n --arg sha "${FILESET_SHA[$set]}" --argjson bytes "${FILESET_BYTES[$set]}" \
              '{ sha256: $sha, artifact_bytes: $bytes }' > "${RUN_DIR}/artifact.${set}.json"
        log "encrypt: ${set} — $(human_bytes "${FILESET_BYTES[$set]}") encrypted"
    done

    ERASURE_SHA="$(backup_encrypt "${RUN_DIR}/erasure-log.jsonl" "${RUN_DIR}/erasure-log.jsonl.age")"
    rm -f -- "${RUN_DIR}/erasure-log.jsonl"
    ERASURE_BYTES="$(stat -c %s "${RUN_DIR}/erasure-log.jsonl.age")"
    jq -n --arg sha "$ERASURE_SHA" --argjson bytes "$ERASURE_BYTES" \
          '{ sha256: $sha, artifact_bytes: $bytes }' > "${RUN_DIR}/artifact.erasure-log.json"

    log "encrypt: OK"
}

# ----- Phase: manifest -----
#
# ONE manifest per run, covering every artifact. It is both the contract
# the verifier checks against and the atomicity anchor: separate artifacts
# must not become independently-missing artifacts.
#
# Uploaded UNENCRYPTED so the verifier can check freshness and integrity
# without decrypting anything. It therefore carries counts and hashes
# ONLY — never a name, a CPF, an email address, or a file name from a file
# set. Anything added here in future must clear that bar.
#
# It describes the run AS CREATED. Pruning removes files from older tiers
# by design, so a manifest in monthly/ may reference artifacts that no
# longer exist; only the newest daily/ run is ever checked for manifest
# completeness.
phase_manifest() {
    log "manifest: assembling"
    backup_assemble_manifest "$RUN_DIR" "$RUN_ID" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
        "$SCRIPT_VERSION" "$MYSQL_VERSION" "$BACKUP_CODE_VERSION" > "${RUN_DIR}/manifest.json"
    backup_manifest_check_clean "${RUN_DIR}/manifest.json"
    log "manifest: OK ($(human_bytes "$(stat -c %s "${RUN_DIR}/manifest.json")"))"
}

# ----- Phase: upload -----
#
# One folder per run, and THE MANIFEST GOES LAST. Its presence is the
# commit marker for the run: a partial upload then reads as an incomplete
# run and fails verification loudly, instead of looking like a healthy
# backup with one database quietly missing.
phase_upload() {
    backup_configure_rclone_writer

    # Both tiers are derived from RUN_ID rather than from `date` a second
    # time, so the folder a run lands in always agrees with its own id —
    # and so BACKUP_RUN_ID is enough to exercise both branches in a test.
    local day_of_month="${RUN_ID:6:2}"
    local day_of_year
    day_of_year="$(date -u -d "${RUN_ID:0:4}-${RUN_ID:4:2}-${RUN_ID:6:2}" +%j)"

    # What goes to each tier is written out in backup_tier_artifacts.
    local -a tiers=(daily)
    if [[ "$day_of_month" == "01" ]]; then
        log "upload: ${RUN_ID} is the first of the month — also writing monthly/"
        tiers+=(monthly)
    fi
    if [[ "$day_of_year" == "001" ]]; then
        log "upload: ${RUN_ID} is the first of the year — also writing yearly/ (reduced baja_resultados only)"
        tiers+=(yearly)
    fi

    # Every file of every tier must be here BEFORE the first upload. A missing
    # one ends the run; nothing ever takes its place.
    local tier name
    for tier in "${tiers[@]}"; do
        for name in $(backup_tier_artifacts "$tier"); do
            [[ -s "${RUN_DIR}/${name}" && -s "${RUN_DIR}/${name}.sha256" ]] \
                || die "${name}, which belongs in ${tier}/, was not made — nothing was uploaded"
        done
    done

    backup_env_upload "$RUN_DIR"
    for tier in "${tiers[@]}"; do upload_tier "$tier"; done

    log "upload: OK"
}

upload_tier() {
    local tier="$1" name
    local dest="${tier}/${RUN_ID}"

    log "upload: -> ${BACKUP_REMOTE}${dest}/"
    for name in $(backup_tier_artifacts "$tier"); do
        rclone_put "${RUN_DIR}/${name}"        "${dest}/${name}"
        rclone_put "${RUN_DIR}/${name}.sha256" "${dest}/${name}.sha256"
    done

    # The manifest is uploaded to every tier, including those where it
    # describes artifacts that tier does not hold. It is the record of what
    # the run contained; a folder without it cannot be interpreted, and the
    # pruner is forbidden from removing one except with its whole folder.
    rclone_put "${RUN_DIR}/manifest.json" "${dest}/manifest.json"
}

# ----- Phase: report -----
#
# Reached only when every phase above succeeded.
phase_report() {
    # Tonight's copies are safe: the complete dump has the table, and the
    # reduced one leaves it empty. But if its rows should be kept for years,
    # they are not being kept, so somebody must decide. No heartbeat until then.
    local unlisted
    unlisted="$(jq -r '.artifacts["baja_resultados-reduced"].unlisted_tables | join(" ")' "${RUN_DIR}/manifest.json")"
    [[ -z "$unlisted" ]] \
        || die "uploaded, but these tables are on no list in scripts/backup-tables.sh, so monthly/ and yearly/ keep them EMPTY: ${unlisted}. Add each to a list"

    local duration=$(( $(date +%s) - START_EPOCH ))
    # A clock step during the run (ntp, or a VM resuming) can make this
    # negative. Duration is reported to Kuma as a ping value, and a
    # negative one is worse than a slightly wrong one.
    if (( duration < 0 )); then duration=0; fi

    local total=$ERASURE_BYTES db set
    for db in "${BACKUP_DUMPS[@]}"; do
        total=$(( total + ${ARTIFACT_BYTES[$db]} ))
    done
    for set in "${BACKUP_FILE_SETS[@]}"; do
        total=$(( total + ${FILESET_BYTES[$set]} ))
    done

    # Declared and assigned separately so a failure inside human_bytes is
    # not masked by `local`'s own exit status.
    local size_text msg
    size_text="$(human_bytes "$total")"
    msg="run=${RUN_ID} dumps=${#BACKUP_DUMPS[@]} file_sets=${#BACKUP_FILE_SETS[@]} size=${size_text} duration=${duration}s"
    log "report: ${msg}"

    if [[ "$BACKUP_REMOTE" != "gdrive:" ]]; then
        warn "report: BACKUP_REMOTE is not the production Drive — skipping the Kuma heartbeat so a dev run cannot mark the monitor healthy"
        return 0
    fi

    kuma_push "${KUMA_PUSH_URL_BACKUP:-}" "$msg" "$(( duration * 1000 ))"
    log "report: OK"
}

# BACKUP_RUN_ID becomes part of every remote path, and the pruner only
# recognises folders named exactly like this. Anything else — a typo, a
# "../" — must stop the run before it uploads somewhere unexpected.
check_run_id() {
    [[ "$RUN_ID" =~ ^[0-9]{8}T[0-9]{6}Z$ ]] \
        || die "run id '${RUN_ID}' is not of the form YYYYMMDDTHHMMSSZ (check BACKUP_RUN_ID)"
    date -u -d "${RUN_ID:0:4}-${RUN_ID:4:2}-${RUN_ID:6:2}" +%F >/dev/null 2>&1 \
        || die "run id '${RUN_ID}' is not a real date"
}

# ----- Dispatch -----
usage() {
    sed -n '2,/^set -euo pipefail$/p' "${BASH_SOURCE[0]}" \
        | sed -e '/^set -euo pipefail$/d' -e 's/^# \{0,1\}//'
}

main() {
    local cmd="${1:-run}"
    case "$cmd" in
        -h|--help|help)
            usage
            exit 0
            ;;
        preflight)
            START_EPOCH="$(date +%s)"
            RUN_ID="${BACKUP_RUN_ID:-$(date -u +%Y%m%dT%H%M%SZ)}"
            check_run_id
            phase_preflight
            ;;
        run)
            START_EPOCH="$(date +%s)"
            RUN_ID="${BACKUP_RUN_ID:-$(date -u +%Y%m%dT%H%M%SZ)}"
            check_run_id
            phase_preflight
            phase_dump
            phase_files
            phase_encrypt
            phase_manifest
            phase_upload
            phase_report
            log "DONE."
            ;;
        *)
            err "unknown subcommand: $cmd"
            usage
            exit 2
            ;;
    esac
}

# Sourced by baja-infra/tests/backup/run-tests.sh, which calls single
# phases against fakes; run as a command otherwise.
if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
    main "$@"
fi
