#!/usr/bin/env bash
# The phpBB upgrade, for real: real images, real MySQL, real forums.
#
# WHAT THIS IS ABOUT, IF YOU HAVE NEVER SEEN IT
#
# A forum has two halves. Its CODE (the PHP files) lives in a Docker
# "volume", a disk that outlives the container using it. Its CONTENT (posts,
# users, settings) lives in the MySQL database. Upgrading phpBB means
# changing both, in step, without harming what people put there: uploaded
# files, avatars, smilies, extensions, and config.php with the password.
#
# scripts/upgrade-phpbb.sh does that. This test starts forums on the OLD
# version, runs that script on them, and looks at the result.
#
# THE THREE PARTS
#
# Each starts its own small stack, so they can run at the same time:
#
#   upgrade      Baja, set up as in production. Dry run, upgrade, a second
#                run, what must survive, the other forum left alone, rollback.
#   interrupted  Fórmula, set up as in development. The script fails or is
#                killed at the worst moments, and must recover. Refusals.
#   login        Baja. After an upgrade, a judge logs in on the forum and the
#                judge area recognises them, "Lembrar-me" included.
#
# HOW TO RUN, from the repository root:
#
#     baja-infra/tests/phpbb-upgrade/stack-test.sh             # all, together
#     baja-infra/tests/phpbb-upgrade/stack-test.sh login       # one
#
# Needs Docker, git, jq and perl. The first run builds four images, which
# takes some minutes; after that a part takes a few. Everything it creates
# has "-49-" and the part's name in its name, publishes no port, and is
# removed at the end, so it can run next to a dev stack. Images are kept, to
# make the next run fast.

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
INFRA="$(cd "${HERE}/../.." && pwd)"
REPO="$(dirname "$INFRA")"
# The last commit whose images and dev databases are on phpBB 3.3.15. The
# test starts from those. For the next upgrade, move it to the last commit
# on the version you are leaving. (CI fetches it.)
OLD_REF="${OLD_REF:-48b12571a963a3c19685d75d0826033746036f4b}"
OLD=3.3.15
NEW=3.3.20

# ----- With no part named: run the three at once -----
if (( $# == 0 )); then
    LOGS="$(mktemp -d)"
    declare -A PIDS=()
    for part in upgrade interrupted login; do
        "$0" "$part" > "${LOGS}/${part}.log" 2>&1 &
        PIDS[$part]=$!
    done
    status=0
    for part in upgrade interrupted login; do
        wait "${PIDS[$part]}" || status=1
        cat "${LOGS}/${part}.log"
    done
    rm -rf -- "$LOGS"
    exit "$status"
fi

PART="$1"
case "$PART" in
    upgrade) FORUMS=(baja formula) ;;
    interrupted) FORUMS=(formula) ;;
    login) FORUMS=(baja) ;;
    *) echo "unknown part: ${PART}" >&2; exit 2 ;;
esac

# ----- Small helpers -----

say()  { printf '[%s] %s\n' "$PART" "$*"; }
ok()   { printf '[%s]   ok   %s\n' "$PART" "$*"; }
fail() { printf '[%s]   FAIL %s\n' "$PART" "$*" >&2; exit 1; }
# same GOT WANTED WHAT: the heart of the test. Both must be equal.
same() { [[ "$1" == "$2" ]] || fail "$3: got '$1', expected '$2'"; ok "$3"; }

for tool in docker git jq perl; do
    command -v "$tool" > /dev/null 2>&1 || fail "${tool} is required"
done
git -C "$REPO" cat-file -e "${OLD_REF}^{commit}" 2>/dev/null \
    || fail "commit ${OLD_REF} is not in this clone: git fetch origin ${OLD_REF}"

TMP="$(mktemp -d)"
SUFFIX="49-${PART}"
PROJECT="baja-49-${PART}"
mkdir -p "${TMP}/old" "${TMP}/data/files" "${TMP}/data/avatars" "${TMP}/upgrades"
git -C "$REPO" archive "$OLD_REF" | tar -x -C "${TMP}/old"

# The judge area's code. A copy, because its container writes into the folder.
cp -r "${REPO}/baja-php" "${TMP}/baja-php"

# The stack's settings: the example ones, plus what the test needs. Last
# value wins, so adding to the end is enough.
ENV_FILE="${TMP}/test.env"
{
    cat "${INFRA}/.env.example"
    echo "COMPOSE_PROJECT_NAME=${PROJECT}"
    echo "COMPOSE_FILE=docker-compose.yml:tests/phpbb-upgrade/docker-compose.test.yml"
    echo "TEST_SUFFIX=${SUFFIX}"
    echo "TEST_OLD_INFRA=${TMP}/old/baja-infra"
    echo "TEST_DATA=${TMP}/data"
    echo "BAJA_APP_PATH=${TMP}/baja-php"
} > "$ENV_FILE"
COMPOSE=(docker compose --project-directory "$INFRA" --env-file "$ENV_FILE" -p "$PROJECT"
         -f "${INFRA}/docker-compose.yml" -f "${HERE}/docker-compose.test.yml")

# upgrade_phpbb ARGS...: the script under test, on this test's stack.
upgrade_phpbb() {
    BAJA_ENV_FILE="$ENV_FILE" PHPBB_UPGRADE_DIR="${TMP}/upgrades" \
        "${INFRA}/scripts/upgrade-phpbb.sh" "$@" < /dev/null
}

cleanup() {
    local status=$?
    if (( status != 0 )); then
        say "the forums' last log lines, for the record:"
        "${COMPOSE[@]}" logs --no-color --tail 25 phpbb-baja phpbb-baja-cron phpbb-formula 2>/dev/null || true
    fi
    "${COMPOSE[@]}" down -v --remove-orphans > /dev/null 2>&1 || true
    # Containers wrote here as root and as www-data, so a container cleans up.
    docker run --rm -v "${TMP}:/t" alpine:3 sh -c 'rm -rf /t/*' > /dev/null 2>&1 || true
    rm -rf -- "$TMP"
    if (( status == 0 )); then say "passed"; else say "FAILED"; fi
}
trap cleanup EXIT

sql() {
    # shellcheck disable=SC2016  # expanded inside the container
    "${COMPOSE[@]}" exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot -BN -e "$0"' "$1" < /dev/null
}

# in_volume FORUM COMMAND: runs a shell command inside a forum's code volume.
in_volume() {
    docker run --rm --network none --entrypoint sh -w /volume \
        -v "${PROJECT}_phpbb_$1_html:/volume" "baja-phpbb-$1-49:new" -c "$2"
}

files_version()    { in_volume "$1" "sed -n \"s/.*'PHPBB_VERSION', '\\(.*\\)'.*/\\1/p\" includes/constants.php"; }
database_version() { sql "SELECT config_value FROM phpbb_$1.phpbb_config WHERE config_name = 'version'"; }

# list_files FORUM LIST [times]: writes down, one line per file in the volume,
# its content (as a "fingerprint", a short code that changes if a single byte
# does), owner and permissions, and with "times" its date too. Comparing the
# lists from before and after proves what did NOT change. cache/ is left out:
# a running forum rewrites it all the time. So is the log db:migrate writes in
# store/, a folder the script never touches: it stays, even after a rollback.
list_files() {
    local format='%n %u %a'
    if [[ "${3:-}" == times ]]; then format='%n %u %a %Y'; fi
    in_volume "$1" "find . -path ./cache -prune -o -type f ! -path './store/migrations_*.log' -print0 | sort -z > /tmp/l
        xargs -0 sha256sum < /tmp/l; xargs -0 stat -c '${format}' < /tmp/l" > "${TMP}/$2"
}
same_files() {
    diff "${TMP}/$1" "${TMP}/$2" | head -20 >&2 || true
    cmp -s "${TMP}/$1" "${TMP}/$2" || fail "$3: the lines above differ"
    ok "$3"
}
# One fingerprint for every row of every table of a forum's database.
tables_fingerprint() {
    local db="phpbb_$1" tables
    tables="$(sql "SET SESSION group_concat_max_len = 100000; SELECT GROUP_CONCAT(table_schema, '.', table_name) FROM information_schema.tables WHERE table_schema = '${db}'")"
    sql "CHECKSUM TABLE ${tables}" | sha256sum
}

# list_content FORUM LIST: writes down, one line per row, what people would
# miss: posts, topics, private messages, groups, bots and accounts. Of the
# accounts, not every column: phpBB itself rewrites a few of the anonymous
# visitor's (last visit, a random code) whenever somebody opens a page.
list_content() {
    local db="phpbb_$1"
    {
        # shellcheck disable=SC2016  # expanded inside the container
        "${COMPOSE[@]}" exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysqldump -uroot \
            --no-create-info --skip-extended-insert --compact --no-tablespaces --set-gtid-purged=OFF "$@"' \
            sh "$db" phpbb_posts phpbb_topics phpbb_privmsgs phpbb_groups phpbb_user_group phpbb_bots phpbb_migrations < /dev/null
        sql "SELECT user_id, user_type, group_id, username, user_password, user_email, user_posts, user_avatar FROM ${db}.phpbb_users ORDER BY user_id"
    } > "${TMP}/$2"
}

container_started() { docker inspect -f '{{.Id}} {{.State.StartedAt}}' "$("${COMPOSE[@]}" ps -aq "$1")"; }
is_running()        { [[ -n "$("${COMPOSE[@]}" ps -q --status running "$1")" ]]; }

# page HOST PATH: the status code a visitor gets, e.g. 200, or 404.
page() {
    "${COMPOSE[@]}" exec -T nginx curl -s -o /dev/null -w '%{http_code}' --max-time 20 \
        -H "Host: $1" "http://127.0.0.1$2" < /dev/null || true
}
host_of() { if [[ "$1" == baja ]]; then echo forum.baja.local; else echo forum.formula.local; fi; }

wait_for() {
    local what="$1" i
    shift
    for (( i = 0; i < 90; i++ )); do
        if "$@"; then return 0; fi
        sleep 2
    done
    fail "waited 3 minutes for ${what}"
}
mysql_healthy() { [[ "$(docker inspect -f '{{.State.Health.Status}}' "$("${COMPOSE[@]}" ps -aq mysql)")" == healthy ]]; }
# Runs it, instead of looking for the file: Composer puts vendor/bin/phpunit
# there a moment before vendor/autoload.php, without which it cannot start.
app_ready()     { "${COMPOSE[@]}" exec -T baja-app vendor/bin/phpunit --version < /dev/null > /dev/null 2>&1; }
forum_up()      { [[ "$(page "$(host_of "$1")" /index.php)" == 200 ]]; }
# The sidecar works once as it starts. After that it sleeps for an hour, so
# from then on nothing but the test touches the forum.
cron_ran() {
    local log
    log="$("${COMPOSE[@]}" logs --no-color phpbb-baja-cron 2>&1)"
    [[ "$log" == *'cron:run completed'* ]]
}

# ----- Before every part: forums running on the old version -----

say "building the images (old ${OLD}, new ${NEW})..."
builds=()
for forum in "${FORUMS[@]}"; do
    docker build -q -f "${TMP}/old/baja-infra/phpbb-${forum}/Dockerfile" -t "baja-phpbb-${forum}-49:old" "${TMP}/old" > /dev/null &
    builds+=($!)
    docker build -q -f "${INFRA}/phpbb-${forum}/Dockerfile" -t "baja-phpbb-${forum}-49:new" "$REPO" > /dev/null &
    builds+=($!)
done
for pid in "${builds[@]}"; do wait "$pid" || fail "an image did not build"; done

services=(nginx)
for forum in "${FORUMS[@]}"; do
    docker tag "baja-phpbb-${forum}-49:old" "baja-phpbb-${forum}-${SUFFIX}:latest"
    services+=("phpbb-${forum}")
done

say "starting MySQL and the forum(s) on ${OLD}..."
"${COMPOSE[@]}" up -d --quiet-pull mysql > /dev/null 2>&1
wait_for "MySQL" mysql_healthy
"${COMPOSE[@]}" up -d --quiet-pull --no-deps "${services[@]}" > /dev/null 2>&1
for forum in "${FORUMS[@]}"; do
    wait_for "the ${forum} forum" forum_up "$forum"
    same "$(files_version "$forum") $(database_version "$forum")" "$OLD $OLD" "${forum} starts with files and database on ${OLD}"
done
# After the forum: a sidecar that starts first fails its first try, and the
# next one is an hour away.
if [[ " ${FORUMS[*]} " == *" baja "* ]]; then
    "${COMPOSE[@]}" up -d --no-deps phpbb-baja-cron > /dev/null 2>&1
    wait_for "the cron sidecar" cron_ran
fi

# Building the new image and giving it the name the stack uses is all an
# operator does before running the script. It must change nothing by itself.
new_images() {
    local forum
    for forum in "${FORUMS[@]}"; do
        docker tag "baja-phpbb-${forum}-49:new" "baja-phpbb-${forum}-${SUFFIX}:latest"
    done
}

# plant FORUM: puts into a forum the kind of things people put there.
plant() {
    in_volume "$1" '
        mkdir -p ext/fake/extra styles/fakestyle
        echo "<?php // an extension an admin installed" > ext/fake/extra/ext.php
        echo "an extra style" > styles/fakestyle/style.cfg
        echo "a smiley an admin uploaded" > images/smilies/fake-smiley.gif
        echo "// a line an admin added" >> config.php'
}
PLANTED="ext/fake/extra/ext.php styles/fakestyle/style.cfg images/smilies/fake-smiley.gif config.php"

# ======================================================================
part_upgrade() {
    local before after tables_t other_tables other_started nginx_started mysql_started

    say "adding what an upgrade must not touch"
    plant baja
    # In production the uploads are folders of the server, outside the volume.
    # Written by a container because they belong to the forum's user.
    docker run --rm -v "${TMP}/data:/d" alpine:3 sh -c \
        'echo "a fake attachment" > /d/files/2_fake; echo "a fake avatar" > /d/avatars/fake_2.png; chown 82:82 /d/files/2_fake /d/avatars/fake_2.png'
    before="$(in_volume baja "sha256sum ${PLANTED}")"
    # A real core file of 3.3.15 that newer versions no longer have.
    in_volume baja 'test -f includes/ucp/ucp_login_link.php' || fail "the old core file this test relies on is not there"
    list_files baja before-upgrade
    list_content baja content-before
    new_images

    say "DRY RUN: says what would happen, writes nothing"
    list_files baja before-dry times
    tables_t="$(tables_fingerprint baja)"
    upgrade_phpbb baja --dry-run > "${TMP}/dry.log" 2>&1 || { cat "${TMP}/dry.log"; fail "the dry run failed"; }
    list_files baja after-dry times
    same_files before-dry after-dry "dry run: not one file changed, not even its date"
    same "$(tables_fingerprint baja)" "$tables_t" "dry run: not one row of any table changed"
    same "$(ls -A "${TMP}/upgrades")" "" "dry run: no dump and no saved code were made"
    grep -q $'^delete\tincludes/ucp/ucp_login_link.php$' "${TMP}/dry.log" || fail "the dry run does not list the old core file as deleted"
    grep -q 'ext/fake/extra/' "${TMP}/dry.log" || fail "the dry run does not mention the extra extension"
    ok "dry run: lists the old core file to delete and the extra extension to keep"

    say "UPGRADE of Baja, with the Fórmula forum watching"
    list_files formula formula-before times
    other_tables="$(tables_fingerprint formula)"
    other_started="$(container_started phpbb-formula)"
    nginx_started="$(container_started nginx)"
    mysql_started="$(container_started mysql)"
    upgrade_phpbb baja --yes > "${TMP}/up.log" 2>&1 || { cat "${TMP}/up.log"; fail "the upgrade failed"; }
    say "what the script printed:"
    sed 's/^/        /' "${TMP}/up.log"
    same "$(files_version baja) $(database_version baja)" "$NEW $NEW" "files and database say ${NEW}"
    after="$(in_volume baja "sha256sum ${PLANTED}")"
    same "$after" "$before" "config.php, the extra extension, style and smiley are byte for byte the same"
    same "$(cat "${TMP}/data/files/2_fake") / $(cat "${TMP}/data/avatars/fake_2.png")" "a fake attachment / a fake avatar" "the attachment and the avatar are the same"
    same "$(in_volume baja 'ls includes/ucp/ucp_login_link.php vendor/symfony/polyfill-php72 2>/dev/null' || true)" "" "the core files ${NEW} dropped are gone"
    same "$(in_volume baja 'find . -path ./files -prune -o -path ./images/avatars/upload -prune -o -type f ! -user www-data ! -path "./ext/baja/*" ! -path "./ext/fake/*" ! -path "./styles/fakestyle/*" ! -name fake-smiley.gif ! -name config.php.template -print')" "" "every phpBB file belongs to the web server's user"
    same "$(page forum.baja.local /index.php) $(page forum.baja.local /app.php/baja/keepalive)" "200 204" "the forum and our baja/auth extension answer"
    same "$(page forum.baja.local /composer.json) $(page forum.baja.local /composer.lock) $(page forum.baja.local /install.off/app.php)" "404 404 404" "nginx does not serve composer.json, composer.lock or the installer's folder"
    is_running phpbb-baja-cron || fail "the cron sidecar is not running"
    ok "the cron sidecar is running again"

    list_files formula formula-after times
    same_files formula-before formula-after "BOTH FORUMS: not one of Fórmula's files changed"
    same "$(tables_fingerprint formula)" "$other_tables" "BOTH FORUMS: not one of Fórmula's rows changed"
    same "$(container_started phpbb-formula)|$(container_started nginx)|$(container_started mysql)" \
        "${other_started}|${nginx_started}|${mysql_started}" "BOTH FORUMS: Fórmula, nginx and MySQL were never restarted"

    say "RUN IT TWICE: the second run has nothing to do"
    wait_for "the cron sidecar" cron_ran
    list_files baja before-twice times
    tables_t="$(tables_fingerprint baja)"
    upgrade_phpbb baja --yes > "${TMP}/twice.log" 2>&1 || { cat "${TMP}/twice.log"; fail "the second run failed"; }
    grep -q 'nothing to do' "${TMP}/twice.log" || fail "the second run did not say 'nothing to do'"
    list_files baja after-twice times
    same_files before-twice after-twice "second run: no file changed"
    same "$(tables_fingerprint baja)" "$tables_t" "second run: no row changed"

    say "ROLLBACK: back to ${OLD}, as if nothing had happened"
    # Something written after the upgrade. A rollback loses it, and must say so.
    sql "INSERT INTO phpbb_baja.phpbb_posts (topic_id, forum_id, poster_id, post_time, post_subject, post_text) VALUES (1, 2, 2, UNIX_TIMESTAMP(), 'fake', 'fake')"
    upgrade_phpbb baja --rollback --yes > "${TMP}/back.log" 2>&1 || { cat "${TMP}/back.log"; fail "the rollback failed"; }
    grep -q 'that includes 1 post(s)' "${TMP}/back.log" || fail "the rollback did not say that 1 post would be lost"
    ok "rollback: warned that 1 post would be lost"
    same "$(files_version baja) $(database_version baja)" "$OLD $OLD" "rollback: files and database say ${OLD}"
    list_files baja after-rollback
    same_files before-upgrade after-rollback "rollback: every file is exactly what it was before the upgrade"
    list_content baja content-after
    same_files content-before content-after "rollback: posts, messages, accounts, groups and bots are exactly what they were"
    same "$(page forum.baja.local /index.php) $(page forum.baja.local /app.php/baja/keepalive)" "200 204" "rollback: the forum answers"
    if upgrade_phpbb baja --rollback --yes > /dev/null 2>&1; then fail "a second rollback was accepted"; fi
    ok "rollback: a second one is refused"
}

# ======================================================================
part_interrupted() {
    local before started

    plant formula
    # In development the uploads are inside the volume.
    in_volume formula 'echo "a fake attachment" > files/2_fake; echo "a fake avatar" > images/avatars/upload/fake_2.png'
    PLANTED+=" files/2_fake images/avatars/upload/fake_2.png"
    before="$(in_volume formula "sha256sum ${PLANTED}")"

    say "REFUSALS: when in doubt, it does not start"
    if upgrade_phpbb formula --yes > "${TMP}/r.log" 2>&1; then fail "it accepted an image without version information"; fi
    grep -q 'built before this script existed' "${TMP}/r.log" || { cat "${TMP}/r.log"; fail "wrong message for an old image"; }
    ok "refuses while the new image was not built"
    new_images
    sql "UPDATE phpbb_formula.phpbb_config SET config_value = '3.3.99' WHERE config_name = 'version'"
    if upgrade_phpbb formula --yes > "${TMP}/r.log" 2>&1; then fail "it accepted a downgrade"; fi
    grep -q DOWNGRADE "${TMP}/r.log" || { cat "${TMP}/r.log"; fail "wrong message for a downgrade"; }
    sql "UPDATE phpbb_formula.phpbb_config SET config_value = '${OLD}' WHERE config_name = 'version'"
    ok "refuses a downgrade"
    started="$(container_started phpbb-formula)"
    if upgrade_phpbb formula > "${TMP}/r.log" 2>&1; then fail "it went ahead without an answer"; fi
    same "$(container_started phpbb-formula)" "$started" "without an answer to its question, it does not touch the forum"

    say "FAILS BEFORE CHANGING ANYTHING: the forum comes back by itself"
    if PHPBB_UPGRADE_TEST_AT=fail:prepared upgrade_phpbb formula --yes > "${TMP}/f.log" 2>&1; then fail "the forced failure did not happen"; fi
    wait_for "the forum to come back" forum_up formula
    same "$(files_version formula) $(database_version formula)" "$OLD $OLD" "still on ${OLD}, and answering"
    same "$(find "${TMP}/upgrades" -name 'dump.sql*')" "" "the dump of the failed try was deleted (it has personal data)"

    # "kill -9" is the rudest way to stop a program: it gets no chance to
    # clean up. A power cut looks the same.
    say "KILLED IN THE MIDDLE OF THE COPY"
    if PHPBB_UPGRADE_TEST_AT=kill:copying upgrade_phpbb formula --yes > "${TMP}/k.log" 2>&1; then fail "it was not killed"; fi
    # Copy a single new file by hand, the one with the version number: the
    # nastiest half-copy there is, since the forum now CLAIMS to be new.
    in_volume formula 'cp -p /var/www/html/includes/constants.php includes/constants.php'
    same "$(files_version formula) $(database_version formula)" "$NEW $OLD" "the files claim ${NEW}, although only one was copied"
    if is_running phpbb-formula; then fail "the half-copied forum is running"; fi
    ok "the forum stays stopped meanwhile"

    say "RUN AGAIN, and KILLED AGAIN, now after the copy"
    if PHPBB_UPGRADE_TEST_AT=kill:copied upgrade_phpbb formula --yes > "${TMP}/k.log" 2>&1; then fail "it was not killed"; fi
    grep -q 'reached: copying' "${TMP}/k.log" || { cat "${TMP}/k.log"; fail "it did not notice the interrupted upgrade"; }
    same "$(database_version formula)" "$OLD" "the database is still on ${OLD}"

    say "RUN AGAIN: it finishes"
    upgrade_phpbb formula --yes > "${TMP}/k.log" 2>&1 || { cat "${TMP}/k.log"; fail "it did not finish"; }
    grep -q 'reached: copied' "${TMP}/k.log" || fail "it did not notice the interrupted upgrade"
    same "$(files_version formula) $(database_version formula)" "$NEW $NEW" "files and database say ${NEW}"
    same "$(in_volume formula "sha256sum ${PLANTED}")" "$before" "config.php, uploads, extension, style and smiley are byte for byte the same"
    same "$(in_volume formula 'ls includes/ucp/ucp_login_link.php 2>/dev/null' || true)" "" "the old core file is gone"
    same "$(page forum.formula.local /index.php)" 200 "the forum answers"

    say "KILLED DURING A ROLLBACK: running it again finishes that too"
    if PHPBB_UPGRADE_TEST_AT=kill:rolling-back upgrade_phpbb formula --rollback --yes > "${TMP}/k.log" 2>&1; then fail "it was not killed"; fi
    if upgrade_phpbb formula --yes > "${TMP}/k.log" 2>&1; then fail "an upgrade was accepted in the middle of a rollback"; fi
    upgrade_phpbb formula --rollback --yes > "${TMP}/k.log" 2>&1 || { cat "${TMP}/k.log"; fail "the rollback did not finish"; }
    same "$(files_version formula) $(database_version formula)" "$OLD $OLD" "back on ${OLD}"
    same "$(in_volume formula "sha256sum ${PLANTED}")" "$before" "and what people added is still the same"
}

# ======================================================================
part_login() {
    new_images
    say "upgrading Baja, and starting the judge area next to it"
    ( upgrade_phpbb baja --yes > "${TMP}/up.log" 2>&1 ) &
    local upgrading=$!
    "${COMPOSE[@]}" build -q baja-app > /dev/null
    "${COMPOSE[@]}" up -d --quiet-pull --no-deps redis baja-app > /dev/null 2>&1
    wait "$upgrading" || { cat "${TMP}/up.log"; fail "the upgrade failed"; }
    same "$(files_version baja) $(database_version baja)" "$NEW $NEW" "files and database say ${NEW}"
    wait_for "the judge area (it installs its libraries)" app_ready

    # The databases are the old ones, and the judge area is today's. So first
    # what every release does, and then what gives each user their forum
    # account: without it nobody has access (docs/rbac.md, "Whose row is it").
    # As root, because some migrations create triggers.
    say "bringing the judge area's old database up to today's code"
    # shellcheck disable=SC2016  # expanded inside the container
    "${COMPOSE[@]}" exec -T baja-app sh -c './propel migration:migrate --connection="resultados=mysql:host=$PHPBB_DB_HOST;dbname=baja_resultados;user=root;password=devrootpass"' \
        < /dev/null > "${TMP}/migrate.log" 2>&1 || { cat "${TMP}/migrate.log"; fail "the migrations failed"; }
    "${COMPOSE[@]}" exec -T baja-app php scripts/vincular-contas.php --apply \
        < /dev/null > "${TMP}/accounts.log" 2>&1 || { cat "${TMP}/accounts.log"; fail "the users could not be tied to their forum accounts"; }
    cat "${TMP}/accounts.log"

    # These tests exist since BAJAAPP-86 and are run by hand in development.
    # They behave like a browser: log in through the forum, open the judge
    # area, let the session expire, come back through "Lembrar-me", log out.
    # What each one checks is explained in baja-php/tests/Auth/Http/.
    say "a judge logs in, on the real pages"
    "${COMPOSE[@]}" exec -T -e BAJA_TEST_DB=1 -e BAJA_TEST_DB_USER=root -e BAJA_TEST_DB_PASS=devrootpass \
        baja-app vendor/bin/phpunit --testsuite auth-http --fail-on-skipped --testdox < /dev/null \
        || fail "logging in does not work on ${NEW}"
    ok "login, logout, keep-alive and \"Lembrar-me\" work on ${NEW}"
}

"part_${PART}"
