# The official result of an event

When an event ends, its result is worked out from the scores and the formulas
each time somebody opens it. A new version of the code, or of PHP, can then
change the result of an event of years ago. So the result is saved (BAJAAPP-160).

**It is saved when somebody ends the event** on the screen "Finalizar evento"
([evento.md](evento.md#depois-do-fim)). A command loads the events that ended
before that, and another one checks. The public reads the
saved result when [the switch](#what-the-public-reads) is on.

## What is saved

A **version** is the whole result of an event: every table, every bracket, the
winners of every awards list and every lap-counted race, on the menu or not. The
first one is saved when the event ends, and each confirmed correction adds
another. The highest number is in force, and an older one never changes.

| Table | One row for each |
|---|---|
| `resultado_oficial` | version: who, when, why, with which code |
| `resultado_oficial_item` | table, bracket, awards list or race of a version: its text |
| `resultado_oficial_linha` | car in a table: position and value. Made from the texts, to find every placing of a car without opening them. **Only the highest version of an event counts** |

`schema.xml` explains each column.

- **A text is what the public results API answers**, as JSON: the raw values and
  the shown ones, for an event that has ended, so what "Spoilers" hides is in
  it. A race is what the lap counting's feed says, without the server's time.
  That time is added when it is read.
- **An awards list also says which of its columns are plain text**
  (`plain_text`, in each category): what a team registered, such as its name.
  `Reader::awards` gives those cells back as `Baja\Premiacao\PlainText`, so the
  page escapes them. The other cells may hold HTML from the formulas.
- **Not saved:** the event's details, its menu, its cars and its configs.
- **An event that has a version cannot be deleted** in the database.
  `Baja\Evento\EventDeletion` deletes the versions first: that is a test event
  on its page, or `scripts/apagar-evento.php`.

## The format of a text

Each text says the number of its format. Today there is one, 1. **A saved text is
never rewritten**, so every format ever used must open, in ten years too:

- To change what a text says, add a format: the next number in `Item::FORMAT`,
  how to open it in `Reader`, and its samples in
  `baja-php/tests/Unit/ResultadoOficial/formats/`.
- When the API gets a field that old texts do not have, `Reader` fills it in.
- Never remove a format or change its samples. If the test of the samples fails,
  the results of past years would change: the code is what is wrong.

## How it is saved

`Baja\ResultadoOficial`: `FrozenView` runs the work, `Picture` builds the items,
`OfficialResults` saves them.

```php
FrozenView::of(function () use ($eventId, ...) {
    $picture = Picture::of($eventId);
    OfficialResults::forApp()->add($eventId, VersionKind::Finished, $user, 'calculado', $picture->items, $nowMs);
});
```

- **Everything is read as it was at one instant**, and judges go on saving
  meanwhile. It works because MySQL shows a transaction the data of its first
  read, and because what PHP already had in memory is forgotten first.
- **A race is not in the database** but in Redis, with a copy in a file. If both
  are lost, `Picture::$lostRaces` says which, and the race is not in `$items`.
  Opening its review page counts it again.
- All of a version is saved, or none of it.

`Finishing\Finishing` does it when an event ends, in the transaction that ends
it. It works the result out while judges go on saving, then takes the event's row,
which waits for whoever is saving and lets nobody else start. If a row of the
event is not what it was (`EventDigest`), or the race changed, it undoes
everything and starts again.

**Which code made it.** `codigo_versao` is the commit the server runs. The
servers get the code with `git pull`, and git writes each one in `.git/logs/HEAD`.
That folder is mounted in `baja-app`, read-only, outside the web root and never in
nginx (`docker-compose.prod.yml`, `CODE_LOG_DIR`). A server without it, such as a
development machine, saves the result without the version, and the screen warns.

## What the public reads

`RESULTADO_OFICIAL`, in `baja-infra/.env`: `calculado` (also when empty or
mistyped) works out ended events as always, and `oficial` reads what was saved.
`SavedResult` is the one place that decides, for each request. Saved, when:

1. the switch is on,
2. the event has ended,
3. and its version in force has that table, bracket, awards list or race.

- **Read by**: `resultado.php`, `torneio.php` and `corrida.php` of the API, and so
  the app; `contagem_feed.php`; the awards page and its PDF. In a saved race the
  lap count in Redis is not needed.
- **An event that was opened again is calculated**, with "Spoilers" as in any
  running event. The saved text has everything that they hide.
- **A table that was not saved is calculated**, with `"official": null`.
- **A text that does not open is an error**, and the log says which one. Never
  another number.
- **Whoever saves or checks a result calculates it**: `Picture` calls the
  endpoints' `forEvento()`, below the switch. Only `handle()`, which answers a
  request, asks `SavedResult`.

**"Corrigido em"** (`Correction`) is on a table, a bracket or a race where what the
public reads is not what the version before said, with the date of the last
version that changed it. Going back to an older result is a correction too. Times,
such as when a prova last changed, do not count. An event with one version opens
one text; with more, two texts are opened only where their fingerprints differ.

## Checking

From `baja-infra/`. It only reads, and the database refuses its writes:

```
docker compose exec baja-app php scripts/resultado-oficial.php --check
```

`--events 25BR,26BR` checks only these. For each event that has a version:

| It says | It means |
|---|---|
| `ALTERED` | A saved version is not as it was saved. Each text has a fingerprint, and each version has one of all of it and of the version before. Somebody with the whole database could work them out again |
| `The event, or how its tables are made, changed` | With the points as stored, the result is not the saved one: a score, a config or a name was changed since, or the code builds the tables in another way |
| `Another calculation gives something else` | The stored points are the saved ones, but the formulas do not give them any more. Correcting one car would change the others too |
| `Could not be checked to the end` | A formula ended PHP, or something else failed. What was found before is listed |

Each difference has its kind, and only the first is an error:

- `result`: a number, a position, a winner, or a car or table more or less.
- `empty or 0`: nothing in place of 0, or 0 in place of nothing. Old PHP gave 0
  where PHP 8 gives nothing.
- `text`: a name, a header, or how a value is drawn.

It says which formula engine it calculates with, and, for an event that differs,
which one the saved result came from. The differences there already were when an
old event was loaded are kept with its version: the check only counts them.

`--public`, in place of `--check`, makes every public answer of those events in
both ways and compares them as text: tables, brackets, the race and its feeds, the
awards page and its PDF. What was kept as known when the event was saved is listed
apart. `NOT SAVED` is what the event has and its version does not. The exit code is
0 when nothing new differs.

At the end `--check` lists the finished events with results and no version. They are
not an error.

The exit code is 0 when no number or position differs, 1 when something needs
looking at, 2 when it could not run.

**In the development database** two events differ when all is saved and checked:
the points of 23BR's APR are not what is typed for cars 14 and 15, and a formula
of 24NE's SUS fails in PHP 8. Both were corrected in production on 30/12/2026.
Here they stay: `SeedEventsTest` uses them to prove that the check finds a real
difference.

## The old events

Events that ended before the app saved results are loaded once, with what v6.1
showed: `scripts/resultado-oficial-carregar.php` reads **the record of v6.1**, a
folder made on production by a runbook of its own. **The record is production
data: it never enters the repository.** The tests make an invented one from the
development database (`tests/Support/MadeUpRecord.php`).

- **It reads every text of the record before writing.** If one is missing, or
  does not open in format 1, it stops, names it, and loads nothing.
- **It compares each event twice**, record against app:
  - *with the stored points*, which is what the public sees now. If a number or a
    position differs, the event is **not loaded**: either it was changed after the
    record, or the new code shows it in another way. `--accept 23BR` loads it with
    what the record shows.
  - *with a new calculation*. A difference here is listed and does not stop it.
    It is what the saved result protects from.
- **An event that has an official result is left alone**, so it can run again.
- **It says which formula engine each side used.** The record was made with
  `eval`, and the app now uses `safe`. Run the trial a second time with
  `-e FORMULA_ENGINE=eval`: a difference that goes away comes from the engine.

What is saved is the record's text. v6.1 did not say everything that format 1
has, and this comes from the app: the state of the prova, whether an awards list
is published and when it changed, and the car of each winner where the list does
not show it. **A race comes from the app**, once it says the same as the record,
also with `--accept`: the record has the public answer, and not the feed.

**Which columns of an awards list are plain text** is not in the record either.
Its tables say it, with the rule of `Premiacao\Resolver`: a column whose `kind`
in the table is `team`, under any header; and Equipe, Escola and UF when the
table has no column of that name, or the list was typed by hand. The others stay
HTML, as v6.1 drew them. An awards list whose table is not in the record is not
loaded, because nothing says it.

## Runbook: loading the old events

After [the tables and the new code](#runbook) are on the server, and with the
newest record of v6.1. Same `dc`, from `baja-infra/`. No event changes, and the
public sees no difference.

**1. Back up**, as in [that runbook](notas.md#runbook-1-saving-and-recalculating)'s
step 1.

**2. Put the record in the container.** `R` is its folder, for example
`R=/home/baja/registro-v6.1/2026-12-30`:

```
dc exec baja-app rm -rf /tmp/registro
dc cp "$R" baja-app:/tmp/registro
```

**3. The trial.** It saves nothing:

```
dc exec -T baja-app php scripts/resultado-oficial-carregar.php --record /tmp/registro > "$R-trial.txt"; echo "code $?"
head -2 "$R-trial.txt"; tail -8 "$R-trial.txt"
```

Expected: `A TRIAL: nothing is saved`, the two engines, and `code 0`, with every
finished event with results under `Would be loaded`.

| Code | What to do |
|---|---|
| 1 | Some are under `NOT LOADED`. The file says why. Decide each one before going on: correct the event, or `--accept` it |
| 2 | It stopped. The message names the text of the record. Nothing was done |

Read what is under `A new calculation would give` too. It does not stop the
loading, but correcting one of those events later changes those values.

**4. Load:**

```
dc exec -T baja-app php scripts/resultado-oficial-carregar.php --record /tmp/registro --apply | tail -8
```

Expected: the same events, now under `Loaded now`.

**5. Check, and clean up:**

```
dc exec -T baja-app php scripts/resultado-oficial.php --check | tail -4
dc exec baja-app rm -rf /tmp/registro
```

Expected: `0 of them to look at`.

**Going back.** With [the switch](#what-the-public-reads) off, nothing reads the saved
results. To load an event again,
delete its version first, in the database: `DELETE FROM resultado_oficial WHERE
evento_id = '23BR' AND tipo = 'carga'`.

## Runbook: the screen "Finalizar evento"

After [the tables](#runbook). There is no migration. Same `dc` and `BRANCH`, from
`baja-infra/`, on staging and on production. Not during an event: step 2 stops the
app for some seconds.

**1. The new code**, with `git pull`, and the app's new web version, as in any
release.

**2. Make the app's container again, once**, for it to get the new folder:

```
dc up -d baja-app
dc restart nginx
```

**3. Check** that it knows its version. Both lines must be the same:

```
dc exec baja-app php -r 'require "vendor/autoload.php"; echo Baja\ResultadoOficial\CodeVersion::current(), "\n";'
git rev-parse HEAD
```

If the first one is empty, the screen still works and warns. The container was not
made again, or the folder is missing: `dc exec baja-app ls -l /run/baja-code`.

**Going back.** Only the code goes back. The results that were saved stay.

## Runbook: the public reads the saved results

After the old events are loaded, on staging first. Same `dc`, from `baja-infra/`.
The release itself changes nothing for the public but the API's new field,
`official`. **Before that release, check the programs that read the API and refuse
fields they do not know**, BajaOvrLay first.

**1. Compare.** It only reads:

```
dc exec -T baja-app php scripts/resultado-oficial.php --public > public.txt; echo "code $?"
tail -4 public.txt
```

Expected: `code 0`, and `0 of them to look at`. With code 1, read each event under
`LOOK AT IT`: `saved -> calculated` is what the public would read from now on, and
what it reads today.

**2. Turn it on:** `RESULTADO_OFICIAL=oficial` in `.env`, and

```
dc up -d baja-app
dc restart nginx
```

**3. Check**, five minutes later, when the copies that browsers and Cloudflare keep
are gone. `official` must not be null:

```
curl -s 'https://api.<domain>/resultados/resultado.php?evt=26BR&id=26BR_GER' | grep -o '"official":.*'
```

**Going back:** the line empty, and step 2's commands again.

## Runbook

Same `dc` and `BRANCH` as in [notas.md](notas.md#runbook-1-saving-and-recalculating),
all commands from `baja-infra/`. It needs [the event's](evento.md) migrations
first.

**The migration comes before the code**, because deleting an event needs the new
tables.

**1. Back up**, and note the version to go back to, as in that runbook's step 1.

**2. Migrate**, with the old code still running: the commands of that runbook's
step 2, with this file:

```
M=baja-php/generated-migrations/PropelMigration_1799800000.php
```

Expected from `migration:status`: `PropelMigration_1799800000`, and only it, in
the list of those that "need to be executed". From `migration:migrate`:

```
Executing migration PropelMigration_1799800000 up
resultado_oficial, _item, _linha: the saved results of ended events (BAJAAPP-160)
3 of 3 SQL statements executed successfully on datasource "resultados"
```

**3. The new code:** `rm "../$M"`, then `git pull`.

**4. Check:**

```
dc exec baja-app php scripts/resultado-oficial.php --check
```

Expected: `0 with an official result, 0 of them to look at.`, and the list of the
finished events with results.

**Going back.** Only the code goes back. The old code does not know the tables,
so leave them. While they are empty, nothing else is needed.

## Tests

| What | Where |
|---|---|
| Every event of the development database: what is saved is what the API answers | `baja-php/tests/ResultadoOficial/Db/SeedEventsTest.php` |
| What the check finds and what it does not count, altered versions, the instant, saving, deleting | `baja-php/tests/ResultadoOficial/Db/OneEventTest.php` |
| Ending an event: what stops it, what warns, a judge who saves at that moment, two people at once, a failure, reopening | `baja-php/tests/ResultadoOficial/Db/FinishingTest.php`, and with a race `FinishingRaceTest.php` |
| The screen | `baja-web/tests/browser/finalizar.spec.ts` |
| What the public reads, "corrigido em", an event opened again, `--public` | `baja-php/tests/ResultadoOficial/Db/PublicReadingTest.php`, with a race `RaceTest.php`; `baja-php/tests/Unit/ResultadoOficial/CorrectionTest.php` |
| The version of the code | `baja-php/tests/Unit/ResultadoOficial/CodeVersionTest.php`, and the folder `baja-infra/tests/listen-modes` |
| A lap-counted race | `baja-php/tests/ResultadoOficial/Db/RaceTest.php` |
| Loading the old events, what stops it, running it twice | `baja-php/tests/ResultadoOficial/Db/LoadingTest.php`, `baja-php/tests/Unit/ResultadoOficial/LoadingTest.php` |
| The migration, there and back | `baja-php/tests/ResultadoOficial/Db/OfficialResultMigrationTest.php` |
| Every format still opens | `baja-php/tests/Unit/ResultadoOficial/FormatsTest.php` |
| What counts as a difference | `baja-php/tests/Unit/ResultadoOficial/ComparisonTest.php` |
