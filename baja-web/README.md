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
  nothing after it. The browser tests fail when anything moves by itself.
- **Every table sorts by pressing its headers.** Use
  `lib/components/ColumnSortHeader.svelte` for each column and `sortRows()` from
  `columnSort.ts` for the rows. The first press goes up, the second down, the third
  back to the table's own order. Where values change by themselves, the rows keep
  the order of the last press (`notas/carList.svelte.ts`). A table that does not
  sort needs a very good reason, written here. There is one: the list of fields
  in the prova editor (BAJAAPP-35). Its order is the judge's form, and is
  changed with the arrows.
- No data is hidden on small screens: a table scrolls sideways instead.
- Text from the API is inserted as text, never as HTML.
- What the app hides is a convenience. PHP decides who may see or do something.
- Design each state: loading, empty, error, no permission, offline.
- Every text on screen is in Brazilian Portuguese.
- No scripts, fonts or images from other sites. The server's
  Content-Security-Policy refuses them.
- Files in `static/` and `static-<site>/` are kept by browsers for up to 30 days: give a changed one
  a new name.
- Versions in `package.json` are exact. Dependabot proposes the updates.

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

## Início, the front page

The pages each person's roles open, in one event (`?evt=26BR`; without it, the
server chooses). The links lead to the judge area. The list comes from
`Baja\Juiz\Inicio`, which the judge area's own start page uses too, so the two
cannot differ.

A prova whose scores are typed in the app opens in `/notas`, with today's page
beside it.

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
