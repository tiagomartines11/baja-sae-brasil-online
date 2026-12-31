# An event's page

`/evento?evt=26BR`, on Baja's app and on Fórmula's results site, is the public
page of an event. Without `evt` it is the site's default event. It replaces the
links that were in the menu of the old results site (BAJAAPP-148).

| On the page | Where it comes from |
|---|---|
| Name, dates, place, "Em andamento" or "Encerrado" | the event (`evento.php`) |
| "Ver os resultados" | always there |
| Filas | the queues that are open, have an opening time, or still have cars in them (`filas.php?evt=`, [filas.md](filas.md)) |
| Regulamento, Informativos, Almanaque, Mapas, Outros | the links the organisers put there |
| "Notificações" (Baja's only), "Relógio Oficial" | the site's settings (`menuLinks` in `baja-web/src/lib/sites/`) |

"Evento" in the menu button's panel opens it, and so does "Página do evento" on
every results page.

While the page is on the screen it asks for the queues again once a minute, and
only if the event has any and is not finished. A queue that closes meanwhile
stays there until the page is opened again, saying so. Each leads to its page in
Baja's app, also from Fórmula's site (`/ir/fila` in nginx).

## The links

Whoever has `evento.manage` on the event edits them at
`/configurar?evt=26BR&tipo=links` ("Configurar", "Links do evento").

- **Name:** plain text, up to 80 characters. HTML in it is shown as text.
- **Address:** `https://` only, up to 2000 characters. Refused too: an IP
  address, and anything before an `@` (in `https://saebrasil.org.br@example.com`
  the site is example.com). The page shows the site each link leads to, and opens
  it in another tab.
- **Section and order:** "Subir" and "Descer" move a link inside its section. A
  section without a visible link is not on the page.
- **"Mostrar na página":** a hidden link is never sent to the public.

The browser and the server check the same rules (`baja-web/src/lib/eventLinks/rules.ts`
and `baja-php/src/Baja/EventLinks/Link.php`), and the tests of both read
`baja-php/tests/Unit/EventLinks/examples.json`.

Before a save the person sees the page as it will be and what changes. A save
sends the whole list and the version it was opened with. If somebody else saved
since then, nothing is stored and the person sees both changes. After a save the
public sees it within 5 seconds in a running event and 5 minutes in a finished
one, the time the API's answer is kept.

### A cloned event

Cloning an event copies its links. The public sees none of them until somebody
opens the screen and saves, with or without changes: last year's regulation on
this year's page would mislead a team. Until then the screen says which event
they came from.

### Where they are kept

`evento_link` has one row for each link; `schema.xml` explains the columns. Every
save writes all the rows of the event again. The history is in `config_historico`
with `tipo = 'links'`: `salvar`, `conferir` (copied links saved as they were),
`copiar` (a clone) and `importar`.

`evento_link.tipo` is always `link` today. It is there for files kept here, such
as maps (BAJAAPP-150).

## Depois do fim

**"Finalizar evento"** ends the event and saves its
[official result](resultado-oficial.md). It is a screen of the app, for whoever
manages the event, under "Configurar" and linked from the event's page in the
back office. From then on the event's scores, configs, cars, brackets, lap
counts, queues, timers and own details don't change, whoever asks and from
wherever: `Baja\Evento\EventLock` refuses it. Still open are what the
certificates read (the president, the term, the hours and "Tem certificado?"),
whether the event is listed, and whether it is the default one
(`Baja\Model\Evento`).

### What the screen checks

It first counts the laps again and works out the points that are waiting, for up
to 10 seconds. Then (`ResultadoOficial\Finishing\Check`):

| | What | What the person does |
|---|---|---|
| **Problems** | Points that can't be worked out; a formula or config that can't be read; a table, bracket, awards list or lap count that can't be made | Corrects it and checks again. The event can't end before that |
| **A choice** | A new calculation gives other points than the published ones, or a score is not what the lap counting has | Has it all calculated again, or keeps what is published and says why |
| **Warnings** | Scores still on a judge's phone, or counting phones with their shift open: whose, and how long ago each was last heard from. A prova that is not final, hidden results, pages outside the menu or without a ranking, awards with an error, a bracket without a winner, empty cells where there is a 0 | Reads them. They are saved with the result |

- **Keeping the published points** lists every prova and car that it covers. The
  reason and the list are saved with the result, and the nightly check does not
  report those differences again. The list may take up to 4 MB. With 80 cars and
  12 provas, all with other points, it takes 0.4 MB. A longer one is refused, and
  the event stays open.
- **Scores still on a phone** are refused after the end and stay on the phone. If
  the event is opened again, they can still be sent.
- **Nothing on the screen changes by itself.** A new check that finds something
  else says so, and shows it when the person presses the button.

### Ending it is all or nothing

`Finishing::finish` checks once more. If what the person read is not true any
more, nothing is saved and the screen shows what there is now. The end, the
result and the [archive](backup-restore.md#event-archives)'s request are saved
together, or none of them. A judge who saves at that moment is either in the
result or makes it start again. An event without results ends too, and nothing is
saved for it.

### Opening it again

On the same screen, with a reason of up to 500 characters. The saved result
stays, and ending the event again saves another version. Both ends and reopenings
are lines of `config_historico` with `tipo = 'evento'` and `acao = 'finalizar'`
or `'reabrir'`. **A page of the back office left open** from before does not undo
it: its form is refused.

## Evento de teste

For training and for trying things out. It works as any other event, but the
public is not led to it.

- **Marked when it is created**, on the new event's page or when cloning. The
  mark never comes off, and a real event never gets it.
- **"Evento de teste" is on each of its pages**, in the back office, in the app
  and on the results site. In lists for the staff its name ends in "(teste)".
- **Left out of** the results site's menu, `eventos.php`, the site's default
  event, the volunteers' campaigns and history, the teams' history, and the
  events and queues to follow. No notification is sent from it. Its own address
  still works for whoever has it.
- **Cloning into one** may also copy the cars, the scores, the brackets and the
  awards, to train with real data. Passes and lap counts are not copied, and
  the copied lap countings do not publish. The copied cars are of no permanent
  team.
- **It can be deleted**, with everything in it, on its own page. A real event
  cannot, there.

Two scripts, from `baja-infra/`. Both only show what they would do until they get
`--apply`. To mark events made before the mark existed, once, all of them or
none:

```
docker compose exec baja-app php scripts/marcar-eventos-teste.php --apply 24ZZ 25TT
```

To delete an event that is not a test. It asks for the code again, and there is
no way back but a backup. `NAME` is the user name of who decided it:

```
docker compose exec baja-app php scripts/apagar-evento.php --apply --user=NAME 24ZZ
```

## Bringing the links of the old menus, once

After the migration, from `baja-infra/`. First a trial, which writes nothing:

```
docker compose exec baja-app php scripts/importar-links-dos-menus.php
```

It lists each link it would bring and each one it leaves out, with the reason: the
queues and other pages of our own, and what is not `https://`. Then:

```
docker compose exec baja-app php scripts/importar-links-dos-menus.php --apply
```

The menus do not change. An event whose page has, or ever had, a link is left
alone, so a second run does nothing.

## Runbook

It needs [the queues' runbook](filas.md#runbook) done first: the page shows them.
The clock ([relogio.md](relogio.md)) goes to the server with it. Same `dc` and
`BRANCH` as in [notas.md](notas.md#runbook-1-saving-and-recalculating), all commands from
`baja-infra/`.

**The migration comes before the code.** With the code first, `evento.php`
answers with an error until the table exists, and every results page needs it.

**1. Back up**, and note the version to go back to (`git rev-parse HEAD`), as in
that runbook's step 1. Keep the app's image too:

```
docker image tag baja-web:latest baja-web:previous
```

**2. Migrate**, with the old code still running: the commands of that runbook's
step 2, with this file:

```
M=baja-php/generated-migrations/PropelMigration_1799300000.php
```

Expected from `migration:status`: `PropelMigration_1799300000`, and only it, in
the list of those that "need to be executed". From `migration:migrate`:

```
Executing migration PropelMigration_1799300000 up
evento_link: the links of the page of each event (BAJAAPP-148)
1 of 1 SQL statements executed successfully on datasource "resultados"
Migration complete. No further migration to execute.
```

**3. The new code, the app built from it, and nginx.** nginx only reads its
templates when its container is created. It is away for some seconds.

```
rm "../$M"
git pull
dc build baja-web && dc up -d baja-web
dc up -d --no-deps --force-recreate nginx
```

**4. The clock's answer is not kept.** Run it twice:

```
curl -s -D - https://app.<domain>/api/hora | grep -iE 'cf-cache-status|cache-control|server_time'
```

Expected: `cf-cache-status: DYNAMIC` or `BYPASS`, `no-store` in the
`cache-control`, and a later `server_time_s` the second time. With `HIT`, stop
and see [relogio.md](relogio.md#cloudflare-must-not-keep-the-answer). And on the
server, whose clock is now the reference:

```
timedatectl | grep synchronized
```

Expected: `System clock synchronized: yes`.

**5. Bring the links of the menus**, as [above](#bringing-the-links-of-the-old-menus-once):
the trial, read its list, then `--apply`. Expected at the end of the second: `N
links imported.`, with the N of the trial.

**6. Try it**, as somebody who manages the event:

| Do | Expected |
|---|---|
| Open `https://app.<domain>/evento?evt=26BR` | The event's name and dates, "Ver os resultados", the imported links |
| "Configurar", "Links do evento", add a hidden link, "Conferir e salvar", "Salvar" | "Salvo às ...". The link is not on the event's page |
| "Histórico" | A line with your user name |
| Remove the link the same way | A second line |
| Open `https://resultados.<domain>/clock.php` | The app's clock, running |

**Going back.** Only the code and the image go back; the old code does not use
the table, so leave it there:

```
git checkout THE_VERSION_OF_STEP_1
docker image tag baja-web:previous baja-web:latest
dc up -d baja-web
dc up -d --no-deps --force-recreate nginx
```

## Tests

| What | Where |
|---|---|
| What may be a link, the order, hidden and copied ones, reading a menu | `baja-php/tests/Unit/EventLinks/EventLinksTest.php` |
| Saving, two people, history, cloning, importing twice, permissions | `baja-php/tests/Prova/Db/EventLinksTest.php` |
| The clone page | `baja-php/tests/Rbac/Db/EventoPageTest.php` |
| Ending, opening again, deleting, cloning into a test event, the two scripts | `baja-php/tests/Evento/Db/EventPagesTest.php` |
| Where a test event is not listed | `baja-php/tests/Evento/Db/TestEventListsTest.php`, `baja-php/tests/Voluntario/Db/EventoDeTesteTest.php` |
| The buttons of the screen, and a change told in words | `baja-web/src/lib/screens/configurar/links/links.spec.ts` |
| Which queues it shows | `baja-web/src/lib/screens/evento/queues.spec.ts` |
| The page on each site, on a phone and a computer | `baja-web/tests/browser/evento.spec.ts` |
| The screen, also with the keyboard alone and with two people | `baja-web/tests/browser/evento-links.spec.ts` |
