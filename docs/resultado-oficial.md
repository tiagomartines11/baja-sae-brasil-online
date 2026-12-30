# The official result of an event

When an event ends, its result is worked out from the scores and the formulas
each time somebody opens it. A new version of the code, or of PHP, can then
change the result of an event of years ago. So the result is saved (BAJAAPP-160).

**Today nothing in the app saves one, and the public sees no difference.** There
are the tables, the code that saves and reads, and a command that checks. What
comes next: loading the events that already ended, then saving when an event
ends, and only then showing the saved result.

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

At the end it lists the finished events with results and no version. They are
not an error.

The exit code is 0 when no number or position differs, 1 when something needs
looking at, 2 when it could not run.

**In the development database** two events differ when all is saved and checked:
the points of 23BR's APR are not what is typed for cars 14 and 15, and a formula
of 24NE's SUS fails in PHP 8. Both were corrected in production on 30/12/2026.
Here they stay: `SeedEventsTest` uses them to prove that the check finds a real
difference.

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
| A lap-counted race | `baja-php/tests/ResultadoOficial/Db/RaceTest.php` |
| The migration, there and back | `baja-php/tests/ResultadoOficial/Db/OfficialResultMigrationTest.php` |
| Every format still opens | `baja-php/tests/Unit/ResultadoOficial/FormatsTest.php` |
| What counts as a difference | `baja-php/tests/Unit/ResultadoOficial/ComparisonTest.php` |
