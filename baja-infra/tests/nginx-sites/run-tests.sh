#!/usr/bin/env bash
# shellcheck disable=SC2016
#   (SC2016: the patterns below hold a literal $ on purpose: they look for
#   nginx variables such as $site_programa, not for shell variables.)
#
# Tests for how nginx tells PHP which program's site an address is
# (BAJAAPP-96).
#
# SOME BACKGROUND FIRST
#
# The same PHP code serves the sites of several competitions ("programs"):
# Baja SAE BRASIL, Fórmula SAE and others. Which one a visitor sees depends
# only on the ADDRESS they opened. nginx has a table of addresses, the map
# $site_programa in nginx/templates/00-sites.conf.template, and passes the
# answer to PHP as the parameter SITE_PROGRAMA. An address that isn't in the
# table is Baja's.
#
# WHAT CAN GO WRONG
#
#   - Somebody adds a new `location` that runs PHP and forgets the parameter.
#     Nothing breaks: PHP takes a missing one to mean Baja. But on Fórmula's
#     address, that one page would show Baja's events.
#   - The program could be taken from something the visitor sends (a
#     parameter, a cookie, a header). Then one address could give two
#     different pages, and Cloudflare, which keeps one copy per address,
#     would show the wrong one to everybody.
#   - The old PHP results pages open any event on any address. If Fórmula's
#     address served them, it would show Baja's results under Fórmula's name.
#
# WHAT THIS CHECKS, IN PLAIN WORDS
#
#   1. On the configuration nginx really loads, in every listen mode (dev,
#      production, staging): nginx accepts it; every location that runs the
#      PHP site passes the parameter; an address not in the table is Baja's.
#      A copy with one location broken on purpose must be caught.
#   2. With real requests, in throwaway containers, to a stand-in for the PHP
#      site that only answers what nginx told it: today's addresses are
#      Baja's, but for Fórmula's own site, which has the results API and none
#      of the old pages; ONE line added to the table makes another address
#      Fórmula's; the visitor can't change that; and event codes of other
#      competitions (27FO, 24H2) work in the address like 26BR does.
#
# It needs Docker and openssl. Everything it starts carries a label with this
# run's id and is removed when the script ends, passed or failed. No port is
# published.
#
# HOW TO RUN, from the repository root:
#
#     baja-infra/tests/nginx-sites/run-tests.sh

set -euo pipefail

# The images the stack itself runs (as in tests/nginx-backends/run-tests.sh).
NGINX_IMAGE="nginx:1.27-alpine"
PHP_IMAGE="php:8.3.36-fpm-alpine"

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TEMPLATES="$(cd "${HERE}/../../nginx/templates" && pwd)"

for tool in docker openssl; do
    command -v "$tool" >/dev/null 2>&1 || { echo "missing tool: ${tool}" >&2; exit 2; }
done

# ----- Cleaning up, whatever happens -----
RUN_ID="nginx-sites-$$-${RANDOM}"
LABEL="baja-test=${RUN_ID}"
TMP="$(mktemp -d)"
cleanup() {
    docker ps -aq --filter "label=${LABEL}" | xargs -r docker rm -f > /dev/null 2>&1 || true
    docker network rm "$RUN_ID" > /dev/null 2>&1 || true
    rm -rf -- "$TMP"
}
trap cleanup EXIT

# ----- A tiny test runner (as in tests/backup/run-tests.sh) -----
PASSED=0
FAILED=0
run_test() {
    local name="$1" fn="$2" out
    if out="$( ( "$fn" ) 2>&1 )"; then
        echo "  ok   ${name}"
        PASSED=$(( PASSED + 1 ))
    else
        echo "  FAIL ${name}"
        printf '%s\n' "$out" | tail -30 | sed 's/^/         /'
        FAILED=$(( FAILED + 1 ))
    fi
}
fail() { echo "ASSERTION FAILED: $*" >&2; exit 1; }
same() { [[ "$1" == "$2" ]] || fail "${3:-value}: got '$1', expected '$2'"; }

# The settings the stack gives nginx (docker-compose.yml), with made-up
# domains.
NGINX_ENV=(
    -e BAJA_DOMAIN=baja.local -e FORMULA_DOMAIN=forum.formula.local -e FORMULA_RESULTS_DOMAIN=resultados.formula.local
    -e STAFF_COOKIE_VALUE=0123456789abcdef0123456789abcdef -e OLD_PUSH_WORKER=keep
    -e NGINX_ENVSUBST_FILTER='^(BAJA_DOMAIN|FORMULA_DOMAIN|FORMULA_RESULTS_DOMAIN|LISTEN_MODE|OLD_PUSH_WORKER|STAFF_COOKIE_VALUE)$'
    -e NGINX_ENTRYPOINT_QUIET_LOGS=1
)

# ======================================================================
# 1. The configuration nginx loads
# ======================================================================

# Every listen mode the templates offer, read from the folder, so that a mode
# added later is checked too.
MODES=()
for f in "${TEMPLATES}"/snippets/listen-*-redirect.conf.template; do
    m="$(basename "$f")"
    MODES+=("${m%-redirect.conf.template}")
done

# Self-signed certificates where listen-tls expects them: nginx -t opens them.
make_certs() {
    local domain
    for domain in baja.local forum.formula.local; do
        mkdir -p "${TMP}/letsencrypt/live/${domain}"
        openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=${domain}" \
            -keyout "${TMP}/letsencrypt/live/${domain}/privkey.pem" \
            -out "${TMP}/letsencrypt/live/${domain}/fullchain.pem" 2>/dev/null
    done
    chmod -R a+rX "${TMP}/letsencrypt"
}

# render MODE: the whole configuration nginx loaded, comments and blank lines
# removed, one directive per line. Fails when nginx refuses it.
render() {
    local out
    out="$(docker run --rm --network none "${NGINX_ENV[@]}" -e LISTEN_MODE="$1" \
        -v "${TEMPLATES}:/etc/nginx/templates:ro" \
        -v "${TMP}/letsencrypt:/etc/letsencrypt:ro" \
        "$NGINX_IMAGE" nginx -T 2>&1)" || { printf '%s\n' "$out"; return 1; }
    sed -e 's/#.*$//' -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e 's/[[:space:]][[:space:]]*/ /g' <<< "$out" \
        | grep -v -e '^$' -e '^nginx: '
}

# php_locations FILE: one line for each location that hands the request to the
# PHP site (baja-app): "with" or "without" SITE_PROGRAMA, the server's name
# and the location. The forums (phpBB) are other sites and don't take it.
php_locations() {
    awk '
        /\{$/ {
            depth++; opened[depth] = $0; passes[depth] = 0; tells[depth] = 0
        }
        /^server_name /                                     { server = $2; sub(/;$/, "", server) }
        /^fastcgi_pass \$backend_baja_app[a-z_]*;$/         { passes[depth] = 1 }
        /^fastcgi_param SITE_PROGRAMA \$site_programa;$/    { tells[depth] = 1 }
        /^\}$/ {
            if (passes[depth]) print (tells[depth] ? "with" : "without"), server, opened[depth]
            depth--
        }
    ' "$1"
}

test_nginx_accepts_every_mode() {
    local mode
    [[ ${#MODES[@]} -ge 2 ]] || fail "found only these listen modes: ${MODES[*]}"
    for mode in "${MODES[@]}"; do
        render "$mode" > "${TMP}/${mode}.conf" \
            || { cat "${TMP}/${mode}.conf"; fail "nginx refused the configuration in ${mode}"; }
    done
}

test_every_php_location_says_the_program() {
    # PHP can't tell a forgotten parameter from "this is Baja's address", so
    # it is caught here, before anybody sees Baja's events on another
    # program's address.
    local mode found missing
    for mode in "${MODES[@]}"; do
        found="$(php_locations "${TMP}/${mode}.conf")"
        # There were 8 when this was written. Far fewer would mean the check
        # stopped seeing them, and passes for the wrong reason.
        (( $(grep -c . <<< "$found") >= 8 )) || { printf '%s\n' "$found"; fail "${mode}: expected at least 8 PHP locations"; }
        missing="$(grep '^without ' <<< "$found" || true)"
        [[ -z "$missing" ]] || fail "${mode}: add 'fastcgi_param SITE_PROGRAMA \$site_programa;' to:
${missing}"
    done
}

test_a_forgotten_location_is_noticed() {
    # The check above, tried on a copy where one location has lost the line:
    # contagem_feed.php of the results site. It must name that one and no
    # other, or it proves nothing about the real configuration.
    awk '
        /^location = \/contagem_feed\.php \{$/ { inside = 1 }
        inside && /SITE_PROGRAMA/              { inside = 0; next }
        { print }
    ' "${TMP}/listen-http.conf" > "${TMP}/broken.conf"
    same "$(php_locations "${TMP}/broken.conf" | grep '^without ')" \
        "without resultados.baja.local location = /contagem_feed.php {" "locations reported"
}

test_an_unknown_address_is_bajas() {
    # The table has one default, BAJA. Without it nginx would answer with an
    # empty program for every address nobody listed: all of today's.
    local mode
    for mode in "${MODES[@]}"; do
        same "$(grep -c '^map .* \$site_programa {$' "${TMP}/${mode}.conf")" "1" "${mode}: maps that set \$site_programa"
        # $host, the address asked for, and nothing else the visitor sends.
        grep -qxF 'map $host $site_programa {' "${TMP}/${mode}.conf" \
            || fail "${mode}: the program must come from \$host"
        sed -n '/^map $host $site_programa {$/,/^}$/p' "${TMP}/${mode}.conf" | grep -qxF 'default BAJA;' \
            || fail "${mode}: the default must be BAJA"
    done
}

# ======================================================================
# 2. Real requests
# ======================================================================

# The stand-in for the PHP site: on every page, one line with what nginx said.
make_php_site() {
    local site
    for site in resultados juiz api api/resultados certificado src; do
        mkdir -p "${TMP}/site/${site}"
    done
    printf '<?php\n' > "${TMP}/site/src/bootstrap.php"
    for site in resultados/contagem_feed juiz/index api/resultados/eventos certificado/index; do
        printf '<?php echo "%s program=", $_SERVER["SITE_PROGRAMA"] ?? "(none)", " event=", $_SERVER["REDIRECT_EVENT"] ?? "", "\\n";\n' "$site" \
            > "${TMP}/site/${site}.php"
    done
    chmod -R a+rX "${TMP}/site"
}

# Two nginx in front of it. "today" has the templates as they are. "formula"
# has what somebody adding two more addresses for Fórmula would write: one line
# for each in the table, and the address in the server_name of the block
# answering it.
start_stack() {
    local which i
    for which in today formula; do
        cp -R "$TEMPLATES" "${TMP}/${which}"
    done
    sed -i 's/^    default BAJA;$/&\n    resultados.outro.local FORMULA;\n    api.outro.local FORMULA;/' \
        "${TMP}/formula/00-sites.conf.template"
    for i in resultados api; do
        sed -i "s/^    server_name ${i}\.\${BAJA_DOMAIN};\$/    server_name ${i}.\${BAJA_DOMAIN} ${i}.outro.local;/" \
            "${TMP}/formula/baja-app-${i}.conf.template"
    done
    chmod -R a+rX "${TMP}/today" "${TMP}/formula"

    docker network create --label "$LABEL" "$RUN_ID" > /dev/null
    docker run -d --name "${RUN_ID}-php" --label "$LABEL" --network "$RUN_ID" --network-alias baja-app \
        -v "${TMP}/site:/var/www/html:ro" "$PHP_IMAGE" > /dev/null
    for which in today formula; do
        docker run -d --name "${RUN_ID}-${which}" --label "$LABEL" --network "$RUN_ID" \
            "${NGINX_ENV[@]}" -e LISTEN_MODE=listen-http \
            -v "${TMP}/${which}:/etc/nginx/templates:ro" -v "${TMP}/site:/var/www/baja-app:ro" \
            "$NGINX_IMAGE" > /dev/null
    done
    # Up to 30 seconds for both to answer.
    for which in today formula; do
        for (( i = 0; i < 30; i++ )); do
            [[ "$(ask "$which" resultados.baja.local /contagem_feed.php)" == *program=* ]] && break
            sleep 1
        done
    done
}

# ask WHICH HOST PATH [HEADER...]: opens an address on one of the two nginx and
# prints the answer. From inside its container, so no port is published.
ask() {
    local which="$1" host="$2" path="$3" extra=() h
    shift 3
    for h in "$@"; do extra+=(--header "$h"); done
    docker exec "${RUN_ID}-${which}" wget -q -O - -T 5 --header "Host: ${host}" "${extra[@]}" "http://127.0.0.1${path}" 2>&1 || true
}

test_todays_addresses_are_bajas() {
    same "$(ask today resultados.baja.local /contagem_feed.php)" "resultados/contagem_feed program=BAJA event=" "the broadcast"
    same "$(ask today juiz.baja.local /)"              "juiz/index program=BAJA event=" "judge area"
    same "$(ask today certificado.baja.local /)"       "certificado/index program=BAJA event=" "certificates"
    same "$(ask today api.baja.local /resultados/eventos.php)" "api/resultados/eventos program=BAJA event=" "API"
}

test_formulas_site_asks_for_its_own_events() {
    # The same API script, on the two addresses that have a site of the new
    # kind. The answer depends on the address alone.
    same "$(ask today resultados.formula.local /api/resultados/eventos.php)" "api/resultados/eventos program=FORMULA event=" "Fórmula's site"
    same "$(ask today app.baja.local /api/resultados/eventos.php)"           "api/resultados/eventos program=BAJA event=" "Baja's site"
}

test_formulas_site_has_no_old_pages() {
    # Every one of these is an address of resultados.baja.local, which runs
    # them in PHP or sends them to Baja's app. On Fórmula's address none may
    # reach PHP: the stand-in would answer with a line that has "program=" in it.
    local path answer
    for path in / /index.php /prova.php '/prova.php?id=26BR_GER' /26BR/ /26BR/prova.php /27FO/prova.php \
                /26BR/contagem_feed.php /contagem_feed.php /overlay.php /resultados/eventos.php /juiz/index.php /api/app/session /api/index.php; do
        answer="$(ask today resultados.formula.local "$path")"
        [[ "$answer" != *program=* ]] || fail "${path} ran a PHP page: ${answer}"
    done
    # The loop proves something only if such an answer can be told apart.
    [[ "$(ask today resultados.baja.local /26BR/contagem_feed.php)" == *program=* ]] || fail "the stand-in did not answer on Baja's address"
}

test_one_line_makes_an_address_formulas() {
    # Every way of reaching PHP on the new address: a page, the same with an
    # event in the address, and the API.
    same "$(ask formula resultados.outro.local /27FO/contagem_feed.php)"    "resultados/contagem_feed program=FORMULA event=27FO" "a page of an event"
    same "$(ask formula resultados.outro.local /contagem_feed.php)"         "resultados/contagem_feed program=FORMULA event=" "a page"
    same "$(ask formula api.outro.local /resultados/eventos.php)"   "api/resultados/eventos program=FORMULA event=" "API"
    # Baja's, served by the same blocks, stay Baja's.
    same "$(ask formula resultados.baja.local /contagem_feed.php)"            "resultados/contagem_feed program=BAJA event=" "Baja's page"
    same "$(ask formula api.baja.local /resultados/eventos.php)"      "api/resultados/eventos program=BAJA event=" "Baja's API"
}

test_the_visitor_cannot_choose_the_program() {
    # Each of these is a visitor asking for Fórmula's program on Baja's
    # address, one way after another. The answer is Baja's every time.
    local expected="resultados/contagem_feed program=BAJA event="
    same "$(ask formula resultados.baja.local '/contagem_feed.php?SITE_PROGRAMA=FORMULA&site_programa=FORMULA&programa=FORMULA')" "$expected" "in the query string"
    same "$(ask formula resultados.baja.local /contagem_feed.php 'Cookie: SITE_PROGRAMA=FORMULA; site_programa=FORMULA')"        "$expected" "in a cookie"
    same "$(ask formula resultados.baja.local /contagem_feed.php 'SITE-PROGRAMA: FORMULA' 'Site-Programa: FORMULA')"              "$expected" "in a header"
    same "$(ask formula resultados.baja.local /contagem_feed.php 'X-Forwarded-Host: resultados.outro.local')"                 "$expected" "in X-Forwarded-Host"
}

test_event_codes_of_every_competition() {
    # The address used to accept only codes ending in BR, SE, SU or NE. Now any
    # event code does: two digits, then two capitals or digits.
    local code site page
    for site in resultados juiz; do
        page=index
        [[ "$site" == resultados ]] && page=contagem_feed  # its front page is in the app
        for code in 26BR 25SU 27FO 24H2; do
            same "$(ask today "${site}.baja.local" "/${code}/${page}.php")" "${site}/${page} program=BAJA event=${code}" "${site} /${code}/"
        done
    done
    # Not event codes: an address like any other that does not exist.
    for code in 27fo 7FOR 127FO; do
        same "$(status_of juiz.baja.local "/${code}/")" "404" "juiz /${code}/"
    done
}

# headers_of HOST PATH: the status line and the headers of the answer.
headers_of() {
    docker exec "${RUN_ID}-today" curl -s -o /dev/null -D - -m 5 -H "Host: $1" "http://127.0.0.1$2" | tr -d '\r' || true
}
status_of() { headers_of "$1" "$2" | sed -n '1s/^HTTP[^ ]* \([0-9]*\).*/\1/p'; }

test_the_judge_site_answers_only_its_own_pages() {
    local path
    # The start page, with and without an event, and a page of an event.
    same "$(ask today juiz.baja.local /)"                      "juiz/index program=BAJA event=" "/"
    same "$(ask today juiz.baja.local /26BR/)"                 "juiz/index program=BAJA event=26BR" "/26BR/"
    same "$(ask today juiz.baja.local /26BR/index.php)"        "juiz/index program=BAJA event=26BR" "/26BR/index.php"
    same "$(status_of juiz.baja.local /26BR)"                  "301" "/26BR"
    # Anything else does not exist, and is not the start page. Nor is what
    # comes after the name of a page part of that page.
    for path in /nada /nada/mais /nada.php /26BR/nada /26BR/nada.php /26BR/nada/mais/ /index.php/ /index.php/x \
                /index.php/x.php /26BR/index.php/x.css /contagem_sync.php/x.php /favicon.ico; do
        same "$(status_of juiz.baja.local "$path")" "404" "$path"
        [[ "$(ask today juiz.baja.local "$path")" != *program=* ]] || fail "${path} ran a page"
    done
}

test_no_other_site_shows_a_judge_page_inside_its_own() {
    local path found
    for path in / /26BR/index.php /nada; do
        found="$(headers_of juiz.baja.local "$path")"
        grep -qiF "Content-Security-Policy: frame-ancestors 'self'" <<< "$found" || fail "${path}: no frame-ancestors in: ${found}"
        grep -qiF "X-Frame-Options: SAMEORIGIN" <<< "$found" || fail "${path}: no X-Frame-Options in: ${found}"
    done
}

echo
echo "nginx sites: the address decides the program (BAJAAPP-96)"
echo "listen modes: ${MODES[*]}"
echo
make_certs
# Pulled once, here, so the pull's progress output never lands in a render.
docker pull -q "$NGINX_IMAGE" > /dev/null
docker pull -q "$PHP_IMAGE" > /dev/null
run_test "nginx accepts the configuration in every listen mode"                  test_nginx_accepts_every_mode
run_test "every location that runs the PHP site says which program it is"        test_every_php_location_says_the_program
run_test "a location that forgets it is noticed"                                 test_a_forgotten_location_is_noticed
run_test "an address that is not in the table is Baja's"                         test_an_unknown_address_is_bajas
make_php_site
start_stack
run_test "today's addresses are all Baja's"                                      test_todays_addresses_are_bajas
run_test "Fórmula's site asks for Fórmula's events"                                test_formulas_site_asks_for_its_own_events
run_test "Fórmula's site serves none of the old PHP pages"                       test_formulas_site_has_no_old_pages
run_test "one line in the table makes an address Fórmula's"                      test_one_line_makes_an_address_formulas
run_test "nothing the visitor sends changes the program"                         test_the_visitor_cannot_choose_the_program
run_test "event codes of every competition work in the address"                  test_event_codes_of_every_competition
run_test "the judge site answers only its own pages, and a 404 for the rest"     test_the_judge_site_answers_only_its_own_pages
run_test "no other site can show a judge page inside its own"                    test_no_other_site_shows_a_judge_page_inside_its_own
echo
echo "${PASSED} passed, ${FAILED} failed"
(( FAILED == 0 ))
