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

- An address that isn't in the map is Baja's. All of today's are, so the
  map has only its default.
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
| Results site | the address's | the archive menu, and the event opened when the address names none |
| Results API | the address's | the events in `eventos.php`. On an address that is not Baja's, another program's event is a `404` |
| Judge area, queues | the event's in the address (`/27FO/`); the address's only when it names none | titles, which queues the queue home lists, the event opened when none is named |

On Baja's addresses an event of any program opens at its own address
(`/27FO/`, `evento.php?evt=27FO`), as it always has. It just isn't listed.
Only the API makes this check: the PHP results pages (`prova.php` and the
others) open any event on any address, so don't give another program's
address to them without adding it.

So the queue home, `fila.<domain>/`, lists Baja's queues, and
`fila.<domain>/27FO/` lists Fórmula's.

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
       resultados.example.org FORMULA;
   }
   ```

2. The server block that answers on that address must list it in its
   `server_name`. This is what every new hostname needs, whatever its
   program. It also needs DNS and a certificate.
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
| A Fórmula event beside Baja's: lists, menus, default event, API | `baja-php/tests/Programa/Db/` (group `programa`) |
| A Fórmula event from its creation to its results | `baja-php/tests/Rbac/Db/FormulaFromCreationToResultsTest.php` (group `rbac`) |
