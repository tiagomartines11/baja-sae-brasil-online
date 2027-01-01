#!/usr/bin/env bash
# Tests for the three nginx listen modes and the compose file sets.
#
# WHAT THIS CHECKS, IN PLAIN WORDS
#
# There are three ways this stack is run, picked by two settings in .env:
#
#   dev         docker-compose.yml                    LISTEN_MODE=listen-http
#   production  + docker-compose.prod.yml             LISTEN_MODE=listen-tls
#   staging     + docker-compose.prod.yml
#               + docker-compose.staging.yml          LISTEN_MODE=listen-proxied
#
# Staging sits behind the VPS's shared Caddy, which owns host ports 80 and
# 443 and forwards to nginx over the external network baja-edge. These tests
# check that:
#
#   - on staging, nginx publishes NO host port, is on baja-edge as well as
#     baja, and has exactly base's mounts (the certificates are not mounted);
#   - the compose config and the nginx configuration of dev and production are
#     exactly the ones in expected/, next to this script;
#   - nginx accepts the rendered configuration in every mode (`nginx -t`);
#   - in listen-proxied, the ONLY trusted proxy is 10.201.0.0/24, the header
#     is still CF-Connecting-IP, and there is no TLS and no redirect to https.
#
# THE EXPECTED FILES
#
# The files people edit (docker-compose*.yml, nginx/templates/) are not what
# runs: compose merges several files and fills in the .env, and nginx's
# templates include one another. So a small edit can change more than it
# seems. expected/ holds the final result, as it should be:
#
#   compose-dev.yml, compose-production.yml   every service, with its settings
#   nginx-dev.conf, nginx-production.conf     every nginx directive, in order
#
# If one of them no longer matches, the test fails and shows the lines. Did
# you mean to change them? Then update the files, read what changed with
# `git diff`, and commit them with your change:
#
#     baja-infra/tests/listen-modes/run-tests.sh --update
#
# Never edit them by hand. If git reports a conflict in one, first solve the
# conflicts in the compose files and templates, then run the same command.
#
# The .env used here is .env.example, so a value changed there can show up in
# the compose files too.
#
# It starts throwaway containers with no network and no published port. It
# needs Docker, jq and openssl, makes a self-signed certificate for
# listen-tls, and removes everything it made when it ends.
#
# HOW TO RUN, from the repository root:
#
#     baja-infra/tests/listen-modes/run-tests.sh

set -euo pipefail

NGINX_IMAGE="nginx:1.27-alpine"
# The Docker Compose that writes the expected files. One fixed version,
# because each prints the same config a little differently: with everybody's
# own, the files would be right on one machine and wrong on the next. After
# changing it, run --update.
COMPOSE_IMAGE="docker/compose-bin:v5.1.3"

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
INFRA="$(cd "${HERE}/../.." && pwd)"
REPO="$(dirname "$INFRA")"
EXPECTED="${HERE}/expected"

UPDATE=0
case "${1:-}" in
    "") ;;
    --update) UPDATE=1 ;;
    *) echo "usage: $0 [--update]" >&2; exit 2 ;;
esac

for tool in docker jq openssl; do
    command -v "$tool" >/dev/null 2>&1 || { echo "missing tool: ${tool}" >&2; exit 2; }
done

TMP="$(mktemp -d)"
trap 'rm -rf -- "$TMP"' EXIT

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
        printf '%s\n' "$out" | tail -60 | sed 's/^/         /'
        FAILED=$(( FAILED + 1 ))
    fi
}
fail() { echo "ASSERTION FAILED: $*" >&2; exit 1; }
same() { [[ "$1" == "$2" ]] || fail "${3:-value}: got '$1', expected '$2'"; }

# ----- The three environments' .env files -----
#
# All made from .env.example.
sed -e 's/^ENV=.*/ENV=dev/' "${INFRA}/.env.example" > "${TMP}/dev.env"
sed -e 's/^ENV=.*/ENV=prod/' -e 's/^LISTEN_MODE=.*/LISTEN_MODE=listen-tls/' \
    "${INFRA}/.env.example" > "${TMP}/prod.env"
# TAILSCALE_IP is in no .env.example; the prod overlay needs one.
echo 'TAILSCALE_IP=100.64.0.1' >> "${TMP}/prod.env"
sed -e 's/^ENV=prod/ENV=staging/' -e 's/^LISTEN_MODE=.*/LISTEN_MODE=listen-proxied/' \
    "${TMP}/prod.env" > "${TMP}/staging.env"
echo 'COMPOSE_FILE=docker-compose.yml:docker-compose.prod.yml:docker-compose.staging.yml' >> "${TMP}/staging.env"

# compose_config DIR ENV_FILE FORMAT [ARGS...]: the merged config, as
# compose prints it in FORMAT (yaml or json). COMPOSE_FILE comes from the
# env file when it has one, as on the server; otherwise the -f flags in ARGS
# decide.
compose_config() {
    local dir="$1" env_file="$2" format="$3"
    shift 3
    ( cd "$dir" && env -u COMPOSE_FILE docker compose --env-file "$env_file" "$@" config --format "$format" )
}

# ======================================================================
# Compose
# ======================================================================

# The checkout's git log: in the app's container alone, read-only, and outside
# the web root. Staging has it too; a development machine does not.
test_only_the_app_sees_the_git_log() {
    local json name
    for name in production staging; do
        if [[ "$name" == staging ]]; then
            json="$(compose_config "$INFRA" "${TMP}/staging.env" json)"
        else
            json="$(compose_config "$INFRA" "${TMP}/prod.env" json -f docker-compose.yml -f docker-compose.prod.yml)"
        fi
        same "$(jq -c '[.services | to_entries[] | .key as $service | (.value.volumes // [])[]
                | select((.source // "") | test("/[.]git(/|$)")) | [$service, .target, .read_only]]' <<< "$json")" \
            '[["baja-app","/run/baja-code",true]]' "${name}: who mounts .git"
        same "$(jq -r '.services["baja-app"].environment.CODE_LOG_DIR' <<< "$json")" "/run/baja-code" "${name}: CODE_LOG_DIR"
    done
    json="$(compose_config "$INFRA" "${TMP}/dev.env" json -f docker-compose.yml)"
    same "$(jq -r '.services["baja-app"].environment.CODE_LOG_DIR // "none"' <<< "$json")" "none" "dev: CODE_LOG_DIR"
}

test_staging_nginx_has_no_host_port() {
    # No -f flags: the files come from COMPOSE_FILE in the staging .env, as
    # they do for a plain `docker compose` on the server.
    local json
    json="$(compose_config "$INFRA" "${TMP}/staging.env" json)"
    # No "ports" at all: not 80 from the base file, not 443 from the prod
    # overlay.
    same "$(jq -c '.services.nginx.ports // []' <<< "$json")" "[]" "nginx ports"
    # Nothing else may have taken 80 or 443 either.
    same "$(jq -r '[.services[] | (.ports // [])[] | select(.published == "80" or .published == "443")] | length' <<< "$json")" \
        0 "services publishing 80 or 443"
    same "$(jq -r '.services.nginx.networks | keys | sort | join(" ")' <<< "$json")" "baja baja-edge" "nginx networks"
    same "$(jq -r '.networks["baja-edge"].external' <<< "$json")" "true" "baja-edge external"
    same "$(jq -r '.networks["baja-edge"].name' <<< "$json")" "baja-edge" "baja-edge name"
    same "$(jq -r '.services.nginx.container_name' <<< "$json")" "baja-nginx" "container_name"
    same "$(jq -r '.services.nginx.environment.LISTEN_MODE' <<< "$json")" "listen-proxied" "LISTEN_MODE"
    # The certificates are not mounted, and nginx has exactly base's mounts:
    # docker-compose.staging.yml restates them, and must not drift.
    jq -e '[.services.nginx.volumes[].source] | any(test("letsencrypt")) | not' <<< "$json" > /dev/null \
        || fail "staging nginx still mounts /etc/letsencrypt"
    local base_mounts staging_mounts
    base_mounts="$(compose_config "$INFRA" "${TMP}/dev.env" json -f docker-compose.yml \
                   | jq -c '.services.nginx.volumes')"
    staging_mounts="$(jq -c '.services.nginx.volumes' <<< "$json")"
    same "$staging_mounts" "$base_mounts" "staging nginx volumes vs docker-compose.yml's"
    # The rest of staging is production's: the prod overlay's MySQL binding
    # and /srv/baja mounts are still there.
    jq -e '.services.mysql.volumes | any(.source == "/srv/baja/mysql")' <<< "$json" > /dev/null \
        || fail "staging lost the prod overlay's /srv/baja/mysql mount"
}

# fixed_compose ENV_NAME ARGS...: docker compose, in the fixed version, on
# this checkout. The checkout is always /repo in there, so the full paths
# compose prints are the same on every machine, and so are the results: the
# container sees none of your own environment variables.
fixed_compose() {
    local env_name="$1"
    shift
    docker run --rm --network none -v "${REPO}:/repo:ro" -v "${TMP}/${env_name}.env:/test.env:ro" \
        -w /repo/baja-infra "$COMPOSE_IMAGE" /docker-compose --env-file /test.env "$@"
}

# made_by: the first lines of every expected file.
made_by() {
    echo "# Made by baja-infra/tests/listen-modes/run-tests.sh --update. Do not edit by hand."
    echo "# $1"
}

# expected_compose NAME: what expected/compose-NAME.yml must hold. All the
# services at once, those that only start with a --profile too (their
# "profiles:" line says which). Compose prints everything in ABC order.
expected_compose() {
    local env_name files=(-f docker-compose.yml)
    case "$1" in
        dev)        env_name=dev ;;
        production) env_name=prod; files+=(-f docker-compose.prod.yml) ;;
    esac
    # The ways it is really started must work as well: a service may not
    # need one that only starts with a profile.
    fixed_compose "$env_name" "${files[@]}" config --quiet || return 1
    fixed_compose "$env_name" "${files[@]}" --profile tools config --quiet || return 1
    made_by "Compose config of $1: ${files[*]}, every profile."
    fixed_compose "$env_name" "${files[@]}" --profile '*' config
}

# is_expected FILE NEW: NEW must be the same as expected/FILE. Says what to do
# when it is not.
is_expected() {
    diff -u --label "expected/$1" --label "this branch" "${EXPECTED}/$1" "$2" && return 0
    echo "expected/$1 does not match. If the change is intended: baja-infra/tests/listen-modes/run-tests.sh --update"
    return 1
}

test_dev_and_prod_compose_as_expected() {
    local name bad=()
    for name in dev production; do
        expected_compose "$name" > "${TMP}/compose-${name}.yml" || fail "${name}: compose refused the config"
        is_expected "compose-${name}.yml" "${TMP}/compose-${name}.yml" || bad+=("$name")
    done
    (( ${#bad[@]} == 0 )) || fail "compose config changed in: ${bad[*]}"
}

test_only_the_app_and_the_backup_have_the_photos() {
    # People's photos are given out only by the app, which checks who is
    # asking. nginx hands out any file it can reach, so the photos' volume
    # must never be mounted into it, nor into any other service that has no
    # business there. The backup may only read them.
    local overlays found
    for overlays in "-f docker-compose.yml" "-f docker-compose.yml -f docker-compose.prod.yml"; do
        # shellcheck disable=SC2086  # a list of options, split on purpose
        found="$(compose_config "$INFRA" "${TMP}/prod.env" json $overlays --profile '*' \
            | jq -r '.services | to_entries[] | .key as $s | .value.volumes[]? | select((.source // "") | test("arquivos$")) | "\($s) \(.target) \(if .read_only then "read-only" else "writes" end)"' | sort -u)"
        same "$found" "$(printf 'backup /state/baja-arquivos read-only\nbaja-app /var/lib/baja-arquivos writes')" "who has the photos (${overlays})"
    done
}

# ======================================================================
# nginx
# ======================================================================

# A self-signed certificate where listen-tls expects one, for each domain.
# nginx -t opens the files, so they must exist; their content is irrelevant.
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

# render TEMPLATES MODE: prints `nginx -T` — the whole configuration nginx
# loaded, every file in it — for the templates in TEMPLATES rendered with
# LISTEN_MODE=MODE, exactly as the container renders them at start. Fails
# when nginx refuses the configuration.
#
# nginx's messages ("syntax is ok", or the error) go to stderr. Keep them
# apart from the configuration: joined with 2>&1, they land in the middle of
# it or after it, depending on how busy the machine is.
#
# --network none: nothing can reach it, and it reaches nothing. The
# upstreams (baja-app, phpbb-*) are named in --add-host only
# because nginx looks them up once when it loads the configuration.
render() {
    local templates="$1" mode="$2"
    docker run --rm --network none \
        --add-host baja-app:127.0.0.1 \
        --add-host phpbb-baja:127.0.0.1 --add-host phpbb-formula:127.0.0.1 \
        -e BAJA_DOMAIN=baja.local -e FORMULA_DOMAIN=forum.formula.local -e FORMULA_RESULTS_DOMAIN=resultados.formula.local \
        -e LISTEN_MODE="$mode" -e STAFF_COOKIE_VALUE=0123456789abcdef0123456789abcdef -e OLD_PUSH_WORKER=keep \
        -e NGINX_ENVSUBST_FILTER='^(BAJA_DOMAIN|FORMULA_DOMAIN|FORMULA_RESULTS_DOMAIN|LISTEN_MODE|OLD_PUSH_WORKER|STAFF_COOKIE_VALUE)$' \
        -e NGINX_ENTRYPOINT_QUIET_LOGS=1 \
        -v "${templates}:/etc/nginx/templates:ro" \
        -v "${TMP}/letsencrypt:/etc/letsencrypt:ro" \
        "$NGINX_IMAGE" nginx -T
}

# directives: the directives of a `nginx -T` output, one per line, sorted.
# Comments, blank lines, the "# configuration file" headers and the include
# lines are dropped.
directives() {
    sed -e 's/#.*$//' -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e 's/[[:space:]][[:space:]]*/ /g' \
        | grep -v -e '^$' -e '^include ' -e '^nginx: ' | LC_ALL=C sort
}

# real_ip: just the real-IP module's directives, sorted. Sorted because the
# order means nothing to nginx: set_real_ip_from builds a set of trusted
# addresses.
real_ip() {
    grep -E '^[[:space:]]*(set_real_ip_from|real_ip_header|real_ip_recursive)[[:space:]]' \
        | sed -e 's/^[[:space:]]*//' | LC_ALL=C sort
}

# our_directives: a `nginx -T` output as the expected files hold it: only our
# own files (conf.d/), in the order nginx reads them, without comments and
# blank lines, and indented by its braces, so that only what nginx sees
# counts. The files that come with the nginx image are left out: no change
# here can touch them.
our_directives() {
    awk '
        /^# configuration file .*:$/ {
            path = $4; sub(/:$/, "", path)
            ours = (path ~ /^\/etc\/nginx\/conf\.d\//)
            if (ours) { sub(/^\/etc\/nginx\//, "", path); print ""; print "# " path }
            depth = 0
            next
        }
        !ours { next }
        /^[ \t]*(#|$)/ { next }
        {
            sub(/[;{}][ \t]+#.*$/, substr($0, match($0, /[;{}][ \t]+#/), 1))
            gsub(/[ \t\r]+/, " "); sub(/^ /, ""); sub(/ $/, "")
            if ($0 ~ /^[}]/) depth--
            printf "%*s%s\n", depth * 4, "", $0
            if ($0 ~ /[{]$/) depth++
        }
    '
}

# expected_nginx NAME: what expected/nginx-NAME.conf must hold.
expected_nginx() {
    local mode
    case "$1" in
        dev)        mode=listen-http ;;
        production) mode=listen-tls ;;
    esac
    [[ -s "${TMP}/${mode}.new.conf" ]] || return 1
    made_by "What nginx loads in $1 (LISTEN_MODE=${mode}), without comments."
    our_directives < "${TMP}/${mode}.new.conf"
}

test_nginx_accepts_every_mode() {
    local mode out
    for mode in listen-http listen-tls listen-proxied; do
        out="$(render "${INFRA}/nginx/templates" "$mode" 2> "${TMP}/${mode}.messages")" \
            || { cat "${TMP}/${mode}.messages"; fail "nginx -T refused ${mode}"; }
        grep -q 'syntax is ok' "${TMP}/${mode}.messages" || fail "${mode}: no 'syntax is ok'"
        printf '%s\n' "$out" > "${TMP}/${mode}.new.conf"
    done
}

test_dev_and_prod_nginx_as_expected() {
    local name bad=()
    for name in dev production; do
        expected_nginx "$name" > "${TMP}/nginx-${name}.conf" || fail "${name}: not rendered (see the test above)"
        is_expected "nginx-${name}.conf" "${TMP}/nginx-${name}.conf" || bad+=("$name")
    done
    (( ${#bad[@]} == 0 )) || fail "nginx configuration changed in: ${bad[*]}"
}

test_proxied_trusts_only_baja_edge() {
    local conf="${TMP}/listen-proxied.new.conf"
    [[ -s "$conf" ]] || fail "listen-proxied: not rendered (see the test above)"
    same "$(real_ip < "$conf")" "real_ip_header CF-Connecting-IP;
set_real_ip_from 10.201.0.0/24;" "listen-proxied real-IP directives"
    # Plain HTTP on 80 only: no TLS, no 443, no redirect to https. (The
    # image's own conf.d/default.conf, a "localhost" server on 80 that every
    # mode has, is the one that adds "listen [::]:80".)
    local d
    d="$(directives < "$conf")"
    local others
    others="$(grep -E '^listen ' <<< "$d" | grep -vE '^listen (80|\[::\]:80)( default_server)?;$' || true)"
    [[ -z "$others" ]] || fail "listen-proxied listens on something other than 80: ${others}"
    same "$(grep -c '^listen 80 default_server;$' <<< "$d")" 1 "default_server on 80"
    if grep -qE '^ssl_|^http2 ' <<< "$d"; then fail "listen-proxied has TLS directives"; fi
    if grep -q 'return 301 https' <<< "$d"; then fail "listen-proxied redirects to https (Caddy does that)"; fi
    grep -q '^absolute_redirect off;$' <<< "$d" || fail "listen-proxied: no absolute_redirect off"
    if grep -q '^absolute_redirect on;$' <<< "$d"; then fail "listen-proxied: a server turns absolute_redirect back on"; fi
}

test_proxied_redirects_stay_on_https() {
    # nginx's own redirect, for real: /26BR on the judge host is answered by
    # nginx itself with a 301 to /26BR/. Behind Caddy the visitor is on
    # https and nginx on http, so the Location must be the bare path (the
    # browser keeps https), never http://juiz.baja.local/26BR/. Busybox
    # wget, from inside the throwaway container: no port is published.
    local out
    out="$(docker run --rm --network none \
        --add-host baja-app:127.0.0.1 \
        --add-host phpbb-baja:127.0.0.1 --add-host phpbb-formula:127.0.0.1 \
        -e BAJA_DOMAIN=baja.local -e FORMULA_DOMAIN=forum.formula.local -e FORMULA_RESULTS_DOMAIN=resultados.formula.local \
        -e LISTEN_MODE=listen-proxied -e STAFF_COOKIE_VALUE=0123456789abcdef0123456789abcdef -e OLD_PUSH_WORKER=keep \
        -e NGINX_ENVSUBST_FILTER='^(BAJA_DOMAIN|FORMULA_DOMAIN|FORMULA_RESULTS_DOMAIN|LISTEN_MODE|OLD_PUSH_WORKER|STAFF_COOKIE_VALUE)$' \
        -e NGINX_ENTRYPOINT_QUIET_LOGS=1 \
        -v "${INFRA}/nginx/templates:/etc/nginx/templates:ro" \
        "$NGINX_IMAGE" sh -c '/docker-entrypoint.sh nginx >/dev/null 2>&1; sleep 1;
            wget -S -O /dev/null --header "Host: juiz.baja.local" http://127.0.0.1/26BR 2>&1 | grep -i "^ *location:"' || true)"
    same "$(sed -e 's/^[[:space:]]*//' -e 's/\r$//' <<< "$out" | head -1)" "Location: /26BR/" "Location header"
}

# Both images are pulled here, once, and not in the middle of a test.
docker pull -q "$NGINX_IMAGE" > /dev/null
docker pull -q "$COMPOSE_IMAGE" > /dev/null
make_certs

if (( UPDATE )); then
    # Everything is made in a temporary folder first: if one of them fails,
    # none of the files in the repo changes.
    ( test_nginx_accepts_every_mode )
    for name in dev production; do
        expected_compose "$name" > "${TMP}/compose-${name}.yml"
        expected_nginx "$name" > "${TMP}/nginx-${name}.conf"
    done
    mkdir -p "$EXPECTED"
    cp "${TMP}"/compose-{dev,production}.yml "${TMP}"/nginx-{dev,production}.conf "$EXPECTED/"
    echo "updated ${EXPECTED#"${REPO}/"}/: read what changed with git diff before you commit it"
    exit 0
fi

echo
echo "listen modes and compose file sets"
echo
run_test "staging: nginx publishes no host port, joins baja-edge, mounts no certificates" test_staging_nginx_has_no_host_port
run_test "dev and production: compose config is the one in expected/"                  test_dev_and_prod_compose_as_expected
run_test "people's photos: only the app and the backup have them, and never nginx"      test_only_the_app_and_the_backup_have_the_photos
run_test "git's log: only the app has it, read-only, on production and staging"          test_only_the_app_sees_the_git_log
run_test "nginx accepts the configuration in listen-http, listen-tls and listen-proxied" test_nginx_accepts_every_mode
run_test "dev and production: nginx configuration is the one in expected/"             test_dev_and_prod_nginx_as_expected
run_test "listen-proxied: trusts only baja-edge, plain HTTP on 80, no redirect"        test_proxied_trusts_only_baja_edge
run_test "listen-proxied: nginx's own redirects keep the visitor on https"             test_proxied_redirects_stay_on_https
echo
echo "${PASSED} passed, ${FAILED} failed"
(( FAILED == 0 ))
