#!/usr/bin/env bash
# Runs the real stack (forum, PHP, database, nginx, the app) apart from any
# other copy on the machine, to try the app by hand and to test it.
#
#     baja-infra/tests/app-stack/stack.sh up         build and start; waits until it answers
#     baja-infra/tests/app-stack/stack.sh browser    the browser tests (needs `up` first)
#     baja-infra/tests/app-stack/stack.sh volunteers made-up volunteers, to try their pages by hand
#     baja-infra/tests/app-stack/stack.sh crowd      300 more in one event, to see and measure a big one (after `volunteers` or `browser`)
#     baja-infra/tests/app-stack/stack.sh emails     sends the volunteers' e-mails that wait in the queue, and shows them
#     baja-infra/tests/app-stack/stack.sh email-worker       starts the service that sends them within seconds (it is off here)
#     baja-infra/tests/app-stack/stack.sh email-worker test  tries that service: speed, MySQL going away, being killed
#     baja-infra/tests/app-stack/stack.sh php        the logged-in API's tests (needs `up` first)
#     baja-infra/tests/app-stack/stack.sh contagem-db  the lap counting's database tests (needs `up` first)
#     baja-infra/tests/app-stack/stack.sh compose …  any docker compose command, e.g. `logs nginx`
#     baja-infra/tests/app-stack/stack.sh down       stop it and delete ITS data
#
# To open it in your own browser, start Chrome with
#     --host-resolver-rules="MAP *.local 127.0.0.1:8077"
# and go to http://app.baja.local/ (seed login: juiz1 / 123456), or to
# http://resultados.formula.local/, which shows an invented event.
#
# APP_STACK_PROJECT and APP_STACK_PORT choose another project name and port,
# for two copies at once. `down` only touches that project's containers and
# volumes.
#
# APP_STACK_EXTRA adds one more compose file (baja-infra/tests/robos uses it).
#
# `browser`, `php` and `volunteers` delete the stack's volunteers and start
# again: do not keep anything of yours there.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
INFRA="$(cd "${HERE}/../.." && pwd)"
REPO="$(dirname "$INFRA")"

export COMPOSE_PROJECT_NAME="${APP_STACK_PROJECT:-baja-appstack}"
export APP_STACK_PORT="${APP_STACK_PORT:-8077}"
HOST_UID="$(id -u)"
HOST_GID="$(id -g)"
PLAYWRIGHT_VERSION="$(sed -n 's/.*"@playwright\/test": "\([0-9.]*\)".*/\1/p' "${REPO}/baja-web/package.json")"
export HOST_UID HOST_GID PLAYWRIGHT_VERSION
[[ -n "$PLAYWRIGHT_VERSION" ]] || { echo "no exact @playwright/test version in baja-web/package.json" >&2; exit 2; }

# .env.example is a complete development .env; a developer's own .env is not
# read, so the stack is the same on every machine.
compose() {
    docker compose --project-directory "$INFRA" --env-file "${INFRA}/.env.example" \
        -f "${INFRA}/docker-compose.yml" -f "${HERE}/docker-compose.override.yml" \
        ${APP_STACK_EXTRA:+-f "$APP_STACK_EXTRA"} "$@"
}

# answers HOST PATH: the HTTP status nginx gives, 000 while nobody answers.
answers() {
    curl -s -o /dev/null -m 5 -w '%{http_code}' -H "Host: $1.baja.local" "http://127.0.0.1:${APP_STACK_PORT}$2" || true
}

# As the database's root: the app's own MySQL user may not write in the forum
# (this stack's own password, from .env.example).
root_password() {
    sed -n 's/^MYSQL_ROOT_PASSWORD=//p' "${INFRA}/.env.example"
}
as_db_root() {
    compose exec -T -e BAJA_TEST_DB=1 -e BAJA_TEST_DB_USER=root -e BAJA_TEST_DB_PASS="$(root_password)" baja-app "$@" < /dev/null
}

# The forum as in production: a new account confirms its address by e-mail.
# No picture to type (a robot could not read it), and no look-up of the mail
# server of addresses that do not exist.
set_up_forum() {
    local setting
    for setting in "require_activation 1" "email_enable 1" "smtp_delivery 1" "smtp_host mailpit" "smtp_port 1025" \
                   "enable_confirm 0" "email_check_mx 0"; do
        # shellcheck disable=SC2086  # a name and a value
        compose exec -T -u www-data phpbb-baja php bin/phpbbcli.php --no-ansi -q config:set $setting < /dev/null
    done
}

wait_for() {
    local host="$1" path="$2" i
    for (( i = 0; i < 150; i++ )); do
        [[ "$(answers "$host" "$path")" == 200 ]] && return 0
        sleep 2
    done
    echo "http://${host}.baja.local${path} did not answer 200 in 5 minutes (last: $(answers "$host" "$path"))" >&2
    compose ps >&2
    compose logs --no-color --tail 30 >&2
    return 1
}

case "${1:-}" in
    up)
        # Made here first: a container running as root would otherwise make
        # them, and files you cannot delete would be left in the checkout.
        mkdir -p "${REPO}/baja-php/default/cache" "${REPO}/baja-php/resultados/cache" "${REPO}/baja-php/juiz/sons/gerados"
        if [[ ! -f "${REPO}/baja-php/vendor/autoload.php" ]]; then
            docker run --rm -u "${HOST_UID}:${HOST_GID}" -e COMPOSER_HOME=/tmp/composer \
                -v "${REPO}/baja-php:/app" composer:2 \
                install --no-interaction --prefer-dist --no-progress --ignore-platform-reqs
        fi
        # By name: the other services keep their shared image names, which must
        # not be rebuilt from this checkout.
        compose build mysql redis phpbb-baja baja-app baja-web nginx
        compose up -d nginx mailpit push-worker push-teste
        wait_for app /resultados
        wait_for app /api/resultados/eventos.php
        wait_for forum /index.php
        set_up_forum
        # Fórmula has no event in the development seed.
        # A running tournament, an open queue and an event still to come are on no site's seed either.
        cat "${HERE}/formula-event.sql" "${HERE}/running-tournaments.sql" "${HERE}/queues.sql" "${HERE}/notifications.sql" \
            | compose exec -T -e MYSQL_PWD="$(root_password)" mysql mysql -uroot --default-character-set=utf8mb4 baja_resultados
        echo "up: http://app.baja.local and http://resultados.formula.local through 127.0.0.1:${APP_STACK_PORT}"
        ;;
    browser)
        shift
        # New made-up volunteers each time: a test that signs somebody up
        # needs somebody who is not signed up yet.
        as_db_root php /var/www/app-stack/seed-volunteers.php > "${REPO}/baja-web/tests/browser/.volunteers.json"
        # The invented events the score screens, the config editor and the teams' registry are tested in.
        as_db_root php tests/Support/score-screens-world.php
        as_db_root php tests/Support/config-screens-world.php
        as_db_root php tests/Support/teams-screens-world.php
        # Races under way, and the keys with which their test goes on with them.
        lap_counting_tokens="$(as_db_root php tests/Support/lap-counting-world.php)"
        # 26BR's Almanaque, from its menu, as will be done once in production.
        as_db_root php scripts/importar-links-dos-menus.php --apply
        compose run --rm -e LAP_COUNTING_TOKENS="$lap_counting_tokens" -e REVIEW_SCREENSHOTS browser npx playwright test "$@"
        ;;
    php)
        shift
        # The tests age and delete forum sessions, which the app's own MySQL
        # user may not do, hence root. The volunteers' tests want no
        # volunteers there but their own.
        as_db_root php /var/www/app-stack/seed-volunteers.php --clear
        as_db_root vendor/bin/phpunit --testsuite app-api --fail-on-skipped "$@"
        ;;
    contagem-db)
        shift
        # With the app's own MySQL user, as in a race. The path and not
        # `--testsuite db`: the rest of that suite has CI steps of its own.
        compose exec -T -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --display-skipped tests/Contagem/Db "$@" < /dev/null
        ;;
    volunteers)
        as_db_root php /var/www/app-stack/seed-volunteers.php
        ;;
    crowd)
        as_db_root php /var/www/app-stack/seed-crowd.php
        ;;
    emails)
        # In production a service sends them, slowly. Here nothing leaves the
        # stack, so there is no reason to wait between two.
        compose exec -T baja-app php scripts/voluntarios-emails.php --enviar --sem-espera --maximo=1000 --por-minuto=60000 --por-dia=99999 < /dev/null || sent=$?
        compose exec -T baja-app php /var/www/app-stack/show-emails.php < /dev/null
        exit "${sent:-0}"
        ;;
    email-worker)
        if [[ "${2:-}" == test ]]; then
            # shellcheck source-path=SCRIPTDIR source=./email-worker-test.sh
            . "${HERE}/email-worker-test.sh"
        else
            compose up -d --no-deps email-worker
            echo "The queue empties by itself now. To stop it: $0 compose stop email-worker"
        fi
        ;;
    compose)
        shift
        compose "$@"
        ;;
    down)
        compose --profile browser --profile dev --profile tools down -v --remove-orphans
        ;;
    *)
        sed -n '2,27p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
        exit 2
        ;;
esac
