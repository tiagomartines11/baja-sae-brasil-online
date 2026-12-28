# Configuring an event: `/configurar`

An event has three kinds of config, each one a JSON text in the database:

| Config | Stored in | What it is |
|---|---|---|
| prova | `prova.params` | the fields the judges fill in, and the formulas of the points |
| resultado | `resultado.colunas` (and `inputs`, the provas it reads) | the columns and the ranking of a results page |
| menu | `evento.menu` | the menu of the results site |

The app's editor (`https://app.<domain>/configurar?evt=26BR`) shows the text
with numbered lines. The old pages (`prova.php`, `resultado.php`, `evento.php`)
still work and stay as they were: they check less, and know nothing of versions
or of the history. They will be retired one by one.

The links of the event's page are edited in the same place, with a screen of
their own: [evento.md](evento.md).

What may be written in each config is explained on the help pages
(`ajuda_prova.php`, `ajuda_resultado.php`, `ajuda_menu.php`), which the editor
links to.

## What a save does

`Baja\Configuracao\ConfigSaver` is the one way the app stores a config. In one
transaction, with the config's row locked:

1. The event is finished and no reason was given: nothing is stored.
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
an older version made in the app, with who, when, why (finished events) and the
config before and after. Nothing else writes in it. When the stored config is
not the one the last line left, the app says that it changed outside the editor.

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
| the screens, on a phone and a computer | `baja-web/tests/browser/configurar.spec.ts` |

## Runbook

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
