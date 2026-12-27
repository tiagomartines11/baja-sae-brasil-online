# Judges' scores: saving and recalculating (BAJAAPP-136)

How a score typed by a judge is stored, what happens when two people save
at the same time, and who works the points out. The rules are in
[`baja-php/src/Baja/Notas/`](../baja-php/src/Baja/Notas/); the judge's pages
(`juiz/entry.php`, `juiz/rolling_entry.php`) and, later, the API only call
them.

- [A save](#a-save)
- [Two people on the same car](#two-people-on-the-same-car)
- [Working the points out](#working-the-points-out)
- [When no answer comes back](#when-no-answer-comes-back)
- [How fast, and the limit](#how-fast-and-the-limit)
- [Tests](#tests)
- [Runbook](#runbook)

## A save

`ScoreSaver` does one save in one short database transaction:

1. lock the car's row (or the place where it would be);
2. compare the version the form was opened with to the stored one;
3. check every value of the form;
4. store the values, raise the version, write the log line;
5. mark the prova "points outdated" (table `recalculo`).

The judge gets the answer right after it. The points are worked out later,
usually within a second.

A save that changes nothing stores nothing: no log line, no new version.

## Two people on the same car

`input.versao` counts how many times a person saved the car's score. The
form carries the number it was opened with (`_versao`). If somebody else
saved meanwhile, the numbers differ and the save is **refused**. Nothing is
merged, even when the two changed different fields.

The judge sees the form again with what they typed, both values of every
field that differs, who saved the other and when. Pressing Salvar again
saves over it, because now they have seen it. Both values are in the log,
the refused one under `RECUSADA`. So are the values of a save that failed for
another reason: the lap count was busy for 10 seconds, or the server broke.

| Situation | What happens |
|---|---|
| Two first scores for a car | One enters, the other is refused |
| Clearing a score | Counts as a save. `nota_apagada` keeps the version when the row goes away, so a form still open is refused |
| Same values as stored, old version | Accepted, nothing to do (a double click, or an answer that got lost) |
| Adding a rolling entry | Never refused; the entries are added one after the other |
| A form opened before this was deployed | Has no version, and saves as before |
| The lap counting, or the spreadsheet (`remote.php`) | Do not raise the version: only people do |

## Working the points out

One car's score can change every car's points, so the whole prova is worked
out again. `Recalculations` does it, with one row per prova in `recalculo`:

| Column | Meaning |
|---|---|
| `pedido` | raised by every save |
| `feito` | the `pedido` the stored points include |
| `pendente_desde` | since when `pedido > feito`; empty when up to date |
| `avisos` | cars whose teams are to be notified once the points exist |

One process at a time works a prova out. It reads `pedido`, does the work,
and stores that number in `feito`. Saves that arrive meanwhile raise
`pedido` again, and one more round covers all of them. Forty saves together
cost a few rounds, not forty. A save that finds the prova busy leaves its work
to whoever is on it, so whoever held the lock looks at the mark once more after
letting go.

**Provas that feed another** (`posicoes`): when a prova is done, those that
read its positions are marked in the same transaction, and worked out next.

**Interrupted work.** If PHP or the server stops half way, `feito` was not
set and the mark is still there. A mark older than 10 seconds that nobody is
working on is finished by the next save in the event, or by
`scripts/notas-recalculo.php`, once a minute from the server's crontab. Each
time, a line by `sistema` goes to the prova's log (`juiz/prova_log.php`).
A prova that cannot be worked out (a formula that kills PHP) gets one line
per interruption and does not hold up the others.

**Requests that show the new points** ("Refresh Pontos", saving a prova's or
a resultado's configuration, `remote.php`) use the same marks and wait for
the result, up to 10 seconds. Giving up is written to the log; the points
follow later. The prova's configuration page also says so ("Os pontos ainda
estão sendo calculados"), and that they are ready once it is loaded again.

### Locks

The lock is `ProvaLock` with the purpose `pontos`, MySQL's `GET_LOCK`, which
MySQL lets go when the process dies. No two processes can wait for each
other in a circle:

- a process holds the points lock of one prova at a time, never of two;
- a save never waits for it;
- the lap counting asks for it while holding its own count lock, but never
  waits: when it is taken, the laps are published at once and the points
  follow, a moment later;
- nobody asks for the count lock while holding the points lock.

## When no answer comes back

`default/js/salvar-nota.js` sends the judge's form without leaving the page.
When the session ended, the connection failed or the server broke, the form
stays with what was typed, and a message says why and what to do. After
logging in again in another tab, Salvar works. The form keeps the version it
was opened with.

Without the script the browser sends the form itself, as it always did.

## How fast, and the limit

Measured over HTTP on a development machine (22 CPU threads, 8 PHP workers
as in production), 60 cars with a score, a prova whose every save changes
every car's points. "Before" is `develop` at bec5133, same machine and
script.

| | Before | Now |
|---|---|---|
| One judge at a time, median / slowest | 265 / 334 ms | 36 / 56 ms |
| 40 judges at the same instant, median / slowest | 2145 / 4460 ms | 459 / 917 ms |
| 40 clients saving without a pause | 12 saves/s | 45 saves/s |

**The limit is about 45 saves per second** on that machine, set by the 8 PHP
workers. A slower server has a lower one; measure there before counting on
it. Above it saves are not lost: they wait for a free worker.

## Tests

In `baja-php/tests/Prova/Db/` (suite `prova-db`), against a made-up event:

| File | What |
|---|---|
| `JudgeSavesTest` | What one save does. Written before the code was moved, to show that nothing else changed |
| `JudgeConflictsTest` | Two people on one car, every combination |
| `ConcurrentSavesTest` | Real requests in parallel: 40 judges, two on one car, 20 rolling entries, two provas feeding a third |
| `InterruptedRecalculationTest` | A process killed half way, the minute check, giving up after 10 s |
| `RecalculationNoticesTest` | Notifications after the points; "truncate" of the spreadsheet |

Whether two requests really meet is luck. For more rounds:

```
docker compose exec -e BAJA_TEST_DB=1 -e BAJA_TEST_ROUNDS=30 baja-app \
    vendor/bin/phpunit --testsuite prova-db --filter ConcurrentSavesTest
```

The page script: `node --test baja-php/tests/js/salvar-nota.test.js`.

## Runbook

**The migration comes before the code.** The checkout is mounted in the
containers, so `git pull` puts new code to work at once, and the new code
cannot read a score without the new column. The old code works with it. So
step 2 fetches only the migration's file.

Do it when no judge is saving. All commands from `baja-infra/`. On
**staging** `COMPOSE_FILE` is in `.env`: leave the `-f` options out
([why](dev-workflow.md#the-env-on-staging)). In **production**:

```
alias dc='docker compose -f docker-compose.yml -f docker-compose.prod.yml'
```

and on staging `alias dc='docker compose'`. `BRANCH` is the branch that
server follows, for example `BRANCH=master`.

**1. Back up.** Production: `./scripts/backup-run.sh`
([docs](backup-restore.md)). Expected: exit status 0. Note the current
version, to go back to:

```
git rev-parse HEAD
```

**2. Migrate, with the old code still running.**

```
M=baja-php/generated-migrations/PropelMigration_1798800000.php
git fetch origin
git show "origin/$BRANCH:$M" > "../$M"
dc exec baja-app sh -c './propel migration:status --connection="resultados=mysql:host=$PHPBB_DB_HOST;dbname=baja_resultados;user=$PHPBB_DB_USER;password=$PHPBB_DB_PASS"'
```

Expected: `PropelMigration_1798800000` in the list of those that "need to be
executed". **If the list has others, stop** and find out why they were never
applied. Then:

```
dc exec baja-app sh -c './propel migration:migrate --connection="resultados=mysql:host=$PHPBB_DB_HOST;dbname=baja_resultados;user=$PHPBB_DB_USER;password=$PHPBB_DB_PASS"'
```

Expected, at the end:

```
Executing migration PropelMigration_1798800000 up
input.versao, recalculo and nota_apagada: judges saving at the same time (BAJAAPP-136)
3 of 3 SQL statements executed successfully on datasource "resultados"
Migration complete. No further migration to execute.
```

If it fails or seems to hang, some query is using `input`: nothing is broken,
the old code goes on. Try again when it is quiet.

**3. The new code.**

```
rm "../$M"
git pull
dc exec -T baja-app php scripts/notas-recalculo.php; echo "exit $?"
```

Expected: `exit 0` and nothing else.

**4. The check, once a minute.** In production, in root's crontab
(`sudo crontab -e`):

```
* * * * * cd /srv/baja/baja-sae-brasil-online/baja-infra && docker compose -f docker-compose.yml -f docker-compose.prod.yml exec -T baja-app php scripts/notas-recalculo.php >> /var/log/baja-notas.log 2>&1
```

On staging the same without the two `-f` options, and with the path of its
checkout. In the deploy user's crontab instead of root's, create the log
first, because that user cannot create files in `/var/log`, and cron would
not start the script:

```
sudo install -o "$USER" -g "$USER" -m 640 /dev/null /var/log/baja-notas.log
```

After two minutes, `ls -l /var/log/baja-notas.log`. Expected: the file
exists and is empty. It only gets a line when there was something to finish:

```
2026-12-26 19:26:15 26BR/ACE: um recálculo não tinha terminado; foi feito agora
```

**5. Try it**, in an event that is not running, with an invented score:

| Do | Expected |
|---|---|
| Open a car in two tabs, save in the first, then a different value in the second | The second is refused, with both values, your user name and the time |
| Press Salvar again in the second | Saved |
| Open the list of a rolling prova | No "Editar" column |
| "Refresh Pontos" in the prova's configuration | Comes back to the same page; the points do not change |

Then delete the invented score.

**Going back.** The old code works with the new tables, so only the code
goes back:

```
dc exec -T baja-app php scripts/notas-recalculo.php    # finish what is pending
git checkout THE_VERSION_OF_STEP_1
```

and take the line out of the crontab. Leave the database as it is. Only if
the tables must go too, and after the old code is back, run
`migration:down` with the migration's file in place, as in step 2. It
undoes the last migration applied, so check with `migration:status` that it
is this one. It loses the version numbers and the pending marks, never a score.
