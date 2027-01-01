# Notifications

Phone and browser notifications, sent by us, for whoever turns them on at
`https://app.<domain>/notificacoes`. Nobody needs a login. No other company
takes part, except each browser's own push service, which no site can avoid.

**New to this?** A site cannot reach a phone directly. The browser gives us an
address at its maker's **push service** (Google, Mozilla, Apple, Microsoft) and
keys. We send an encrypted message there, and the maker hands it to the
browser, even with our site closed. Our server proves who it is with a pair of
keys of its own, called **VAPID**.

- [The pages](#the-pages)
- [Who gets what](#who-gets-what)
- [Sending one from PHP](#sending-one-from-php)
- [How a message leaves](#how-a-message-leaves)
- [Where messages really go: `PUSH_MODO`](#where-messages-really-go-push_modo)
- [In the browser](#in-the-browser)
- [Security](#security)
- [What is deleted, and when](#what-is-deleted-and-when)
- [When the monitor alerts](#when-the-monitor-alerts)
- [The old service worker](#the-old-service-worker)
- [Runbook](#runbook)
- [Trying it on real phones](#trying-it-on-real-phones)
- [Tests](#tests)

## The pages

| Address | For | |
|---|---|---|
| `/notificacoes` | everybody | Turn on and off, choose what to follow, send a test to this device |
| `/notificacoes/enviar?evt=26BR` | `notificacao.send` on the event | Write one. Shows the text and the number of devices before sending |
| `/notificacoes/enviadas?evt=26BR` | the same | Every message of the event, automatic ones too, and what became of each |

What `/notificacoes` shows is always what the server has stored. A box changes
when the server confirms, not when it is pressed.

## Who gets what

A device follows an event **in general**, a **team** of an event, or both.

| Message | Goes to who follows | Is worth sending for |
|---|---|---|
| Queue: "Sua vez está chegando" | the team | 10 min |
| Queue: "Cadê você?" | the team | until the car's time ends; 5 min without a limit |
| Points published | the team | 2 h |
| Written by the organisers | the event, or the teams chosen | 6 h |
| "Enviar um teste para mim" | that device | 2 min |

After that time a message is dropped, by us and by the push service.

An event can be followed until 30 days after its last day. Without that date,
until 30 days after 31 December of its year.

## Sending one from PHP

```php
Notifications::forRequest()->send(
    Audience::teams('26BR', [7]),            // or Audience::event('26BR')
    'Título', 'Texto', '/resultados?evt=26BR',
    Kind::GENERAL,
);
```

It writes one row and returns. Call it **inside** the transaction of what it
tells about: then either both exist or neither does. After the commit,
`Notifications::tellWorker()` makes it leave at once instead of within 15
seconds. The link must be of one of our sites.

## How a message leaves

```
 a page ──► push_mensagem ──► the worker: one push_envio for each device ──► push service
             (MySQL)                      (deleted when it is answered)
```

No page ever talks to a push service. The container **`push-worker`** does
(`scripts/push-worker.php`), limited to a quarter of a core and 128 MB. It runs
two processes, so that nothing stands in front of a car's turn:

| Process | Sends | |
|---|---|---|
| `fila` | only the queues' messages | normal priority |
| `geral` | points first, then general ones. A queue's message too, if `fila` left it for 5 s | lowest priority (`nice 19`) |

- **Waiting.** A process with nothing to do sleeps in Redis until a page taps
  it. A tap may be lost, so it also asks MySQL every **15 s**. With Redis down
  it asks every **2 s**: the queue does not depend on Redis.
- **A failure.** No answer, 429 or 5xx: again after 10 s, 1 min and 5 min, then
  given up. Ten failures in a row and that host is left alone for 30 s; each host
  counts for itself.
- **A crash.** What a process took is free for another one after a minute.
  Nothing is lost. What was sent but not yet written down is sent again, and on
  the phone the second takes the place of the first.
- Each process ends every 15 minutes and is started again.

### Measured

In the real container, with the tests' push service on the same machine. A real
one answers more slowly, which costs time, not CPU.

| | Time | CPU | Memory, peak |
|---|---|---|---|
| 1,000 devices | 4.0 s | 1.0 s | 41 MB |
| 5,000 devices | 19.3 s | 4.8 s | 41 MB |

**A car called while a message goes to 5,000 devices**: 40 calls, one every 0.3 s.
From the call to the push service: median 51 ms, slowest 391 ms.

**With nothing to do**: under 0.1% of a core, with Redis up or down.

To measure again, with the tests' stack up (`BAJA_TEST_DB_PASS` is
`MYSQL_ROOT_PASSWORD` of `.env.example`):

```
S=baja-infra/tests/app-stack/stack.sh
$S compose exec push-worker cat /sys/fs/cgroup/cpu.stat /sys/fs/cgroup/memory.peak     # before and after
$S compose exec -e BAJA_TEST_DB=1 -e BAJA_TEST_DB_USER=root -e BAJA_TEST_DB_PASS=... baja-app php tests/Push/measure.php 5000
```

## Where messages really go: `PUSH_MODO`

Staging's database is a copy of production's, with everybody's phones in it. A
test there must reach nobody. Three protections, each enough by itself:

1. **`PUSH_MODO`** in `.env`. Only the word `real` sends, and only production has
   it. Missing or misspelled, it is `captura`: messages are kept and shown on
   "Notificações enviadas", and go nowhere.
2. **The keys.** Each environment has its own pair, and each device is stored
   with the pair it was made with. The worker never tries another pair's.
3. The push service itself refuses a device whose pair is another one.

To see one arrive on staging: turn notifications on there, open "Notificações
enviadas" and press **"Receber de verdade neste aparelho"**. Only the devices
marked so receive in `captura`.

## In the browser

`avisos-worker.js` is a **service worker**: a script that the browser keeps and
runs when a message arrives. It has its own part of the site, `/notificacoes`.
The one of the score screens has `/notas`; `APP_OFFLINE=off` removes that one
and leaves this alone.

**The browser may replace the address** it gave us. The new one keeps all that
the old one followed. Two chances to notice:

- the browser tells `avisos-worker.js` (`pushsubscriptionchange`);
- each time `/notificacoes` is opened, it compares the address with the one it
  sent last time.

The old address is what proves to the server which device it is.

**iPhone and iPad** only give notifications to a site opened by its icon on the
Home Screen (iOS 16.4 or later). The page explains how. `manifest.json` gives
that icon its name and image.

## Security

- **A device's address is a secret**: whoever has it can change what the device
  follows. It comes in the body of a request, is in no answer, on no screen and
  in no log (`Address::hide`).
- Only `https` addresses of the four known push services are accepted, checked
  when stored and again when sending. No redirect is followed. A browser with
  another push service is refused: `Address::HOSTS`. Google and Mozilla have one
  exact host each. For Apple and Microsoft any name under `push.apple.com` and
  `notify.windows.com` is accepted, as
  [Apple](https://developer.apple.com/documentation/usernotifications/sending-web-push-notifications-in-web-apps-and-browsers)
  and [Microsoft](https://learn.microsoft.com/en-us/windows/apps/develop/notifications/push-notifications/request-create-save-notification-channel)
  ask.
- 300 new devices in 10 minutes, and 2,000 in a day, from one internet address.
  An event's visitors share one.
- The private key is in `.env` and in the `push-worker` container only.
- A notification only opens our own sites, checked by the server and again by
  the browser.

## What is deleted, and when

| What | When |
|---|---|
| A device whose push service says 404 or 410 (the person turned it off) | at once |
| A device that got none of the last 10 messages, over more than 2 days, while another device of the same push service got one. When every device fails, the trouble is the service's or our server's, and none is deleted | daily |
| A device that did not open the page for 24 months | daily |
| What is followed of an event that is over | 30 days after it |
| The history | after 180 days |

400 and 403 are **our** mistakes: they go to the log, and nobody is deleted.

## When the monitor alerts

As with the backups, **silence is the alarm**: about once a minute, while all is
well, the worker opens the address in `KUMA_PUSH_URL_PUSH`. It stops when a
process is dead, a setting is wrong, a queue's message has waited for over a
minute, or another for over 10 minutes.

**1. What does it say?** From `baja-infra/`, with `dc` as in the
[runbook](#runbook):

```
dc ps push-worker
dc logs --since 30m push-worker
```

The reason is after `NO HEARTBEAT WHILE THIS LASTS:`.

| It says | Do |
|---|---|
| nothing, and `ps` does not say `Up` | `dc up -d push-worker` |
| the name of a `PUSH_...` setting | what is wrong with it is on the same line. Fix `.env`, then `dc up -d --no-deps baja-app push-worker` |
| `the process "..." is not running` | `dc restart push-worker`. If it comes back, the lines above it say why |
| `message(s) waiting for more than` and `keeps failing: nothing is sent to it` | that push service is in trouble. It goes on by itself |
| `message(s) waiting for more than`, and nothing else | `dc restart push-worker` |
| `MySQL does not answer` | the whole site has that problem |
| `all is well again` | nothing. If the monitor still alerts, the server cannot reach it |

**2. Meanwhile**, scores and queues go on. Managers of a queue see "Aviso no
celular parado, ainda não saiu", so they know to call people out loud.

## The old service worker

Until this change, notifications came from OneSignal, turned on at
`resultados.<domain>`. Its service worker stays in people's browsers until it
is told to leave: taking its file away does nothing. The browser asks for that
file, `/OneSignalSDKWorker.js`, when it visits that address and when a message
arrives. `OLD_PUSH_WORKER` in `.env` says what it gets:

| | It gets | So |
|---|---|---|
| `keep` (or nothing) | 404 | The old one stays. The last message through OneSignal works, and so does going back |
| `remove` | `old-push-worker.js` | It deletes what the old one stored, and itself |

**When:** `remove` from one week after the change ([step 8](#runbook)). Whoever
never comes back keeps a script that does nothing: nobody can send to it once
the OneSignal account is closed.

**After 12 months**, delete from the code: `baja-php/resultados/old-push-worker.js`,
its location in `baja-app-resultados.conf.template`, `OLD_PUSH_WORKER`, and
`avisos-antigos.spec.ts`. The address `notificacoes.php` stays.

## Runbook

The same steps on staging and in production; the table says what differs.
**Production at least two weeks before the event**, and not on a day with
queues or scores.

| | Staging | Production |
|---|---|---|
| `PUSH_MODO` | `captura` | `real` |
| Keys | its own pair | its own pair |
| Monitor | none | yes |
| Steps 7 to 9 | no | yes |

It needs [the event page's runbook](evento.md#runbook) done first. All commands
from `baja-infra/`. In **production**:

```
alias dc='docker compose -f docker-compose.yml -f docker-compose.prod.yml'
```

and on **staging** `alias dc='docker compose'`
([why](dev-workflow.md#the-env-on-staging)). `BRANCH` is the branch that server
follows, for example `BRANCH=master`.

**1. Back up.** Production: `./scripts/backup-run.sh`. Expected: exit status 0.
Note the version to go back to, and keep the images:

```
git rev-parse HEAD
docker image tag baja-web:latest baja-web:previous
docker image tag baja-app:latest baja-app:previous
```

**2. Migrate**, with the old code still running. It is not affected.

```
M=baja-php/generated-migrations/PropelMigration_1799400000.php
git fetch origin
git show "origin/$BRANCH:$M" > "../$M"
dc exec baja-app sh -c './propel migration:status --connection="resultados=mysql:host=$PHPBB_DB_HOST;dbname=baja_resultados;user=$PHPBB_DB_USER;password=$PHPBB_DB_PASS"'
```

Expected: only `PropelMigration_1799400000` in the list of those that "need to
be executed". **If the list has others, stop.** Then:

```
dc exec baja-app sh -c './propel migration:migrate --connection="resultados=mysql:host=$PHPBB_DB_HOST;dbname=baja_resultados;user=$PHPBB_DB_USER;password=$PHPBB_DB_PASS"'
```

Expected, at the end:

```
Executing migration PropelMigration_1799400000 up
push_aparelho, push_segue, push_mensagem, push_envio, push_processo: our own notifications (BAJAAPP-153)
6 of 6 SQL statements executed successfully on datasource "resultados"
Migration complete. No further migration to execute.
```

**3. The new code**, its libraries and its images.

```
rm "../$M"
git pull
dc build baja-app baja-web
dc up -d --no-deps baja-app
dc exec --user "$(id -u):$(id -g)" baja-app composer install --no-dev --no-interaction
```

Expected: `Installing minishlink/web-push` among the lines, and no error.

**4. The keys**, once for each environment, **never copied from another**:

```
dc exec -T baja-app php -r 'require "vendor/autoload.php"; ["publicKey" => $p, "privateKey" => $k] = Minishlink\WebPush\VAPID::createVapidKeys(); echo "PUSH_VAPID_PUBLIC_KEY=$p\nPUSH_VAPID_PRIVATE_KEY=$k\n";'
```

Expected: two lines, of 87 and 43 characters after the `=`. Put them in `.env`,
with these (the address is the organisation's, never a person's):

```
PUSH_MODO=captura
PUSH_CONTACT=mailto:ADDRESS_OF_THE_ORGANISATION
OLD_PUSH_WORKER=keep
KUMA_PUSH_URL_PUSH=
```

In **production**, `PUSH_MODO=real`, and in `KUMA_PUSH_URL_PUSH` the address of
a new check on Healthchecks.io: period 1 minute, grace 5 minutes. Leave
`ONESIGNAL_AUTH` as it is until step 9: going back needs it.

> **Losing production's private key makes everybody turn notifications on
> again.** The `.env` is copied every night
> ([backup-restore.md](backup-restore.md)); update the holders' password
> managers now too. Clear the terminal: the key is on it.

**5. Start.**

```
dc up -d --no-deps baja-app baja-web push-worker
dc run --rm --no-deps nginx nginx -t
dc up -d --no-deps --force-recreate nginx
dc logs --tail 20 push-worker
```

Expected: `test is successful`, then `push-worker: started` and **no** line with
`NO HEARTBEAT WHILE THIS LASTS`. In production the check turns green within two
minutes.

**6. Try it.** First from any computer:

```
curl -s  https://app.<domain>/api/app/notifications | grep -o '"public_key":"[^"]*"'
curl -sI https://resultados.<domain>/notificacoes.php | grep -iE '^(HTTP|location)'
curl -sI https://resultados.<domain>/OneSignalSDKWorker.js | head -1
curl -sI https://app.<domain>/avisos-worker.js | grep -iE '^(HTTP|cache-control)'
```

Expected: the public key of step 4; `302` to `//app.<domain>/notificacoes?antigas=1`;
`404`; `200` and `no-store`. Then [on real phones](#trying-it-on-real-phones).

**7. Tell people** (production, when both phones worked). Their old
subscriptions cannot be moved: each person has to turn them on again. In
OneSignal's own panel, send to everybody:

- title `As notificações mudaram`, text `Toque para ligar de novo`
- link `https://app.bajasaebrasil.net/notificacoes?antigas=1`

It is the last message sent there.

**8. One week later**, remove the old service worker: `OLD_PUSH_WORKER=remove` in
`.env`, then

```
dc up -d --no-deps --force-recreate nginx
curl -s https://resultados.<domain>/OneSignalSDKWorker.js | grep -c unregister
```

Expected: `1`. If it is `0`, purge that address at Cloudflare and try again.

**9. After 30 days** without trouble, close the OneSignal account and delete
`ONESIGNAL_AUTH` from `.env`. From here on there is no going back to it.

### New code later

The worker reads new code when its processes end, every 15 minutes. To have it
at once, after any `git pull`: `dc restart push-worker`.

### Going back

Until step 8, whoever had notifications before still gets them from the old
code. After it, each person would have to turn them on there again.

```
dc stop push-worker
git checkout THE_VERSION_OF_STEP_1
docker image tag baja-web:previous baja-web:latest
docker image tag baja-app:previous baja-app:latest
dc up -d --no-deps baja-app baja-web
dc rm -f push-worker
dc up -d --no-deps --force-recreate nginx
```

Leave the tables: the old code does not use them, and they hold who turned the
new ones on. If you go forward again, everybody is still there.

To stop sending **without going back**: `PUSH_MODO=captura`, then `dc up -d
--no-deps baja-app push-worker`. Messages are kept, not sent, and are not sent later.

## Trying it on real phones

On staging, press "Receber de verdade neste aparelho" (above) after step 2 of
each list. You need `notificacao.send` on an event that is not over.

**Android** (Chrome):

| Do | Expected |
|---|---|
| 1. Open `https://app.<domain>/notificacoes`, "Ligar as notificações", Permitir | "Ligadas", and "Avisos gerais do evento" marked |
| 2. Mark a team. Close the page and open it again | The team is marked, at the top |
| 3. "Enviar um teste para mim", and lock the phone | "Teste" arrives in a few seconds |
| 4. Tap it | The page opens |
| 5. From a computer, `/notificacoes/enviar?evt=...`, to that team | The number of devices is right; it arrives; tapping opens the page chosen |
| 6. Queue: call that team's car to the door | "Cadê você?" arrives in a second or two; the manager sees "Avisada" |
| 7. "Desligar", and send again | Nothing arrives |

**iPhone** (iOS 16.4 or later):

| Do | Expected |
|---|---|
| 1. Delete an old icon of the site, if there is one. Open the address in Safari | Instructions, and no "Ligar" button |
| 2. Do what they say, and open the new icon. "Ligar as notificações", Permitir | "Ligadas" |
| 3. Steps 2 to 7 of Android | The same |

**The old address**, on a phone that had the old notifications: open
`https://resultados.<domain>/notificacoes.php`. Expected: the new page, saying "As
notificações mudaram".

## Tests

| What | Where |
|---|---|
| Who receives; the queue: order, late, crash, two workers, a push service slow, refusing or down; staging's protections; cleaning; replaced addresses; the API; the migration there and back | `baja-php/tests/Push/Db/`, `--testsuite push-db` |
| Every message can be opened by a browser: random devices, the longest message, the example of the standard | `baja-php/tests/Unit/Push/EncryptorTest.php` |
| Known and strange addresses, and none in the log | `baja-php/tests/Unit/Push/AddressTest.php` |
| The tests' own push service starts with its port taken, or says why it can't | `baja-php/tests/Unit/Push/PushWorldTest.php` |
| Queue calls and scores are no slower with the push service in trouble | `NoticesTest` in `tests/Fila/Db`, `RecalculationNoticesTest` in `tests/Prova/Db` |
| Each situation a device can be in | `baja-web/src/lib/screens/notificacoes/*.spec.ts` |
| On a phone and a computer: turn on, follow, receive, tap, turn off, replaced address, blocked, iPhone, the organisers' pages | `baja-web/tests/browser/notificacoes.spec.ts` |
| The old service worker stays with a 404 and leaves with the cleaner | `baja-web/tests/browser/avisos-antigos.spec.ts` |
| The old addresses, and each value of `OLD_PUSH_WORKER` | `baja-infra/tests/app-host/run-tests.sh` |

They use a push service of their own
(`baja-php/tests/Push/Support/fake-push-service.php`), which checks the
signature and decrypts each message as strictly as a browser. (A browser throws
away, in silence, a message it cannot open, and the push service has answered 201
all the same.) It is accepted only with `ENV=dev`. The part no test covers
is a real push service with a real phone: that is the list above.

```
S=baja-infra/tests/app-stack/stack.sh
$S up
$S browser notificacoes
$S compose stop push-worker          # or it would take the messages of the next ones
$S compose exec -e BAJA_TEST_DB=1 -e BAJA_TEST_DB_USER=root -e BAJA_TEST_DB_PASS=... baja-app vendor/bin/phpunit --testsuite push-db
```
