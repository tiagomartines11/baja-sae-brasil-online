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

# shellcheck disable=SC2329  # called by the trap
finish() {
    [[ "$KEEP" == --manter ]] && return
    docker rm -f "$NAME-mysql" "$NAME-forum" > /dev/null 2>&1 || true
    docker network rm "$NAME" > /dev/null 2>&1 || true
}
trap finish EXIT

[[ -f "${REPO}/baja-php/vendor/autoload.php" ]] || { echo "Falta baja-php/vendor (composer install)." >&2; exit 2; }
docker build -q -t "$NAME-app" "${INFRA}/baja-app" > /dev/null &
docker build -q -t "$NAME-forum" -f "${INFRA}/phpbb-baja/Dockerfile" "$REPO" > /dev/null &
wait

if [[ -z "$(docker ps -q -f "name=^${NAME}-mysql$")" ]]; then
    docker network create "$NAME" > /dev/null 2>&1 || true
    docker rm -f "$NAME-mysql" > /dev/null 2>&1 || true
    # In memory (tmpfs): nothing stays on the disk, and it starts sooner.
    docker run -d --name "$NAME-mysql" --network "$NAME" --network-alias mysql --tmpfs /var/lib/mysql \
        -e MYSQL_ROOT_PASSWORD=root -e MYSQL_RESULTADOS_PASSWORD=x -e MYSQL_PHPBB_BAJA_PASSWORD=x -e MYSQL_PHPBB_FORMULA_PASSWORD=x \
        -e MYSQL_BACKUP_USER=backup -e MYSQL_BACKUP_PASSWORD=x -e TZ=America/Sao_Paulo \
        -v "${INFRA}/mysql/init:/docker-entrypoint-initdb.d:ro" mysql:8.4 > /dev/null
fi
# Over TCP: while the seed is loading, MySQL answers only on its socket.
for (( i = 0; i < 180; i++ )); do
    docker exec "$NAME-mysql" mysql -h127.0.0.1 -uroot -proot -e 'SELECT 1' > /dev/null 2>&1 && break
    sleep 1
done

if [[ -z "$(docker ps -q -f "name=^${NAME}-forum$")" ]]; then
    docker rm -f "$NAME-forum" > /dev/null 2>&1 || true
    docker run -d --name "$NAME-forum" --network "$NAME" -e MYSQL_PHPBB_BAJA_PASSWORD=x -e BAJA_AUTH_ALLOWED_DOMAIN_SUFFIX=.baja.local \
        -e BAJA_AUTH_DEFAULT_REDIRECT=http://baja.local/ -v "${INFRA}/tests/robos/forum:/robos:ro" "$NAME-forum" > /dev/null
fi
# Two groups that share nothing run at the same time. Inside a group, one
# after the other: the forum's tests and PHP's use the same database.
LOGS="$(mktemp -d)"
robots() {
    docker run --rm -v "${INFRA}/tests/robos/robos:/robos:ro" -w /robos node:24-alpine node --test --test-reporter=spec 'testes/*.test.ts'
}
backstage() {
    "$(dirname "${BASH_SOURCE[0]}")/../../forum/testar.sh" "$NAME-forum" "$NAME-mysql" || return 1
    docker run --rm --network "$NAME" \
        -e BAJA_TEST_DB=1 -e BAJA_TEST_DB_USER=root -e BAJA_TEST_DB_PASS=root -e PHPBB_DB_HOST="$NAME-mysql" -e PHPBB_DB_PORT=3306 -e PHPBB_DB_NAME=phpbb_baja \
        -e PHPBB_DB_USER=root -e PHPBB_DB_PASS=root -e STORAGE_ENCRYPTION_KEY=ZmFrZS1rZXktZm9yLXRoZS10ZXN0LXN0YWNrLW9ubHk= -e BAJA_DOMAIN=baja.local \
        -v "${REPO}/baja-php:/var/www/html:ro" -v "${INFRA}/tests/robos/bastidores:/robos:ro" --entrypoint php "$NAME-app" \
        vendor/bin/phpunit --no-configuration --do-not-cache-result --fail-on-skipped --fail-on-warning --colors=auto --testdox --bootstrap /robos/carregar.php /robos/testes
}
robots > "$LOGS/robots" 2>&1 & ROBOTS=$!
backstage > "$LOGS/backstage" 2>&1 & BACKSTAGE=$!
failed=0
wait "$ROBOTS" || failed=1
wait "$BACKSTAGE" || failed=1
cat "$LOGS/robots" "$LOGS/backstage"
rm -rf "$LOGS"
exit "$failed"
