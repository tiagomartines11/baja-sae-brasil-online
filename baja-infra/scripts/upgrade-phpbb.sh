#!/usr/bin/env bash
# upgrade-phpbb.sh — move one forum to the phpBB version of its image.
#
# Usage:
#   upgrade-phpbb.sh <baja|formula> [--yes]              upgrade
#   upgrade-phpbb.sh <baja|formula> --dry-run            say what would change; write nothing
#   upgrade-phpbb.sh <baja|formula> --rollback [--yes]   undo the last upgrade
#   upgrade-phpbb.sh -h | --help
#
# --yes answers yes to every question, for the tests. On a server, read the
# questions.
#
# Build the new image first: docker compose build phpbb-baja
# How it all works, and how to do the next upgrade: docs/phpbb-upgrade.md
#
# WHY A SCRIPT
#
# A forum's code is in a Docker volume, which Docker fills from the image
# only when the volume is created. Building a new image changes nothing in a
# forum that exists. `down -v` would, by deleting the volume, and with it
# config.php, the smilies and extensions the admins added, and, outside
# production, every upload. Never do that.
#
# WHAT IT DOES, IN ORDER
#
#   1. Prints the version in the volume, the database and the image. Stops
#      if there is nothing to do, or if it would be a downgrade.
#   2. Lists what would change, and what in the volume is not phpBB's or
#      ours (it stays). Asks before going on.
#   3. Stops this forum and its cron sidecar. Nothing else.
#   4. Dumps the forum's database, whole. AFTER stopping, so that a rollback
#      loses nothing written before the upgrade. The nightly backup cannot
#      replace this dump: it leaves out sessions, "remember me" keys and the
#      search index.
#   5. Saves the volume's code.
#   6. Copies the new code in and deletes the core files phpBB dropped.
#   7. Runs phpBB's db:migrate as www-data, before the forum starts.
#   8. Starts both containers and checks versions, extensions and the page.
#
# It never reads, changes or deletes config.php, files/,
# images/avatars/upload/ or store/. In production the first two folders are
# separate mounts, and steps 5 and 6 run in a container that does not have
# them at all.
#
# IF IT STOPS HALFWAY
#
# Before step 6, nothing has changed: it starts the forum again by itself.
# From step 6 on, the forum stays stopped, because old and new code may be
# mixed. Run the same command again to finish, or --rollback to go back.
# The step reached is written to a file, since a half-copied volume can
# already claim to be the new version.
#
# Environment:
#   BAJA_ENV_FILE       the stack's .env (default: baja-infra/.env)
#   PHPBB_UPGRADE_DIR   where the dump and the saved code go (default:
#                       /srv/baja/phpbb-upgrade, or in dev
#                       baja-infra/backup-local/phpbb-upgrade). It holds
#                       personal data: delete it when the upgrade is settled.
#   PHPBB_UPGRADE_TEST_AT  test hook, "kill:STEP" or "fail:STEP": die there
#                       (tests/phpbb-upgrade/stack-test.sh)

set -euo pipefail
umask 077

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
INFRA_DIR="$(dirname "$SCRIPT_DIR")"
LOG_PREFIX="upgrade-phpbb"
# shellcheck source-path=SCRIPTDIR
# shellcheck source=./backup-lib.sh
source "$SCRIPT_DIR/backup-lib.sh"
# shellcheck source-path=SCRIPTDIR source=./compose-files.sh
source "$SCRIPT_DIR/compose-files.sh"

FORUM=""            # baja | formula
ASSUME_YES=no
COMPOSE=()
SERVICE=""          # phpbb-baja
DATABASE=""         # phpbb_baja
HAS_CRON=no
VOLUME=""           # the code volume's real name
IMAGE=""            # the image's tag
ONE_OFF=""          # name of the throwaway containers
FORUM_HOST=""
STATE_DIR=""        # this forum's folder in PHPBB_UPGRADE_DIR
RUN_DIR=""          # this upgrade's folder in there
PHASE=""            # last step written to RUN_DIR/state
STOPPED=no

usage() {
    sed -n '2,/^set -euo pipefail$/p' "${BASH_SOURCE[0]}" \
        | sed -e '/^set -euo pipefail$/d' -e 's/^# \{0,1\}//'
}

confirm() {
    local answer
    if [[ "$ASSUME_YES" == yes ]]; then
        log "$1 yes (--yes)"
        return 0
    fi
    [[ -t 0 ]] || die "this needs an answer and there is no terminal: $1"
    read -r -p "[${LOG_PREFIX}] $1 Type yes to go on: " answer
    [[ "$answer" == yes ]] || die "stopped: you did not type yes"
}

# ----- The stack -----

load_config() {
    local env_file="${BAJA_ENV_FILE:-${INFRA_DIR}/.env}" config
    [[ -f "$env_file" ]] || die "stack env not found: ${env_file}"
    load_env_file "$env_file"
    local defaults=(docker-compose.yml)
    if [[ "${ENV:-dev}" != dev ]]; then
        defaults+=(docker-compose.prod.yml)
    fi
    compose_file_args "$INFRA_DIR" "${defaults[@]}"
    COMPOSE=(docker compose --project-directory "$INFRA_DIR" "${COMPOSE_FILE_ARGS[@]}")

    SERVICE="phpbb-${FORUM}"
    DATABASE="phpbb_${FORUM}"
    if [[ "$FORUM" == baja ]]; then
        FORUM_HOST="forum.${BAJA_DOMAIN:?not set in ${env_file}}"
    else
        FORUM_HOST="${FORMULA_DOMAIN:?not set in ${env_file}}"
    fi

    # Names come from the merged compose config, never from a guess.
    config="$("${COMPOSE[@]}" config --format json)" || die "docker compose cannot read the stack's configuration"
    IMAGE="$(jq -r --arg s "$SERVICE" '.services[$s].image' <<< "$config")"
    VOLUME="$(jq -r --arg s "$SERVICE" '
        (.services[$s].volumes[] | select(.target == "/var/www/html" and .type == "volume") | .source) as $v
        | .volumes[$v].name' <<< "$config")"
    HAS_CRON="$(jq -r --arg s "${SERVICE}-cron" 'if .services[$s] then "yes" else "no" end' <<< "$config")"
    ONE_OFF="$(jq -r --arg s "$SERVICE" '.services[$s].container_name // (.name + "-" + $s)' <<< "$config")-upgrade"
    [[ -n "$VOLUME" && "$VOLUME" != null ]] || die "${SERVICE} has no code volume at /var/www/html"

    local base="${PHPBB_UPGRADE_DIR:-}"
    if [[ -z "$base" ]]; then
        if [[ "${ENV:-dev}" == dev ]]; then
            base="${INFRA_DIR}/backup-local/phpbb-upgrade"
        else
            base=/srv/baja/phpbb-upgrade
        fi
    fi
    STATE_DIR="${base}/${FORUM}"

    # `docker run -v name:/x` would CREATE a missing volume, empty.
    docker volume inspect "$VOLUME" > /dev/null 2>&1 || die "the volume ${VOLUME} does not exist: this forum was never started"
    docker image inspect "$IMAGE" > /dev/null 2>&1 || die "no image ${IMAGE}: build it first (docker compose build ${SERVICE})"
    db_query_nodb "SELECT 1" > /dev/null || die "cannot reach MySQL through the stack's mysql container: is the stack up?"
}

# As root, through the mysql container, whose own environment has the
# password: it is on no command line. Replaces backup-lib.sh's versions,
# which connect with an option file.
mysql_tool() {
    local tool="$1"
    shift
    # shellcheck disable=SC2016  # expanded inside the container
    "${COMPOSE[@]}" exec -T mysql sh -c \
        'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec "$0" -uroot --default-character-set=utf8mb4 "$@"' "$tool" "$@" < /dev/null
}
db_query_nodb() { mysql_tool mysql -BN -e "$1"; }
db_query()      { mysql_tool mysql -BN "$1" -e "$2"; }

# code_sync MODE COMMAND: docker/phpbb/code-sync.sh in a throwaway container
# with the code volume (MODE ro or rw) and nothing else: no network, no
# uploads. A writing one has a fixed name, so two can never run at once.
code_sync() {
    local name="$ONE_OFF"
    if [[ "$1" == ro ]]; then name+="-ro-$$"; fi
    docker run --rm -i --name "$name" --network none --user 0 \
        -v "${VOLUME}:/volume:$1" --entrypoint /usr/local/bin/code-sync.sh "$IMAGE" "$2"
}

# The same image as the forum service, with its network, configuration and
# mounts, but not its entrypoint, which would touch the extensions first.
forum_cli() {
    "${COMPOSE[@]}" run --rm --no-deps -T --name "$ONE_OFF" --entrypoint su-exec \
        "$SERVICE" www-data php /var/www/html/bin/phpbbcli.php "$@" < /dev/null
}

image_info()        { docker run --rm --network none --entrypoint cat "$IMAGE" "/usr/local/share/baja/phpbb/$1" 2>/dev/null; }
volume_version()    { code_sync ro version < /dev/null; }
database_version()  { db_query "$DATABASE" "SELECT config_value FROM phpbb_config WHERE config_name = 'version'"; }
active_extensions() { db_query "$DATABASE" "SELECT ext_name FROM phpbb_ext WHERE ext_active = 1 ORDER BY ext_name"; }

# older A B: whether version A comes before version B.
older() { [[ "$1" != "$2" && "$(printf '%s\n' "$1" "$2" | sort -V | head -n 1)" == "$1" ]]; }

stop_forum() {
    log "stopping ${SERVICE}$([[ "$HAS_CRON" == no ]] || echo " and ${SERVICE}-cron")"
    STOPPED=yes
    # The sidecar first, so that it does not start a run against a forum
    # that is going away.
    if [[ "$HAS_CRON" == yes ]]; then "${COMPOSE[@]}" stop "${SERVICE}-cron"; fi
    "${COMPOSE[@]}" stop "$SERVICE"
}

start_forum() {
    log "starting ${SERVICE}$([[ "$HAS_CRON" == no ]] || echo " and ${SERVICE}-cron")"
    # --no-deps: MySQL, nginx and everything else are left as they are.
    "${COMPOSE[@]}" up -d --no-deps "$SERVICE"
    if [[ "$HAS_CRON" == yes ]]; then "${COMPOSE[@]}" up -d --no-deps "${SERVICE}-cron"; fi
    STOPPED=no
}

# The forum's front page as a visitor gets it, asked for inside the nginx
# container, so that neither DNS nor Cloudflare is involved.
forum_answers() {
    local scheme=http port=80 page
    if [[ "${LISTEN_MODE:-}" == listen-tls ]]; then scheme=https port=443; fi
    page="$("${COMPOSE[@]}" exec -T nginx curl -fsSk --max-time 20 \
        --resolve "${FORUM_HOST}:${port}:127.0.0.1" "${scheme}://${FORUM_HOST}/index.php" < /dev/null 2>/dev/null)" || return 1
    [[ "$page" == *'id="phpbb"'* ]]
}

# ----- The record of an upgrade: RUN_DIR/state, KEY=value lines -----
#
#   preparing     nothing changed yet
#   copying       the volume may hold a mix of old and new code
#   copied        the new code is in, the database is old
#   migrated      both are new, the forum is not started
#   done          started and checked
#   rolling-back  the old code or database is being put back
#   rolled-back   back on the old version, started and checked
#   abandoned     stopped before anything changed

state_get() { sed -n "s/^$2=//p" "$1/state" | tail -n 1; }
state_put() { printf '%s=%s\n' "$1" "$2" >> "${RUN_DIR}/state"; }

set_phase() {
    state_put phase "$1"
    sync -f "${RUN_DIR}/state"
    PHASE="$1"
    case "${PHPBB_UPGRADE_TEST_AT:-}" in
        "kill:$1") kill -9 $$ ;;
        "fail:$1") die "test hook: failing at ${1}" ;;
    esac
}

# The newest upgrade of this forum that got as far as changing something.
last_run() {
    local dir phase found=""
    for dir in "$STATE_DIR"/*/; do
        [[ -f "${dir}state" ]] || continue
        phase="$(state_get "$dir" phase)"
        case "$phase" in ""|preparing|abandoned) ;; *) found="${dir%/}" ;; esac
    done
    printf '%s' "$found"
}

on_exit() {
    local rc=$?
    trap - EXIT
    (( rc != 0 )) || exit 0
    case "$PHASE" in
        preparing)
            err "nothing was changed"
            if [[ "$STOPPED" == yes ]]; then
                start_forum || err "and the forum did not start again: docker compose up -d --no-deps ${SERVICE}"
            fi
            rm -f -- "${RUN_DIR}"/dump.sql* "${RUN_DIR}"/code.tar.gz*
            state_put phase abandoned ;;
        copying|copied|migrated)
            err "NOT finished (reached: ${PHASE}). If the forum is stopped, that is on purpose. Either:"
            err "  finish:  $0 ${FORUM}"
            err "  go back: $0 ${FORUM} --rollback" ;;
        rolling-back)
            err "the rollback is NOT finished. Run it again: $0 ${FORUM} --rollback" ;;
    esac
    exit "$rc"
}

lock() {
    mkdir -p "$STATE_DIR" 2>/dev/null || true
    [[ -w "$STATE_DIR" ]] || die "cannot write to ${STATE_DIR}. Create it for your user: sudo install -d -m 700 -o \$USER $(dirname "$STATE_DIR")"
    exec 9> "${STATE_DIR}/.lock"
    flock -n 9 || die "another upgrade of this forum is running"
    # A container can outlive a script that was killed.
    docker rm -f "$ONE_OFF" > /dev/null 2>&1 || true
}

# ----- What would change -----

print_plan() {
    local plan="$1" action
    for action in add change delete; do
        log "$(printf '%-6s %5d files' "$action" "$(grep -c "^${action}"$'\t' "$plan" || true)")"
    done
    if grep -q $'^edited\t' "$plan"; then
        warn "core files somebody edited by hand. The upgrade replaces them; the saved code keeps your version:"
        sed -n $'s/^edited\t/    /p' "$plan"
    fi
    if grep -q $'^keep\t' "$plan"; then
        log "not from phpBB or from our image; these STAY as they are:"
        # An extension or a style is one line; anything else, one per file.
        sed -n $'s/^keep\t//p' "$plan" \
            | sed -E 's#^(ext/[^/]+/[^/]+)/.*#\1/#; s#^(styles/[^/]+)/.*#\1/ (files added to it)#' \
            | sort | uniq -c | awk '{ n = $1; $1 = ""; printf "   %s  [%d file%s]\n", $0, n, (n == 1 ? "" : "s") }'
    fi
}

# ----- Upgrade -----

take_dump() {
    log "dumping ${DATABASE}"
    # The flags of dump_one in backup-db.sh, which explains each, without
    # its excluded tables.
    mysql_tool mysqldump --single-transaction --add-drop-database --routines --triggers --events \
        --no-tablespaces --set-gtid-purged=OFF --databases "$DATABASE" > "${RUN_DIR}/dump.sql.partial" \
        || die "mysqldump failed"
    tail -c 4096 "${RUN_DIR}/dump.sql.partial" | grep -q '^-- Dump completed' || die "the dump is truncated"
    mv "${RUN_DIR}/dump.sql.partial" "${RUN_DIR}/dump.sql"
}

save_code() {
    log "saving the current code"
    code_sync ro save < /dev/null > "${RUN_DIR}/code.tar.gz.partial" || die "could not save the code"
    gzip -t "${RUN_DIR}/code.tar.gz.partial" || die "the saved code is damaged"
    mv "${RUN_DIR}/code.tar.gz.partial" "${RUN_DIR}/code.tar.gz"
}

check_space() {
    local db_kb free_kb need_kb
    db_kb="$(db_query_nodb "SELECT CEIL(COALESCE(SUM(data_length + index_length), 0) / 1024) FROM information_schema.TABLES WHERE table_schema = '${DATABASE}'")"
    free_kb="$(df -Pk "$STATE_DIR" | awk 'NR == 2 { print $4 }')"
    # The dump, the rewritten copy a rollback makes of it, and the code.
    need_kb=$(( db_kb * 3 + 200 * 1024 ))
    (( free_kb > need_kb )) || die "${STATE_DIR} has $(( free_kb / 1024 )) MB free, and this needs $(( need_kb / 1024 )) MB"
}

# check_result VERSION: the versions, the extensions that were on before, and
# the page. The entrypoint waits for MySQL and purges the cache first, so the
# page gets some time.
check_result() {
    local want="$1" got ext missing="" i
    log "checking"
    got="$(volume_version)"
    [[ "$got" == "$want" ]] || die "the files say ${got}, not ${want}"
    got="$(database_version)"
    [[ "$got" == "$want" ]] || die "the database says ${got}, not ${want}"
    for (( i = 0; i < 60; i++ )); do
        if forum_answers; then break; fi
        sleep 2
    done
    (( i < 60 )) || die "${FORUM_HOST} did not answer with a forum page in 2 minutes: docker compose logs ${SERVICE}"
    got="$(active_extensions)"
    for ext in $(state_get "$RUN_DIR" extensions); do
        grep -qxF "$ext" <<< "$got" || missing+=" ${ext}"
    done
    [[ -z "$missing" ]] || die "extensions that were enabled and no longer are:${missing}"
    log "files ${want}, database ${want}, extensions enabled: $(tr '\n' ' ' <<< "$got")"
    log "${FORUM_HOST} answers. It was down for $(( $(date +%s) - $(state_get "$RUN_DIR" stopped_at) )) s"
}

upgrade() {
    local dry_run="$1" have_files have_db to previous resume="" plan name
    to="$(image_info version)" || die "${IMAGE} was built before this script existed: docker compose build ${SERVICE}"
    previous="$(image_info previous-version)"
    have_files="$(volume_version)"
    have_db="$(database_version)"
    [[ -n "$have_files" && -n "$have_db" ]] || die "cannot read the current version (files: '${have_files}', database: '${have_db}')"
    log "${SERVICE}: files ${have_files}, database ${have_db}, new image ${to}"

    name="$(last_run)"
    if [[ -n "$name" ]]; then
        case "$(state_get "$name" phase)" in
            copying|copied|migrated) resume="$name" ;;
            rolling-back) die "a rollback was interrupted. Finish it first: $0 ${FORUM} --rollback" ;;
        esac
    fi

    if [[ -n "$resume" ]]; then
        [[ "$(state_get "$resume" to)" == "$to" ]] \
            || die "an upgrade to $(state_get "$resume" to) is unfinished, and the image is now ${to}. Go back first: $0 ${FORUM} --rollback"
        log "an upgrade was interrupted (reached: $(state_get "$resume" phase)); this continues it"
    else
        if [[ "$have_files" == "$to" && "$have_db" == "$to" ]]; then
            log "nothing to do"
            return 0
        fi
        if older "$to" "$have_files" || older "$to" "$have_db"; then
            die "that would be a DOWNGRADE, which phpBB does not support. Was the image built from an old checkout?"
        fi
        if [[ "$have_files" == "$to" ]] || older "$have_files" "$have_db"; then
            die "files and database are on different versions, and no upgrade is unfinished: somebody restored one without the other. See \"Files and database disagree\" in docs/phpbb-upgrade.md"
        fi
        [[ "$have_files" == "$previous" ]] \
            || die "this image upgrades from ${previous}, not from ${have_files}. Set PHPBB_PREVIOUS_VERSION and its SHA-256 in the Dockerfile and build again"
    fi

    name="$(db_query "$DATABASE" "SELECT config_value FROM phpbb_config WHERE config_name = 'server_name'")"
    if [[ "$name" != "$FORUM_HOST" ]]; then
        warn "the forum's \"Domain name\" setting is '${name}', and it is served as ${FORUM_HOST}. Since 3.3.16 phpBB always trusts the setting: fix it in the ACP (General > Server settings) before going on"
    fi

    plan="$(mktemp)"
    # shellcheck disable=SC2064  # the name as it is now
    trap "rm -f -- '$plan'" RETURN
    code_sync ro plan < /dev/null > "$plan" || die "could not compare the volume with the image"
    print_plan "$plan"
    if [[ "$dry_run" == yes ]]; then
        log "every file:"
        grep -E $'^(add|change|delete)\t' "$plan" || true
        log "then db:migrate would take the database from ${have_db} to ${to}"
        log "dry run: nothing was written"
        return 0
    fi
    if grep -qE $'^keep\t(ext|styles)/' "$plan"; then
        confirm "Extensions or styles above are not ours. Have you checked that they work with phpBB ${to}?"
    fi

    lock
    check_space
    trap on_exit EXIT
    trap 'exit 143' TERM
    trap 'exit 130' INT
    trap 'exit 129' HUP

    if [[ -n "$resume" ]]; then
        RUN_DIR="$resume"
        PHASE="$(state_get "$RUN_DIR" phase)"
        stop_forum
    else
        confirm "Stop ${FORUM_HOST} and upgrade it from ${have_files} to ${to}?"
        # A run killed before it changed anything left a partial dump.
        for name in "$STATE_DIR"/*/; do
            if [[ -f "${name}state" && "$(state_get "$name" phase)" == preparing ]]; then rm -rf -- "$name"; fi
        done
        RUN_DIR="${STATE_DIR}/$(date -u +%Y%m%dT%H%M%SZ)"
        mkdir "$RUN_DIR"
        state_put from "$have_files"
        state_put to "$to"
        state_put extensions "$(active_extensions | tr '\n' ' ')"
        cp "$plan" "${RUN_DIR}/plan.txt"
        state_put upgraded_at "$(date +%s)"
        state_put stopped_at "$(date +%s)"
        state_put phase preparing
        PHASE=preparing
        stop_forum
        take_dump
        save_code
        # The test hook's last chance to stop before anything changes.
        [[ "${PHPBB_UPGRADE_TEST_AT:-}" != fail:prepared ]] || die "test hook: failing before the copy"
        set_phase copying
    fi

    # Always compared again from what is on disk, so repeating it is safe,
    # and on a volume that is already right it does nothing.
    log "copying the new code"
    code_sync rw apply < /dev/null
    if [[ "$PHASE" == copying ]]; then set_phase copied; fi

    log "clearing the cache and running db:migrate"
    code_sync rw clear-cache < /dev/null
    forum_cli db:migrate 2>&1 | tee -a "${RUN_DIR}/migrate.log" || die "db:migrate failed, see above and ${RUN_DIR}/migrate.log"
    forum_cli cache:purge
    if [[ "$PHASE" == copied ]]; then set_phase migrated; fi

    start_forum
    check_result "$to"
    set_phase "done"
    log "done. The way back, for as long as you keep it: $0 ${FORUM} --rollback"
    log "It is in ${RUN_DIR}, with personal data. Delete that folder once the upgrade is settled."
}

# ----- Rollback -----

rollback() {
    local from to since posts
    RUN_DIR="$(last_run)"
    [[ -n "$RUN_DIR" ]] || die "no upgrade to undo in ${STATE_DIR}"
    PHASE="$(state_get "$RUN_DIR" phase)"
    [[ "$PHASE" != rolled-back ]] || die "the last upgrade was already undone"
    from="$(state_get "$RUN_DIR" from)"
    to="$(state_get "$RUN_DIR" to)"
    since="$(state_get "$RUN_DIR" upgraded_at)"
    if [[ ! -s "${RUN_DIR}/dump.sql" || ! -s "${RUN_DIR}/code.tar.gz" ]]; then
        PHASE=""
        die "the dump or the saved code is gone from ${RUN_DIR}"
    fi
    # The image has the list of files the upgrade brought. Another version's
    # list would leave some of them behind.
    [[ "$(image_info version)" == "$to" ]] || { PHASE=""; die "the image is no longer ${to}, the version to undo: build that one again"; }

    log "undoing the upgrade of $(date -d "@${since}" '+%d/%m/%Y %H:%M'): ${SERVICE} goes from ${to} back to ${from}"
    warn "EVERYTHING written to this forum's database since then is lost: posts, messages, new accounts, settings"
    # The database may be half restored if this is a second try.
    if posts="$(db_query "$DATABASE" "SELECT COUNT(*) FROM phpbb_posts WHERE post_time >= ${since}" 2>/dev/null)"; then
        warn "that includes ${posts} post(s)"
    fi
    confirm "Go back to ${from}?"

    lock
    trap on_exit EXIT
    trap 'exit 143' TERM
    trap 'exit 130' INT
    trap 'exit 129' HUP
    if [[ "$PHASE" != rolling-back ]]; then
        state_put stopped_at "$(date +%s)"
        set_phase rolling-back
    fi
    stop_forum
    log "putting the code back"
    code_sync rw restore < "${RUN_DIR}/code.tar.gz"
    code_sync rw clear-cache < /dev/null
    log "putting the database back"
    "${SCRIPT_DIR}/restore-db.sh" "${RUN_DIR}/dump.sql" --into "$DATABASE" --replace > "${RUN_DIR}/restore.log" \
        || { cat "${RUN_DIR}/restore.log"; die "the database was not restored"; }
    start_forum
    check_result "$from"
    set_phase rolled-back
    log "back on ${from}"
}

main() {
    local mode=upgrade
    while (( $# > 0 )); do
        case "$1" in
            -h|--help) usage; exit 0 ;;
            --dry-run) [[ "$mode" == upgrade ]] || die "--dry-run and --rollback do not go together"; mode=dry-run ;;
            --rollback) [[ "$mode" == upgrade ]] || die "--dry-run and --rollback do not go together"; mode=rollback ;;
            --yes) ASSUME_YES=yes ;;
            baja|formula) [[ -z "$FORUM" ]] || die "one forum at a time"; FORUM="$1" ;;
            *) err "unknown argument: $1"; usage >&2; exit 2 ;;
        esac
        shift
    done
    [[ -n "$FORUM" ]] || { usage >&2; exit 2; }
    local tool
    for tool in docker jq perl flock; do
        command -v "$tool" > /dev/null 2>&1 || die "$tool not found"
    done
    load_config
    case "$mode" in
        upgrade) upgrade no ;;
        dry-run) upgrade yes ;;
        rollback) rollback ;;
    esac
}

main "$@"
