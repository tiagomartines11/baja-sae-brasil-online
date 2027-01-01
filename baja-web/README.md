# baja-web: the sites of the competitions

Two sites come from this folder: Baja's app, at `app.<domain>`, and Fórmula
SAE's results, at an address of its own. See [One code, several
sites](#one-code-several-sites).

They are **static** sites: the build is plain HTML,
CSS and JavaScript files, and every piece of data comes from the PHP API on the
same host (`/api/...`). There is no Node server in production.

Built with [SvelteKit](https://svelte.dev/docs/kit) 3, Svelte 5 and TypeScript.
You do not need to know any of them to start: read "Svelte in five minutes"
below, then copy an existing screen.

## Run it

You need Node 24 (`node --version`). In this folder:

```
npm ci              # once, and again whenever package-lock.json changes
npm run dev         # opens on http://localhost:5173, with the public results
```

`npm run dev` updates the page while you edit. It reads the real, public
results API. To see a running event without waiting for one, use invented data:

```
npm run mock-api    # terminal 1
npm run dev:mock    # terminal 2, then open /resultados?evt=00NE
```

Both commands show Baja's site. For another, put its name first, in both
terminals: `SITE=formula npm run dev:mock`.

To try the app with the forum, PHP and the database, as in production:

```
baja-infra/tests/app-stack/stack.sh up      # from the repository root
```

The script says how to open it in your browser, and does not touch a
development stack you already have running.

## Check it

```
npm run lint          # style and old Svelte syntax
npm run check         # types
npm run api-types:check   # the logged-in API's types match docs/app-api.yaml
npm test              # the logic, without a browser (a second or two)
npm run build         # writes each site to build/<site>/
npm run test:build    # what is in those files, and what must not be
../baja-infra/tests/app-stack/stack.sh browser   # a real browser, needs `stack.sh up`
```

CI runs all of them. After changing the app, run `stack.sh up` again before the
browser tests: they test the image, not your folder.

## Where things are

| Folder | What is in it |
|---|---|
| `src/routes/` | One folder per address: `routes/resultados/+page.svelte` is `/resultados`. `+layout.svelte` is the frame around every page; `+error.svelte` is the "page not found". |
| `src/lib/screens/<screen>/` | What only that screen uses: its logic (`.ts`, each with its tests beside it in `.spec.ts`) and its pieces (`components/`). |
| `src/lib/components/` | Pieces shared by the screens: messages, menus, the scrolling table frame. |
| `src/lib/attendance/` | Marks of who came to work that wait for a signal: the only thing people enter that is kept in the browser. |
| `src/lib/api/` | **The only place that calls the API**, and the shape of its answers. `app-api.d.ts` is generated from [`docs/app-api.yaml`](../docs/app-api.yaml) by `npm run api-types`, never edited by hand. |
| `src/lib/session/` | Who is logged in: the `session` object, the login form and the message shown when a session ends. |
| `src/lib/sites/` | What differs between the sites: one settings file each, and their colours in `looks/`. |
| `src/lib/site/` | The frame around every page, the bar's links and the addresses of the forum and the judge area. |
| `src/service-worker/` | Opens the score screens without signal. Only in a site with login. |
| `src/routes-results/` | The addresses of a site that only shows results. Its pages are the ones in `src/routes/`. |
| `src/lib/styles/` | `tokens.css`: the theme's colours and sizes, generated from the design system, never edited by hand. `base.css`: fonts and page-wide rules. |
| `static/` | Files served as they are, on every site: the fonts. |
| `static-<site>/` | The same, for one site: its logo and icons. |
| `tests/browser/` | The browser tests. |
| `tools/` | The mock API and build helpers. |

## One code, several sites

- `import { site } from '#site'` gives the settings of the site being built.
  Write `site.name`, never a competition's name: `npm test` looks for them.
- The program whose events are shown is **not** decided here. The server
  decides it, from the address.
- A page that only one site has goes in that site's folder of routes. Fórmula's
  has no login, and none of its code: `npm run test:build` checks.
- How to add a site: [`docs/program-sites.md`](../docs/program-sites.md).

## Svelte in five minutes

A `.svelte` file is one piece of the page: a `<script>`, some HTML, a `<style>`
that applies to that piece only.

```svelte
<script lang="ts">
	// What whoever uses this piece must give it.
	let { name }: { name: string } = $props();
	// A value the screen follows: change it and the page updates.
	let presses = $state(0);
	// Worked out from others, and kept up to date.
	const label = $derived(presses === 1 ? 'vez' : 'vezes');
</script>

<button onclick={() => presses++}>{name}: {presses} {label}</button>
{#if presses > 10}<p>Chega.</p>{/if}
```

- `$effect(() => { ... })` runs code when the values it reads change. Use it to
  start loading something; use `$derived` for anything that can be calculated.
- A file that uses `$state` outside a component is named `something.svelte.ts`.
- Examples on the internet often use the syntax before Svelte 5 (`export let`,
  `on:click`, `<slot>`, stores). `npm run lint` refuses it; `eslint.config.js`
  lists each old form and what to write instead.

## Add a screen

1. **Address:** create `src/routes/<address>/+page.svelte`, with a `<title>`
   inside `<svelte:head>`. What the screen is showing goes after the `?`
   (`?evt=26BR`), not in the path: the site is plain files, so only addresses
   known at build time exist. Never put personal data in an address.
2. **Data:** public results: add a function to `src/lib/api/`. Anything that
   needs a login: `session.get()` and `session.send()`, see
   [Login and session](#login-and-session). A screen loads with one call, two
   at most, never one that waits for another.
3. **Logic and pieces:** `src/lib/screens/<screen>/`. Keep decisions in `.ts`
   files with tests; keep the `.svelte` files about drawing.
4. **Link:** if it belongs in the bar, add it to `sections` in the
   site's settings (`src/lib/sites/`).
5. **Browser test:** `tests/browser/<screen>.spec.ts`, importing `test` from
   `./fixtures`.

Examples to follow: `routes/+page.svelte` with `lib/screens/inicio/` (small,
needs a login) and `routes/resultados/` with `lib/screens/resultados/` (large,
public).

## Rules every screen follows

- **Nothing moves unless the person asked for it.** Reserve the final size
  before the data arrives. A message goes over the page, or in a place with
  nothing after it. The browser tests fail when anything moves by itself, and
  for the browser that is anything later than half a second after a press. When
  the answer to a press has to move something, and may come later, the test says
  which element with `movesOnly()` (`tests/browser/fixtures.ts`).
  `slowServer()`, there too, makes every answer late enough for this to show.
- No data is hidden on small screens: a table scrolls sideways instead.
- Every table sorts: see [Tables](#tables).
- Text from the API is inserted as text, never as HTML.
- What the app hides is a convenience. PHP decides who may see or do something.
- Design each state: loading, empty, error, no permission, offline.
- Every text on screen is in Brazilian Portuguese.
- No scripts, fonts or images from other sites. The server's
  Content-Security-Policy refuses them.
- Files in `static/` and `static-<site>/` are kept by browsers for up to 30 days: give a changed one
  a new name.
- Versions in `package.json` are exact. Dependabot proposes the updates.

## Tables

**Every table sorts by clicking a header:** up, down, and back to the usual order.

The first press goes up, the second down, and the third back. There are two
headers, which look and act the same. They differ in who keeps the choice:

| The table | The header | Who puts the rows in order | Example |
|---|---|---|---|
| comes a page at a time | `SortHeader.svelte` | the server (`sort` in the request), or only the page on the screen would be in order: `PagedList`, and in PHP `Baja\Voluntario\Ordem` | `SignupTable.svelte` |
| of the volunteers, all in the browser, only to read | `SortHeader.svelte` | `Sorting` and `sortRows()`, of `sorting.svelte.ts` | `DemandEveryDay.svelte` |
| of the volunteers, all in the browser, and changed right there | `SortHeader.svelte` | `KeptSorting`, of `sorting.svelte.ts` | `DemandTable.svelte` |
| of the scores, the results and the configuration | `ColumnSortHeader.svelte` | `sortRows()`, of `columnSort.ts` | `ChangesTable.svelte` |
| of those, with values that change by themselves | `ColumnSortHeader.svelte` | the rows keep the order of the last press: `heldOrder.ts` | `notas/carList.svelte.ts` |

The `.ts` files and `ColumnSortHeader.svelte` are in `src/lib/components/`, and
`SortHeader.svelte` with the volunteers' pages.

- **It sorts the whole list,** not only the page on the screen.
- **A total is not a row.** It stays at the end: draw it apart, in `<tfoot>`.
- **A row with nothing in that column is at the end,** up and down (`null`).
- **On a phone,** where a table becomes cards, there is no header to press:
  `SortSelect.svelte` is a list with the same choices. A table that slides
  sideways on a phone keeps its headers, and needs no list.
- **A row that was changed stays where it is** until the person sorts again, or
  asks for the list again. A new one goes to the end.
- **A table that does not sort needs a very good reason,** and says it in the
  comment at the top of its file. There are two: `PairScreen.svelte`, and the list of
  fields in the prova editor (`FieldList.svelte`, BAJAAPP-35), whose order is the
  judge's form and is changed with the arrows.

The results (`ResultsTable.svelte`) sort in their own, older way: "Pos." is the
way back to the official order.

## Login and session

The accounts are the forum's. The form on `/entrar` posts to the forum, which
always sends the browser back to `/entrar/retorno`; that page goes on to where
the person wanted to be, or shows what went wrong.

Every screen uses the same object, from `src/lib/session/session.svelte.ts`:

```ts
import type { HomeAnswer } from '#lib/api/appClient.ts';
import { session } from '#lib/session/session.svelte.ts';

session.status;                  // 'loading', 'loggedIn', 'loggedOut', 'unavailable'
session.user?.username;
const home = await session.get<HomeAnswer>('/home');      // load
await session.send('PUT', '/some/address', { score: 10 }); // save
```

- **A page belongs to whoever opened it.** If their session ends, or somebody
  else logs in on the same browser, the page stays as it is, with what was
  typed. A message opens over it, the login happens in a second window, and the
  first one notices by itself. Until its owner is back, `send()` saves nothing
  and throws. So: when `send()` throws, keep what was typed on the screen.
- While **somebody else** is logged in, `get()` loads nothing either: it opens
  the message and throws an error with the code `OTHER_PERSON`. The answer would
  be the other person's data under the owner's name. `src/routes/+page.svelte`
  shows how a screen loads again once the owner is back.
- Both add the token of the login the page was opened with, and get a new one
  when the same person logged in again. By it the server notices a change of
  person that the page cannot see, such as a login on the forum.
- **"Lembrar-me"** needs one trip to the forum and back. Only a page that has
  nothing typed in it yet may leave for that: it says so in its `+page.ts`, with
  `mayLeaveToResume: true` (see `src/routes/+page.ts`).

A new screen does not repeat any of that: `loadScreen()` loads its data and
`LoadedPage.svelte` shows the waiting, the "Entre" and the errors
(`src/lib/session/`). `routes/voluntarios/cadastro/+page.svelte` is an example.

## Meu perfil

`/perfil`, for everybody who logs in (`src/lib/screens/perfil/`). `/meus-dados`,
its old address, leads there. Nothing in it may assume that the person is a
volunteer: the server says which cards and which fields somebody has.

- **One card, one save.** `cardDraft.svelte.ts` is a card being edited: it checks a
  field when the person leaves it, sends only what changed, and when another device
  saved the same card, keeps what was typed and lets the person choose.
- **The same fields elsewhere.** A page that needs something from the profile asks
  only for what is missing, with `missingData.svelte.ts` and `MissingFields.svelte`.
- **Another e-mail** counts only after its link was opened, on `/perfil/email#…`.
  The main one is the forum's, and is changed there.
- **What is valid** is decided here (`src/lib/validation/`) and again by the server.
  Both are tested with one list, `docs/validation-cases.json`.
- **A phone** is `PhoneField.svelte`. The countries and the way each writes a number
  come from `libphonenumber-js`, which the browser loads only when there is a phone
  to fill in (34 kB). It never says whether a phone is right: `phone.ts` does.

## The volunteers' pages

| Address | What it is |
|---|---|
| `/voluntarios` | for a visitor, what is open; for a volunteer, where they stand and the one next thing |
| `/voluntarios/cadastro` | becoming a volunteer, once for all years: only what is missing from the profile |
| `/voluntarios/inscricao?evento=…` | the sign-up for one event |
| `/voluntarios/atividades?evento=…&parte=…` | what somebody with a place does at the event, on which days, what changed, and their answer |
| `/voluntarios/lideranca` | for who leads an activity: its demand and, once the result is out, who works there |
| `/voluntarios/entrar#…`, `/voluntarios/parar#…` | links from e-mails |

- **The sign-up form is data.** HR writes it ([docs/voluntarios.md](../docs/voluntarios.md));
  `SignupForm.svelte` shows any of them in one page, with what does not come from
  the form: the history (asked once, then one line that can be opened) and the answer about teams. `Field.svelte`
  shows any type of question. A new type needs a case there and in `answers.ts`.
- **Sensitive questions in a row share one consent** (`Questions.svelte`): the text,
  the box and its error come once, after the last of them. What is sent still has
  a consent for each answer.
- **What the profile needs comes first** (`MissingFirst.svelte`), and is saved in
  the profile. Most people have nothing missing, and see only the form.
- **Which questions are shown** is decided here (`conditions.ts`) and again by the
  server. Both are tested with one list, `baja-php/tests/fixtures/so-se.json`.
- **Drafts are on the server**, never in the browser (`formDraft.svelte.ts`).
- **"Minhas atividades" shows only what HR sent**, with HR's message on top. An
  answer sends back the number of the version on the screen. When HR sent something
  newer meanwhile (409 `out_of_date`), the page shows the new one and says that the
  answer was not taken. What an answer changes is at the end of the page or in
  places of a fixed height, so nothing jumps.
- **The secret of a link** comes after `#`, which browsers do not send. The page
  takes it out of the address bar at once and sends it in a body.
- Never "campanha", "rodada" or "candidatura" on screen: "inscrição", and the
  event's name.

To try them, `stack.sh volunteers` fills the test stack with made-up people. They
are listed in `baja-infra/tests/app-stack/seed-volunteers.php`: log in as
`vol-novo-computador`, password `123456`. `stack.sh emails` sends at once the e-mails that
wait in the queue and shows them, with their links. To see the allocation with 300 people:
`stack.sh crowd`.

## HR's pages about the volunteers

| Address | What it is |
|---|---|
| `/gestao/voluntarios?prog=BAJA` | the registrations, first those waiting; approving several |
| `/gestao/voluntarios/cadastro?prog=BAJA&id=…` | one registration and its person: the decision, everything on file, what is missing or wrong in the profile, and what the person changed or says is wrong |
| `/gestao/voluntarios/inscricoes?prog=BAJA&evento=…` | who signed up for an event, how many per day and rank, the spreadsheet |
| `/gestao/voluntarios/evento?prog=BAJA&evento=…` | dates, who the event is for and who was let in anyway, how many were invited and signed up, the e-mails |
| `/gestao/voluntarios/preparar?prog=BAJA&evento=…`, `…/preparar/novo` | setting up an event: all its sign-ups together, what is missing in each, opening and closing them; and making a new event from it |
| `…/preparar/datas`, `…/preparar/parte?…&rodada=…`, `…/preparar/textos?…&email=…` or `&texto=…` | its names, dates and deadlines; the activities and items of one part; its e-mails and the texts people accept, with a preview |
| `/gestao/voluntarios/selecao?prog=BAJA&rodada=…` | the selection of a round: each step in order, where it stands, and what is missing |
| `…/selecao/ajustes`, `…/pedidos`, `…/regras` | its steps: hours and limits; the people head judges asked for; the rules, with the draft and the version that applies |
| `…/selecao/demanda`, `…/lideres` | how many people each day and for what, written line by line; who leads each activity |
| `…/selecao/alocacao` | "Mapa": the whole event at once, activities by days, and where people are missing. A cell opens who is there and who could go |
| `…/alocacao/dia?…&dia=2027-03-20` | "Dia": one day, each place with its people. Touch somebody and then a place to move them. During the event the step "Alocação" opens here, on today. On a phone its top is short (`isShort`), so that the first places are on the first screen |
| `…/alocacao/pessoas` | "Pessoas": a row for each person and a column for each day; who is free, who works outside what they asked for; including somebody who never signed up |
| `…/selecao/panorama` | "Seleção": the last run of the selection in numbers, to read. Deciding stays in `…/selecao/resultado` |
| `…/alocacao/avisos`, `…/preencher`, `…/grupos` | telling people, and their answers; filling several places at once; the WhatsApp group and the "recado" of each activity |
| `…/alocacao/presenca` | who came, day by day: which activities nobody checked yet, who did not come, and marking any of them |
| `…/selecao/alocacao/papeis`, `…/alocacao/historico` | who gets into the judge area because of where they work, and who no longer needs to; after the event, what each person did goes into their history |
| `/gestao/voluntarios/repetidos?prog=BAJA`, `…/par?par=…` | records that may be one person, and two of them side by side |
| `/gestao/cozinha?rodada=…`, `/gestao/cozinha/nomes?rodada=…` | what the kitchen cooks, by restriction and day, with nobody's name, to print or to copy as a text for WhatsApp; and who wrote what, to give it a name |

- **The kitchen is not one of HR's pages** (`KitchenPage.svelte`): SAE's staff may
  have only its permission, often on one event, and none of HR's. So it asks the server
  which lists the person may read, and has no `?prog=`. A suggested name is shown
  as a question, never as done.
- **Mapa, Dia and Pessoas are one answer of the server** (`WithMap.svelte`), drawn in
  three ways. What they say is decided in `map.ts`. Before the result is published they
  show what the selection proposes, and nobody can be moved.
- **Touching a name opens the person's card** (`PersonSummary.svelte`) over any of these
  pages. On "Dia", for who may move people, it picks the person up, and "Ver resumo" is
  beside it.
- **An area has the same colour on every page**, by its order in the event (`--area-1` to
  `--area-8` in `base.css`), and its name is always beside the colour.
- `ManagedPage.svelte` is the frame of each: it finds out which programs the
  person manages, and links the pages to each other. `WithEvent.svelte` adds the
  choice of an event. Buttons they may not use are not shown; the API refuses anyway.
- **What is searched is never in the address.** The list is kept in memory
  (`pagedList.svelte.ts`), so coming back from a record finds it as it was.
- **Restricted things are not on the page.** A CPF, a diet or the reason of a
  standing is asked for with a purpose, shown in a dialog, and forgotten when it
  closes.
- Every word of the API becomes Portuguese in one file, `words.ts`.
- **An event being set up has all its sign-ups** (`WithSetupEvent.svelte`, `setup.ts`).
  The other pages are about one sign-up (`WithEvent.svelte`) or one part of it
  (`WithRound.svelte`), and do not open by themselves on one that is still a draft.
- **The demand page is one for HR and for leaders** (`DemandScreen.svelte`). The
  API decides what each gets: a leader only the lines with an activity of theirs,
  and no limit nor who has a place before the result is out. A line keeps its
  place until the page is opened again (`demandBoard.svelte.ts`).
- **Every change of the allocation goes the same way:** the server says what would
  happen, HR reads it, and it is saved with the mark of what they read
  (`allocationChange.svelte.ts`, `components/StepDialog.svelte`). What only HR reads
  and what the person will read are two boxes that look different on purpose.
  `inclusion.ts` makes the same steps work for somebody who never signed up.
- **Marks of who came never get lost, and never write over somebody else's**
  (`src/lib/attendance/`). `pendingMarks.ts` has the rules, `outbox.svelte.ts`
  stores and sends, and the layout starts it, so marks go out from any page. Only
  codes are stored, never a name.
- **Beside a phone goes `WhatsAppButton.svelte`.** It shows nothing when the phone
  is missing or does not work. The number goes only to WhatsApp's address.

In the test stack, log in as `vol-rh-computador` (decides and reads everything)
or `vol-gerente-computador` (sees, does not decide), password `123456`.
`vol-balcao-computador` may also include somebody who never signed up.
`vol-lider-computador` leads an activity whose result is out.
`vol-lidermarca-computador` leads one at an event that is happening today.

## Início, the front page

The pages each person's roles open, in one event (`?evt=26BR`; without it, the
server chooses). The links lead to the judge area. The list comes from
`Baja\Juiz\Inicio`, which the judge area's own start page uses too, so the two
cannot differ.

A prova whose scores are typed in the app opens in `/notas`, with today's page
beside it.

The pages about the volunteers are of no event, so they come from
`src/lib/site/ownPages.ts`, for Início and for the menu. A new page that needs a
role goes there. "Não há nada aqui para você" is only for who has none of either.

## The queues, `/filas` and `/fila`

`src/lib/screens/fila/`. [docs/filas.md](../docs/filas.md) has the rules and the
addresses; the pieces are:

| File | What |
|---|---|
| `feed.svelte.ts` | Asks the server again and again, never lets an older answer replace a newer one, and says when there was no news for 15 seconds |
| `serverClock.ts` | The server's time, for the countdowns |
| `settling.svelte.ts` | Stops the buttons for a second when what they act on changes |
| `managing.ts`, `teamView.ts`, `settingsForm.ts` | What each screen shows and allows |
| `place.ts`, `texts.ts` | The addresses and the words |

## Schools and permanent teams, `/gestao/equipes` and `/gestao/equipe`

`src/lib/screens/equipes/`. [docs/equipes.md](../docs/equipes.md) has the words
and the rules; the pieces are:

| File | What |
|---|---|
| `registry.ts`, `forms.ts`, `place.ts` | What the lists and the forms show and send, and the addresses |
| `loaded.svelte.ts`, `saving.svelte.ts` | An answer to show, and one save with what the server said of it |
| `RegistryTable.svelte` | Every table here: sorts by its headers, slides sideways on a phone |

`src/lib/screens/carros/`, the cars of an event at `/gestao/carros`, is made of
the same pieces. `cars.ts` has what it works out: what a new car starts with, and
which numbers are in conflict.

`src/lib/screens/equipes-publicas/` has the pages anybody can open, `/equipes` and
`/equipe`, on both sites. They use the table and the search of the above, and
nothing of the login. `publicTeams.ts` has the filters and the addresses.

## Entering scores, `/notas`

`src/lib/screens/notas/`. [docs/notas.md](../docs/notas.md#the-app-notas)
explains how a save travels; the pieces are:

| File | What |
|---|---|
| `scoreForm.ts` | The rules of the form: what each field accepts, what is locked, when it may be saved |
| `outbox.ts` | The rules of the saves that wait on the device. Plain functions over a list |
| `store.ts` | Where the device keeps them (IndexedDB) |
| `outbox.svelte.ts` | Sends them, one at a time, on any page of the app |
| `prova.svelte.ts` | One open prova: its cars, and what others save |
| `formState.svelte.ts` | One form being filled in |
| `carList.svelte.ts`, `carSorting.ts` | The order the person left the list of cars in, and what each column sorts by |
| `ProvaPage`, `CarTable`, `CarView`, `RollingView` | The screens |
| `StatusBar`, `WaitingSaves`, `Phones` | What is on the server and what is not |

`src/service-worker/` opens them without signal. A browser only allows that on
an https site, so on `http://app.baja.local` start Chrome also with
`--unsafely-treat-insecure-origin-as-secure=http://app.baja.local`.

## The results page

- Any event, chosen from a menu by year; with none in the address, the one the
  API marks as the site's default. The address says what is open:
  `?evt=26BR`, `&r=26BR_END` (a table), `&live=END` (a race),
  `&equipe=28` (a team), `&destaque=28` (a team's row marked).
- During an event the data refreshes every 5 s (2 s for a race). Numbers change
  in place; rows only change order when the visitor presses a header or
  "Reordenar", or ticks "Reordenar sozinho".
- `ResultsTable` has headers of its own (`sorting.ts`): scores start from the
  highest, and "Pos." goes back to the official order.
- A tournament has its last rounds as a tree and the ones before as boards, one
  line per match. `lib/screens/resultados/bracket.ts` decides what to show;
  `bracketTree.ts`, where the tree draws it. `&destaque=28` marks a car's way.
- `lib/screens/resultados/displayText.ts` reads the official page's HTML (struck
  through scores, cones, colours) safely, without ever inserting it.

Known gaps:

- The team page asks for every table and tournament of the event, about twenty
  requests per visit, because the API has no endpoint for one team. It does not
  refresh during an event. Only `teamScreen.svelte.ts` would change.
- Events not marked as finished in the API are treated as running and refreshed.
- Links, other colours and sizes typed into a formula are dropped.
- On a phone, a table's header does not stay on screen when scrolling down.
- The sort choice is not kept in the address.
