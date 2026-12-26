#!/usr/bin/env bash
# Tests contas.php against a real phpBB, the throwaway one of
# bastidores/testes/rodar.sh, which calls this. Not to be run by hand.
#
# What we want to know: do the accounts work, does deleting them leave the
# forum as it was, and does it refuse when something is not a robot's?
set -euo pipefail
FORUM="$1" MYSQL="$2"
failures=0

accounts() { docker exec -i -u www-data "$FORUM" php /robos/contas.php "$@"; }
sql() { docker exec "$MYSQL" mysql -uroot -proot -N -B phpbb_baja -e "$1" 2> /dev/null; }
# Every account and every group membership, as one line of text.
photograph() { sql "SELECT * FROM phpbb_users ORDER BY user_id; SELECT * FROM phpbb_user_group ORDER BY user_id, group_id; SELECT config_value FROM phpbb_config WHERE config_name = 'num_users'" | sha256sum; }
check() {
    if [[ "$2" == "$3" ]]; then echo " ✔ $1"; else echo " ✘ $1: esperava \"$3\", veio \"$2\""; failures=$((failures + 1)); fi
}
refused() { if "$@" > /dev/null 2>&1; then echo "aceitou"; else echo "recusou"; fi; }

# The container first changes its own database (extensions, permissions), and
# only then becomes php-fpm. Before that, "as it was" would not mean much.
for (( i = 0; i < 90; i++ )); do
    [[ "$(docker exec "$FORUM" cat /proc/1/comm 2> /dev/null)" == php-fpm ]] && break
    sleep 1
done
PASSWORD=uma-senha-qualquer-de-teste
two='{"senha":"'$PASSWORD'","contas":[{"nome":"robo-001","email":"robo-001@robos.invalid"},{"nome":"robo-002","email":"robo-002@robos.invalid"}]}'

echo "Contas do fórum"
# What an earlier run left, in a database that was kept: robots, and the address of another forum (ComandosTest tries several).
sql "DELETE FROM phpbb_users WHERE username LIKE 'robo-%' OR user_id >= 800000; UPDATE phpbb_config SET config_value = '.baja.local' WHERE config_name = 'cookie_domain'"
docker exec -u www-data "$FORUM" php /var/www/html/bin/phpbbcli.php -q cache:purge
before="$(photograph)"
check "makes the two accounts" "$(accounts criar <<< "$two")" '{"contas":2}'
check "they are ordinary, active members" "$(sql "SELECT COUNT(*) FROM phpbb_users u JOIN phpbb_groups g USING (group_id) WHERE username LIKE 'robo-%' AND user_type = 0 AND group_name = 'REGISTERED'")" 2
check "refuses to make them twice" "$(refused accounts criar <<< "$two")" recusou
check "refuses a name that is not a robot's" "$(refused accounts criar <<< "${two//robo-00/pessoa-00}")" recusou
accounts apagar > /dev/null
check "after deleting them the forum is as it was" "$(photograph)" "$before"
check "deleting again does no harm" "$(accounts apagar | cut -c1-12)" '{"contas":0,'

accounts criar <<< "$two" > /dev/null
sql "UPDATE phpbb_users SET user_email = 'pessoa@exemplo.invalid' WHERE username = 'robo-002'"
before="$(photograph)"
check "refuses when an account named like a robot has somebody's address" "$(refused accounts apagar)" recusou
check "and then nothing was deleted" "$(photograph)" "$before"
sql "UPDATE phpbb_users SET user_email = 'robo-002@robos.invalid', user_posts = 1 WHERE username = 'robo-002'"
check "refuses when a robot has written in the forum" "$(refused accounts apagar)" recusou
sql "UPDATE phpbb_users SET user_posts = 0 WHERE username = 'robo-002'; UPDATE phpbb_config SET config_value = '.bajasaebrasil.net' WHERE config_name = 'cookie_domain'"
docker exec -u www-data "$FORUM" php /var/www/html/bin/phpbbcli.php -q cache:purge
check "refuses in the forum of production" "$(refused accounts apagar)" recusou
sql "UPDATE phpbb_config SET config_value = '.baja.local' WHERE config_name = 'cookie_domain'"
docker exec -u www-data "$FORUM" php /var/www/html/bin/phpbbcli.php -q cache:purge
accounts apagar > /dev/null
[[ "$failures" == 0 ]] || { echo "$failures falha(s) nas contas do fórum" >&2; exit 1; }
echo
