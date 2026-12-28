#!/usr/bin/env bash
# HTTP tests for the old results site, its cache and the judges' staff cookie
# (docs/results-address.md, docs/results-caching.md; BAJAAPP-23, BAJAAPP-146).
#
# The situation: the results are in the app. During an event some numbers can
# be secret ("spoilers"), and the app never shows those. A judge allowed to see
# them opens the old page, on the old address.
#
# What they check, in plain words: everybody else who opens an old address is
# sent to the app; only the right cookie AND a judge's session in the
# resultado's authorized_users get the old page, past the spoilers, and only
# while there are any; and any response built with a session is marked
# "private, no-store", so no cache ever keeps it. The pages that stay on this
# address (the broadcast, the notifications, the clock) are cached as before.
#
# These need nginx and PHP both in the path (nginx picks the public or the
# session path from the cookie), so they run against a running dev stack,
# from the host:
#
#   baja-php/tests/results-caching/http-test.sh [results-url] [juiz-url]
#
# The defaults are http://resultados.baja.local and http://juiz.baja.local.
# The URLs must use the vhosts' own hostnames, not 127.0.0.1: nginx picks the
# server block by Host. If they are not in your hosts file, point curl at the
# stack with CURL_EXTRA instead:
#
#   CURL_EXTRA="--resolve resultados.baja.local:80:127.0.0.1 --resolve juiz.baja.local:80:127.0.0.1" \
#       baja-php/tests/results-caching/http-test.sh
#
# Like tests/certificado/insercao-http-test.sh, it sets up what it needs
# through `docker exec` into the app container (APP_CONTAINER, default
# baja-app): a made-up event 29NE with spoilers on (fixture.sql next to this
# file), four ZZStaff* users, and their forum sessions, seeded straight into
# the Redis session cache instead of logging in through the forum. It reads
# the right cookie value from that container's STAFF_COOKIE_VALUE. All of it
# is removed at the end, including on failure. It refuses to run unless the
# container says ENV=dev.
#
# Cloudflare is not in the path here, so this checks what the server sends;
# docs/results-caching.md has the curl checklist for the real thing.

set -u

RESULTS="${1:-http://resultados.baja.local}"
JUIZ="${2:-http://juiz.baja.local}"
# shellcheck disable=SC2206
CURL_ARGS=(${CURL_EXTRA:-})
APP="${APP_CONTAINER:-baja-app}"
DIR="$(cd "$(dirname "$0")" && pwd)"

PASS=0
FAIL=0
SKIP=0

green() { printf '\e[32m%s\e[0m\n' "$1"; }
red()   { printf '\e[31m%s\e[0m\n' "$1"; }
grey()  { printf '\e[90m%s\e[0m\n' "$1"; }

ok()   { green "PASS  $1"; PASS=$((PASS + 1)); }
bad()  { red   "FAIL  $1"; FAIL=$((FAIL + 1)); }
skip() { grey  "SKIP  $1"; SKIP=$((SKIP + 1)); }

same() { # name expected actual
    if [[ "$2" == "$3" ]]; then ok "$1"; else bad "$1 (expected \"$2\", got \"$3\")"; fi
}

contains() { # name needle haystack
    if grep -qiF -- "$2" <<< "$3"; then ok "$1"; else bad "$1 (did not find \"$2\")"; fi
}

lacks() { # name needle haystack
    if grep -qiF -- "$2" <<< "$3"; then bad "$1 (found \"$2\")"; else ok "$1"; fi
}

finish() {
    echo
    echo "$PASS passed, $FAIL failed, $SKIP skipped"
    [[ $FAIL -eq 0 ]]
    exit $?
}

if ! docker exec "$APP" true 2>/dev/null; then
    skip "results cache tests (no $APP container; set APP_CONTAINER)"
    finish
fi
if [[ "$(docker exec "$APP" printenv ENV)" != "dev" ]]; then
    red "$APP is not a dev container (ENV is not dev); this script writes a test event, so it stops here."
    exit 1
fi

# The right cookie value, as nginx and baja-app know it.
STAFF="$(docker exec "$APP" printenv STAFF_COOKIE_VALUE)"
if [[ -z "$STAFF" ]]; then
    red "$APP has no STAFF_COOKIE_VALUE; see baja-infra/.env.example"
    exit 1
fi

# --- Fixtures ----------------------------------------------------------------
#
# Four users and their forum session ids (32 characters, like phpBB's):
#
#   SID_AUT  ZZStaffAutorizado  judge, in 29NE_SPL's authorized_users
#   SID_JUI  ZZStaffJuiz        judge, NOT in authorized_users
#   SID_EQU  ZZStaffEquipe      team member: a team queue code only (no role)
#   SID_SEM  ZZStaffSemConta    logged in to the forum, no account here
#   SID_GUE  a forum guest: phpBB gives every visitor a session id, with
#            _u=1 (the anonymous user). Not seeded; it is not looked up.
SID_AUT=zzstaffaut00000000000000000000000
SID_JUI=zzstaffjui00000000000000000000000
SID_EQU=zzstaffequ00000000000000000000000
SID_SEM=zzstaffsem00000000000000000000000
SID_GUE=zzstaffgue00000000000000000000000

php_in_app() { # code, run with the app's autoloader and database
    docker exec -i "$APP" php -r 'require "/var/www/html/vendor/autoload.php"; require "/var/www/html/src/config.php";'"$1"
}

cleanup() {
    php_in_app '
        $r = new Redis();
        $r->connect(getenv("REDIS_HOST"), (int) getenv("REDIS_PORT"));
        foreach (["'"$SID_AUT"'", "'"$SID_JUI"'", "'"$SID_EQU"'", "'"$SID_SEM"'"] as $sid) {
            $r->del("baja:phpbb:session:" . $sid);
        }
        \Baja\Tests\Support\LegacyGrants::removeForUsers(\Propel\Runtime\Propel::getWriteConnection("resultados"), "ZZStaff%");
        \Baja\Model\UserQuery::create()
            ->filterByUsername(["ZZStaffAutorizado", "ZZStaffJuiz", "ZZStaffEquipe"])
            ->delete();
        \Propel\Runtime\Propel::getConnection()->exec("DELETE FROM evento WHERE evento_id = \"29NE\"");
    ' >/dev/null 2>&1
}
trap cleanup EXIT
cleanup  # left over from a run that was interrupted

# fixture.sql, one statement at a time, so that an error in any of them stops.
php_in_app '
    $db = \Propel\Runtime\Propel::getConnection();
    foreach (preg_split("/;\s*$/m", stream_get_contents(STDIN)) as $statement) {
        if (trim(preg_replace("/^--.*$/m", "", $statement)) !== "") {
            $db->exec($statement);
        }
    }
    foreach ([
        ["ZZStaffAutorizado", ["index", "29NE_SPL"]],
        ["ZZStaffJuiz", ["index", "29NE_SPL"]],
        ["ZZStaffEquipe", ["29NE_FILA_1_1"]],
    ] as [$nome, $perms]) {
        $u = \Baja\Model\UserQuery::create()->findOneByUsername($nome) ?? new \Baja\Model\User();
        $u->setUsername($nome);
        $u->setPermissions($perms);
        $u->save();
        // Staff since BAJAAPP-76 means holding a grant: what the migration
        // makes of the codes (a team queue code gives none).
        \Baja\Tests\Support\LegacyGrants::give(\Propel\Runtime\Propel::getWriteConnection("resultados"), (int) $u->getUserId(), $perms);
    }
    $r = new Redis();
    $r->connect(getenv("REDIS_HOST"), (int) getenv("REDIS_PORT"));
    foreach ([
        "'"$SID_AUT"'" => "ZZStaffAutorizado",
        "'"$SID_JUI"'" => "ZZStaffJuiz",
        "'"$SID_EQU"'" => "ZZStaffEquipe",
        "'"$SID_SEM"'" => "ZZStaffSemConta",
    ] as $sid => $nome) {
        $r->setex("baja:phpbb:session:" . $sid, 900, json_encode(["user_id" => 2, "username" => $nome]));
    }
' < "$DIR/fixture.sql" >/dev/null || { red "could not load the fixtures"; exit 1; }

# --- Requests ------------------------------------------------------------------
#
# Each takes the cookies to send ("" for none) and a URL, and prints the
# response headers then the body. session_cookies <sid> gives the forum's
# cookies for a session; staff_cookie <value> the staff cookie.

session_cookies() { echo "phpbb3_baja_sid=$1; phpbb3_baja_u=2"; }
guest_cookies()   { echo "phpbb3_baja_sid=$SID_GUE; phpbb3_baja_u=1"; }

fetch() { # cookies url  -> headers, blank line, body
    local jar=()
    [[ -n "$1" ]] && jar=(-b "$1")
    curl -s "${CURL_ARGS[@]}" "${jar[@]}" -D - "$2"
}
headers_of() { sed '/^\r\?$/q' <<< "$1"; }
body_of()    { sed '1,/^\r\?$/d' <<< "$1"; }
status_of()  { head -1 <<< "$1" | awk '{print $2}'; }
header_value() { # name response
    headers_of "$2" | grep -i "^$1:" | head -1 | cut -d: -f2- | sed 's/^ *//; s/\r$//'
}

PAGE="$RESULTS/29NE/prova.php?id=29NE_SPL"
LIVE="public, max-age=10, s-maxage=15"
FINISHED="public, max-age=300, s-maxage=3600"
PRIVATE="private, no-store"
# The redirects name no port, as on a real server; a test stack may have one.
APP_SITE="$(sed 's#//resultados\.#//app.#; s#:[0-9]*$##' <<< "$RESULTS")/resultados"

# What car 1's Pontos shows past the spoilers, and its position there: 1st, a
# gold medal.
REAL_VALUE="87.5"
MEDAL="class='ouro'"
SPOILER_TEXT="ZZOCULTO"

location_of() { # the Location, with the scheme written: "//app..." means "the scheme you are using"
    local to
    to="$(header_value Location "$1")"
    [[ "$to" == //* ]] && to="${RESULTS%%:*}:${to}"
    echo "$to"
}
to_the_app() { # name cookies path expected-query expected-cache-control
    local resp
    resp=$(fetch "$2" "$RESULTS$3")
    same "$1: to the app" "302 $APP_SITE$4" "$(status_of "$resp") $(location_of "$resp")"
    same "$1: kept by nobody" "$5" "$(header_value Cache-Control "$resp")"
    # The secret must not travel in the page behind the redirect either.
    lacks "$1: the real value is not in the answer" "$REAL_VALUE" "$(body_of "$resp")"
}
flags() { # spoilers finalizado: the two switches of the event 29NE
    php_in_app '\Propel\Runtime\Propel::getConnection()->exec("UPDATE evento SET spoilers = '"$1"', finalizado = '"$2"' WHERE evento_id = \"29NE\"");'
}

SPL="?evt=29NE&r=29NE_SPL"
JUDGE_AUT="baja_staff=$STAFF; $(session_cookies "$SID_AUT")"

echo
echo "--- without the right staff cookie: the app, whoever it is ---"
to_the_app "no cookie" "" "/29NE/prova.php?id=29NE_SPL" "$SPL" "no-cache"
to_the_app "a forum guest" "$(guest_cookies)" "/29NE/prova.php?id=29NE_SPL" "$SPL" "no-cache"
# The session is not even read: a judge who lost the cookie is the public.
to_the_app "an authorized judge's session alone" "$(session_cookies "$SID_AUT")" "/29NE/prova.php?id=29NE_SPL" "$SPL" "no-cache"
for wrong in "wrong" "${STAFF}x" "${STAFF:0:20}"; do
    to_the_app "baja_staff=${wrong:0:12}..." "baja_staff=$wrong; $(session_cookies "$SID_AUT")" "/29NE/prova.php?id=29NE_SPL" "$SPL" "no-cache"
done
resp=$(fetch "" "$PAGE")
lacks "and no cookie is set" "Set-Cookie" "$(headers_of "$resp")"

echo
echo "--- the staff cookie, but nobody who may see the secret: the app too ---"
to_the_app "no session" "baja_staff=$STAFF" "/29NE/prova.php?id=29NE_SPL" "$SPL" "$PRIVATE"
to_the_app "a guest's session" "baja_staff=$STAFF; $(guest_cookies)" "/29NE/prova.php?id=29NE_SPL" "$SPL" "$PRIVATE"
for sid in "$SID_JUI" "$SID_EQU" "$SID_SEM"; do
    to_the_app "${sid:0:10}" "baja_staff=$STAFF; $(session_cookies "$sid")" "/29NE/prova.php?id=29NE_SPL" "$SPL" "$PRIVATE"
    to_the_app "${sid:0:10}, the event's menu" "baja_staff=$STAFF; $(session_cookies "$sid")" "/29NE/" "?evt=29NE" "$PRIVATE"
    to_the_app "${sid:0:10}, the judge area's link" "baja_staff=$STAFF; $(session_cookies "$sid")" "/29NE/index_juiz.php" "?evt=29NE" "$PRIVATE"
done

echo
echo "--- a judge in authorized_users, while the numbers are secret: the old page ---"
resp=$(fetch "$JUDGE_AUT" "$PAGE")
same "200" 200 "$(status_of "$resp")"
same "no-store" "$PRIVATE" "$(header_value Cache-Control "$resp")"
contains "the real value is shown" "$REAL_VALUE" "$(body_of "$resp")"
lacks "the spoiler is not" "$SPOILER_TEXT" "$(body_of "$resp")"
contains "and the ranking (a gold medal)" "$MEDAL" "$(body_of "$resp")"
resp=$(fetch "$JUDGE_AUT" "$PAGE&fbclid=IwAR0abc")
contains "also from a link shared on Facebook" "$REAL_VALUE" "$(body_of "$resp")"
same "never kept" "$PRIVATE" "$(header_value Cache-Control "$resp")"
resp=$(fetch "$JUDGE_AUT" "$RESULTS/prova.php?id=29NE_SPL")
same "with no event in the address, the page of its event" "302 /29NE/prova.php?id=29NE_SPL" "$(status_of "$resp") $(header_value Location "$resp")"
same "never kept" "$PRIVATE" "$(header_value Cache-Control "$resp")"
for menu in "/29NE/" "/29NE/index.php" "/29NE/index_juiz.php"; do
    resp=$(fetch "$JUDGE_AUT" "$RESULTS$menu")
    same "$menu: the old menu, never kept" "200 $PRIVATE" "$(status_of "$resp") $(header_value Cache-Control "$resp")"
done
resp=$(fetch "$JUDGE_AUT" "$RESULTS/29NE")
same "/29NE gets its slash first" "302 /29NE/" "$(status_of "$resp") $(header_value Location "$resp")"
# A judge who opens the judge area's link without the staff cookie gets it.
resp=$(fetch "$(session_cookies "$SID_AUT")" "$RESULTS/29NE/index_juiz.php")
contains "the judge area's link gives the staff cookie" "baja_staff=$STAFF" "$(headers_of "$resp")"

echo
echo "--- the same judge, when there is nothing secret to see: the app ---"
to_the_app "another event, with nothing secret" "$JUDGE_AUT" "/22BR/prova.php?id=22BR_GER" "?evt=22BR&r=22BR_GER" "$PRIVATE"
to_the_app "its menu" "$JUDGE_AUT" "/22BR/" "?evt=22BR" "$PRIVATE"
to_the_app "a bracket" "$JUDGE_AUT" "/24SU/torneio.php?id=24SU_SPR" "?evt=24SU&r=24SU_SPR" "no-cache"
to_the_app "a bracket, by prova.php" "$JUDGE_AUT" "/24SU/prova.php?id=24SU_SPR" "?evt=24SU&r=24SU_SPR" "$PRIVATE"
to_the_app "a result that does not exist" "$JUDGE_AUT" "/29NE/prova.php?id=29NE_ZZZ" "?evt=29NE&r=29NE_ZZZ" "$PRIVATE"
to_the_app "a strange value" "$JUDGE_AUT" "/29NE/prova.php?id=//stranger.invalid" "?evt=29NE" "$PRIVATE"
flags 0 0
to_the_app "spoilers switched off" "$JUDGE_AUT" "/29NE/prova.php?id=29NE_SPL" "$SPL" "$PRIVATE"
to_the_app "spoilers switched off, the menu" "$JUDGE_AUT" "/29NE/index_juiz.php" "?evt=29NE" "$PRIVATE"
flags 1 1
to_the_app "the event is over" "$JUDGE_AUT" "/29NE/prova.php?id=29NE_SPL" "$SPL" "$PRIVATE"
to_the_app "the event is over, the menu" "$JUDGE_AUT" "/29NE/index_juiz.php" "?evt=29NE" "$PRIVATE"
flags 1 0
resp=$(fetch "$JUDGE_AUT" "$PAGE")
contains "and with both back as they were, the old page again" "$REAL_VALUE" "$(body_of "$resp")"

echo
echo "--- every public page: public without the cookie, no-store with it ---"
# The pages that stay on this address, from docs/results-caching.md, with the parameters each reads.
PUBLIC_PAGES=(
    "/notificacoes.php"
    "/29NE/notificacoes.php"
    "/overlay.php?evt=29NE&ovl=1"
    "/overlaydata.php?evt=29NE&mode=json"
)
for page in "${PUBLIC_PAGES[@]}"; do
    resp=$(fetch "" "$RESULTS$page")
    cc=$(header_value Cache-Control "$resp")
    if [[ "$cc" == public,* ]]; then ok "$page: public ($cc)"; else bad "$page: expected a public header, got \"$cc\""; fi
    lacks "$page: no cookie set" "Set-Cookie" "$(headers_of "$resp")"

    for sid in "$SID_AUT" "$SID_EQU" ""; do
        cookies="baja_staff=$STAFF"
        [[ -n "$sid" ]] && cookies="$cookies; $(session_cookies "$sid")"
        resp=$(fetch "$cookies" "$RESULTS$page")
        same "$page with the staff cookie${sid:+ and session ${sid:0:10}}: no-store" \
            "$PRIVATE" "$(header_value Cache-Control "$resp")"
    done
done

echo
echo "--- how long: finished events are cached longer ---"
resp=$(fetch "" "$RESULTS/29NE/notificacoes.php")
same "29NE is not finished: the short cache" "$LIVE" "$(header_value Cache-Control "$resp")"
resp=$(fetch "" "$RESULTS/22BR/notificacoes.php")
same "22BR is finished: the long cache" "$FINISHED" "$(header_value Cache-Control "$resp")"
resp=$(fetch "" "$RESULTS/overlaydata.php?evt=29NE&mode=json")
same "race data of an event not finished: seconds" "public, max-age=1, s-maxage=2" "$(header_value Cache-Control "$resp")"
resp=$(fetch "" "$RESULTS/overlaydata.php?evt=22BR&mode=json")
same "race data of a finished event: the long cache" "$FINISHED" "$(header_value Cache-Control "$resp")"
# em_andamento only marks the default event (the one a URL with no event
# opens); it is not "running". The seed's 26BR has it and is finished.
resp=$(fetch "" "$RESULTS/26BR/notificacoes.php")
same "the default event, finished: the long cache" "$FINISHED" "$(header_value Cache-Control "$resp")"
resp=$(fetch "" "$RESULTS/notificacoes.php")
same "and so for a URL with no event, which opens it" "$FINISHED" "$(header_value Cache-Control "$resp")"

echo
echo "--- clean URLs: tracking tags and junk are redirected away ---"
resp=$(fetch "" "$RESULTS/29NE/overlay.php?fbclid=IwAR0abc&ovl=1&evt=29NE")
same "301" 301 "$(status_of "$resp")"
same "to the same page with only its parameters, in its order" "/29NE/overlay.php?evt=29NE&ovl=1" "$(header_value Location "$resp")"
same "and the redirect is cacheable" "$FINISHED" "$(header_value Cache-Control "$resp")"
lacks "and sets no cookie" "Set-Cookie" "$(headers_of "$resp")"
resp=$(fetch "" "$RESULTS/29NE/overlay.php?evt=29NE&ovl=1")
same "the clean URL itself is not redirected" 200 "$(status_of "$resp")"
resp=$(fetch "$JUDGE_AUT" "$RESULTS/29NE/notificacoes.php?fbclid=x")
same "with the staff cookie the redirect still happens" 301 "$(status_of "$resp")"
same "but is not cached" "$PRIVATE" "$(header_value Cache-Control "$resp")"

echo
echo "--- the judges' former URL ---"
resp=$(fetch "" "$RESULTS/29NE/prova_juiz.php?id=29NE_SPL&x=1")
same "prova_juiz.php: to prova.php, same id and event" "302 /29NE/prova.php?id=29NE_SPL" "$(status_of "$resp") $(header_value Location "$resp")"
same "not cached" "$PRIVATE" "$(header_value Cache-Control "$resp")"

echo
echo "--- the staff cookie: set for judges only (juiz area, where login lands) ---"
# After a login the forum sends the browser to the judge area's index.php;
# that page load is where the cookie is set.
resp=$(fetch "$(session_cookies "$SID_AUT")" "$JUIZ/index.php")
setc=$(headers_of "$resp" | grep -i "^Set-Cookie: baja_staff=")
contains "a judge gets the cookie" "baja_staff=$STAFF" "$setc"
contains "on the parent domain" "domain=." "$setc"
contains "HttpOnly" "HttpOnly" "$setc"
contains "SameSite=Lax" "SameSite=Lax" "$setc"
contains "Path=/" "path=/" "$setc"

resp=$(fetch "$(session_cookies "$SID_JUI")" "$JUIZ/index.php")
contains "a judge not in any authorized_users gets it too (it is not about spoilers)" "baja_staff=$STAFF" "$(headers_of "$resp")"

resp=$(fetch "baja_staff=$STAFF; $(session_cookies "$SID_AUT")" "$JUIZ/index.php")
lacks "a judge who has it is not sent it again" "baja_staff=" "$(headers_of "$resp")"

resp=$(fetch "baja_staff=an-old-value; $(session_cookies "$SID_AUT")" "$JUIZ/index.php")
contains "a judge with an old value gets the new one" "baja_staff=$STAFF" "$(headers_of "$resp")"

resp=$(fetch "$(session_cookies "$SID_EQU")" "$JUIZ/index.php")
lacks "a team member does not get it" "baja_staff=" "$(headers_of "$resp")"
resp=$(fetch "$(session_cookies "$SID_SEM")" "$JUIZ/index.php")
lacks "a forum user with no account here does not get it" "baja_staff=" "$(headers_of "$resp")"
resp=$(fetch "" "$JUIZ/login.php")
lacks "nor does a visitor who is not logged in" "baja_staff=" "$(headers_of "$resp")"

resp=$(fetch "baja_staff=$STAFF; $(session_cookies "$SID_EQU")" "$JUIZ/index.php")
contains "a team member who has it (copied) loses it" "baja_staff=deleted" "$(headers_of "$resp")"

echo
echo "--- logout clears it ---"
resp=$(fetch "baja_staff=$STAFF; $(session_cookies "$SID_AUT")" "$JUIZ/login.php?act=logout")
same "logout redirects to the forum" 302 "$(status_of "$resp")"
contains "and deletes the staff cookie" "baja_staff=deleted" "$(headers_of "$resp")"

finish
