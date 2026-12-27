#!/usr/bin/env bash
# Made-up volunteers that use the volunteer system from outside, as people do
# (BAJAAPP-133). Read README.md first; on staging, follow RUNBOOK.md.
#
#     robos.sh <onde> <comando> [opções]
#
#   <onde>       teste      the robots' own test stack, on this computer
#                staging    the staging server (run it there)
#
#   <comando>    conferir   may the robots run here? Changes nothing
#                popular    fills the site up to a point and stops there, for you to look at
#                abertura   opening day: everybody arrives in a few minutes. Says how long each step took and how the server was
#                temporada  also what comes after: HR decides everything, people come back, the selection, its result, the waitlist (only teste)
#                limpar     shows what the robots left; with --apagar, deletes it
#                pilha up|down   starts or deletes the test stack (only teste)
#
#   opções       --quantos=300   how many volunteers, from 20 to 900
#                --semente=1     the same number gives the same people and the same decisions
#                --ate=inscritos where popular stops: everybody signed up, and HR's work half done
#                --juntos=8      how many use the site at the same time (not in abertura: there nobody waits for anybody)
#                --minutos=10    only for abertura: in how many minutes they all arrive, from 1 to 60
#                --autor=NOME    your username in the judge area: the HR robots' role is given in your name (not needed in abertura)
#                --apagar        only for limpar
#
# The robots' own tests: bastidores/testes/rodar.sh
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
NODE=node:24-alpine
export APP_STACK_PROJECT="${APP_STACK_PROJECT:-bajaapp133}"
export APP_STACK_PORT="${APP_STACK_PORT:-8133}"
export APP_STACK_EXTRA="${HERE}/docker-compose.robos.yml"

die() { echo "$*" >&2; exit 1; }
usage() { sed -n '2,25p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit 2; }

# ---- What was asked ----------------------------------------------------------

[[ $# -ge 2 ]] || usage
PLACE="$1" COMMAND="$2"
shift 2
HOW_MANY=300 SEED=1 TOGETHER=8 MINUTES=10 DELETE=no AUTHOR=
case "$PLACE" in
    teste)
        APP="${APP_STACK_PROJECT}-baja-app-1" FORUM="${APP_STACK_PROJECT}-phpbb-baja-1" NGINX="${APP_STACK_PROJECT}-nginx-1" WEB="${APP_STACK_PROJECT}-baja-web-1"
        MYSQL="${APP_STACK_PROJECT}-mysql-1" REDIS="${APP_STACK_PROJECT}-redis-1"
        INSIDE="${APP_STACK_PROJECT}_baja" EDGE="${APP_STACK_PROJECT}_robos-edge" DOMAIN=baja.local AUTHOR=superadmin
        ;;
    staging)
        APP=baja-app FORUM=baja-phpbb-baja NGINX=baja-nginx WEB=baja-web MYSQL=baja-mysql REDIS=baja-redis EDGE=baja-edge DOMAIN=bajasaebrasil.com.br
        INSIDE="$(docker inspect -f '{{range $name, $_ := .NetworkSettings.Networks}}{{$name}} {{end}}' "$APP" 2> /dev/null | cut -d' ' -f1)" || die "O contêiner $APP não está rodando aqui."
        ;;
    *) usage ;;
esac
if [[ "$COMMAND" == pilha ]]; then
    [[ "$PLACE" == teste && "${1:-}" =~ ^(up|down)$ ]] || usage
    exec "${HERE}/../app-stack/stack.sh" "$1"
fi
for option in "$@"; do
    case "$option" in
        --quantos=*) HOW_MANY="${option#*=}" ;;
        --semente=*) SEED="${option#*=}" ;;
        # The only point there is so far. The selection will bring others.
        --ate=inscritos) [[ "$COMMAND" == popular ]] || usage ;;
        --juntos=*) TOGETHER="${option#*=}" ;;
        --minutos=*) [[ "$COMMAND" == abertura ]] || usage; MINUTES="${option#*=}" ;;
        --autor=*) AUTHOR="${option#*=}" ;;
        --apagar) DELETE=yes ;;
        *) usage ;;
    esac
done
[[ "$HOW_MANY" =~ ^[0-9]{1,3}$ && "$SEED" =~ ^[0-9]{1,6}$ && "$TOGETHER" =~ ^[1-9][0-9]?$ && "$MINUTES" =~ ^([1-9]|[1-5][0-9]|60)$ ]] || usage

# It never asks anything. Without this, the containers would eat the input of a script that calls it.
exec < /dev/null

# ---- The tools, each in its container ----------------------------------------

TMP="$(mktemp -d -t robos.XXXXXX)" # Only this user can read it: it holds the password of the run.
REMOTE="/tmp/robos-$$"
ROBOTS="robos-$$"
MAIL_PID='' HR_IN=no EYES=''

# Whatever happens, also Ctrl-C: nobody keeps sending e-mails, HR robots stop
# being HR, and nothing of ours stays in the containers. The people stay, for
# `limpar`.
finish() {
    local status=$?
    trap - EXIT INT TERM
    docker rm -f "$ROBOTS" > /dev/null 2>&1 || true
    stop_measuring
    stop_mail || true
    if [[ "$HR_IN" == yes ]]; then
        backstage tirar-papeis "--autor=$AUTHOR" > /dev/null || echo "ATENÇÃO: não consegui tirar o papel dos robôs do RH. Ele acaba sozinho em 12 horas, ou rode limpar --apagar." >&2
    fi
    docker exec "$APP" rm -rf "$REMOTE" > /dev/null 2>&1 || true
    docker exec "$FORUM" rm -rf "$REMOTE" > /dev/null 2>&1 || true
    rm -rf "$TMP"
    exit "$status"
}
trap finish EXIT
trap 'exit 130' INT TERM

# The servers have the application, but not this folder: it is lent to them.
lend() {
    tar -C "${HERE}/bastidores" --exclude=testes -c . | docker exec -i "$APP" sh -c "mkdir -p $REMOTE && tar -x -C $REMOTE" 2> /dev/null || die "O contêiner $APP não está rodando."
    tar -C "${HERE}/forum" -c contas.php | docker exec -i -u www-data "$FORUM" sh -c "mkdir -p $REMOTE && tar -x -C $REMOTE" 2> /dev/null || die "O contêiner $FORUM não está rodando."
}
backstage() { docker exec -i "$APP" php "$REMOTE/robos.php" "$@"; }
forum() { docker exec -i -u www-data "$FORUM" php "$REMOTE/contas.php" "$@"; }
# A calculation: no network at all.
node_alone() { docker run --rm -i --network none -v "${HERE}/robos:/robos:ro" "$NODE" node "/robos/$1" "${@:2}"; }

start_mail() {
    mkfifo "$TMP/mail"
    backstage entregar < "$TMP/mail" > "$TMP/mail.out" 2>&1 &
    MAIL_PID=$!
    exec 7> "$TMP/mail" # While this is open, it goes on sending.
}
stop_mail() {
    [[ -n "$MAIL_PID" ]] || return 0
    exec 7>&-
    local pid="$MAIL_PID"
    MAIL_PID=''
    wait "$pid"
}

# Two pairs of eyes: medir.sh on the server, and Medidor.php beside the
# database. They must not hold the mail's pipe (7) open, or it would never end.
start_measuring() {
    mkfifo "$TMP/eyes"
    "${HERE}/medir.sh" "$APP" "$FORUM" "$NGINX" "$WEB" "$MYSQL" "$REDIS" "robos-$$" > "$TMP/server" 2> /dev/null 7>&- &
    EYES=$!
    backstage medir < "$TMP/eyes" > "$TMP/database" 2> /dev/null 7>&- &
    EYES="$EYES $!"
    exec 8> "$TMP/eyes"
}
stop_measuring() {
    [[ -n "$EYES" ]] || return 0
    local server database
    read -r server database <<< "$EYES"
    EYES=''
    kill "$server" 2> /dev/null || true
    exec 8>&-
    wait "$server" "$database" || true
}

# The robots stand where Caddy stands (EDGE), and can also open their mailbox (INSIDE).
with_network() {
    docker create -i --name "$ROBOTS" --label "robos=$PLACE" --network "$EDGE" -v "${HERE}/robos:/robos:ro" "$NODE" node "$@" > /dev/null
    docker network connect "$INSIDE" "$ROBOTS"
    docker start -a -i "$ROBOTS"
    docker rm -f "$ROBOTS" > /dev/null # -f: after a Ctrl-C it may still be stopping.
}

# The robots of a season also ask for what has no page yet: the selection.
# Each line they print goes to `robos.php selecao`, and its answer is their
# next line of input. The one that is not a request is the result.
#
#     request, then answers -> robots -> lines -> selecao -> answers (again)
#
# If selecao dies, the robots notice (their input ends) and write it down.
season() {
    mkfifo "$TMP/asked"
    # shellcheck disable=SC2094  # "asked" is a pipe, not a file: reading and writing it at once is the idea.
    { cat "$TMP/request" || true; backstage selecao < "$TMP/asked" || true; } \
        | with_network /robos/rodar.ts \
        | tee -p "$TMP/said" > "$TMP/asked" # -p: goes on writing down even if selecao is gone.
    grep '"regras":' "$TMP/said" > "$TMP/result" || die "Os robôs pararam no meio e não disseram o resultado."
}

# ---- Is it here? -------------------------------------------------------------

lend
backstage conferir || exit 3
# What was typed and what the server says it is must be the same place.
[[ "$(docker exec "$APP" printenv ROBOS_PERMITIDOS)" == "$PLACE" ]] || { echo "Este servidor não é \"$PLACE\"." >&2; exit 3; }

# ---- The commands ------------------------------------------------------------

# When robos.sh is killed (or the connection to the server drops), its robots
# go on alone, and nobody can clean while they still sign up.
stop_old_robots() {
    local old
    mapfile -t old < <(docker ps -aq --filter "label=robos=$PLACE")
    [[ ${#old[@]} -gt 0 ]] || return 0
    echo "Ainda havia robôs trabalhando, de uma execução interrompida. Parando..."
    docker rm -f "${old[@]}" > /dev/null
    sleep 3 # For the requests they had already sent.
}

clean() {
    if [[ "$DELETE" == no ]]; then
        { backstage olhar; forum olhar; } > "$TMP/clean"
        node_alone juntar.ts limpeza < "$TMP/clean"
        echo
        echo "Nada foi apagado. Para apagar: robos.sh $PLACE limpar --apagar"
        return
    fi
    stop_old_robots
    # The forum is asked first, because it may refuse, and is cleaned last: without the accounts, a connected person could not be recognised.
    forum olhar > /dev/null
    backstage apagar > "$TMP/clean"
    forum apagar >> "$TMP/clean"
    node_alone juntar.ts limpeza < "$TMP/clean"
    with_network /robos/esvaziar-correio.ts
    # What a killed run had no time to take away. The local one holds its password.
    docker exec "$APP" find /tmp -maxdepth 1 -name 'robos-*' ! -name "robos-$$" -exec rm -rf {} +
    docker exec "$FORUM" find /tmp -maxdepth 1 -name 'robos-*' ! -name "robos-$$" -exec rm -rf {} +
    find "$(dirname "$TMP")" -maxdepth 1 -user "$(id -u)" -name 'robos.*' ! -path "$TMP" -exec rm -rf {} +
    echo "Limpo. As linhas de role_audit sobre os robôs do RH ficam: essa tabela não aceita apagar."
}

# Lines of the logs, since the run began, with a robot's name, address, phone or CPF.
look_at_logs() {
    local since="$1" cpf container lines=0 found=0
    cpf="$(printf '900[. ]?%03d[. ]?[0-9]{3}[- ]?[0-9]{2}' "$((10#$SEED % 1000))")"
    for container in "$APP" "$FORUM" "$NGINX" "$WEB"; do
        docker logs --since "$since" "$container" > "$TMP/log" 2>&1 || true
        lines=$((lines + $(wc -l < "$TMP/log")))
        found=$((found + $(grep -cE "robos\\.invalid|Rob(ô|%C3%B4|\\\\u00f4)[ +%]|11[ )]{0,2}90000-?0[0-9]{3}|$cpf" "$TMP/log" || true)))
    done
    local failures='[]'
    [[ "$found" == 0 ]] || failures="[{\"robo\":\"(logs)\",\"passo\":\"nos logs\",\"detalhe\":\"$found linha(s) com nome, e-mail, telefone ou CPF\"}]"
    echo "{\"frase\":\"Nenhum nome, e-mail, telefone ou CPF apareceu nos logs\",\"vezes\":$lines,\"falhas\":$failures}"
}

run() {
    local mode="$1" began since scheme=https address report how=
    # A few create their own account on the forum's page. Not on staging: see robos/conta-forum.ts.
    [[ "$PLACE" == staging ]] || how=pelo-forum
    # Opening day is only volunteers: no HR robot, so no role to give.
    [[ "$mode" != abertura ]] || how=sem-rh
    [[ -n "$AUTHOR" || "$mode" == abertura ]] || die "Falta --autor=<seu usuário na área de juízes>."
    began="$(date +%s)" since="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    address="$(docker inspect -f "{{(index .NetworkSettings.Networks \"$EDGE\").IPAddress}}" "$NGINX")"

    echo "Preparando $HOW_MANY voluntários (semente $SEED)..."
    node_alone planejar.ts "$SEED" "$HOW_MANY" "$how" > "$TMP/plan"
    echo "\"$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')\"" > "$TMP/password"
    [[ "$mode" == abertura ]] || HR_IN=yes
    # All or nothing: when it refuses, there is no role to take back.
    backstage preparar "--autor=$AUTHOR" < "$TMP/plan" > "$TMP/context" || { HR_IN=no; exit 1; }
    cat "$TMP/plan" "$TMP/password" | node_alone juntar.ts contas | forum criar > /dev/null
    cat "$TMP/plan" "$TMP/password" "$TMP/context" \
        | node_alone juntar.ts pedido "modo=$mode" "juntos=$TOGETHER" "minutos=$MINUTES" "alvo=http://$address" "dominio=$DOMAIN" "esquema=$scheme" > "$TMP/request"

    start_mail
    if [[ "$mode" == abertura ]]; then
        start_measuring
        sleep 8 # To know how the server is when nobody is arriving.
    fi
    if [[ "$mode" == temporada ]]; then
        season
    else
        with_network /robos/rodar.ts < "$TMP/request" > "$TMP/result"
    fi
    : > "$TMP/measures"
    if [[ "$mode" == abertura ]]; then
        stop_measuring
        cat "$TMP/server" "$TMP/database" | node_alone medidas.ts "$(nproc)" "robos-$$" > "$TMP/measures"
    fi
    stop_mail || { cat "$TMP/mail.out" >&2; echo "ATENÇÃO: os e-mails pararam no meio." >&2; }

    echo "Conferindo as regras..."
    # A site that fell must not take the report with it: that is when it matters most.
    backstage regras > "$TMP/rules" || echo '[{"frase":"Deu para conferir as regras no banco","vezes":1,"falhas":[{"robo":"(site)","passo":"conferir as regras","detalhe":"o contêiner do site não respondeu"}]}]' > "$TMP/rules"
    look_at_logs "$since" > "$TMP/logs"
    mkdir -p "${HERE}/relatorios"
    report="${HERE}/relatorios/$(date +%Y-%m-%d-%H%M)-$PLACE-$mode.md"
    cat "$TMP/result" "$TMP/rules" "$TMP/logs" "$TMP/measures" \
        | node_alone juntar.ts tudo "semente=$SEED" "modo=$mode" "lugar=$PLACE" "comecou=$(date -d "@$began" '+%d/%m/%Y %H:%M')" "minutos=$(( ($(date +%s) - began + 59) / 60 ))" \
        | node_alone relatorio.ts > "$report"
    cat "$report"
    echo "Este relatório está em $report"
    echo "Os robôs continuam aqui. Para apagar: robos.sh $PLACE limpar"
    # For CI: a broken rule or a surprise is a failure.
    grep -q '^✅' "$report"
}

case "$COMMAND" in
    conferir) ;; # Already done above.
    popular) run popular ;;
    abertura) run abertura ;;
    temporada)
        [[ "$PLACE" == teste ]] || die "A temporada inteira é só na pilha de teste. No staging: popular."
        run temporada
        ;;
    limpar) clean ;;
    *) usage ;;
esac
