# One site per program

Several competitions share this server and this code: Baja SAE BRASIL,
Fórmula SAE and others. Each is a *program* (table `programa`), and every
event belongs to one (`evento.programa_id`). This page says how a page
knows which program it is about, and how to give a program an address of
its own (BAJAAPP-96).

## The address decides

```
visitor opens          nginx looks it up               PHP reads it in one class
resultados.<domain> →  map $host $site_programa     →  Baja\Programa\SitePrograma
                       (00-sites.conf.template)        ($_SERVER['SITE_PROGRAMA'])
```

- An address that isn't in the map is Baja's. The only other one today is
  `FORMULA_RESULTS_DOMAIN`, Fórmula's (`resultados.fsaebrasil.net` in
  production).
- The program never comes from a parameter, a cookie or a header. A visitor
  chooses which address to open, and nothing more.
- Without nginx (scripts, tests) it is Baja's.
- The map names a program at the **top** of the tree (`BAJA`, `FORMULA`),
  not a region. A site covers its program and everything below it, so the
  regional events (`BAJA_SU`, `BAJA_SE`, `BAJA_NE`) are on Baja's.

Nothing works out a program from an event's code: `27FO` is Fórmula's
because its row says so.

## What the program changes

| Where | Which program | What it changes |
|---|---|---|
| Old results site, `resultados.<domain>` | the address's | on the pages that stayed there: the archive menu, and the event opened when the address names none |
| Results API | the address's | the events in `eventos.php`, the queues in `filas.php` and the [permanent teams](equipes.md#the-public-pages). On an address that is not Baja's, another program's event is a `404` |
| Judge area | the event's in the address (`/27FO/`); the address's only when it names none | titles, the event opened when none is named |

On Baja's addresses an event of any program opens at its own address
(`/27FO/`, `evento.php?evt=27FO`), as it always has. It just isn't listed.
Only the API makes this check. The old PHP results pages open any event on any
address, and only lead to Baja's app now
([`results-address.md`](results-address.md)), so another program's address must
not serve them. Fórmula's doesn't: it has the API and the built site only.

So the app's `/filas` lists Baja's queues, and `/filas?evt=27FO` lists
Fórmula's.

## The results site of a program

Baja's results are a page of its app (`app.<domain>/resultados`). Another
program gets a site of its own: the same page, with its own name, logo and
colours, as the front page, and no login. Both are built from `baja-web/`,
and travel in the same image.

```
baja-web/src/lib/sites/baja.ts      ─ npm run build →  build/baja/     ┐ one image,
baja-web/src/lib/sites/formula.ts   ─ npm run build →  build/formula/  ┘ baja-web
```

nginx tells the container which program the address is about, and the
container serves that program's files. A program without a site gets a
"not found", never another program's page.

Besides the results it has the event's page ([evento.md](evento.md)), the teams
([equipes.md](equipes.md#the-public-pages)) and the
official clock ([relogio.md](relogio.md)).

What such a site answers is in `results-sites.conf.template`: the public
API (`/api/resultados/`), its files, and `/ir/...`, which sends a visitor to
the other sites. Not there on purpose: `/api/app/`, the judge area, and the
old PHP results pages.

### How to add a program's site

The example is a made-up program `DRONE`, already in the table `programa`, at
the top of the tree.

In `baja-web/`:

1. **Settings.** Copy `src/lib/sites/formula.ts` to `drone.ts` and change
   every value. `settings.ts` says what each one means. This is the only
   place where the competition's name may be written.
2. **List.** Add it to `SITES` in `src/lib/sites/all.ts`.
3. **Images.** Create `static-drone/` with the logo, `favicon.ico`,
   `favicon-192.png` and `apple-touch-icon.png`. Use the files the
   organisers give, as they are. A logo that needs a light background can
   go with `defaultTheme: 'light'`, as Fórmula's.
4. **Colours.** Use an existing look, or create
   `src/lib/sites/looks/<name>.css`. It may change brand and action colours
   only. `npm test` measures the contrast in both themes.
5. **Links.** Name the new site in the `otherSites` of the others, so that
   they can send visitors there.
6. **Check.** `npm test && npm run build && npm run test:build`. To see it:
   `SITE=drone npm run dev`.

In `baja-infra/`:

7. **Address.** A variable for the hostname, `DRONE_RESULTS_DOMAIN`, in
   `.env.example`, and in `docker-compose.yml` in two places of the nginx
   service: the list of variables and `NGINX_ENVSUBST_FILTER`.
8. **nginx.** One line in the map (`00-sites.conf.template`), and a server
   block in `results-sites.conf.template`, copied from Fórmula's. A new
   domain also needs its own certificate, so its own three
   `snippets/listen-*-drone.conf.template`. Add the `/ir/...` the other
   sites' settings name.
9. **Tests.** Give the hostname to the four tests that start nginx
   (`app-host`, `nginx-sites`, `nginx-backends`, `listen-modes`). For the
   browser tests: an entry in `baja-web/tests/browser/sites.ts`, two
   projects in `playwright.config.ts`, an invented event beside
   `tests/app-stack/formula-event.sql`, and the name in that folder's
   `docker-compose.override.yml`.

Then DNS, the certificate, the `.env` and Cloudflare, as in
[Adding an address](#adding-an-address).

### Classes in one event

Combustion and electric cars run in one Fórmula event, but compete apart.
The page treats a group of the event's menu as a class when the group has an
overall table of its own and the event has at least two of those. An overall
table is known by the end of its id: `overallEndings` in the settings
(`26FO_GEC`, `26FO_GEE`). Then the headings name the class, and a team's page
shows only the class it ran in.

### "Demonstração"

Fórmula's official results are published by SAE BRASIL, not here. So every
page of its site carries that word and that sentence, and a finished event
never says "Resultado oficial". It is the setting `demonstration`; `null`
removes it.

## The default event

"Evento padrão site?" (`evento.em_andamento`) marks the event a site opens
when its address names none. There is one per program at the top of the
tree: marking 27FO takes the mark off Fórmula's other events and leaves
Baja's alone. Regional events count as Baja's. Only a platform admin can
change it (see [`rbac.md`](rbac.md)).

A program with no marked event opens its newest listed event of type
"Nacional". One with neither opens no event.

A Fórmula event should have the type "Nacional": events of type "Outro" are
left out of `eventos.php` and never opened by default.

## Adding an address

1. In `baja-infra/nginx/templates/00-sites.conf.template`, add one line to
   the map:

   ```
   map $host $site_programa {
       default BAJA;
       ${FORMULA_RESULTS_DOMAIN} FORMULA;
       juiz.example.org FORMULA;
   }
   ```

2. The server block that answers on that address must list it in its
   `server_name`. This is what every new hostname needs, whatever its
   program. It also needs DNS and a certificate that covers it, and on
   staging a line in the Caddy stack.
3. Run `baja-infra/tests/nginx-sites/run-tests.sh`.
4. Recreate nginx, which reads its templates only when it starts:
   `docker compose up -d --force-recreate nginx`.
5. In Cloudflare, add the hostname to the cache rules that should cover it
   ([results pages](results-caching.md#the-cloudflare-cache-rule),
   [API](results-api.md#cloudflare-cache-rule-after-deploy)). The cache key
   needs no change: it always includes the host, so two programs' answers
   are never mixed.

No PHP changes. A new nginx location that runs PHP must pass
`fastcgi_param SITE_PROGRAMA $site_programa;`, or it is served as Baja's.
The test in step 3 fails when one doesn't.

## Tests

| What | Where |
|---|---|
| The map, every PHP location, and that a visitor can't change the program | `baja-infra/tests/nginx-sites/run-tests.sh` |
| Each site's files, headers and links, and that no other page is there | `baja-infra/tests/app-host/run-tests.sh` |
| No competition's name outside its settings; contrast; the built files | `baja-web/tools/sites.spec.ts`, `contrast.spec.ts`, `builds.test.mjs` |
| The results page on every site, in a browser | `baja-web/tests/browser/resultados.spec.ts`, `formula.spec.ts` |
| A Fórmula event beside Baja's: lists, menus, default event, API | `baja-php/tests/Programa/Db/` (group `programa`) |
| A Fórmula event from its creation to its results | `baja-php/tests/Rbac/Db/FormulaFromCreationToResultsTest.php` (group `rbac`) |
