#!/usr/bin/env bash
# Tests for the web server in front of the sites built from baja-web/: Baja's
# app (app.<domain>) and Fórmula's results (FORMULA_RESULTS_DOMAIN). And for
# the two addresses that send people to the app: the base domain (<domain>),
# which has no site, and the old results site (resultados.<domain>).
#
# SOME BACKGROUND FIRST
#
# A visitor's request goes through two nginx servers:
#
#   browser -> main nginx -> baja-web (a small nginx holding the built files)
#                         -> PHP      (for /api/...)
#
# baja-web holds the files of every site. The main nginx tells it which
# competition ("program") the address is about, and it serves that one's.
#
# Every answer carries a Cache-Control header, which tells browsers and
# Cloudflare whether they may keep a copy, and for how long. Getting it wrong
# hurts in two opposite ways: a page kept too long means a deploy that nobody
# sees; a personal answer kept at all may be shown to somebody else.
#
# The main nginx runs in three ways, chosen by LISTEN_MODE in .env:
#
#   listen-http      development: plain http
#   listen-tls       production: https, with the certificate in nginx
#   listen-proxied   staging: plain http behind another server (Caddy)
#
# WHAT THIS CHECKS
#
# In each of the three modes, with the REAL app image and the REAL nginx
# templates: the status and cache header of each kind of file and answer, the
# security headers, that every script inside our pages is allowed by the
# Content-Security-Policy, and that /api/ never answers with a web page. Then,
# that each address gets its own site and nothing of the other: a visitor of
# Fórmula's must never see Baja's name, files or old pages, nor the reverse.
#
# PHP is a stand-in here: a few lines that answer with what they received. What
# the real PHP code answers is tested in baja-php/tests.
#
# It needs Docker, curl and openssl. The containers it starts are its own,
# carry this run's label, and are removed at the end.
#
# HOW TO RUN, from the repository root:
#
#     baja-infra/tests/app-host/run-tests.sh
#
# It builds the app image first. APP_WEB_IMAGE=<image> uses one already built.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
INFRA="$(cd "${HERE}/../.." && pwd)"
REPO="$(dirname "$INFRA")"
# The image the stack runs, read from there so that the two cannot differ.
NGINX_IMAGE="$(sed -n 's/^ *image: \(nginx:.*\)$/\1/p' "${INFRA}/docker-compose.yml")"
PHP_IMAGE="php:8.3.36-fpm-alpine"
DOMAIN="example.test"
FORMULA_SITE="resultados.formula.test"

for tool in docker curl openssl; do
    command -v "$tool" > /dev/null 2>&1 || { echo "missing tool: ${tool}" >&2; exit 2; }
done

RUN_ID="app-host-$$-${RANDOM}"
LABEL="baja-test=${RUN_ID}"
TMP="$(mktemp -d)"
cleanup() {
    docker ps -aq --filter "label=${LABEL}" | xargs -r docker rm -f > /dev/null 2>&1 || true
    docker network ls -q --filter "label=${LABEL}" | xargs -r docker network rm > /dev/null 2>&1 || true
    rm -rf -- "$TMP"
}
trap cleanup EXIT

WEB_IMAGE="${APP_WEB_IMAGE:-}"
if [[ -z "$WEB_IMAGE" ]]; then
    WEB_IMAGE="baja-web-test:local"
    docker build -q -t "$WEB_IMAGE" -f "${INFRA}/baja-web/Dockerfile" "$REPO" > /dev/null
fi

# ----- The stand-in for PHP -----
# It answers with the settings nginx passed to it, and with the cache header
# the real results API sends for a running event.
mkdir -p "${TMP}/php/api/resultados" "${TMP}/php/app-api" "${TMP}/php/src"
echo '<?php' > "${TMP}/php/src/bootstrap.php"
cat > "${TMP}/php/api/resultados/evento.php" <<'PHP'
<?php
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: public, max-age=5, s-maxage=5');
echo json_encode([
    'program' => $_SERVER['SITE_PROGRAMA'] ?? null,
    'skip_auth' => $_SERVER['SKIP_AUTH'] ?? null,
    'forwarded' => ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '') . ($_SERVER['HTTP_X_REAL_IP'] ?? '') . ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''),
    'path_info' => $_SERVER['PATH_INFO'] ?? '',
]);
PHP
# The old results site's pages. Each says its name and what nginx told it. The
# pages that are gone are not here, so asking PHP for one would be an error.
mkdir -p "${TMP}/php/resultados"
for page in index prova index_juiz prova_juiz overlay overlaydata contagem_feed; do
    cat > "${TMP}/php/resultados/${page}.php" <<'PHP'
<?php
header('Cache-Control: ' . (empty($_SERVER['SKIP_AUTH']) ? 'private, no-store' : 'public, max-age=10, s-maxage=15'));
echo basename(__FILE__, '.php'), ' event=', $_SERVER['REDIRECT_EVENT'] ?? '',
    ' session=', empty($_SERVER['SKIP_AUTH']) ? 'yes' : 'no', ' query=', $_SERVER['QUERY_STRING'];
PHP
done
# The logged-in API's one script. ?crash=1 stands for a PHP that breaks before
# it can say anything: an error status and an empty page.
cat > "${TMP}/php/app-api/index.php" <<'PHP'
<?php
if (isset($_GET['crash'])) {
    http_response_code(500);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
echo json_encode([
    'program' => $_SERVER['SITE_PROGRAMA'] ?? null,
    'app_api' => $_SERVER['BAJA_APP_API'] ?? null,
    'uri' => $_SERVER['REQUEST_URI'],
    'forwarded' => ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '') . ($_SERVER['HTTP_X_REAL_IP'] ?? '') . ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''),
], JSON_UNESCAPED_SLASHES);
PHP
# What listen-tls needs: a certificate for each domain, self-signed.
for name in "$DOMAIN" "formula.test"; do
    mkdir -p "${TMP}/letsencrypt/live/${name}"
    openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=${name}" \
        -keyout "${TMP}/letsencrypt/live/${name}/privkey.pem" \
        -out "${TMP}/letsencrypt/live/${name}/fullchain.pem" 2> /dev/null
done
chmod -R a+rX "$TMP"

# ======================================================================
# One listen mode. Runs in a process of its own; its report goes to stdout.
# ======================================================================
test_mode() {
    local mode="$1"
    local net="${RUN_ID}-${mode}" failed=0 port scheme=http inside=80
    [[ "$mode" == listen-tls ]] && { scheme=https; inside=443; }
    # One mode with "opening without signal" turned off (docs/notas.md).
    local offline=on
    [[ "$mode" == listen-proxied ]] && offline=off
    # The same for the other setting: both values are seen.
    local old_worker=keep
    [[ "$mode" == listen-proxied ]] && old_worker=remove

    docker network create --label "$LABEL" "$net" > /dev/null
    docker run -d --label "$LABEL" --name "${net}-php" --network "$net" --network-alias baja-app \
        -v "${TMP}/php:/var/www/html:ro" "$PHP_IMAGE" > /dev/null
    docker run -d --label "$LABEL" --network "$net" --network-alias baja-web \
        -e BAJA_DOMAIN="$DOMAIN" -e APP_OFFLINE="$offline" "$WEB_IMAGE" > /dev/null
    docker run -d --label "$LABEL" --name "${net}-nginx" --network "$net" -p "127.0.0.1::${inside}" \
        -e BAJA_DOMAIN="$DOMAIN" -e FORMULA_DOMAIN=formula.test -e FORMULA_RESULTS_DOMAIN="$FORMULA_SITE" -e LISTEN_MODE="$mode" \
        -e STAFF_COOKIE_VALUE=0123456789abcdef0123456789abcdef -e OLD_PUSH_WORKER="$old_worker" \
        -e NGINX_ENVSUBST_FILTER='^(BAJA_DOMAIN|FORMULA_DOMAIN|FORMULA_RESULTS_DOMAIN|LISTEN_MODE|OLD_PUSH_WORKER|STAFF_COOKIE_VALUE)$' \
        -v "${INFRA}/nginx/templates:/etc/nginx/templates:ro" \
        -v "${REPO}/baja-php:/var/www/baja-app:ro" \
        -v "${TMP}/letsencrypt:/etc/letsencrypt:ro" "$NGINX_IMAGE" > /dev/null
    port="$(docker port "${net}-nginx" "$inside" | head -1 | sed 's/.*://')"

    # get PATH [curl options]: asks for a page of $host, the app's unless a
    # test says otherwise. The headers land in $head (lower case names) and the
    # content in $body.
    local head body host="app.${DOMAIN}"
    get() {
        local path="$1"
        shift
        curl -sk -m 10 --path-as-is --resolve "${host}:${port}:127.0.0.1" \
            -D "${TMP}/${mode}.head" -o "${TMP}/${mode}.body" "$@" "${scheme}://${host}:${port}${path}" || true
        head="$(tr -d '\r' < "${TMP}/${mode}.head" 2> /dev/null | sed -E 's/^([A-Za-z-]+):/\L\1:/')"
        body="$(tr -d '\0' < "${TMP}/${mode}.body" 2> /dev/null || true)"
    }
    status() { sed -n '1s/^[^ ]* \([0-9]*\).*/\1/p' <<< "$head"; }
    header() { sed -n "s/^$1: //p" <<< "$head"; }
    # check WHAT ACTUAL EXPECTED
    check() {
        if [[ "$2" == "$3" ]]; then
            echo "  ok   ${mode}: $1"
        else
            echo "  FAIL ${mode}: $1: got '$2', expected '$3'"
            failed=1
        fi
    }

    : > "${TMP}/${mode}.head"
    : > "${TMP}/${mode}.body"
    local i
    for (( i = 0; i < 60; i++ )); do
        get /resultados
        [[ "$(status)" == 200 ]] && break
        sleep 0.5
    done

    # --- Pages: kept, but checked every time, so a deploy shows up at once.
    get /resultados
    check "a page is found" "$(status)" 200
    check "a page is re-checked every time" "$(header cache-control)" "no-cache"
    check "a page is HTML" "$(header content-type)" "text/html"

    # Every script written inside the page must be on the policy's list, or
    # the browser refuses it and the page stays dead. Prints how many scripts
    # the page last asked for has, and how many of them are not on the list.
    local policy
    count_scripts() {
        local all=0 missing=0 hash
        while IFS= read -r hash; do
            all=$(( all + 1 ))
            [[ "$policy" == *"'sha256-${hash}'"* ]] || missing=$(( missing + 1 ))
        done < <(docker run --rm -i --label "$LABEL" "$PHP_IMAGE" php -r '
            preg_match_all("~<script\b(?![^>]*\bsrc=)[^>]*>(.*?)</script>~s", stream_get_contents(STDIN), $m);
            foreach ($m[1] as $text) echo base64_encode(hash("sha256", $text, true)), "\n";' < "${TMP}/${mode}.body")
        echo "${all} ${missing}"
    }
    policy="$(header content-security-policy)"
    check "every inline script is allowed by its fingerprint" "$(count_scripts)" "2 0"
    # "unsafe-inline" would allow any script, an attacker's included.
    check "no other inline script is allowed" "$(grep -c "script-src[^;]*unsafe" <<< "$policy" || true)" 0
    check "the policy names this domain's forum" "$(grep -c "form-action 'self' forum.${DOMAIN};" <<< "$policy" || true)" 1
    check "nobody may frame the app" "$(header x-frame-options)" "DENY"
    check "file types are not guessed" "$(header x-content-type-options)" "nosniff"

    # --- The script that opens the score screens without signal. A copy of it
    # kept anywhere would make it impossible to turn off.
    get /service-worker.js
    check "the service worker is found" "$(status)" 200
    check "the service worker is never kept" "$(header cache-control)" "no-store"
    check "the service worker is a script" "$(header content-type)" "application/javascript"
    check "with APP_OFFLINE=$offline, it is the right one" "$(grep -c 'registration.unregister' <<< "$body" || true)" "$([[ $offline == off ]] && echo 1 || echo 0)"

    # --- The one that receives notifications, whatever APP_OFFLINE says.
    get /avisos-worker.js
    check "the notifications' worker is found" "$(status)" 200
    check "the notifications' worker is never kept" "$(header cache-control)" "no-store"
    check "the notifications' worker is a script" "$(header content-type)" "application/javascript"
    get /manifest.json
    check "what a phone needs to put the app on its Home Screen" "$(status) $(header content-type)" "200 application/json"
    check "and the policy lets the page name it" "$(grep -c "manifest-src 'self';" <<< "$policy" || true)" 1

    get /resultados
    # --- Files with a fingerprint in the name: kept for a year.
    local asset page="$body"
    asset="$(grep -o '_app/immutable/[^"]*\.js' <<< "$page" | head -1)"
    get "/${asset}"
    check "a fingerprinted file is found" "$(status)" 200
    check "a fingerprinted file is kept for a year" "$(header cache-control)" "public, max-age=31536000, immutable"
    # Scripts under 1 KB are sent as they are (gzip_min_length): compressing
    # them saves nothing. So look at one that is larger.
    while IFS= read -r asset; do
        get "/${asset}"
        (( ${#body} > 1024 )) && break
    done < <(grep -o '_app/immutable/[^"]*\.js' <<< "$page")
    get "/${asset}" -H 'Accept-Encoding: gzip'
    check "a script travels compressed" "$(header content-encoding)" "gzip"
    # After a deploy, an old tab may ask for a file that is gone. A page in its
    # place, or a kept "not found", would break that tab in confusing ways.
    get /_app/immutable/gone.js
    check "a missing one is a 404" "$(status)" 404
    check "a missing one is never kept" "$(header cache-control)" "no-store"
    get /_app/version.json
    check "the version file is re-checked every time" "$(status) $(header cache-control)" "200 no-cache"
    get /fonts/barlow-latin-400-normal.woff2
    check "a font is kept for 30 days" "$(status) $(header cache-control)" "200 public, max-age=2592000"

    # --- What time it is, for the official clock. nginx answers alone, on both
    # sites: the stand-in for PHP knows nothing of this address.
    local site first second
    for site in "app.${DOMAIN}" "$FORMULA_SITE"; do
        host="$site"
        get /api/hora
        check "${site} says what time it is" "$(status) $(header content-type)" "200 application/json; charset=utf-8"
        check "and nobody may keep the answer" "$(header cache-control)" "no-store"
        # Seconds since 1970 with milliseconds, as this computer counts them.
        first="$(sed -nE 's/^\{"server_time_s":([0-9]+)\.([0-9]{3})\}$/\1\2/p' <<< "$body")"
        check "it is the time now" "$([[ -n "$first" ]] && (( $(date +%s%3N) - first < 5000 && first - $(date +%s%3N) < 5000 )) && echo yes)" yes
        sleep 0.05
        get /api/hora
        second="$(tr -dc 0-9 <<< "$body")"
        check "and later the second time" "$(( second > first ))" 1
        get /relogio
        check "and it has the clock's page" "$(status) $(header content-type)" "200 text/html"
    done
    host="app.${DOMAIN}"

    # --- Addresses that lead elsewhere, or nowhere.
    get '/?evt=26BR'
    check "the front page is a page, re-checked every time" "$(status) $(header content-type) $(header cache-control)" "200 text/html no-cache"
    get '/entrar/retorno?error=missing'
    check "so is the page the forum returns to" "$(status) $(header content-type) $(header cache-control)" "200 text/html no-cache"
    get '/resultados/?evt=26BR'
    check "a slash at the end is forgiven" "$(status) $(header location)" "302 /resultados?evt=26BR"
    get '/\example.com/'
    check "an address cannot send the visitor to another site" "$(status)" 404
    get /nada-aqui
    check "an unknown page is a 404 with the app's own page" "$(status) $(header content-type) $(header cache-control)" "404 text/html no-cache"

    # --- The API.
    get '/api/resultados/evento.php?evt=26BR' -H 'X-Forwarded-For: 203.0.113.9' -H 'X-Real-IP: 203.0.113.9' -H 'CF-Connecting-IP: 203.0.113.9'
    check "PHP's own cache header arrives untouched" "$(status) $(header cache-control)" "200 public, max-age=5, s-maxage=5"
    # skip_auth: no forum session is read, so the answer is the same for all.
    # forwarded: a visitor cannot invent the address the rate limit counts.
    check "results are asked without a session, and forged addresses are dropped" "$body" '{"program":"BAJA","skip_auth":"1","forwarded":"","path_info":""}'
    get /api/nada
    check "an unknown API address answers JSON, never a page" "$(status) $(header content-type)" "404 application/json; charset=utf-8"
    check "and is never kept" "$(header cache-control)" "private, no-store"

    # The logged-in API. Its answers are personal: a copy kept by a cache on
    # the way could be shown to somebody else.
    get '/api/app/session?resume=1' -H 'X-Forwarded-For: 203.0.113.9' -H 'X-Real-IP: 203.0.113.9' -H 'CF-Connecting-IP: 203.0.113.9'
    check "a logged-in answer is never kept" "$(status) $(header cache-control)" "200 private, no-store"
    check "every address of it goes to its one script, forged addresses dropped" "$body" '{"program":"BAJA","app_api":"1","uri":"/api/app/session?resume=1","forwarded":""}'
    get '/api/app/session?crash=1'
    check "a crash in PHP still answers JSON" "$(status) $(header content-type) $(header cache-control)" "500 application/json; charset=utf-8 private, no-store"
    check "with the usual shape" "$(grep -c '"code":"internal_error"' <<< "$body" || true)" 1
    head -c 1100000 /dev/zero > "${TMP}/${mode}.big"
    get /api/app/logout -X POST -H 'Expect:' --data-binary "@${TMP}/${mode}.big"
    check "a body over 1 MB is refused in JSON" "$(status) $(header content-type)" "413 application/json; charset=utf-8"
    get /app-api/index.php
    check "the script has no address of its own" "$(status)" 404

    # --- Two sites from one image: the address decides which.
    has() { if [[ "$body" == *"$1"* ]]; then echo yes; else echo no; fi; }
    get / -H 'X-Site-Programa: FORMULA'
    check "Baja's address gives Baja's site, whatever the visitor sends" "$(has '<title>Início - Baja SAE BRASIL</title>')" yes
    get /img/logo-formula.svg
    check "and has none of Fórmula's files" "$(status)" 404
    get '/ir/formula?evt=26FO'
    check "it sends a Fórmula event's visitor to Fórmula's site" "$(status) $(header location)" "302 //${FORMULA_SITE}/?evt=26FO"

    host="$FORMULA_SITE"
    get / -H 'X-Site-Programa: BAJA'
    check "Fórmula's address opens on a page, re-checked every time" "$(status) $(header content-type) $(header cache-control)" "200 text/html no-cache"
    # What the browser shows before running any JavaScript.
    check "with Fórmula's title" "$(has '<title>Resultados - Fórmula SAE BRASIL</title>')" yes
    check "with Fórmula's logo" "$(has '/img/logo-formula.svg')" yes
    check "in the light theme" "$(has '<html lang="pt-BR" data-theme="light">')" yes
    check "saying that it is a demonstration" "$(has 'Os resultados oficiais são os publicados pela SAE BRASIL.')" yes
    check "with Baja's name nowhere" "$(grep -ci baja <<< "$body" || true)" 0
    check "kept out of search engines" "$(header x-robots-tag)" "noindex, nofollow"
    # Each build has scripts of its own, so each needs its own list.
    policy="$(header content-security-policy)"
    check "its inline scripts are allowed by their fingerprints" "$(count_scripts)" "2 0"
    # No login there: its pages have no reason to talk to a forum.
    check "its policy names no forum" "$(grep -c "forum" <<< "$policy" || true)" 0
    get /img/logo-formula.svg
    check "its logo is there, as an image" "$(status) $(header content-type)" "200 image/svg+xml"
    get /favicon.ico
    check "and its icon" "$(status)" 200

    # The login and Início are Baja's. The old PHP pages open any event on any
    # address, so here they would show Baja's results as Fórmula's.
    local path
    for path in /resultados /entrar /entrar/retorno /img/logo-baja-cor.png \
                /index.php /prova.php '/prova.php?id=26BR_GER' /26BR /26BR/prova.php /contagem_feed.php /juiz/index.php /resultados/eventos.php; do
        get "$path"
        check "Fórmula's address has no ${path}" "$(status)" 404
    done
    # The slash at the end is removed first, as on any page: then it is /26BR.
    get /26BR/
    check "nor /26BR/" "$(status) $(header location)" "302 /26BR"
    get /api/app/session
    check "nor the logged-in API" "$(status) $(header content-type)" "404 application/json; charset=utf-8"
    get '/api/resultados/evento.php?evt=26FO' -H 'X-Site-Programa: BAJA'
    check "its results API is asked for Fórmula's program" "$(status) ${body}" '200 {"program":"FORMULA","skip_auth":"1","forwarded":"","path_info":""}'
    get '/ir/baja?evt=26BR'
    check "it sends a Baja event's visitor to Baja's site" "$(status) $(header location)" "302 //app.${DOMAIN}/resultados?evt=26BR"
    get '/ir/fila?evt=26FO&fila=1'
    check "a queue's page is in Baja's app, for every program" "$(status) $(header location)" "302 //app.${DOMAIN}/fila?evt=26FO&fila=1"
    get /ir/forum
    check "and to Fórmula's forum" "$(status) $(header location)" "302 //formula.test/"
    host="app.${DOMAIN}"

    # --- The base domain, which people type and old links have. It has no page
    # of its own: every address on it opens the app's front page. The path and
    # the query are dropped, because the site that was there had one page only,
    # so there is nothing in the app that they could mean.
    #
    # 302 and "no-cache" say "for now, ask again next time". With a 301 a
    # browser would remember the answer for good, and Cloudflare could keep it:
    # putting a site back on this address would then not reach those visitors.
    #
    # Location starts with "//", which means "the same http or https you are
    # using". On staging nginx sees http while the visitor is on https, so
    # writing its own scheme there would send them out of https.
    host="$DOMAIN"
    for path in / '/?evt=26BR' /vagas /img/Logo_Branca.png /api/vagas /26BR/prova.php //example.com/; do
        get "$path"
        check "the base domain sends ${path} to the app" "$(status) $(header location)" "302 //app.${DOMAIN}/"
        check "and nobody keeps that answer" "$(header cache-control)" "no-cache"
    done

    # An address that reaches this server and that nobody configured: a
    # subdomain with a typing mistake, or a stranger's domain pointed here. It
    # gets the same answer. The target must be our own name, written in the
    # configuration: made from the address that came in, a stranger could have
    # our server send people to a place of theirs.
    for host in "nada.${DOMAIN}" "www.${DOMAIN}" stranger.invalid; do
        get '/qualquer?x=1'
        check "an unknown address (${host}) goes to our app too" "$(status) $(header location) $(header cache-control)" "302 //app.${DOMAIN}/ no-cache"
    done

    # --- The old results site. Its pages are in the app now, but its
    # addresses are in years of posts, favourites, e-mails and notifications.
    # Whoever opens one must arrive at the same result, not at an error.
    #
    # goes_to OLD_ADDRESS NEW_ADDRESS: who opens the first, with no staff
    # cookie, is sent to the second, in the app. 302 and "no-cache" as above:
    # nobody may remember it, so the address can lead elsewhere one day.
    host="resultados.${DOMAIN}"
    goes_to() {
        get "$1"
        check "the old address ${1:0:70} opens ${2} in the app" \
            "$(status) $(header location) $(header cache-control)" "302 //app.${DOMAIN}${2} no-cache"
    }
    goes_to /                                    /resultados
    goes_to /index.php                           /resultados
    goes_to /26BR                                '/resultados?evt=26BR'
    goes_to /26BR/                               '/resultados?evt=26BR'
    goes_to /26BR/index.php                      '/resultados?evt=26BR'
    # What the queues' notifications open: two slashes at the end.
    goes_to /26SE//                              '/resultados?evt=26SE'
    goes_to '/26BR/prova.php?id=26BR_GER'        '/resultados?evt=26BR&r=26BR_GER'
    goes_to '/26BR/torneio.php?id=26BR_SPR'      '/resultados?evt=26BR&r=26BR_SPR'
    goes_to '/26BR/torneio.php?id=26BR_SPR&overlay=1' '/resultados?evt=26BR&r=26BR_SPR'
    # No event in the path: the resultado's code starts with it.
    goes_to '/prova.php?id=25SU_GER'             '/resultados?evt=25SU&r=25SU_GER'
    goes_to '/torneio.php?id=24SU_SPR'           '/resultados?evt=24SU&r=24SU_SPR'
    # Two different events: the resultado's is the one that has it.
    goes_to '/25BR/torneio.php?id=26BR_SPR'      '/resultados?evt=26BR&r=26BR_SPR'
    # A code without its event in front, as notifications sent before this
    # change have. Alone it names no resultado: the event opens, or all of them.
    goes_to '/26BR/prova.php?id=ACE'             '/resultados?evt=26BR'
    goes_to '/prova.php?id=ACE'                  /resultados
    # Facebook and others add their own parameters to a link somebody shares.
    goes_to '/26BR/prova.php?fbclid=IwAR0abc&id=26BR_GER&utm_source=x' '/resultados?evt=26BR&r=26BR_GER'
    goes_to '/26BR/?fbclid=IwAR0abc'             '/resultados?evt=26BR'
    # "_" as some programs write it in a link.
    goes_to '/26BR/prova.php?id=26BR%5FGER'      '/resultados?evt=26BR&r=26BR_GER'
    # Pages that are gone, pages only the app has, and what never existed.
    goes_to /20BR/mapa.php                       '/resultados?evt=20BR'
    goes_to /enduro_dump.php                     /resultados
    goes_to /t.php                               /resultados
    goes_to /26BR/nada.php                       '/resultados?evt=26BR'
    goes_to /26BR/nada/mais                      '/resultados?evt=26BR'
    goes_to /favorito-antigo                     /resultados

    # Whatever a stranger writes in the address must not go on: a link that
    # starts with our name could then carry their text, or lead to their site.
    # %0d%0a is a line break: it would let them add headers to our answer.
    local strange
    for strange in '26BR_GER%0d%0aSet-Cookie:%20a=1' '//stranger.invalid' 'https://stranger.invalid/' '26BR_GER%26x=1' \
                   '26BR_GERAL' '26br_ger' '26BR_' '%22%3E%3Cscript%3E' '../26BR_GER' "26BR_GER'"; do
        goes_to "/prova.php?id=${strange}"       /resultados
        goes_to "/26BR/prova.php?id=${strange}"  '/resultados?evt=26BR'
        check "and gets no header of theirs" "$(header set-cookie)" ""
    done
    goes_to '/prova.php?id[]=26BR_GER'           /resultados
    goes_to //stranger.invalid/                  /resultados
    goes_to /26br/prova.php                      /resultados

    # The official clock is a page of the app now, the same for every event.
    for path in /clock.php /26BR/clock.php '/clock.php?fbclid=IwAR0abc'; do
        goes_to "$path"                          /relogio
    done

    # So are the notifications. "antigas": the page then says that the ones
    # turned on here no longer arrive.
    goes_to /notificacoes.php                    '/notificacoes?antigas=1'
    goes_to '/26BR/notificacoes.php?fbclid=x'    '/notificacoes?antigas=1&evt=26BR'

    # The script of the notifications before ours, which browsers still have
    # and ask for by these names. The setting decides whether it goes away now.
    for path in /OneSignalSDKWorker.js /OneSignalSDKUpdaterWorker.js; do
        get "$path"
        check "with OLD_PUSH_WORKER=${old_worker}, ${path}" "$(status) $(grep -c 'registration.unregister' <<< "$body" || true)" \
            "$([[ $old_worker == remove ]] && echo '200 1' || echo '404 0')"
        check "and nobody keeps the answer" "$(header cache-control)" "no-store"
        if [[ $old_worker == remove ]]; then
            check "it is a script" "$(header content-type)" "application/javascript"
        fi
    done

    # What stays on this address: the broadcast, as it was, for everybody.
    local answer
    for answer in 'overlay evt=26BR&ovl=1' 'overlaydata evt=26BR&mode=json' 'contagem_feed evt=26BR'; do
        get "/26BR/${answer%% *}.php?${answer#* }"
        check "${answer%% *}.php still answers here" "$(status) ${body}" "200 ${answer%% *} event=26BR session=no query=${answer#* }"
        check "and may be kept for a moment" "$(header cache-control)" "public, max-age=10, s-maxage=15"
    done
    for path in /robots.txt /css/overlay.css /js/overlay.js /img/baja.png; do
        get "$path"
        check "the file ${path} is still here" "$(status)" 200
    done

    # Judges. During an event some numbers are kept secret from the public (the
    # "spoilers"), and a few judges may see them, on the old page only. nginx
    # cannot tell who a judge is, only that the browser has the staff cookie:
    # it then asks PHP, which decides (Baja\Site\ResultsInTheApp).
    local staff='Cookie: baja_staff=0123456789abcdef0123456789abcdef'
    get '/26BR/prova.php?id=26BR_GER' -H "$staff"
    check "with the staff cookie, PHP decides" "$(status) ${body}" "200 prova event=26BR session=yes query=id=26BR_GER"
    check "and nobody may keep what it says" "$(header cache-control)" "private, no-store"
    get /26BR/ -H "$staff"
    check "also on the event's front page" "$(status) ${body}" "200 index event=26BR session=yes query="
    get /26BR -H "$staff"
    check "/26BR gets its slash first: the old menu's links need it" "$(status) $(header location) $(header cache-control)" "302 /26BR/ no-cache"
    get '/26BR/torneio.php?id=26BR_SPR' -H "$staff"
    check "a bracket is only in the app, for judges too" "$(status) $(header location)" "302 //app.${DOMAIN}/resultados?evt=26BR&r=26BR_SPR"
    # A cookie with any other value is worth nothing.
    for path in wrong 0123456789abcdef0123456789abcdefx 0123456789abcdef; do
        get '/26BR/prova.php?id=26BR_GER' -H "Cookie: baja_staff=${path}"
        check "a made-up staff cookie (${path}) is the public" "$(status) $(header location)" "302 //app.${DOMAIN}/resultados?evt=26BR&r=26BR_GER"
    done
    # The judge area's own links: PHP gives a judge the staff cookie there, so
    # it is asked even without one.
    for path in index_juiz prova_juiz; do
        get "/26BR/${path}.php"
        check "${path}.php always asks PHP who it is" "$(status) ${body}" "200 ${path} event=26BR session=yes query="
    done

    # --- The old queue pages. Their addresses may be on signs printed for an
    # event: whoever opens one must arrive at the same queue, in the app.
    host="fila.${DOMAIN}"
    goes_to '/fila.php?evento=26BR&fila=2'       '/fila?evt=26BR&fila=2'
    goes_to '/fila.php?fila=2&evento=26BR&fbclid=IwAR0abc' '/fila?evt=26BR&fila=2'
    # Typed from a sign, in small letters: the app reads them the same.
    goes_to '/fila.php?evento=26br&fila=2'       '/fila?evt=26br&fila=2'
    goes_to '/26BR/fila.php?evento=26BR&fila=2'  '/fila?evt=26BR&fila=2'
    # The manager's page, and the one where a team took its number.
    goes_to '/filaadmin.php?evento=26BR&fila=1'  '/fila/gerenciar?evt=26BR&fila=1'
    goes_to '/senha.php?evento=26BR&fila=1&carro=7' '/fila/equipe?evt=26BR&fila=1&carro=7'
    goes_to '/senha.php?evento=26BR&fila=1'      /filas
    goes_to /login.php                           /entrar
    # No queue in the address: the list, of the event if there is one.
    goes_to /                                    /filas
    goes_to /index.php                           /filas
    goes_to /filapicker.php                      /filas
    goes_to /27FO                                '/filas?evt=27FO'
    goes_to /27FO/                               '/filas?evt=27FO'
    goes_to /27FO/index.php                      '/filas?evt=27FO'
    goes_to /fila.php                            /filas
    goes_to '/fila.php?evento=26BR'              /filas
    goes_to /filaaction.php                      /filas
    goes_to /favorito-antigo                     /filas
    # Nothing a stranger writes goes on.
    for strange in '2%0d%0aSet-Cookie:%20a=1' '//stranger.invalid' '2%26x=1' '-1' '0' '12345' '%22%3E%3Cscript%3E' "2'"; do
        goes_to "/fila.php?evento=26BR&fila=${strange}" /filas
        check "and gets no header of theirs" "$(header set-cookie)" ""
        goes_to "/fila.php?evento=${strange}&fila=2" /filas
    done
    goes_to '/senha.php?evento=26BR&fila=1&carro=7%26x=1' /filas
    goes_to //stranger.invalid/                  /filas

    # The app must answer by itself. If it also redirected to the app, the
    # browser would go round in circles and show an error instead of a page.
    host="app.${DOMAIN}"
    get /
    check "the app does not redirect to itself" "$(status) $(header location)" "200 "

    # A program that has an address and no site yet. Any page at all would be
    # another competition's.
    local program answer
    for program in AERO ../baja ''; do
        answer="$(docker exec "${net}-nginx" curl -s -o /dev/null -w '%{http_code} %{size_download}' -H "X-Site-Programa: ${program}" http://baja-web/)"
        check "a program with no site ('${program}') gets no page" "${answer%% *}" 404
        (( ${answer##* } < 1000 )) || { echo "  FAIL ${mode}: '${program}' got a page of ${answer##* } bytes"; failed=1; }
    done

    docker stop -t 0 "${net}-php" > /dev/null
    get '/api/resultados/evento.php?evt=26BR'
    check "with PHP down, the API still answers JSON" "$(status) $(header content-type)" "503 application/json; charset=utf-8"
    check "and that is never kept" "$(header cache-control)" "private, no-store"
    get /api/app/session
    check "with PHP down, so does the logged-in API" "$(status) $(header content-type) $(header cache-control)" "503 application/json; charset=utf-8 private, no-store"
    get /resultados
    check "with PHP down, the pages still open" "$(status)" 200

    return "$failed"
}

echo
echo "the sites' hosts, in every listen mode"
echo
modes=(listen-http listen-tls listen-proxied)
pids=()
for mode in "${modes[@]}"; do
    test_mode "$mode" > "${TMP}/${mode}.report" 2>&1 &
    pids+=("$!")
done
result=0
for index in "${!modes[@]}"; do
    wait "${pids[$index]}" || result=1
    cat "${TMP}/${modes[$index]}.report"
done
echo
if (( result == 0 )); then echo "all passed"; else echo "FAILED"; fi
(( result == 0 ))
