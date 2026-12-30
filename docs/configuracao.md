# Configuring an event: `/configurar`

An event has three kinds of config, each one a JSON text in the database:

| Config | Stored in | What it is |
|---|---|---|
| prova | `prova.params` | the fields the judges fill in, and the formulas of the points |
| resultado | `resultado.colunas` (and `inputs`, the provas it reads) | the columns and the ranking of a results page |
| menu | `evento.menu` | the menu of the results site |

The app's editor (`https://app.<domain>/configurar?evt=26BR`) shows the text
with numbered lines, a prova also as fields and formulas
([below](#the-prova-editor)), and a resultado also as columns
([below](#the-resultado-editor)). The old pages (`prova.php`, `resultado.php`, `evento.php`)
still work and stay as they were: they check less, and know nothing of versions
or of the history. They will be retired one by one.

The links of the event's page are edited in the same place, with a screen of
their own: [evento.md](evento.md).

What may be written in each config is explained on the help pages
(`ajuda_prova.php`, `ajuda_resultado.php`, `ajuda_menu.php`), which the editor
links to.

## The prova editor

Three views of ONE text (`baja-web/src/lib/screens/configurar/ProvaEditor.svelte`):

| View | For |
|---|---|
| Campos | what the judge fills in: fields, options, repeated groups, their order |
| Fórmulas | "1. Contas de cada carro" (`vars`), "2. Comparar os carros" (`min_max`), "3. Pontos" (`pontos`) |
| JSON | everything |

The text is the only thing that is kept. "Campos" and "Fórmulas" are drawn from
it, and each change there replaces its own piece of it (`provaModel.ts`), never
the whole. So what these two do not show stays as it was, and they say what that
is, with a link to its line: `type`, `posicoes`, the brackets, a name the
software does not know. A bracket opens in the JSON. While the JSON has a
mistake, or the same name twice, the other two are locked and say which line.
"Desfazer" works for all three.

### What is next to it

While somebody types, the app asks the server half a second after the last
letter (`check` with `preview`, [app-api.yaml](app-api.yaml)). One answer has:

- **Tela do juiz**: the form of the score screens themselves, with one car's
  score. Other numbers can be typed to try. Nothing there is saved.
- **Conta**: that car's formulas in the order they are worked out, with the
  numbers in the place of the names. It is the calculation of a judge's save,
  listened to (`Baja\Configuracao\CarSteps`), not a second one.
- **Problemas**: what a save would say.

With the largest prova of the seed (22BR_APD) an answer takes about 0.15 s.
What is being typed always runs in the safe engine, whichever the site uses
([formula-engine.md](formula-engine.md)).

### Help for writing a formula

- **Where it is wrong** is marked in the formula: the mistake in the writing, a
  name that does not exist (everywhere it is written), or the part that failed
  while it ran, such as a divisor that was zero. That last one is found by
  working the pieces of the formula out again, one by one, only after it failed
  (`Baja\Formula\FailedPart`).
- For a name that does not exist, the closest one is offered. With two just as
  close (`$T_7`, where there are `$T_1` to `$T_6`) none is.
- **What it gives**: for the chosen car, and over all of them, "38 carros: de 0
  a 30 · 2 sem valor · 1 com erro". Pressing "sem valor" or "com erro" shows one
  of those cars in "Conta"; pressing again, the next one.
- Two results get a note there, and stop nothing: **points below zero**, right
  for a penalty and wrong for the rest; and **points for a car without a value**.
  The second means that every value of "2. Comparar os carros" the formula reads
  is empty. To PHP an empty value is smaller than any time, so
  `$T <= $Tmin ? 100 : 0` gives 100 to a car that did not run; ask first, as in
  `$T > 0 && ...`.
- **`$`** opens the names that can be used there, with what each is and its
  value for the chosen car. Arrows, Enter or Tab to choose, Esc to close.
- **Fórmulas prontas**: nine common calculations. The person answers a few
  questions and gets a formula like any other; nothing remembers where it came
  from. In all of them, a car without a value, or with 9999, gets no points, and
  nothing is divided by zero.

### Changing a code or a name

Formulas, resultados and scores know a field by its code. So before one changes,
is removed or repeats fewer times, a window says which formulas and resultados
use it, and how many cars have a score in it (`Baja\Configuracao\NameUses`). The
formulas of the same prova can be changed together. **Resultados, brackets and
scores never are**: a score stays under the old code, and is seen again if the
code comes back.

## The resultado editor

Three views of one text too (`ResultadoEditor.svelte`, with what both editors
share in `EditorFrame.svelte` and `changes.svelte.ts`):

| View | For |
|---|---|
| Colunas | the columns in their order, each one's title, what it shows, its formulas, the value in bold, what it shows while there are spoilers |
| Classificação | the column that ranks (`pos`), the direction (`pos_order`), the tie-breaker (`tiebreak`), which cars appear (`filter`: only names it can use are offered, those the first prova works out, because of BAJAAPP-44) |
| JSON | everything |

It works as the prova's: each change replaces its own piece of the text
(`resultadoModel.ts`), and what is not shown stays, with a note and a link to its
line. Only in the JSON: `sort`, `size`, `hidden`, `val_api`, `authorized_users`,
and the brackets, which open there. "Desfazer" also undoes a ticked prova.

The buttons "Negrito", "Vermelho", "Cone"... write in the formula the few marks
the app draws (`resultados/displayText.ts`), and nothing remembers them:
`$T` becomes `'<b>' . $T . '</b>'`. "Colunas prontas" are four common columns:
position, number and team; the attempts with the best one in bold; points with
two decimals; a sum.

### Como fica no site

Below the three views, over the whole width: the results page's own table, with
the text that is being typed (`Baja\Configuracao\ResultadoPreview`). The rules
are the site's (`ResultsBuilder`), and nothing is stored. For the seed's 381
resultados with columns, it is cell by cell what the public API gives.

- **Spoilers:** the same rule as "what changes" below. Whoever the config does
  not name in `authorized_users` sees what the public sees.
- The list of names a formula can use says where each comes from, and never what
  a car has: that could be a result still hidden.
- **Two provas that give a car the same name:** the site reads them in the order
  of their codes, not in the order they were ticked, so the last code counts.
  The table and the list of names follow the site. "What changes" and the check
  of the formulas still use the ticked order; it only matters in that case.

### After the event ends

The three views are gone, as in the prova's editor: the page shows the text,
the provas it reads, what is wrong with it, the history and the backups, all of
it only to read ([evento.md](evento.md), "Depois do fim").

### Changing the title of a column

Formulas to its right, the ranking and the awards know a column by its title. So
before one changes or is removed, a window says who reads it. The formulas and
the ranking of the same resultado can be changed together. **An award never is**
(`Baja\Configuracao\AwardUses`): the window names it, and so does the review
before a save, because an award that asks for a title that is gone shows empty
cells and no error. The review also says when the ranking is worked out in
another way, which can change a podium. Of an award that is not published,
whoever may not manage the awards only learns that there is one.

## What a save does

`Baja\Configuracao\ConfigSaver` is the one way the app stores a config. In one
transaction, with the config's row locked:

1. The event has ended: nothing is stored ([evento.md](evento.md), "Depois do
   fim"). Its configs can still be read, compared and copied to another event.
2. It is what is stored already: nothing is stored.
3. Somebody changed it since it was opened: nothing is stored, and the person
   sees both texts. Nothing is ever put together by itself.
4. It has an error that the stored config does not have: nothing is stored.
5. Otherwise the version before goes to the backups, the new one is stored,
   the history gets a line, and the points are marked as outdated.

Then the points are worked out, exactly as after a judge's save
([notas.md](notas.md)): one recalculation at a time per prova, and what is
interrupted is finished by the check that runs every minute. A resultado's save
works out the provas that take a position from it (`posicoes`).

A prova is stored under the lock of its lap counting, because the settings of
the count (`contagem`) are in the same JSON. The editor refuses to change
those: they have a page of their own, which checks them against the race.

### The version

A mark of the name, the provas and the text (`StoredConfig::$version`). It is
worked out from what is stored, so ANY write changes it: the app's, an old
page's, the lap counting's, the brackets'. The editor sends back the one it was
opened with.

An old page does the opposite: it looks at nothing and overwrites. While both
exist, a save on an old page can erase one made in the app minutes before. The
history then says "mudou fora deste editor", and the version before is in the
history and in the backups.

### Errors and warnings

`Baja\Configuracao\ConfigValidator` finds both. An ERROR stops the save, unless
the stored config has the same one: an old mistake must not stop somebody who is
correcting another. A WARNING never stops anything.

| Errors | Warnings |
|---|---|
| the JSON cannot be read, or has the same name twice | a name the software does not know |
| a formula cannot be read | a variable that does not exist |
| two formulas need each other (a circle) | `max()` or `min()` of a list that may be empty |
| a field or repeated group is wrong; a code twice | a formula that fails for some cars |
| `posicoes` in a circle, or that gives a hidden ranking away | a ranking that ranks nobody |
| a name of a formula that is not a name | a column empty for every car |
| the lap counting's settings were changed | |

The formulas are read by the same engine that calculates them, and the warnings
come from the same check as `scripts/results-config-check.php`
([results-config-check.md](results-config-check.md)): each rule exists once.

### What changes in the results

Before a save the app shows which points and which lines of which resultados
would change (`Baja\Configuracao\WhatChanges`). It does in memory what the save
does in the database, the provas that depend on others by their positions
included, and stores nothing. With 60 cars it takes about 0.1 s.

It compares with what is PUBLISHED now. A prova that was last worked out by an
older version of the software can show differences the config did not cause:
they are what any recalculation of it would do. Nothing is shown of a result
that is hidden from that person (spoilers), nor of the points of a prova they
may not configure.

## The history

Table `config_historico`: one line for each save, creation, copy and return to
an older version made in the app, with who, when and the
config before and after. Nothing else writes in it. When the stored config is
not the one the last line left, the app says that it changed outside the editor.

Until BAJAAPP-160 a finished event could be changed by giving a reason. Those
lines keep it (`motivo`), and the app still shows it.

The lines go away with their event (`ON DELETE CASCADE`).

## Backups

The last five versions, and those somebody gave a name, in the columns the old
pages use (`params_backup`, `colunas_backup`) and in their format, so each side
shows the other's. The menu has none, but its history has every version.

## The order of the items

MySQL keeps the items of each `{ }` in an order of its own (shorter names
first). So a config opened again may have them in another order than it was
typed in. Since BAJAAPP-128 the order of the formulas changes nothing. While
somebody is typing, and after their save, the text stays as they typed it.

Everything else is kept to the letter: `2.0` stays `2.0`, and what the editor
does not know stays where it is.

## Who may do it

The same as on the old pages: `prova.configure` for a prova, `resultado.edit`
for a resultado, `evento.manage` for the menu. Creating a prova takes the
permission on the whole event. A copy also takes the permission where the
original is.

## Is every config fine?

```bash
docker compose exec baja-app php scripts/config-open-check.php
```

It only reads. It checks that every config of every event opens in the editor
and could be saved again as it is, and lists the errors already stored.

## What is only on the old pages

In the app a prova's `type`, its `posicoes`, a bracket and the settings of a
resultado listed [above](#the-resultado-editor) are changed in the JSON view. These are not in the app at all:

Deleting a prova or a resultado; cloning an event; creating and deleting
events; the event's own data (title, dates, status, spoilers...); "Refresh
Pontos" without a save; the settings of the lap counting; the brackets.

## Tests

| What | Where |
|---|---|
| reading JSON, the messages, the backups | `tests/Unit/Configuracao` |
| opening, saving, conflicts, history, permissions | `tests/Prova/Db/ConfigApiTest.php` |
| the preview is what the save does | `tests/Prova/Db/ConfigChangesTest.php` |
| every config of the seed is saved as it was | `tests/Prova/Db/ConfigSeedTest.php` |
| the screens, on a phone and a computer | `baja-web/tests/browser/configurar.spec.ts`, `configurar-prova.spec.ts` and `configurar-resultado.spec.ts` |
| "Conta" is what a judge's save gives; who may see it | `tests/Prova/Db/ProvaPreviewTest.php` |
| "Como fica no site" is what the site shows after a save; names, uses, awards; who may see it | `tests/Prova/Db/ResultadoPreviewTest.php` |
| the same for every resultado of the seed | `tests/Prova/Db/ResultadoPreviewSeedTest.php` |
| the part of a formula that failed | `tests/Unit/Formula/FailedPartTest.php` |
| what the ready-made formulas are worth | `tests/fixtures/ready-formulas.json`, read by `ReadyFormulasTest.php` and `readyFormulas.spec.ts`; the ready-made columns, the same way, in `ready-columns.json` |
| every prova of the seed opens, and each change touches only its own piece | `baja-web/src/lib/screens/configurar/provaSeed.spec.ts`, and `resultadoSeed.spec.ts` for the resultados |

## Runbook 1: the editor

It needs both runbooks of [notas.md](notas.md) done, and works the same way:
the same `dc` and `BRANCH`, all commands from `baja-infra/`, and **the migration
comes before the code**. With the code first, the editor answers with an error
until the table exists; the old pages do not use it. Admins may be working on
the old pages meanwhile.

**1. Back up**, and note the version to go back to, as in runbook 1, step 1.

**2. Migrate**, with the commands of runbook 1, step 2, and this file:

```
M=baja-php/generated-migrations/PropelMigration_1799000000.php
```

Expected from `migration:status`: `PropelMigration_1799000000`, and only it, in
the list of those that "need to be executed". From `migration:migrate`:

```
Executing migration PropelMigration_1799000000 up
config_historico: who changed each config, when and why (BAJAAPP-35)
1 of 1 SQL statements executed successfully on datasource "resultados"
Migration complete. No further migration to execute.
```

**3. The new code, and the app built from it.**

```
rm "../$M"
git pull
dc build baja-web && dc up -d baja-web
dc exec -T baja-app php scripts/config-open-check.php; echo "exit $?"
```

Expected: a list of errors that are in stored configs already, some of them
years old, which stop nothing. Then `N configs checked, 0 would not be saved as
they are.` and `exit 0`. If it lists any after that line, do not use the editor
for those, and report them.

**4. Try it**, in an event that is not running, as somebody who manages it:

| Do | Expected |
|---|---|
| Open Início in the app and choose the event | "Configurar provas, resultados e menu" |
| Open a prova, "Conferir e salvar" | "Você não mudou nada." |
| Change the prova's name, "Conferir e salvar" | The old and the new name, and "Nenhum ponto e nenhum resultado muda." |
| "Salvar", then "Histórico" | "Salvo às ...", and a line with your user name |
| Open the same prova on the old page | The new name |
| Put the name back the same way | A second line in the history |

If "Nenhum ponto e nenhum resultado muda." does not appear, and points are
listed, that prova was last worked out by an older version of the software.
Do not save it in an event that has already ended.

**Going back.** The old pages never stopped working, and what was saved in the
app is an ordinary config to them. Go back to the version noted in step 1 and
build the app from it:

```
git checkout THE_VERSION_OF_STEP_1
dc build baja-web && dc up -d baja-web
```

Leave the table: the old code does not use it. `migration:down`, as in runbook
1, erases the history for good; the configs themselves are not touched.

## Runbook 2: fields and formulas

It needs runbook 1 done. It has **no migration of its own** and changes nothing
in the database, nor any old page. The same `dc` and `BRANCH`, all commands from
`baja-infra/`. First on staging, then in production.

If the same `git pull` brings other work with migrations
(`git diff --stat HEAD "origin/$BRANCH" -- ../baja-php/generated-migrations`),
the runbooks of that work come first.

**1. Back up**, and note the version to go back to, as in runbook 1, step 1.

**2. The new code, and the app built from it.** PHP first: the app of before
works with the new PHP, but not the other way round.

```
git pull
dc build baja-web && dc up -d baja-web
dc exec -T baja-app php scripts/config-open-check.php; echo "exit $?"
```

Expected: the same list of old errors as in runbook 1, `N configs checked, 0
would not be saved as they are.` and `exit 0`.

**3. Try it**, in an event that is not running, as somebody who manages it.
Nothing is stored until the last window:

| Do | Expected |
|---|---|
| Open a prova with scores | "Campos", the list of fields, and "Tela do juiz" with one car's score. Above, "Tipo: ..." |
| "Fórmulas", and a formula of "3. Pontos" | "Escrita certa", the car's points and "N carros: de ... a ..." |
| Compare the car's points with the published ones | The same |
| Type ` + $` at the end | A list of names, each with a value |
| Esc, then type `X` | "$X não existe...", and `$X` marked in the formula |
| "Desfazer" until it is grey | "Escrita certa", and no "Há mudanças que ainda não foram salvas." |
| "Campos", change a field's code and press Enter | A window with who uses it. Enter again: nothing changed |
| Change a field's name, "Conferir e salvar" | The old and the new text, and "Nenhum ponto e nenhum resultado muda." |
| "Salvar", then open the prova on the old page | The new name. Put it back the same way |

If the car's points are not the published ones, the prova was last worked out by
an older version of the software; "Conferir e salvar" would list them. Do not
save it in an event that has already ended.

**Going back.** What was saved is an ordinary config, for the old pages and for
the editor of before:

```
git checkout THE_VERSION_OF_STEP_1
dc build baja-web && dc up -d baja-web
```

Expected: "Configurar" opens a prova as text only. Nothing else has to be undone.

## Runbook 3: the resultado's columns

It needs runbook 2 done. It has **no migration of its own** and changes nothing
in the database, nor any old page. The same `dc` and `BRANCH`, all commands from
`baja-infra/`. First on staging, then in production.

If the same `git pull` brings other work with migrations, the runbooks of that
work come first (the command is in runbook 2).

**1. Back up**, and note the version to go back to, as in runbook 1, step 1.

**2. The new code, and the app built from it**, with the commands of runbook 2,
step 2.

Expected: the same list of old errors as before, `N configs checked, 0 would not
be saved as they are.` and `exit 0`.

**3. Try it**, in an event that is not finished, as somebody who manages it.
Nothing is stored until the last window:

| Do | Expected |
|---|---|
| Open a resultado with scores | One line with its provas, "Colunas", and below "Como fica no site" with the cars |
| Compare that table with the results site | The same. While the event has spoilers, both hide the same values |
| Choose a column with a formula, and type ` + $` at its end | A list of names |
| Esc, then type `NADA` | "$NADA não existe...", marked in the formula |
| "Desfazer" until it is grey | The table as before, and no "Há mudanças que ainda não foram salvas." |
| Change the title of the column that ranks, and press Enter | A window with who uses it. Enter again: nothing changed |
| Change the resultado's name, "Conferir e salvar" | The old and the new name, and "Nenhum ponto e nenhum resultado muda." |
| "Salvar", then open the resultado on the old page | The new name. Put it back the same way |

**Going back.** What was saved is an ordinary config, for the old pages and for
the editor of before:

```
git checkout THE_VERSION_OF_STEP_1
dc build baja-web && dc up -d baja-web
```

Expected: "Configurar" opens a resultado as text only. Nothing else has to be
undone.
