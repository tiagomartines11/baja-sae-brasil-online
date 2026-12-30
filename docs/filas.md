# The queues (BAJAAPP-149)

Before an inspection, teams take a number (senha) on the phone, and a manager
at the door calls the numbers one by one. The screens are in the app; the
rules are in [`baja-php/src/Baja/Fila/`](../baja-php/src/Baja/Fila/), and
nothing else gives or changes a number.

- [Addresses](#addresses)
- [The rules](#the-rules)
- [Two people at the same time](#two-people-at-the-same-time)
- [What a screen shows, and when it stops](#what-a-screen-shows-and-when-it-stops)
- [Notifications](#notifications)
- [Load and cache](#load-and-cache)
- [Tests](#tests)
- [Runbook](#runbook)

## Addresses

| Address, on `app.<domain>` | For |
|---|---|
| `/filas` | everybody: the open queues, and "Minhas filas" for who is logged in. `?evt=26BR`: all of that event's |
| `/fila?evt=26BR&fila=2` | everybody, and the big screen |
| `/fila/equipe?evt=26BR&fila=2&carro=7` | a team: take, swap and give up a number |
| `/fila/gerenciar?evt=26BR&fila=2` | who manages the queue |
| `/filas/configurar?evt=26BR` | who manages the event's queues: create, schedule, delete |

"Filas", in the panel of the menu button, opens the first one.

To link to a queue from anywhere, use the second one. In an event's menu, inside
a submenu, a link needs `php` in it (`EventoEndpoint`), so there use the old
address below.

The old addresses, `fila.<domain>`, may be on printed signs. nginx sends each
to the same thing in the app (`baja-app-fila.conf.template`), and only codes
and numbers go on:

| Old address | Opens |
|---|---|
| `/fila.php?evento=26BR&fila=2` | `/fila?evt=26BR&fila=2` |
| `/filaadmin.php?evento=26BR&fila=2` | `/fila/gerenciar?evt=26BR&fila=2` |
| `/senha.php?evento=26BR&fila=2&carro=7` | `/fila/equipe?evt=26BR&fila=2&carro=7` |
| `/login.php` | `/entrar` |
| `/26BR/` | `/filas?evt=26BR` |
| anything else | `/filas` |

In the judge area, `admin_filas.php` and `fila.php` lead to the settings, or to
`/filas` for who manages one queue only.

**Who may do what.** A manager has `fila.manage` on the queue or above it
([`rbac.md`](rbac.md)). A team's access is a code of the person's, not a role:
`{EVT}_FILA_{n}_{car}`. A manager gives it on the queue's page, or in bulk in
`admin_fila_acesso.php`.

## The rules

A number is in one of these states (`Status`):

```
na fila ──> na porta ──> atendida     the car went in
   │            │
   │            ├──────> ausente      it did not arrive
   └────────────┴──────> desistiu, cancelada
```

"Next" may also call a car straight in. Any ended number can be corrected: back
to the queue, or to another ending.

- **Taking**: with the queue open, for a car of the event. One number at a time
  for each car, unless the queue allows several.
- **Swapping**: the old number is given up and a new one given at the end, both
  or neither. As often as the team wants, also after being called, while the
  queue is open and allows it.
- **Giving up**: also with the queue closed.
- **Calling**: also with the queue closed: who has a number is attended.
- **Waiting at the door**: when the time runs out the card turns red and
  nothing else happens. The manager decides.
- **A car that shows up late** takes a new number. The manager can put the old
  one back instead.
- **Opening and closing** by themselves is worked out from the hour at every
  question (`Schedule`), so it is on time also when nobody has a page open.
- **History**: every change writes who, when, from what and to what in
  `fila_historico`, in the same transaction. Managers see it. The public and
  the teams never see a person's name.
- A queue with numbers cannot be deleted. In a finished event nothing
  changes: the settings are only shown, and a save is refused (`event_finished`).

## Two people at the same time

Every change locks the queue's row, so changes of one queue happen one after
the other, and a number is never given twice.

Each action also says what the person was looking at: the number's
`ts_status`, which every change raises. If it is no longer so, the action is
**refused**, and the screen shows who changed what. So two managers never call
the same car without knowing, and a button pressed twice acts once.

## What a screen shows, and when it stops

A page asks again every 4 seconds (the manager's, 3). `fila.versao` goes up
with every change: an older answer, from a cache, never replaces a newer one.

- **Without signal**: after 15 seconds without news the numbers leave the screen
  and it says since when there is no connection. An old number is never shown
  as the current one. An action without signal fails and says so; it is not
  kept for later.
- **Time**: the countdown uses the server's clock, sent in every answer, plus
  the answer's age (`Age`). The phone's clock is not used.
- **Nothing moves under a finger**: the manager's panel says which car "next"
  will call. When somebody else changes that, the buttons stop for a second and
  the panel says so. The list changes only when asked.

## Notifications

Two, to who follows that team on the page "Notificações":

| | When |
|---|---|
| "Sua vez está chegando" | the car is among the first five, and a car was called in the last hour. Once for each number; the manager's button can repeat it |
| "Cadê você?" | the car was called to the door |

They are stored in the transaction of the change (`fila_aviso`), and another
program sends them ([notificacoes.md](notificacoes.md)): whatever happens to it,
the queue goes on. The manager sees what became of each:

| | |
|---|---|
| "Aviso saindo" | stored, less than 15 s ago |
| "Aviso ainda não saiu" | more than that: the program that sends is stopped, or late |
| "Avisada" | at least one device's push service took it |
| "Sem aviso no celular" | nobody follows the team |
| "Aviso não enviado" | there are devices, and none got it |
| "Aviso só capturado" | nothing is sent for real here (staging) |

## Load and cache

`/api/resultados/fila.php` is the same for everybody and may be kept for
**2 seconds**. With the Cloudflare rule below, each Cloudflare location asks
our server at most once every 2 seconds for each queue. The team's and
manager's own answers (`/api/app/`) are never kept.

Measured with 300 people asking every 4 seconds about a queue of 80 cars, on a
development PC, for 24 seconds each (CPU: PHP, MySQL, nginx and Redis added up):

| | Reach the server | CPU | Slowest 1% |
|---|---|---|---|
| without a cache, as on staging | 66 a second | 0.4 of a core | from 9 ms |
| with a 2 second cache | 0.4 a second | 0.02 of a core | |

The limit is 9000 questions a minute from one internet address: at an event all
the phones share the venue's.

In ten minutes one team's account may take or swap 30 numbers; one manager may
give 120 and make 300 other changes (`QueueTeamEndpoints`, `QueueEndpoints`).
The busiest queue of 26BR gave 351 in the whole event.

## Tests

| What | Where |
|---|---|
| Each rule, one by one; many requests at the same moment, in processes of their own; settings; notifications; who may do what; the migration there and back; the seed's 1211 past numbers | `baja-php/tests/Fila/Db/`, `--testsuite fila-db` |
| Schedule and states, without a database | `baja-php/tests/Unit/Fila/` |
| What the screens decide | `baja-web/src/lib/screens/fila/*.spec.ts` |
| A team's and a manager's whole way, keyboard, no signal, nothing moving, on a phone and a computer | `baja-web/tests/browser/filas.spec.ts` |
| The old addresses | `baja-infra/tests/app-host/run-tests.sh` |

```
baja-infra/tests/app-stack/stack.sh up
baja-infra/tests/app-stack/stack.sh compose exec -e BAJA_TEST_DB=1 -e BAJA_TEST_DB_USER=root -e BAJA_TEST_DB_PASS=... \
    baja-app vendor/bin/phpunit --testsuite fila-db
baja-infra/tests/app-stack/stack.sh browser filas
```

## Runbook

**The migration and the code go together, with no queue open.** The old code
cannot give numbers on the new table, nor the new code on the old one. Between
steps 3 and 4 no number can be given.

All commands from `baja-infra/`. In **production**:

```
alias dc='docker compose -f docker-compose.yml -f docker-compose.prod.yml'
```

and on **staging** `alias dc='docker compose'`
([why](dev-workflow.md#the-env-on-staging)). `BRANCH` is the branch that server
follows, for example `BRANCH=master`. A shortcut for the questions:

```
sql() { dc exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -t baja_resultados' <<< "$1"; }
```

**1. Ask first.** Any queue open or about to open?

```
sql "SELECT f.evento_id, f.fila_id, f.nome, f.status, f.abertura_programada, f.fechamento_programado FROM fila f JOIN evento e USING (evento_id) WHERE f.status <> 0 AND COALESCE(e.finalizado, 0) = 0"
```

Expected: nothing. If a queue in use is listed, wait.

Any number of an event that no longer exists? The new table refuses them.

```
sql "SELECT s.evento_id, COUNT(*) FROM senha s LEFT JOIN evento e USING (evento_id) WHERE e.evento_id IS NULL GROUP BY 1"
```

Expected: nothing. If there are, **stop** and decide what to do with them.

Then keep this answer, to compare later:

```
sql "SELECT evento_id, fila_id, COUNT(*), MAX(senha) FROM senha GROUP BY 1, 2"
```

**2. Back up.** Production: `./scripts/backup-run.sh`
([docs](backup-restore.md)). Expected: exit status 0. Note the version to go
back to, and keep the app's image:

```
git rev-parse HEAD
docker image tag baja-web:latest baja-web:previous
```

**3. Migrate.**

```
M=baja-php/generated-migrations/PropelMigration_1799200000.php
git fetch origin
git show "origin/$BRANCH:$M" > "../$M"
dc exec baja-app sh -c './propel migration:status --connection="resultados=mysql:host=$PHPBB_DB_HOST;dbname=baja_resultados;user=$PHPBB_DB_USER;password=$PHPBB_DB_PASS"'
```

Expected: only `PropelMigration_1799200000` in the list of those that "need to
be executed". **If the list has others, stop** and find out why they were never
applied. Then:

```
dc exec baja-app sh -c './propel migration:migrate --connection="resultados=mysql:host=$PHPBB_DB_HOST;dbname=baja_resultados;user=$PHPBB_DB_USER;password=$PHPBB_DB_PASS"'
```

Expected, at the end:

```
Executing migration PropelMigration_1799200000 up
senha to InnoDB, fila.versao, fila_historico and fila_aviso: the queues in the new app (BAJAAPP-149)
6 of 6 SQL statements executed successfully on datasource "resultados"
Migration complete. No further migration to execute.
```

**4. The new code**, right after.

```
rm "../$M"
git pull
dc build baja-web
dc up -d --no-deps baja-web
dc run --rm --no-deps nginx nginx -t
dc up -d --no-deps --force-recreate nginx
```

Expected: `test is successful`. nginx is out for about a second.

**5. Cloudflare** (production only). The rule in
[`results-caching.md`](results-caching.md) is for `resultados.<domain>` and does
**not** cover the queues. The one that does is **`App results API`**, rule 2 in
[`dev-workflow.md`](dev-workflow.md#cloudflare): host `app.<domain>`, path
starting with `/api/resultados/`. Check that it is there, with a queue that
exists:

```
curl -sI 'https://app.<domain>/api/resultados/fila.php?evt=26BR&id=2' | grep -i cf-cache-status
```

twice in 2 seconds. Expected the second time: `cf-cache-status: HIT`. `DYNAMIC`
or `BYPASS`: the rule is missing. Create it, as `dev-workflow.md` says, with
**Edge TTL: use the cache-control header, bypass if not present** and the query
string parameters `evt`, `id`, `p`, `display` in the cache key. The queues
work without it, at the numbers of [Load and cache](#load-and-cache).

**6. Check.**

| Do | Expected |
|---|---|
| The third question of step 1 | the same answer |
| Open `https://fila.<domain>/fila.php?evento=26BR&fila=2` | the app, at `/fila?evt=26BR&fila=2` |
| In an event that is not running, create a queue in `/filas/configurar`, open it, take a number for a car, call it | each step shows at once; the history has your name |
| Close that queue | "Fechada" on every screen within seconds |

### Going back

Close the queues in the app first. Then the database, **before** the code,
because the migration's file is in the new code:

```
dc exec baja-app sh -c './propel migration:status --connection="resultados=mysql:host=$PHPBB_DB_HOST;dbname=baja_resultados;user=$PHPBB_DB_USER;password=$PHPBB_DB_PASS"'
```

Expected: nothing to execute. `migration:down` undoes the last one applied: if
a later migration than `1799200000` was applied since, **stop**.

```
dc exec baja-app sh -c './propel migration:down --connection="resultados=mysql:host=$PHPBB_DB_HOST;dbname=baja_resultados;user=$PHPBB_DB_USER;password=$PHPBB_DB_PASS"'
```

Expected:

```
Executing migration PropelMigration_1799200000 down
3 of 3 SQL statements executed successfully on datasource "resultados"
```

Then the code, the app and nginx:

```
git checkout THE_VERSION_OF_STEP_2
docker image tag baja-web:previous baja-web:latest
dc up -d --no-deps --force-recreate baja-web nginx
```

Every number stays, also those taken since, and the old code goes on from the
last one. What is lost is when each number was called and until when it waited.
The history and the notices stay in their tables; the old code does not look at
them, and going forward again finds them.
