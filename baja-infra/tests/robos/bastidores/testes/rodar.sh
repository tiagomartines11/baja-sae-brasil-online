#!/usr/bin/env bash
# The tests of the robots themselves. They need Docker and nothing else: not
# the site, not staging, not the test stack.
#
#     baja-infra/tests/robos/bastidores/testes/rodar.sh            everything
#     baja-infra/tests/robos/bastidores/testes/rodar.sh --manter   keep the database for the next time (faster)
#
# The cleaning tests delete people from a database. It is an empty one, made
# here with the repository's seed, on a network of its own, and thrown away.
set -euo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../../../.." && pwd)"
INFRA="${REPO}/baja-infra"
NAME=baja-robos-testes
KEEP="${1:-}"
# The PHP tests in three groups, each with a database of its own, so that they
# can run at the same time. A test file that is in none of them is an error.
GROUPS_OF_TESTS=("Comandos Guarda" "Limpeza" "Preparo Regras")

# shellcheck disable=SC2329  # called by the trap
finish() {
    [[ "$KEEP" == --manter ]] && return
    docker rm -f "$NAME-mysql-0" "$NAME-mysql-1" "$NAME-mysql-2" "$NAME-forum" "$NAME-mailpit" > /dev/null 2>&1 || true
    docker network rm "$NAME" > /dev/null 2>&1 || true
}
trap finish EXIT

[[ -f "${REPO}/baja-php/vendor/autoload.php" ]] || { echo "Falta baja-php/vendor (composer install)." >&2; exit 2; }
for file in "${INFRA}"/tests/robos/bastidores/testes/*Test.php; do
    test="$(basename "$file" Test.php)"
    [[ " ${GROUPS_OF_TESTS[*]} " == *" $test "* ]] || { echo "$test não está em nenhum grupo de testes (rodar.sh)." >&2; exit 2; }
done
docker build -q -t "$NAME-app" "${INFRA}/baja-app" > /dev/null &
docker build -q -t "$NAME-forum" -f "${INFRA}/phpbb-baja/Dockerfile" "$REPO" > /dev/null &
wait

is_running() { [[ -n "$(docker ps -q -f "name=^$1$")" ]]; }
docker network create "$NAME" > /dev/null 2>&1 || true
for n in 0 1 2; do
    is_running "$NAME-mysql-$n" && continue
    docker rm -f "$NAME-mysql-$n" > /dev/null 2>&1 || true
    # In memory (tmpfs): nothing stays on the disk, and it starts sooner.
    docker run -d --name "$NAME-mysql-$n" --network "$NAME" --tmpfs /var/lib/mysql \
        -e MYSQL_ROOT_PASSWORD=root -e MYSQL_RESULTADOS_PASSWORD=x -e MYSQL_PHPBB_BAJA_PASSWORD=x -e MYSQL_PHPBB_FORMULA_PASSWORD=x \
        -e MYSQL_BACKUP_USER=backup -e MYSQL_BACKUP_PASSWORD=x -e TZ=America/Sao_Paulo \
        -v "${INFRA}/mysql/init:/docker-entrypoint-initdb.d:ro" mysql:8.4 > /dev/null
done
# Over TCP: while the seed is loading, MySQL answers only on its socket.
for n in 0 1 2; do
    for (( i = 0; i < 180; i++ )); do
        docker exec "$NAME-mysql-$n" mysql -h127.0.0.1 -uroot -proot -e 'SELECT 1' > /dev/null 2>&1 && break
        sleep 1
    done
done
# The forum looks for a server called mysql: the first database.
docker network disconnect "$NAME" "$NAME-mysql-0"
docker network connect --alias mysql "$NAME" "$NAME-mysql-0"

if ! is_running "$NAME-forum"; then
    docker rm -f "$NAME-forum" > /dev/null 2>&1 || true
    docker run -d --name "$NAME-forum" --network "$NAME" -e MYSQL_PHPBB_BAJA_PASSWORD=x -e BAJA_AUTH_ALLOWED_DOMAIN_SUFFIX=.baja.local \
        -e BAJA_AUTH_DEFAULT_REDIRECT=http://baja.local/ -v "${INFRA}/tests/robos/forum:/robos:ro" "$NAME-forum" > /dev/null
fi
# A real Mailpit under its real name, for ComandosTest.
if ! is_running "$NAME-mailpit"; then
    docker rm -f "$NAME-mailpit" > /dev/null 2>&1 || true
    docker run -d --name "$NAME-mailpit" --network "$NAME" --network-alias mailpit axllent/mailpit:latest > /dev/null
fi

LOGS="$(mktemp -d)"
robots() {
    docker run --rm -v "${INFRA}/tests/robos/robos:/robos:ro" -w /robos node:24-alpine node --test --test-reporter=spec 'testes/*.test.ts'
}
backstage() {
    local n="$1" tests
    # The forum's tests use the first database too, so they go before its group.
    [[ "$n" != 0 ]] || "$(dirname "${BASH_SOURCE[0]}")/../../forum/testar.sh" "$NAME-forum" "$NAME-mysql-0" || return 1
    tests="${GROUPS_OF_TESTS[n]}"
    docker run --rm --network "$NAME" \
        -e BAJA_TEST_DB=1 -e BAJA_TEST_DB_HOST="$NAME-mysql-$n" -e BAJA_TEST_DB_USER=root -e BAJA_TEST_DB_PASS=root \
        -e PHPBB_DB_HOST="$NAME-mysql-$n" -e PHPBB_DB_PORT=3306 -e PHPBB_DB_NAME=phpbb_baja \
        -e PHPBB_DB_USER=root -e PHPBB_DB_PASS=root -e STORAGE_ENCRYPTION_KEY=ZmFrZS1rZXktZm9yLXRoZS10ZXN0LXN0YWNrLW9ubHk= -e BAJA_DOMAIN=baja.local \
        -v "${REPO}/baja-php:/var/www/html:ro" -v "${INFRA}/tests/robos/bastidores:/robos:ro" --entrypoint php "$NAME-app" \
        vendor/bin/phpunit --no-configuration --do-not-cache-result --fail-on-skipped --fail-on-warning --colors=auto --testdox --bootstrap /robos/carregar.php \
        --filter "/Robos.Testes.(${tests// /|})Test::/" /robos/testes
}
robots > "$LOGS/0" 2>&1 & PIDS=($!)
for n in 0 1 2; do
    backstage "$n" > "$LOGS/$((n + 1))" 2>&1 & PIDS+=($!)
done
failed=0
for pid in "${PIDS[@]}"; do wait "$pid" || failed=1; done
cat "$LOGS"/*
rm -rf "$LOGS"
exit "$failed"
