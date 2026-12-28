#!/usr/bin/env bash
# Tests for the web server in front of the sites built from baja-web/: Baja's
# app (app.<domain>) and Fórmula's results (FORMULA_RESULTS_DOMAIN). And for
# the base domain (<domain>), which has no site and sends everybody to the app.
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

    docker network create --label "$LABEL" "$net" > /dev/null
    docker run -d --label "$LABEL" --name "${net}-php" --network "$net" --network-alias baja-app \
        -v "${TMP}/php:/var/www/html:ro" "$PHP_IMAGE" > /dev/null
    docker run -d --label "$LABEL" --network "$net" --network-alias baja-web \
        -e BAJA_DOMAIN="$DOMAIN" -e APP_OFFLINE="$offline" "$WEB_IMAGE" > /dev/null
    docker run -d --label "$LABEL" --name "${net}-nginx" --network "$net" -p "127.0.0.1::${inside}" \
        -e BAJA_DOMAIN="$DOMAIN" -e FORMULA_DOMAIN=formula.test -e FORMULA_RESULTS_DOMAIN="$FORMULA_SITE" -e LISTEN_MODE="$mode" \
        -e STAFF_COOKIE_VALUE=0123456789abcdef0123456789abcdef \
        -e NGINX_ENVSUBST_FILTER='^(BAJA_DOMAIN|FORMULA_DOMAIN|FORMULA_RESULTS_DOMAIN|LISTEN_MODE|STAFF_COOKIE_VALUE)$' \
        -v "${INFRA}/nginx/templates:/etc/nginx/templates:ro" \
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
