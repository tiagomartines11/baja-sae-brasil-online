#!/usr/bin/env bash
# HTTP-level tests for the public certificate routes.
#
# The PHP suite (tests/certificado/run.php) covers the lookup rules; these
# cover the things that only exist once nginx and PHP are both in the path —
# routing, response headers, status codes, and what does or does not appear in
# the bytes sent to a browser.
#
# Run from the host against a stack serving the certificado vhost:
#   baja-php/tests/certificado/http-test.sh [base-url] [token] [cpf]
#
# The base URL must be the vhost's own hostname, not 127.0.0.1 — nginx picks
# the server block by Host, and an address lands on whichever vhost is the
# default. If that hostname is not in /etc/hosts, point it at the stack with
# CURL_EXTRA instead of editing hosts:
#
#   CURL_EXTRA="--resolve certificado.baja.local:80:127.0.0.1" \
#       baja-php/tests/certificado/http-test.sh http://certificado.baja.local <token> <cpf>
#
# The token must belong to a participant in that database. Without one, the
# tests that need a real certificate are skipped.

set -u

BASE="${1:-http://certificado.baja.local}"
# Extra curl arguments, e.g. --resolve. Word-split on purpose.
# shellcheck disable=SC2206
CURL_ARGS=(${CURL_EXTRA:-})
TOKEN="${2:-}"
CPF="${3:-}"

PASS=0
FAIL=0
SKIP=0

green() { printf '\e[32m%s\e[0m\n' "$1"; }
red()   { printf '\e[31m%s\e[0m\n' "$1"; }
grey()  { printf '\e[90m%s\e[0m\n' "$1"; }

ok() {
    local name="$1" condition="$2" detail="${3:-}"
    if [[ "$condition" == "1" ]]; then
        green "PASS  $name"
        PASS=$((PASS + 1))
    else
        red "FAIL  $name${detail:+ ($detail)}"
        FAIL=$((FAIL + 1))
    fi
}

skip() {
    grey "SKIP  $1 ($2)"
    SKIP=$((SKIP + 1))
}

status_of() { curl -s "${CURL_ARGS[@]}" -o /dev/null -w "%{http_code}" "$1"; }
body_of()   { curl -s "${CURL_ARGS[@]}" "$1"; }
header_of() { curl -s "${CURL_ARGS[@]}" -D - -o /dev/null "$1" | tr -d '\r'; }

# --- failure responses are indistinguishable ---------------------------------
#
# A well-formed token that does not exist, a token of the wrong length, and a
# junk path must all answer the same. Any difference between them tells a
# caller whether a token is real, and by extension whether a person competed.

unknown=$(body_of "$BASE/verificar/AAAAAAAAAAAAAAAAAAAAAA")
short=$(body_of "$BASE/verificar/AAAAAAAAAAAAAAAAAAAAA")
junk=$(body_of "$BASE/verificar/x/y/z")

ok "unknown token returns 404" \
   "$([[ $(status_of "$BASE/verificar/AAAAAAAAAAAAAAAAAAAAAA") == 404 ]] && echo 1 || echo 0)"
ok "malformed token returns 404" \
   "$([[ $(status_of "$BASE/verificar/AAAAAAAAAAAAAAAAAAAAA") == 404 ]] && echo 1 || echo 0)"
ok "unknown and malformed tokens return byte-identical bodies" \
   "$([[ "$unknown" == "$short" ]] && echo 1 || echo 0)"
ok "junk under /verificar/ returns the same body" \
   "$([[ "$unknown" == "$junk" ]] && echo 1 || echo 0)"

# --- /buscar tells nobody whether a document exists --------------------------
#
# The body for "no such document" and for "document found, but no row's name
# matched" must be identical to the byte. Any difference — a count, a word, a
# whitespace change — answers "did this person compete?" to anyone who asks.

# POSTs to /buscar are rate limited by address, so a previous run — or a few
# manual searches in a browser — can still be inside the window when this
# starts. A 429 here is the limiter working, not a failure of what is being
# tested, so wait the window out once rather than reporting noise.
post_buscar() {
    local body code attempt
    for attempt in 1 2; do
        body=$(curl -s "${CURL_ARGS[@]}" -X POST \
            --data-urlencode "documento=$1" --data-urlencode "nome=$2" \
            -w '\n%{http_code}' "$BASE/buscar")
        code="${body##*$'\n'}"
        body="${body%$'\n'*}"
        if [[ "$code" != 429 ]]; then
            printf '%s' "$body"
            return 0
        fi
        # To stderr: this function's stdout is the response body, captured by
        # the caller, so a progress notice here would be prepended to it and
        # compared against the other responses as though it were content.
        [[ "$attempt" == 1 ]] && { grey "      (rate limited, waiting for the window)" >&2; sleep 62; }
    done
    printf '%s' "$body"
}

# A fresh document each run, from urandom rather than $RANDOM. Failures
# accumulate against a document and five of them change the response, so a
# value that repeats across nearby runs eventually compares a throttled page
# against a not-found one and reports a failure that is nothing to do with the
# code. $RANDOM is seeded per shell from the pid and the clock, which is
# exactly the kind of repeating this needs not to do.
random_document() {
    od -An -N5 -tu1 < /dev/urandom | tr -d ' \n' | cut -c1-11
}

doc_a=$(random_document)
doc_b=$(random_document)

unknown_doc=$(post_buscar "$doc_a" "Alguem Improvavel Inexistente")
wrong_name=$(post_buscar "$doc_b" "Nome Que Nao Confere")
bare_first=$(post_buscar "$doc_b" "Joao")

# On mismatch, say what differs. Sizes alone send you guessing, and the two
# ways this fails — a throttled page against a not-found one, or a real match
# against either — look the same in a byte count.
first_difference() {
    diff <(printf '%s' "$1") <(printf '%s' "$2") 2>/dev/null \
        | grep -E '^[<>]' | sed 's/^[<>] *//' | grep -v '^$' | head -2 | tr '\n' '|'
}

ok "unknown document and wrong name give byte-identical bodies" \
   "$([[ "$unknown_doc" == "$wrong_name" ]] && echo 1 || echo 0)" \
   "${#unknown_doc} vs ${#wrong_name} bytes; $(first_difference "$unknown_doc" "$wrong_name")"
ok "a rejected bare first name gives the same body too" \
   "$([[ "$unknown_doc" == "$bare_first" ]] && echo 1 || echo 0)"

# The per-document throttle is deliberately not exercised here. Reaching it
# needs five failed lookups against one document, and nginx's per-address
# limit refuses the sixth request of any kind long before that — which is
# itself worth knowing: from a single address the address limit is always the
# one that bites, and the document counter is what covers an attacker spread
# across many. Its behaviour, including that a throttled invented document is
# indistinguishable from a throttled real one, is tested in backoff_test.php.

buscar_headers=$(header_of "$BASE/buscar")
ok "/buscar sends Cache-Control: no-store" \
   "$(grep -qi '^Cache-Control:.*no-store' <<<"$buscar_headers" && echo 1 || echo 0)"
ok "/buscar sends X-Robots-Tag: noindex" \
   "$(grep -qi '^X-Robots-Tag: noindex' <<<"$buscar_headers" && echo 1 || echo 0)"
ok "/buscar carries no Google Analytics tag" \
   "$(grep -qi 'googletagmanager\|gtag(\|google-analytics' <<<"$(body_of "$BASE/buscar")" && echo 0 || echo 1)"
ok "/buscar does not use a number input, which would eat a leading zero" \
   "$(grep -qi 'type="number"' <<<"$(body_of "$BASE/buscar")" && echo 0 || echo 1)"

# --- the legacy routes resolve nothing ---------------------------------------
#
# /c/{evt}/{cpf-hex} is printed on every certificate ever issued, so it must
# keep answering indefinitely. It must also never resolve a certificate again,
# and must never carry the CPF onward — not in the Location header, not as a
# query parameter to prefill the form.

legacy_headers=$(header_of "$BASE/c/26BR/c56f0bb55")
legacy_status=$(status_of "$BASE/c/26BR/c56f0bb55")
legacy_location=$(grep -i '^Location:' <<<"$legacy_headers")

ok "legacy /c/{evt}/{hex} returns 302" "$([[ "$legacy_status" == 302 ]] && echo 1 || echo 0)" "got $legacy_status"
ok "legacy route redirects to /buscar" \
   "$(grep -q '/buscar' <<<"$legacy_location" && echo 1 || echo 0)" "$legacy_location"
ok "legacy redirect carries no CPF in any encoding" \
   "$(grep -qi 'c56f0bb55\|52998224725\|cpf' <<<"$legacy_location" && echo 0 || echo 1)" "$legacy_location"
ok "legacy route does not return a PDF" \
   "$(grep -qi 'application/pdf' <<<"$legacy_headers" && echo 0 || echo 1)"

direct_headers=$(header_of "$BASE/certificado.php?evt=26BR&cpf=c56f0bb55")
ok "certificado.php resolves nothing directly either" \
   "$(grep -qi 'application/pdf' <<<"$direct_headers" && echo 0 || echo 1)"
ok "certificado.php redirects to /buscar" \
   "$(grep -qi '^Location:.*\/buscar' <<<"$direct_headers" && echo 1 || echo 0)"

post_legacy=$(curl -s "${CURL_ARGS[@]}" -D - -o /dev/null -X POST -d 'evt=26BR&cpf=52998224725' "$BASE/c/novo/certificado" | tr -d '\r')
ok "POST to the old form target resolves nothing" \
   "$(grep -qi 'application/pdf' <<<"$post_legacy" && echo 0 || echo 1)"
ok "POST to the old form target redirects to /buscar" \
   "$(grep -qi '^Location:.*\/buscar' <<<"$post_legacy" && echo 1 || echo 0)"

root_headers=$(header_of "$BASE/")
ok "the site root no longer serves an event selector" \
   "$(grep -qi '^Location:.*\/buscar' <<<"$root_headers" && echo 1 || echo 0)"

# --- headers -----------------------------------------------------------------

headers=$(header_of "$BASE/verificar/AAAAAAAAAAAAAAAAAAAAAA")
ok "not-found page sends X-Robots-Tag: noindex" \
   "$(grep -qi '^X-Robots-Tag: noindex' <<<"$headers" && echo 1 || echo 0)"

if [[ -z "$TOKEN" ]]; then
    skip "certificate page tests" "no token given as \$2"
    printf '\n%d passed, %d failed, %d skipped\n' "$PASS" "$FAIL" "$SKIP"
    [[ "$FAIL" -eq 0 ]] || exit 1
    exit 0
fi

page=$(body_of "$BASE/verificar/$TOKEN")
page_headers=$(header_of "$BASE/verificar/$TOKEN")
pdf_headers=$(header_of "$BASE/verificar/$TOKEN/pdf")

ok "certificate page returns 200" \
   "$([[ $(status_of "$BASE/verificar/$TOKEN") == 200 ]] && echo 1 || echo 0)"
ok "certificate page sends X-Robots-Tag: noindex" \
   "$(grep -qi '^X-Robots-Tag: noindex' <<<"$page_headers" && echo 1 || echo 0)"
ok "certificate page sends Referrer-Policy: no-referrer" \
   "$(grep -qi '^Referrer-Policy: no-referrer' <<<"$page_headers" && echo 1 || echo 0)"
ok "certificate page sends Cache-Control: no-store" \
   "$(grep -qi '^Cache-Control:.*no-store' <<<"$page_headers" && echo 1 || echo 0)"

# --- no Google Analytics -----------------------------------------------------

ok "certificate page carries no Google Analytics tag" \
   "$(grep -qi 'googletagmanager\|gtag(\|google-analytics' <<<"$page" && echo 0 || echo 1)"

# --- SAE BRASIL identity, not Baja -------------------------------------------
#
# The system issues certificates for several SAE BRASIL student programmes.
# Event names legitimately contain "Baja" — that is what the event is called —
# but no Baja mark or asset belongs in the page's own furniture.

ok "page carries the SAE BRASIL wordmark" \
   "$(grep -q 'sae-brasil-wordmark' <<<"$page" && echo 1 || echo 0)"
ok "wordmark asset is served" \
   "$([[ $(status_of "$BASE/img/sae-brasil-wordmark.png") == 200 ]] && echo 1 || echo 0)"
ok "no Baja logo asset in the page furniture" \
   "$(grep -qi 'baja_grande\|img/baja\.' <<<"$page" && echo 0 || echo 1)"
ok "page title is SAE BRASIL" \
   "$(grep -qi '<title>[^<]*SAE BRASIL' <<<"$page" && echo 1 || echo 0)"

# --- no analytics, and therefore no cookie question --------------------------
#
# With no analytics there is no non-essential cookie on this property, so no
# consent banner is required and none should be added. Session and auth cookies
# would be strictly necessary anyway, and consent is the wrong legal basis for
# those — but this vhost sets SKIP_AUTH and has no session at all.

ok "certificate page sets no cookie" \
   "$(grep -qi '^Set-Cookie' <<<"$page_headers" && echo 0 || echo 1)"
ok "/buscar sets no cookie" \
   "$(grep -qi '^Set-Cookie' <<<"$buscar_headers" && echo 0 || echo 1)"
ok "no consent banner was added in place of analytics" \
   "$(grep -qi 'cookie-consent\|aceitar cookies\|consentimento de cookies' <<<"$page" && echo 0 || echo 1)"

# --- the page is not the PDF -------------------------------------------------

ok "certificate page is HTML, not a PDF" \
   "$(grep -qi '^Content-Type: text/html' <<<"$page_headers" && echo 1 || echo 0)"
ok "PDF route returns a PDF" \
   "$(grep -qi '^Content-Type: application/pdf' <<<"$pdf_headers" && echo 1 || echo 0)"

# --- the download filename carries the token, not a document -----------------

ok "download filename is certificado_{token}.pdf" \
   "$(grep -qi "filename=\"certificado_${TOKEN}.pdf\"" <<<"$pdf_headers" && echo 1 || echo 0)" \
   "$(grep -i 'content-disposition' <<<"$pdf_headers")"

# --- no sibling certificates, no document number -----------------------------
#
# The page must show this row and nothing else. Counting the token occurrences
# catches a stray link to another certificate; the only ones expected are the
# PDF button and any self-reference.

other_tokens=$(grep -o '/verificar/[A-Za-z0-9_-]\{22\}' <<<"$page" | grep -v "$TOKEN" | wc -l)
ok "no link to any other certificate" "$([[ "$other_tokens" -eq 0 ]] && echo 1 || echo 0)" \
   "found $other_tokens"

ok "page does not offer to list the participant's other certificates" \
   "$(grep -qi 'outros certificados\|demais certificados\|todos os certificados' <<<"$page" && echo 0 || echo 1)"

# --- the document number appears nowhere, in any encoding --------------------

if [[ -z "$CPF" ]]; then
    skip "document number absent from the page" "no CPF given as \$3"
else
    digits="${CPF//[^0-9]/}"
    unpadded="$(sed 's/^0*//' <<<"$digits")"
    hex="$(printf '%x' "$unpadded")"
    punctuated="${digits:0:3}.${digits:3:3}.${digits:6:3}-${digits:9:2}"

    leaked=0
    for form in "$digits" "$unpadded" "$hex" "$punctuated"; do
        if grep -qi -- "$form" <<<"$page"; then
            red "        leaked as: $form"
            leaked=1
        fi
    done
    ok "document number absent from the certificate page in every encoding" \
       "$([[ "$leaked" -eq 0 ]] && echo 1 || echo 0)"

    ok "document number absent from the PDF response headers" \
       "$(grep -qi -- "$hex" <<<"$pdf_headers" && echo 0 || echo 1)"
fi

# --- the page does not pay for a PDF render ----------------------------------
#
# The whole argument for an HTML confirmation page is that dompdf is the most
# expensive thing here and most verifications do not need it. If the page ever
# starts rendering one, this is what notices.

page_ms=$(curl -s "${CURL_ARGS[@]}" -o /dev/null -w '%{time_total}' "$BASE/verificar/$TOKEN" | tr -d '.' | sed 's/^0*//')
pdf_ms=$(curl -s "${CURL_ARGS[@]}" -o /dev/null -w '%{time_total}' "$BASE/verificar/$TOKEN/pdf" | tr -d '.' | sed 's/^0*//')
ok "certificate page is much cheaper than the PDF it links to" \
   "$([[ "${page_ms:-0}" -lt "${pdf_ms:-1}" ]] && echo 1 || echo 0)" \
   "page ${page_ms}, pdf ${pdf_ms} (microseconds)"

# --- /requerimento exists, and gives nothing away --------------------------------
#
# The form where somebody says a certificate is wrong. Reached by two routes
# from /buscar — a result's "corrigir" link and the empty-result page — so the
# checks here are that nginx routes it at all, that it carries the same
# private headers every other page on this vhost does, and that the query
# string it accepts carries nothing about a person.

requerimento_code=$(status_of "$BASE/requerimento")
ok "GET /requerimento is served" "$([[ "$requerimento_code" == 200 ]] && echo 1 || echo 0)" "HTTP $requerimento_code"

requerimento_headers=$(header_of "$BASE/requerimento")
ok "/requerimento sends Cache-Control: no-store" \
   "$(grep -qi '^Cache-Control:.*no-store' <<<"$requerimento_headers" && echo 1 || echo 0)"
ok "/requerimento sends X-Robots-Tag: noindex" \
   "$(grep -qi '^X-Robots-Tag: noindex' <<<"$requerimento_headers" && echo 1 || echo 0)"
ok "/requerimento sends Referrer-Policy: no-referrer" \
   "$(grep -qi '^Referrer-Policy: no-referrer' <<<"$requerimento_headers" && echo 1 || echo 0)"

requerimento_body=$(body_of "$BASE/requerimento")
ok "/requerimento carries no Google Analytics tag" \
   "$(grep -qi 'googletagmanager\|gtag(\|google-analytics' <<<"$requerimento_body" && echo 0 || echo 1)"
ok "/requerimento does not use a number input for the document" \
   "$(grep -qi 'type="number"' <<<"$requerimento_body" && echo 0 || echo 1)"
ok "/requerimento offers all three cases" \
   "$(grep -q 'value="incorreto"' <<<"$requerimento_body" \
      && grep -q 'value="ausente"' <<<"$requerimento_body" \
      && grep -q 'value="indevido"' <<<"$requerimento_body" && echo 1 || echo 0)"
ok "/requerimento says a valid certificate stays verifiable" \
   "$(grep -qi 'continua verific' <<<"$requerimento_body" && echo 1 || echo 0)"

# A malformed token in the query string must not become an error page. It is
# simply not a certificate, and the page says nothing about it until the form
# is submitted.
bad_token_code=$(status_of "$BASE/requerimento?caso=incorreto&t=nao-e-um-token")
ok "/requerimento tolerates a malformed token in the URL" \
   "$([[ "$bad_token_code" == 200 ]] && echo 1 || echo 0)" "HTTP $bad_token_code"

# The document number must never reach a URL, which is the rule the whole
# certificate work package exists to enforce. The form posts, so a GET
# carrying a document parameter must not be answered as though it were a
# submission, and must not print the value back.
doc_probe=$(random_document)
echo_body=$(body_of "$BASE/requerimento?documento=$doc_probe")
ok "/requerimento does not echo a document handed to it in the query string" \
   "$(grep -q "$doc_probe" <<<"$echo_body" && echo 0 || echo 1)"

# --- /buscar links to /requerimento ----------------------------------------------
#
# The entry point for a certificate that is not there. If it disappears the
# form still works and nobody can find it, which is the failure that looks
# like nothing at all.
ok "/buscar offers the missing-certificate route" \
   "$(grep -q '/requerimento?caso=ausente' <<<"$(body_of "$BASE/buscar")" && echo 1 || echo 0)"

# --- pressing "Enviar" several times at once makes one report --------------------
#
# BAJAAPP-89. The answer to POST /requerimento takes seconds (it sends two
# emails first), a student pressed the button six times while waiting, and
# six identical reports were saved. Here several identical POSTs are sent at
# the same moment, the way those presses arrived, and the database must end up
# with exactly one row for them.
#
# Counting rows needs the database, so this reaches into the app container
# with `docker exec`, like insercao-http-test.sh does; set APP_CONTAINER if
# yours is not called baja-app. It is skipped when there is no container to
# reach, and when Turnstile is configured (these POSTs carry no captcha).
#
# Sits before the rate-limit checks below on purpose: it uses up some of the
# POST budget they measure, and they only need it to run out.

APP="${APP_CONTAINER:-baja-app}"

# Run a bit of PHP inside the app container with the database configured.
# The PHP code is $1; anything after it arrives in $argv.
app_php() {
    local code="$1"
    shift
    docker exec "$APP" php -r 'require "vendor/autoload.php"; require "src/config.php"; '"$code" "$@"
}

if ! docker exec "$APP" true 2>/dev/null; then
    skip "simultaneous /requerimento submissions" "no $APP container; set APP_CONTAINER"
elif grep -q 'cf-turnstile' <<<"$requerimento_body"; then
    skip "simultaneous /requerimento submissions" "Turnstile is configured, so a scripted POST is refused"
else
    # The per-address limit (5 an hour) would refuse this check when the suite
    # runs twice within an hour from the same machine. Those counters only
    # slow down abuse; on a local stack, clearing them costs nothing.
    app_php '$r = new Redis(); $r->connect(getenv("REDIS_HOST") ?: "redis", (int) (getenv("REDIS_PORT") ?: 6379)); foreach ($r->keys("cert_requerimento:*") as $k) { $r->del($k); }' >/dev/null 2>&1

    req_doc=$(random_document)
    req_email="zz-fixture-http-$req_doc@example.org"

    post_requerimento() {
        curl -s "${CURL_ARGS[@]}" -X POST -w '\n%{http_code}' \
            --data-urlencode 'caso=ausente' \
            --data-urlencode 'evento=outro' \
            --data-urlencode 'evento_texto=Evento de teste http, 2009' \
            --data-urlencode 'nome=ZZFixtureHttp Fulana Testeson' \
            --data-urlencode "documento=$req_doc" \
            --data-urlencode 'funcao=juiz' \
            --data-urlencode "email=$1" \
            --data-urlencode 'descricao=Participei do evento e o certificado nao aparece na busca.' \
            --data-urlencode 'ciente=1' \
            "$BASE/requerimento"
    }

    # Five at once: each `&` starts a request in the background without
    # waiting for the previous one, and `wait` waits for all of them. Five
    # because nginx lets a burst of that size through to PHP.
    req_dir=$(mktemp -d)
    for n in 1 2 3 4 5; do
        post_requerimento "$req_email" >"$req_dir/$n" &
    done
    wait

    req_reached=0
    for n in 1 2 3 4 5; do
        [[ "$(tail -n1 "$req_dir/$n")" == 200 ]] && req_reached=$((req_reached + 1))
    done

    req_rows=$(app_php 'echo Baja\Model\CertificadoRequerimentoQuery::create()->filterByDocumento($argv[1])->count();' "$req_doc")

    ok "simultaneous identical submissions reach PHP" "$([[ "$req_reached" -ge 2 ]] && echo 1 || echo 0)" \
       "$req_reached of 5 answered 200; the rest were rate limited by nginx"
    ok "simultaneous identical submissions save one report" "$([[ "$req_rows" == 1 ]] && echo 1 || echo 0)" \
       "$req_rows rows for one report"

    # The same report from another email: saved as a second row, and the page
    # shows that person their own protocol — never the first report's protocol
    # or its email, since whoever typed this may not be the person who sent
    # the first one.
    req_first=$(app_php 'echo Baja\Model\CertificadoRequerimentoQuery::create()->filterByDocumento($argv[1])->findOne()->getRequerimentoId();' "$req_doc")
    req_other=$(post_requerimento "zz-fixture-http-outro-$req_doc@example.org")
    req_other_code="${req_other##*$'\n'}"

    # The burst above has usually spent nginx's POST allowance, so a 429 here
    # is the limiter working. Wait the window out once, as post_buscar does.
    if [[ "$req_other_code" == 429 ]]; then
        grey "      (rate limited, waiting for the window)"
        sleep 62
        req_other=$(post_requerimento "zz-fixture-http-outro-$req_doc@example.org")
        req_other_code="${req_other##*$'\n'}"
    fi

    if [[ "$req_other_code" == 429 ]]; then
        skip "a duplicate from another email" "rate limited by nginx; rerun after a minute"
    else
        ok "a duplicate from another email is accepted" \
           "$(grep -q 'Requerimento recebido' <<<"$req_other" && echo 1 || echo 0)" "HTTP $req_other_code"
        ok "its page does not show the first report's protocol" \
           "$([[ -n "$req_first" ]] && ! grep -qF -- "$req_first" <<<"$req_other" && echo 1 || echo 0)"
        ok "or the first report's email" \
           "$(grep -qF -- "$req_email" <<<"$req_other" && echo 0 || echo 1)"
        req_linked=$(app_php 'echo Baja\Model\CertificadoRequerimentoQuery::create()->filterByDocumento($argv[1])->filterByDuplicadoDe($argv[2])->count();' "$req_doc" "$req_first")
        ok "and it is saved pointing at the first report" "$([[ "$req_linked" == 1 ]] && echo 1 || echo 0)" "$req_linked linked rows"
    fi

    rm -rf "$req_dir"
    app_php 'Baja\Model\CertificadoRequerimentoQuery::create()->filterByDocumento($argv[1])->delete();' "$req_doc" >/dev/null
fi

# --- /acompanhar, the report status page ------------------------------------------
#
# BAJAAPP-88. A participant follows their report at /acompanhar?p={protocolo}.
# The protocol is the only key to the page, so: nginx must route it, the page
# must never be kept by a cache or indexed, a wrong protocol must look exactly
# like a malformed one, and the protocol must not be written to the access
# log in the clear, where it would be a working link to somebody's report.

unknown_protocol="$(od -An -N16 -tx1 < /dev/urandom | tr -d ' \n' | cut -c1-22)"
acomp_unknown=$(body_of "$BASE/acompanhar?p=$unknown_protocol")
acomp_short=$(body_of "$BASE/acompanhar?p=abc")

ok "/acompanhar with an unknown protocol returns 404" \
   "$([[ $(status_of "$BASE/acompanhar?p=$unknown_protocol") == 404 ]] && echo 1 || echo 0)"
ok "/acompanhar with a malformed protocol returns 404" \
   "$([[ $(status_of "$BASE/acompanhar?p=abc") == 404 ]] && echo 1 || echo 0)"
ok "unknown and malformed protocols return byte-identical bodies" \
   "$([[ "$acomp_unknown" == "$acomp_short" ]] && echo 1 || echo 0)"
ok "the not-found page says Protocolo não encontrado" \
   "$(grep -q 'Protocolo não encontrado' <<<"$acomp_unknown" && echo 1 || echo 0)"

acomp_headers=$(header_of "$BASE/acompanhar?p=$unknown_protocol")
ok "/acompanhar sends Cache-Control: private, no-store" \
   "$(grep -qi '^Cache-Control: private, no-store' <<<"$acomp_headers" && echo 1 || echo 0)" \
   "$(grep -i '^Cache-Control' <<<"$acomp_headers")"
ok "/acompanhar sends Referrer-Policy: no-referrer" \
   "$(grep -qi '^Referrer-Policy: no-referrer' <<<"$acomp_headers" && echo 1 || echo 0)"
ok "/acompanhar sends X-Robots-Tag: noindex" \
   "$(grep -qi '^X-Robots-Tag: noindex' <<<"$acomp_headers" && echo 1 || echo 0)"
ok "/acompanhar sets no cookie" \
   "$(grep -qi '^Set-Cookie' <<<"$acomp_headers" && echo 0 || echo 1)"

# The access log. nginx writes it to the container's stdout, so it is read
# with `docker logs`; set NGINX_CONTAINER if yours is not called baja-nginx.
# The random protocol requested above must not be in it, and the line for
# that request must say [redacted] where the query string was.
NGINX="${NGINX_CONTAINER:-baja-nginx}"
if ! docker logs --since 2m "$NGINX" >/dev/null 2>&1; then
    skip "the protocol is redacted in the access log" "no $NGINX container; set NGINX_CONTAINER"
else
    acomp_log=$(docker logs --since 2m "$NGINX" 2>/dev/null)
    ok "the protocol is not written to the access log" \
       "$(grep -qF -- "$unknown_protocol" <<<"$acomp_log" && echo 0 || echo 1)"
    ok "the status page's log line shows p= as [redacted]" \
       "$(grep -qE '"GET /acompanhar(\.php)?\?\[redacted\] ' <<<"$acomp_log" && echo 1 || echo 0)"
fi

# A real report, closed with a reply, read through nginx the way the link in
# the email is followed. Needs the database, so it goes through the app
# container like the check above; skipped without one.
if ! docker exec "$APP" true 2>/dev/null; then
    skip "a closed report through /acompanhar" "no $APP container; set APP_CONTAINER"
else
    acomp_mark="$(od -An -N4 -tx1 < /dev/urandom | tr -d ' \n')"
    acomp_id=$(app_php '
        $r = new Baja\Model\CertificadoRequerimento();
        $r->setRequerimentoId(Baja\Certificado\Token::generate());
        $r->setCaso("ausente");
        $r->setEventoTexto("Evento de teste http, 2009");
        $r->setDocumento("00000000191");
        $r->setNome("ZZFixtureHttp Nome Privado " . $argv[1]);
        $r->setEmail("zz-fixture-http-acomp-" . $argv[1] . "@example.org");
        $r->setDescricao("Descricao privada " . $argv[1]);
        $r->setResolucao("Nota interna " . $argv[1]);
        $r->setResposta("Resposta publica " . $argv[1]);
        $r->setStatus("resolvido");
        $r->setCriadoEm(new DateTime());
        $r->setResolvidoEm(new DateTime());
        $r->save();
        echo $r->getRequerimentoId();' "$acomp_mark")

    acomp_body=$(body_of "$BASE/acompanhar?p=$acomp_id")
    ok "a closed report's status page returns 200" \
       "$([[ $(status_of "$BASE/acompanhar?p=$acomp_id") == 200 ]] && echo 1 || echo 0)"
    ok "and shows Resolvido with the reply" \
       "$(grep -q 'Resolvido' <<<"$acomp_body" && grep -q "Resposta publica $acomp_mark" <<<"$acomp_body" && echo 1 || echo 0)"
    ok "and not the name, the email, the description or the internal note" \
       "$(grep -qE "Nome Privado $acomp_mark|zz-fixture-http-acomp-$acomp_mark|Descricao privada $acomp_mark|Nota interna $acomp_mark" <<<"$acomp_body" && echo 0 || echo 1)"
    ok "and not the document" \
       "$(grep -q '00000000191' <<<"$acomp_body" && echo 0 || echo 1)"

    app_php 'Baja\Model\CertificadoRequerimentoQuery::create()->filterByRequerimentoId($argv[1])->delete();' "$acomp_id" >/dev/null
fi

# --- POST /buscar is rate limited, reads are not -----------------------------
#
# nginx cannot select a location by method, and the internal rewrite to
# buscar.php restarts location matching, so the limit is keyed on
# "$request_method:$uri" after the rewrite. If that key ever stops matching,
# every POST goes through unlimited and nothing else looks wrong — hence this.
#
# Kept last, with the /requerimento limit check beside it, because both forms
# share one limit_req zone: whichever runs first spends the other's budget,
# and anything after them measures the wrong thing.

limited=0
for _ in $(seq 1 12); do
    code=$(curl -s "${CURL_ARGS[@]}" -o /dev/null -w '%{http_code}' -X POST \
        --data-urlencode 'documento=99988877766' --data-urlencode 'nome=Teste Limite' "$BASE/buscar")
    [[ "$code" == 429 ]] && limited=$((limited + 1))
done
ok "POST /buscar is rate limited" "$([[ "$limited" -gt 0 ]] && echo 1 || echo 0)" \
   "$limited of 12 rejected"

read_limited=0
for _ in $(seq 1 12); do
    [[ $(status_of "$BASE/buscar") == 429 ]] && read_limited=$((read_limited + 1))
done
ok "GET /buscar is not rate limited" "$([[ "$read_limited" -eq 0 ]] && echo 1 || echo 0)" \
   "$read_limited of 12 rejected"

# The same key has to match /requerimento, or the form that sends two emails per
# submission is the one endpoint on this vhost with no limit in front of it.
requerimento_limited=0
for _ in $(seq 1 12); do
    code=$(curl -s "${CURL_ARGS[@]}" -o /dev/null -w '%{http_code}' -X POST \
        --data-urlencode 'caso=ausente' --data-urlencode 'nome=Teste Limite' "$BASE/requerimento")
    [[ "$code" == 429 ]] && requerimento_limited=$((requerimento_limited + 1))
done
ok "POST /requerimento is rate limited" "$([[ "$requerimento_limited" -gt 0 ]] && echo 1 || echo 0)" \
   "$requerimento_limited of 12 rejected"

requerimento_read_limited=0
for _ in $(seq 1 12); do
    [[ $(status_of "$BASE/requerimento") == 429 ]] && requerimento_read_limited=$((requerimento_read_limited + 1))
done
ok "GET /requerimento is not rate limited" "$([[ "$requerimento_read_limited" -eq 0 ]] && echo 1 || echo 0)" \
   "$requerimento_read_limited of 12 rejected"

printf '\n%d passed, %d failed, %d skipped\n' "$PASS" "$FAIL" "$SKIP"
[[ "$FAIL" -eq 0 ]] || exit 1
