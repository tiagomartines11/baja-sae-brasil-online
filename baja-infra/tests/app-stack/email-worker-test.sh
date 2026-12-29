# shellcheck shell=bash
# `stack.sh email-worker test`: tries the service that sends the volunteer
# e-mails on the real thing (docs/voluntarios.md, BAJAAPP-158). Read by
# stack.sh, whose functions it uses. About two minutes; needs `up` first.
#
# What the PHP tests cannot pretend:
#   1. an e-mail arrives within seconds;
#   2. MySQL restarts in the middle: the service comes back by itself;
#   3. the process that sends is killed: another one takes its place;
#   4. the whole container is killed, as when the server loses power;
#   5. it is asked to stop: it finishes the e-mail that is on its way.
# After each: everybody got theirs, and NOBODY GOT TWO.

check() { compose exec -T baja-app php /var/www/app-stack/email-worker-check.php "$@" < /dev/null; }

# everybody_got_theirs PEOPLE LOST: waits until nothing is waiting. LOST is how
# many may be "incerto": the one that was exactly on its way at that moment.
everybody_got_theirs() {
    local people="$1" lost="$2" counts='' i
    local WAITING=1 SENT=0 UNSURE=0 OTHER=0 ARRIVED=0 TWICE=0
    for (( i = 0; i < 60; i++ )); do
        # While MySQL restarts there is no answer: ask again.
        if counts="$(check count 2> /dev/null)" && [[ "$counts" == WAITING=* ]]; then
            eval "$counts"
            [[ "$WAITING" == 0 ]] && break
        fi
        sleep 1
    done
    echo "   $counts"
    [[ "$WAITING" == 0 && "$OTHER" == 0 && "$TWICE" == 0 ]] || return 1
    (( SENT + UNSURE == people && UNSURE <= lost && ARRIVED >= SENT && ARRIVED <= SENT + UNSURE ))
}

failed=0
# try TEXT PEOPLE LOST: writes down whether it went well, and goes on.
try() {
    echo "$1"
    if everybody_got_theirs "$2" "$3"; then
        echo "   ok"
    else
        echo "   FAILED"
        failed=1
    fi
}

check ready || as_db_root php /var/www/app-stack/seed-volunteers.php > /dev/null
compose stop email-worker
check empty
compose up -d --no-deps email-worker

check queue 1
started=$SECONDS
try "1. one e-mail" 1 0
if (( SECONDS - started > 15 )); then
    echo "   FAILED: it took $((SECONDS - started)) seconds"
    failed=1
fi

check queue 60
sleep 2
compose restart mysql
try "2. MySQL restarted in the middle of 60" 61 1

check queue 60
sleep 2
compose exec -T email-worker pkill -9 -f 'email-worker.php enviar' < /dev/null
try "3. the process that sends was killed" 121 2

check queue 60
sleep 2
compose kill email-worker
compose up -d --no-deps email-worker
try "4. the container was killed" 181 3

check queue 60
sleep 2
compose stop email-worker
code="$(docker inspect -f '{{.State.ExitCode}}' "$(compose ps -aq email-worker)")"
[[ "$code" == 0 ]] || { echo "   FAILED: asked to stop, it ended with $code"; failed=1; }
compose up -d --no-deps email-worker
try "5. asked to stop, and started again" 241 3

[[ "$failed" == 0 ]] || compose logs --no-color --tail 40 email-worker
compose stop email-worker
exit "$failed"
