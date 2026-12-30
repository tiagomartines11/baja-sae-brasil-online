# Schools and permanent teams (BAJAAPP-13)

The table `equipe` has one row for each car in each event, with its name and
school typed again every year. The registry says which of those rows are the same
team coming back. The rules are in
[`baja-php/src/Baja/Equipes/`](../baja-php/src/Baja/Equipes/).

- [The words](#the-words)
- [The rules](#the-rules)
- [The cars of an event](#the-cars-of-an-event)
- [The public pages](#the-public-pages)
- [Who may change what](#who-may-change-what)
- [The screens](#the-screens)
- [The tables](#the-tables)
- [The import](#the-import)
- [Tests](#tests)
- [Runbook](#runbook)

## The words

| On the screens | In the code | What it is |
|---|---|---|
| Escola | `instituicao`, school | Shared by all programs. Has at least one campus |
| Campus | `campus` | Where the team is. Shown only when its school has more than one |
| Equipe | `equipe_permanente`, team | Comes back year after year. Of one campus and one program |
| Carro | a row of `equipe`, car | One appearance in one event. A team may bring several |

"Program" here is always one at the top: BAJA, FORMULA, AERO. A regional event
belongs to the program above it, and so do its teams.

## The rules

- **The registry changes no event.** Linking a car, or renaming a team or a
  school, changes no result, no score, and no name of a past or running event.
- **A car needs no team.** Without one, everything works as before.
- **A car is linked to a team of its own event's program.** An event with linked
  cars can't be moved to another top program, nor its program put under another:
  the page says how many cars are linked.
- **Names are unique without looking at accents and capitals**: "Itajuba" and
  "ITAJUBÁ" are the same. For a school among all, for a campus in its school, for
  a team in its campus and program.
- **Nothing in use is deleted.** A school with teams, or a team with cars, is made
  inactive ("Ativa"). It then stays in the lists, marked.
- **A site or a social network** starts with `https://` or `http://`.
- **Letters**: the table `equipe` is in latin1, and a car will take its name from
  here. A name with a letter it can't keep is refused, and the message shows the
  letter. Nothing is replaced silently.
- **Two people at once**: a save says which version it started from. If somebody
  saved meanwhile nothing is stored, and the form shows who it was and what is
  different. Saving again then goes over it.
- **History**: every change writes who, when, before and after in
  `equipe_historico`, in the same transaction.

## The cars of an event

The rules are in [`Cars.php`](../baja-php/src/Baja/Equipes/Cars.php), and what a
new car starts with in [`EventCars.php`](../baja-php/src/Baja/Equipes/EventCars.php).

- **Choosing the team fills in the rest** from its last event: names, school,
  city, state and number. Everything can be changed, and what the person already
  typed stays. If the team had two cars, the first whose number is free is taken.
- **The state** comes from the team's campus: `EX` for one abroad. Many old cars
  have a region there ("S", "SE"), which is not repeated.
- **The number** goes from 1 to 999, is of one car only, and never changes: the
  scores are kept by it.
- **Many at once** (up to 200) come from another event. Every number and conflict
  is shown first. All are added, or none.
- **A car that has something in the event can't be deleted**, by anybody: scores,
  matches of a tournament, a number in a queue, or laps. The screen lists them and
  offers "Marcar ausente". The empty entries that a calculated prova makes for
  every car are not scores: they go with the car, and that prova is recalculated.
- **Disqualifying** recalculates nothing by itself.
- **After the event ends nothing of a car changes**, and none is added or deleted.
  Only its link to a team still changes: it changes no result. Old lines of the
  history keep the reason that used to be asked.
- **An event the public doesn't see** is offered as a start only to who manages
  its cars.
- **An old value that would be refused today** may stay, until somebody changes
  that field.

## The public pages

Anybody can open them, on `app.<domain>` and on Fórmula's site:

| Address | What |
|---|---|
| `/equipes` | the teams of this site's program, with a search and filters by state and school |
| `/equipe?id=12` | one team, and every event it was in, the latest first, with a link from each car to its results |

On Baja's app, "Equipes" is the last link of the menu button's panel. Fórmula's
site gets it (`menuLinks` in `baja-web/src/lib/sites/formula.ts`) when its teams
are registered. In the results, the page of a car has "Todos os eventos desta
equipe". The rules are in [`PublicTeams.php`](../baja-php/src/Baja/Equipes/PublicTeams.php):

- **Only the site's own teams.** Another program's team doesn't exist there.
- **Only events everybody sees**: those of the results' menu. A hidden event, or
  one of the type "Outro", is not shown nor counted.
- **A car marked as absent was not there**: not shown nor counted.
- **A team without any such car has no page**, so a team registered for an event
  that is still hidden doesn't give it away. An inactive team keeps its page.
- **A car has the name it had in the event**, never the registry's.
- **No placings.** They will come with the official results (BAJAAPP-160).

The pages ask once, and don't ask again by themselves. Cloudflare keeps the
answers for five minutes ([results-api.md](results-api.md#the-permanent-teams)),
so a change in the registry takes up to that long to show, and as long again in a
browser that has just asked.

## Who may change what

The permission is `equipe_permanente.manage`, asked at the program. The roles
`program_manager` and `platform_admin` have it ([rbac.md](rbac.md)).

| To | You must manage the teams of |
|---|---|
| see the registry, create a school, add a campus | the program |
| create, change or delete a team; link a car | its program |
| change, make inactive or delete a school | every program with a team in it |
| change, make inactive or delete a campus | every program with a team in it |

A car's data inside an event, and the team it is linked to from there, take
`equipe.manage` on that event (`event_manager` has it). Who has only that chooses
among the teams that exist. For a new one, they add the car without a team, and
who manages the program links it later. The screen says so.

## The screens

| Address, on `app.<domain>` | What |
|---|---|
| `/gestao/equipes?prog=BAJA` | the program's teams |
| `/gestao/equipes?prog=BAJA&ver=escolas` | the schools |
| `/gestao/equipes?prog=BAJA&ver=carros` | the cars without a team, to give them one |
| `/gestao/equipes?prog=BAJA&escola=12` | a school and its campuses |
| `/gestao/equipe?prog=BAJA&id=12` | a team: its cars, its data, its history |
| `/gestao/carros?evt=26BR` | the cars of an event, and who is present |
| `/gestao/carros?evt=26BR&carro=12` | one car: its data, deleting it, its history |
| `/gestao/carros?evt=26BR&carro=novo` | one more car |
| `/gestao/carros?evt=26BR&ver=varios` | many more, from another event |

Início opens them for who may: "Equipes permanentes e escolas", and "Carros do
evento". The old `admin_equipes.php` and `equipe.php` lead to the last four.

A car that gets another team keeps its row, saying where it went, until the page
is opened again: nothing moves under a finger. The lists show the first 100 rows
and a button for the rest; the search looks at all of them.

## The tables

`schema.xml` explains each column.

| Table | What |
|---|---|
| `instituicao`, `campus`, `equipe_permanente` | see [the words](#the-words) |
| `equipe.equipe_permanente_id` | the car's team, or null |
| `equipe_historico` | who changed what. It has no foreign keys, so it outlives what was deleted |

## The import

`baja-php/scripts/importar-equipes.php` reads one CSV file, with one line for each
car: UTF-8, separated by commas, and this first line exactly:

```
evento,carro,nome_do_carro,equipe_chave,equipe,equipe_curto,escola,escola_curto,sigla,campus,campus_curto,cidade,estado,pais
```

| Column | What |
|---|---|
| `evento`, `carro` | the event's code and the car's number: `26BR`, `12` |
| `nome_do_carro` | its name in the database, exactly. It proves that the line is about that car |
| `equipe_chave` | any word that is the same for all the cars of one team, and different for each program. **Empty: a test car**, counted and left without a team |
| `equipe`, `equipe_curto` | the team's name and short name |
| `escola`, `escola_curto`, `sigla` | the school's name (up to 100 letters), short name and initials |
| `campus`, `campus_curto` | the campus. Without a name of its own, repeat the city |
| `cidade`, `estado`, `pais` | the campus's: `Itajubá`, `MG`, `BR` |

What may be empty in a car with a team: `equipe_curto`, `escola_curto`, `sigla`,
`campus_curto`.

**It only adds.** It never renames, moves or unlinks, and what a person did on the
screens wins over the list.

| When | It |
|---|---|
| the list contradicts itself, or a name is there in two spellings | writes nothing, and says each line |
| the car's name is not the database's | reports the car and leaves it alone |
| the database doesn't have the car or the event | reports it |
| somebody moved the car, or took its team away | reports it and leaves it alone |
| a team would get no car | doesn't create it, and says so |
| two names look alike ("Baja Quati", "Baja Quatí 2") | points them out. A person decides |

It writes all or nothing. A second run changes nothing. **The list has real data
and never goes into the repository.** The tests use invented schools.

## Tests

| What | Where |
|---|---|
| Fields, names that are the same, what an import would do; no database | `baja-php/tests/Unit/Equipes/` |
| The rules, who may do what, the API, the import twice, every result before and after, the migrations there and back | `baja-php/tests/Equipes/Db/`, `--testsuite equipes-db` |
| What the screens decide | `registry.spec.ts`, `cars.spec.ts` and `publicTeams.spec.ts`, in `baja-web/src/lib/screens/equipes/`, `carros/` and `equipes-publicas/` |
| The screens, on a phone and a computer | `equipes.spec.ts`, `carros.spec.ts` and, on both sites, `equipes-publicas.spec.ts`, in `baja-web/tests/browser/` |

## Runbook

### The public pages

No migration, and nothing to change at Cloudflare: only new code, after the one
[below](#the-registry-and-the-import). Note the version to go back to, and keep
the image, as in its step 1. Then do its step 3 without the `rm`. Check, without
a login:

1. This prints how many teams there are, and with `FORMULA_RESULTS_DOMAIN` in
   place of `app.<domain>`, Fórmula's:
   ```
   curl -s https://app.<domain>/api/resultados/equipespermanentes.php | grep -o '"last_year"' | wc -l
   ```
   Expected: the program's teams with a car in a public event. `0` before the
   list is imported.
2. `https://app.<domain>/equipes` lists them. One opens, and a car of it leads to
   its results.
3. From there, "Todos os eventos desta equipe" leads back.
4. The results of the last event are as before.

Going back is the code only, as in [Going back](#going-back). It loses nothing:
these pages write nothing.

### The cars of an event

No migration: only new code, after the one [below](#the-registry-and-the-import).
Note the version to go back to, and keep the image, as in its step 1. Then do its
step 3 without the `rm`. Check, as who manages an event:

1. Início has "Carros do evento", with the event's cars.
2. `juiz/admin_equipes.php?EVT=26BR`, with that event's code, leads to the same page.
3. A car with scores shows "Este carro não pode ser apagado".
4. The results of the last event are as before.

Going back is the code only, as in [Going back](#going-back). It loses nothing:
the old pages read and write the same cars.

### The registry and the import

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

The migrations only add, and the old code works on the new tables. Do it when no
event is running: `equipe` is locked for a moment.

**1. Back up.** Production: `./scripts/backup-run.sh`
([docs](backup-restore.md)). Expected: exit status 0. Note the version to go back
to, and keep the app's image:

```
git rev-parse HEAD
docker image tag baja-web:latest baja-web:previous
```

**2. Migrate, with the old code still running.**

```
M=baja-php/generated-migrations
git fetch origin
git show "origin/$BRANCH:$M/PropelMigration_1799600000.php" > "../$M/PropelMigration_1799600000.php"
git show "origin/$BRANCH:$M/PropelMigration_1799600100.php" > "../$M/PropelMigration_1799600100.php"
dc exec baja-app sh -c './propel migration:status --connection="resultados=mysql:host=$PHPBB_DB_HOST;dbname=baja_resultados;user=$PHPBB_DB_USER;password=$PHPBB_DB_PASS"'
```

Expected:

```
2 migrations need to be executed:
   PropelMigration_1799600000 
   PropelMigration_1799600100 
```

**If the list has others, stop** and find out why they were never applied. Then:

```
dc exec baja-app sh -c './propel migration:migrate --connection="resultados=mysql:host=$PHPBB_DB_HOST;dbname=baja_resultados;user=$PHPBB_DB_USER;password=$PHPBB_DB_PASS"'
```

Expected:

```
2 migrations to execute
Executing migration PropelMigration_1799600000 up
instituicao, campus, equipe_permanente, equipe_historico, equipe.equipe_permanente_id: permanent teams (BAJAAPP-13)
5 of 5 SQL statements executed successfully on datasource "resultados"
Executing migration PropelMigration_1799600100 up
equipe_permanente.manage for platform_admin and program_manager (BAJAAPP-13)
2 of 2 SQL statements executed successfully on datasource "resultados"
Migration complete. No further migration to execute.
```

**3. The new code.**

```
rm "../$M/PropelMigration_1799600000.php" "../$M/PropelMigration_1799600100.php"
git pull
dc build baja-web
dc up -d --no-deps baja-web
```

Expected: `git pull` ends without a conflict, and `dc ps baja-web` says `Up`.

**4. Check.** Log in as who manages the program. Início has "Equipes permanentes e
escolas"; it opens an empty list, and "Carros sem equipe" shows the cars.

**5. The list, first as a trial.** Keep the file outside the checkout, for example
in your home folder. It writes nothing:

```
dc exec -T baja-app php scripts/importar-equipes.php < ~/lista.csv; echo "exit $?"
```

Expected: it starts with `Trial: nothing is written.`, and ends like this, with
the list's own numbers:

```
8 lines read: 0 cars already linked, 1 test car without a team.
Would write: 2 schools, 3 campuses, 3 teams, 4 links.
exit 0
```

Read every section. `exit 1` and `The list has problems` say which lines to
correct. Look at "Look alike" with care: two teams that are one are easier to join
in the list than later.

**6. Import**, when the trial is right:

```
dc exec -T baja-app php scripts/importar-equipes.php --apply < ~/lista.csv; echo "exit $?"
```

Expected: the same, with `Importing.` at the start and `Written:` at the end, with
the trial's numbers. Run it once more. Expected now:

```
Nothing to change.
exit 0
```

Compare with the database, then delete the file from the server:

```
sql "SELECT COUNT(*) AS cars, COUNT(equipe_permanente_id) AS with_team FROM equipe"
rm ~/lista.csv
```

Expected: `with_team` is the number of links of step 6.

**7. The results are the same.** Open the results of one finished event and of the
last one. Expected: as before.

### Going back

**The code only** is enough, and loses nothing: the old code doesn't look at the
new tables.

```
git checkout THE_VERSION_OF_STEP_1
docker image tag baja-web:previous baja-web:latest
dc up -d --no-deps --force-recreate baja-web
```

**The tables too** deletes every school, team, link and their history. The cars
stay as they are. First the code, as above. Then put the two migration files in
place, as in step 2, and run `migration:status` as there. Expected: nothing to
execute. `migration:down` undoes the last one applied: if a later migration than
`1799600100` was applied since, **stop**. Run it **twice**:

```
dc exec baja-app sh -c './propel migration:down --connection="resultados=mysql:host=$PHPBB_DB_HOST;dbname=baja_resultados;user=$PHPBB_DB_USER;password=$PHPBB_DB_PASS"'
```

Expected, the first time and the second:

```
Executing migration PropelMigration_1799600100 down
2 of 2 SQL statements executed successfully on datasource "resultados"
```

```
Executing migration PropelMigration_1799600000 down
5 of 5 SQL statements executed successfully on datasource "resultados"
```

**A wrong list was imported**, and nobody has worked on the screens yet: run
`migration:down` twice as above, without going back in the code, then step 2's
`migration:migrate`. The registry is empty again. Between the two its screens
don't open; the rest of the site works.
