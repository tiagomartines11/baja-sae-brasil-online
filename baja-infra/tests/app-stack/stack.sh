#!/usr/bin/env bash
# Runs the real stack (forum, PHP, database, nginx, the app) apart from any
# other copy on the machine, to try the app by hand and to test it.
#
#     baja-infra/tests/app-stack/stack.sh up         build and start; waits until it answers
#     baja-infra/tests/app-stack/stack.sh browser    the browser tests (needs `up` first)
#     baja-infra/tests/app-stack/stack.sh php        the logged-in API's tests (needs `up` first)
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
        -f "${INFRA}/docker-compose.yml" -f "${HERE}/docker-compose.override.yml" "$@"
}

# answers HOST PATH: the HTTP status nginx gives, 000 while nobody answers.
answers() {
    curl -s -o /dev/null -m 5 -w '%{http_code}' -H "Host: $1.baja.local" "http://127.0.0.1:${APP_STACK_PORT}$2" || true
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

# Runs a command of the tests in the PHP container. They delete things that the
# app's own MySQL user may not, such as forum sessions, hence root (this
# stack's own, from .env.example).
run_php() {
    local root_password
    root_password="$(sed -n 's/^MYSQL_ROOT_PASSWORD=//p' "${INFRA}/.env.example")"
    compose exec -T -e BAJA_TEST_DB=1 -e BAJA_TEST_DB_USER=root -e BAJA_TEST_DB_PASS="$root_password" \
        baja-app "$@" < /dev/null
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
        compose up -d nginx push-worker push-teste
        wait_for app /resultados
        wait_for app /api/resultados/eventos.php
        wait_for forum /index.php
        # Fórmula has no event in the development seed.
        root_password="$(sed -n 's/^MYSQL_ROOT_PASSWORD=//p' "${INFRA}/.env.example")"
        # A running tournament, an open queue and an event still to come are on no site's seed either.
        cat "${HERE}/formula-event.sql" "${HERE}/running-tournaments.sql" "${HERE}/queues.sql" "${HERE}/notifications.sql" | compose exec -T -e MYSQL_PWD="$root_password" mysql \
            mysql -uroot --default-character-set=utf8mb4 baja_resultados
        echo "up: http://app.baja.local and http://resultados.formula.local through 127.0.0.1:${APP_STACK_PORT}"
        ;;
    browser)
        shift
        # The invented events the score screens, the config editor and the teams' registry are tested in.
        run_php php tests/Support/score-screens-world.php
        run_php php tests/Support/config-screens-world.php
        run_php php tests/Support/teams-screens-world.php
        # Races under way, and the keys with which their test goes on with them.
        lap_counting_tokens="$(run_php php tests/Support/lap-counting-world.php)"
        # 26BR's Almanaque, from its menu, as will be done once in production.
        run_php php scripts/importar-links-dos-menus.php --apply
        compose run --rm -e LAP_COUNTING_TOKENS="$lap_counting_tokens" -e REVIEW_SCREENSHOTS browser npx playwright test "$@"
        ;;
    php)
        shift
        run_php vendor/bin/phpunit --testsuite app-api --fail-on-skipped "$@"
        ;;
    compose)
        shift
        compose "$@"
        ;;
    down)
        compose --profile browser --profile dev --profile tools down -v --remove-orphans
        ;;
    *)
        sed -n '2,22p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
        exit 2
        ;;
esac
