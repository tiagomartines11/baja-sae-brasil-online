# Public results API

Read-only JSON with the competition's public data: events, teams, results
tables, the live endurance race and tournament brackets. No login, no key,
any origin. Its first consumer is BajaOvrLay, the stream overlay system;
this page is the contract its scoring adapter (BAJAOVRLAY-18) is written
against, and the same endpoints will later serve the general public.

For whoever maintains it: the code is `baja-php/api/resultados/` (one thin
file per endpoint) and `baja-php/src/Baja/Api/Resultados/`. The tests are
listed at the end.

- [Basics](#basics)
- [Endpoints](#endpoints): [eventos](#get-resultadoseventosphp) ·
  [evento](#get-resultadoseventophp) ·
  [equipes](#get-resultadosequipesphp) · [resultado](#get-resultadosresultadophp) ·
  [corrida](#get-resultadoscorridaphp) · [torneio](#get-resultadostorneiophp)
- [The permanent teams](#the-permanent-teams)
- [The official result](#the-official-result)
- [Spoilers](#spoilers)
- [Caching](#caching)
- [Rate limits](#rate-limits)
- [Cloudflare cache rule (after deploy)](#cloudflare-cache-rule-after-deploy)
- [Stability](#stability)
- [Developing and testing](#developing-and-testing)

## Basics

**Host.** The API vhost: `https://api.<domain>` in production,
`http://api.baja.local` in dev. Every path below is relative to it, e.g.
`https://api.<domain>/resultados/evento.php?evt=26BR`. (The generated docs
at `/` list them as `/api/resultados/…`, the foundation's convention for
`base_url`; on the API host there is no `/api` prefix.)

**Methods.** `GET` (and `HEAD`). Anything else is `405`. A CORS preflight
(`OPTIONS`) is answered, so a browser may send `X-Request-ID`.

**CORS.** `Access-Control-Allow-Origin: *` on every answer, no credentials.
Overlays are pages on hosts we do not know.

**Format.** JSON, UTF-8. Keys are English. Ids are the site's own
(`26BR`, `26BR_GER`, `END`). Times are integers in **milliseconds since
1970, UTC** (`*_ms`); durations are milliseconds too. Names (teams,
schools, resultados, provas) are as stored, so they may carry a trailing
space or an HTML entity the organisers typed; tables' `display` values are
HTML on purpose.

**Ids.** Written exactly as stored, case included: `26br` is a `404`,
not 26BR. One URL per answer keeps the cache effective.

**Query string, strictly.** Each endpoint accepts exactly the parameters
listed for it, and refuses anything else with `400`:

- a parameter it does not document (`?evt=26BR&t=123`): `unknown_parameter`;
- a parameter given twice, an empty one (`&&`, a trailing `&`), or a value
  that does not match its pattern: `invalid_parameter`. Values are checked
  as sent: ids never need percent-encoding, so `26%42R` is refused;
- a required parameter missing: `missing_parameter`.

The order of the parameters does not matter. Anything after the script
name (`/resultados/evento.php/x`) is a `404`.

| Parameter | Pattern | Example |
|---|---|---|
| `evt` | 4 letters or digits | `26BR` |
| `id` | `evt`, `_`, 1 to 3 letters or digits; in `fila.php`, the queue's number; in `equipepermanente.php`, the team's | `26BR_GER`, `2`, `12` |
| `p` | 1 to 3 letters or digits | `END` |
| `display` | exactly `1` | `1` |

**Errors.** The API foundation's shape, plus a code to test:

```json
{"success":false,"error":"Parâmetro desconhecido \"nocache\". Aceitos: evt, id, display.","code":"unknown_parameter"}
```

| Status | `code` | When |
|---|---|---|
| 400 | `unknown_parameter`, `invalid_parameter`, `missing_parameter` | see above |
| 404 | `not_found` | the event, resultado or prova does not exist (in that event); or, on an address that is not Baja's, the event is of another program |
| 404 | `wrong_type` | the id exists but belongs to another endpoint: a tournament asked of `resultado.php`, a table of `torneio.php`, a prova without lap counting of `corrida.php` |
| 405 | (none) | a method other than GET/HEAD |
| 429 | (none) | rate limit; see [Rate limits](#rate-limits) |
| 500 | `internal_error` | a bug; the details are in the server log, not in the answer |

`error` is Portuguese, for people; test `code`. Errors are never cached
(see [Caching](#caching)).

## Endpoints

| Endpoint | Example (dev seed) |
|---|---|
| The events | `/resultados/eventos.php` |
| Event: status, resultados, provas | `/resultados/evento.php?evt=26BR` |
| Teams | `/resultados/equipes.php?evt=26BR` |
| A results table | `/resultados/resultado.php?evt=26BR&id=26BR_GER` (`&display=1` for the HTML) |
| A live race | `/resultados/corrida.php?evt=26BR&p=END` |
| A tournament bracket | `/resultados/torneio.php?evt=26BR&id=26BR_SPR` |
| The queues that are open or will open; all of an event's | `/resultados/filas.php`, `/resultados/filas.php?evt=26BR` |
| A queue | `/resultados/fila.php?evt=26BR&id=2` |
| The permanent teams; one of them | `/resultados/equipespermanentes.php`, `/resultados/equipepermanente.php?id=12` |

The examples below are real answers from the dev seed, with long lists cut
(marked).

### GET /resultados/eventos.php

No parameters. The events, newest first (by year, then Nacional, Sudeste,
Nordeste, Sul, then id), each with what [`evento.php`](#get-resultadoseventophp)
says about it in `event` and `status`, and that endpoint's URL for the rest.

Only the events of the program the address is for: on `api.<domain>`,
Baja's, regional ones included. See
[One site per program](program-sites.md).

```json
{
  "events": [
    {
      "event": {
        "id": "26BR",
        "name": "31ª Competição Baja SAE BRASIL",
        "title": "Baja SAE BRASIL - 2026",
        "year": 2026,
        "type": "Nacional",
        "program": {"id": "BAJA", "name": "Baja SAE BRASIL", "site": "BAJA"},
        "location": "em São José dos Campos - SP",
        "dates": "25 a 29 de Março de 2026",
        "listed": true,
        "test": false
      },
      "status": {"default_event": true, "finished": true, "spoilers_active": false},
      "url": "/resultados/evento.php?evt=26BR"
    },
    "… one per event"
  ]
}
```

Fields as in `evento.php`. Three other kinds of event are left out:

- events not `listed`, as the results site's archive menu leaves them out.
  They still answer at their own `evento.php` URL;
- events of type `Outro`, for now. They too answer at their own URL;
- [test events](evento.md#evento-de-teste). They too answer at their own URL.

Cached like the event that changes soonest: 5 s while any listed event is
not finished, else 300 (see [Caching](#caching)).

### GET /resultados/evento.php

`?evt=` (required). The event, its status, and what can be fetched.

```json
{
  "event": {
    "id": "26BR",
    "name": "31ª Competição Baja SAE BRASIL",
    "title": "Baja SAE BRASIL - 2026",
    "year": 2026,
    "type": "Nacional",
    "program": {"id": "BAJA", "name": "Baja SAE BRASIL", "site": "BAJA"},
    "location": "em São José dos Campos - SP",
    "dates": "25 a 29 de Março de 2026",
    "listed": true,
    "test": false
  },
  "status": {"default_event": true, "finished": true, "spoilers_active": false},
  "resultados": [
    {"id": "26BR_SGE", "name": "Segurança Estática", "group": "Segurança", "type": "table",
     "provas": ["SGE"], "url": "/resultados/resultado.php?evt=26BR&id=26BR_SGE"},
    {"id": "26BR_END", "name": "Enduro", "group": "Enduro", "type": "table",
     "provas": ["END"], "url": "/resultados/resultado.php?evt=26BR&id=26BR_END"},
    {"id": "26BR_GER", "name": "Geral", "group": null, "type": "table",
     "provas": ["AVF", "MAN", "TRA", "… 23 in all"], "url": "/resultados/resultado.php?evt=26BR&id=26BR_GER"}
  ],
  "provas": [
    {"id": "SGE", "name": "Segurança Estática", "type": "normal", "status": "final",
     "tournament": false, "lap_counted": false, "live_url": null},
    {"id": "END", "name": "Enduro", "type": "laps", "status": "final",
     "tournament": false, "lap_counted": true, "live_url": "/resultados/corrida.php?evt=26BR&p=END"},
    {"id": "EPN", "name": "Penalizações Enduro", "type": "rolling", "status": "final",
     "tournament": false, "lap_counted": false, "live_url": null}
  ],
  "teams_url": "/resultados/equipes.php?evt=26BR",
  "links": [
    {"section": "almanac", "name": "Almanaque",
     "address": "https://arquivos.saebrasil.org.br/2026/BajaNacional/AlmanaqueBajaSAE2026.pdf"}
  ]
}
```

| Field | Meaning |
|---|---|
| `event.type` | `Nacional`, `Sudeste`, `Nordeste`, `Sul` or `Outro` (anything else: a test or side event, not in `eventos.php`), or null if the event has none |
| `event.listed` | shown in the results site's archive menu. An event that is not is still public at its own address, here as on the site |
| `event.test` | a [test event](evento.md#evento-de-teste): its results are not real. Say so wherever you show it |
| `event.program` | the competition program the event is of. `id` and `name` are its own, which can be a region's (`BAJA_SU`, "Baja Sul"). `site` is the program at the top (`BAJA`), whose site lists the event. Ids may be added |
| `status.default_event` | the event the results site opens when no event is named in its address; at most one event of each program has it, so two programs can each have one. It says **nothing about whether the event is running**: a finished event can be the default (26BR above), a running one may not be. Use `finished` for that |
| `status.finished` | the event is over and its results are official. **The only "live or finished" flag**: everything else that depends on it (spoilers, cache times) follows it. An event without it counts as running |
| `status.spoilers_active` | spoilers hide some values right now; see [Spoilers](#spoilers) |
| `resultados` | the event's menu, in menu order. `group` is the submenu it is under (null at the top level). `type`: `table` (fetch `url`, which is `resultado.php`) or `tournament` (`url` is `torneio.php`). `provas`: the provas it is made of |
| `provas` | each prova of those resultados, once. `type`: `normal`, `rolling`, `tournament` or `laps`. `status`: `partial` while judges are still entering it, `final` once closed. `lap_counted` provas have a live race at `live_url` |
| `links` | what the organisers put on [the event's page](evento.md), in its order; often empty. `section`: `regulation`, `bulletins`, `almanac`, `maps` or `other`. `name` is plain text: escape it. `address` is always `https://` |

Only the menu's resultados are listed, as on the public site. A resultado
the organisers left out of the menu still answers at its own URL, as the
site's page does: 26BR's tournament, `26BR_SPR`, is such a case.

### GET /resultados/equipes.php

`?evt=` (required). The event's teams, by car number. Teams only: nothing
about the people in them.

```json
{
  "event_id": "26BR",
  "teams": [
    {"number": 1, "name": "BAJA UFMG", "short_name": "Baja UFMG",
     "school": "Universidade Federal de Minas Gerais - UFMG", "school_short": "UFMG",
     "city": "Belo Horizonte", "state": "MG", "disqualified": false,
     "permanent_team_id": 12},
    {"number": 2, "name": "Equipe FEI Baja", "short_name": "FEI",
     "school": "Fundação Educacional Inaciana - FEI", "school_short": "FEI",
     "city": "São Bernardo do Campo", "state": "SP", "disqualified": false,
     "permanent_team_id": null}
  ]
}
```

(53 teams in all.) The other endpoints identify a team by `number`; this
is where to look up its names. `permanent_team_id` is the team's page in
[the permanent teams](#the-permanent-teams), or null when it has none on this
address.

### GET /resultados/resultado.php

`?evt=` and `?id=` (required), `?display=1` (optional). One results table,
the overall standings (`…_GER`) or a prova's, **exactly as the public
results page computes it**: the same `Baja\Results\ResultsBuilder`, as the
public sees it. The API adds no rule of its own; the rules are
[`results-rules.md`](results-rules.md).

```json
{
  "event_id": "26BR",
  "resultado_id": "26BR_GER",
  "name": "Geral",
  "provas": ["AVF", "MAN", "TRA", "… 23 in all"],
  "spoilers_active": false,
  "prova_state": null,
  "ranking": {"by": "Total", "order": "desc"},
  "columns": [
    {"header": "Pos", "kind": "position", "ranking": false},
    {"header": "#", "kind": "team_number", "ranking": false},
    {"header": "Equipe", "kind": "team", "ranking": false},
    {"header": "Região", "kind": "formula", "ranking": false},
    {"header": "Penalidade", "kind": "formula", "ranking": false},
    {"header": "Segurança", "kind": "formula", "ranking": false},
    {"header": "Projeto", "kind": "formula", "ranking": false},
    {"header": "Dinâmicas", "kind": "formula", "ranking": false},
    {"header": "Enduro", "kind": "formula", "ranking": false},
    {"header": "Total", "kind": "formula", "ranking": true}
  ],
  "rows": [
    {
      "position": 1,
      "team": {"number": 5, "name": "Poli Baja",
               "school": "Escola Politécnica da Universidade de São Paulo - Poli USP",
               "state": "SP", "disqualified": false},
      "cells": [
        {"raw": 1, "display": 1}, {"raw": 5, "display": 5},
        {"raw": "Poli Baja", "display": "Poli Baja"}, {"raw": "SP", "display": "SP"},
        {"raw": 0, "display": 0}, {"raw": -5, "display": -5},
        {"raw": 252.39999999999998, "display": 252.39999999999998},
        {"raw": 238.41, "display": 238.41}, {"raw": 330.43, "display": 330.43},
        {"raw": 816.24, "display": "<b>816.24</b>"}
      ]
    },
    "… 51 rows in all"
  ],
  "official": null
}
```

That is with `&display=1`; without it each cell is only `{"raw": …}`.

| Field | Meaning |
|---|---|
| `spoilers_active` | while true, columns with a spoiler value show it (`"SPOILERS"`, `"?"`) instead of the real one, and positions follow what is shown. See [Spoilers](#spoilers) |
| `prova_state` | where the judges are with the prova, for a table made of exactly one (`26BR_END`); null for any other (`26BR_GER`). An example: `{"prova_id": "END", "status": "partial", "elapsed_ms": 5100000, "updated_at_ms": 1774702740000}` |
| `prova_state.status` | `partial` while the judges are still entering it, `final` once closed, as in `evento.php` |
| `prova_state.elapsed_ms` | time since the prova's start, when this answer was made (it may be a few seconds old, see [Caching](#caching)). Null when it has no start recorded, once it or the event is closed, and when the start is more than a day ago (copied from another event). For a race's own clock, with red flags and finish, use `corrida.php` |
| `prova_state.updated_at_ms` | when the prova's data last changed. Null in old events |
| `ranking` | what the table is ranked by (`by`, a column header or a formula variable) and `order`: `desc` highest first, `asc` lowest first (times). Null when the table ranks nobody |
| `columns` | in the page's order. `kind`: `position` (the Pos column), `team_number`, `team`, `formula`, or `list` (several lines per cell). `ranking`: the column `ranking.by` names. A column with no title has `header: null` |
| `rows` | **in position order**: ranked rows best first, then the rows with no position (by car number). A prova with several runs gives a team several rows. (The page lists rows in another order and lets the visitor sort.) |
| `rows[].position` | 1 for the best, equal numbers for a tie (1, 2, 2, 4). **Null** when the team has no value to rank by, the table ranks nobody, or spoilers hide it (rule R3). Never 0 |
| `rows[].team` | as the table's formulas see it; `number` is the key into `equipes.php` |
| `rows[].cells` | one per column, same order as `columns`. Two columns with the same header share one value, as on the page |
| `cells[].raw` | for programs: HTML and struck-through text removed; a **number** when the text is exactly one (`"12,5"` → 12.5), else the text; `null` when empty; for a `list` column, a list. Some columns define their own (`val_api`). Rules: [results-rules.md, Raw values](results-rules.md#raw-values-for-the-api) |
| `cells[].display` | only with `display=1`: what the page shows, HTML included. A number is sent as the number, at full precision (the page prints `252.4` for the `252.39999999999998` above) |
| `official` | where the answer comes from: [the saved result](#the-official-result), or null when it was calculated |

A tournament resultado is a `404 wrong_type` here; use `torneio.php`.

### GET /resultados/corrida.php

`?evt=` and `?p=` (required): a prova of type `laps`. The endurance race as
the lap counting has it now: standings, laps, last pass, lap times, each
car's status and stops, and the race clock.

While the event is running, everything comes from the lap counting's public feed
(`Baja\Contagem\Service\PublicFeed`, also served at
`resultados/contagem_feed.php`). The feed **never recalculates the race**:
it reads the snapshot of the last recalculation, which the counting makes
every few seconds at most, and works out the clock-dependent parts on the
spot. This endpoint renames the feed's fields into this contract and adds
nothing of its own. In particular **there are no gaps** between cars, as
the feed has none: work them out from `laps` and `last_pass_ms` if you
need them.

A race ten minutes in (the lap counting's test event `00NE`, three cars;
the seed has no counted race):

```json
{
  "event_id": "00NE",
  "prova_id": "ZZL",
  "name": "Enduro de teste",
  "simulation": false,
  "calculated_at_ms": 1760000600000,
  "clock": {
    "state": "running",
    "start_ms": 1760000000000,
    "finish_ms": null,
    "elapsed_ms": 600000,
    "server_time_ms": 1760000600000,
    "planned_duration_ms": null,
    "scoring_start_ms": 1760000000000,
    "prova_status": "partial"
  },
  "pace": {"median_lap_ms": null, "laps_in_window": 5, "window_s": 900},
  "cars": [
    {"position": 1, "number": 11, "team": "Equipe 11", "school": "Escola 11", "laps": 3,
     "last_pass_ms": 1760000390000, "last_lap_ms": 120000, "best_lap_ms": 120000,
     "expected_lap_ms": null, "status": "running", "status_since_ms": null,
     "pit": {"inside": false, "since_ms": null, "stops": 0, "total_ms": 0, "last_ms": null},
     "fueling": null},
    {"position": 2, "number": 22, "team": "Equipe 22", "school": "Escola 22", "laps": 2,
     "last_pass_ms": 1760000300000, "last_lap_ms": 130000, "best_lap_ms": 130000,
     "expected_lap_ms": null, "status": "running", "status_since_ms": null,
     "pit": {"inside": false, "since_ms": null, "stops": 0, "total_ms": 0, "last_ms": null},
     "fueling": null},
    {"position": null, "number": 33, "team": "Equipe 33", "school": "Escola 33", "laps": 0,
     "last_pass_ms": 1760000050000, "last_lap_ms": null, "best_lap_ms": null,
     "expected_lap_ms": null, "status": "running", "status_since_ms": null,
     "pit": {"inside": false, "since_ms": null, "stops": 0, "total_ms": 0, "last_ms": null},
     "fueling": null}
  ],
  "best_lap": {"number": 11, "team": "Equipe 11", "school": "Escola 11", "lap": 1,
               "lap_time_ms": 120000, "at_ms": 1760000150000},
  "best_lap_history": [
    {"number": 11, "team": "Equipe 11", "school": "Escola 11", "lap": 1,
     "lap_time_ms": 120000, "at_ms": 1760000150000}
  ],
  "recent_stops": []
}
```

The seed's own 26BR Enduro, a race that was run from the spreadsheet and
never counted:

```json
{
  "event_id": "26BR", "prova_id": "END", "name": "Enduro", "simulation": false,
  "calculated_at_ms": null,
  "clock": {"state": "waiting", "start_ms": null, "finish_ms": null, "elapsed_ms": null,
            "server_time_ms": 1792890969037, "planned_duration_ms": null,
            "scoring_start_ms": 1774789261000, "prova_status": "final"},
  "pace": null, "cars": [], "best_lap": null, "best_lap_history": [], "recent_stops": [], "official": null
}
```

| Field | Meaning |
|---|---|
| `simulation` | the prova accepts simulated passes (a test). Do not show it as a real race |
| `calculated_at_ms` | when the laps were last recalculated. If it stops moving while cars run, the count has stalled; a quiet race keeps it moving. Null before the first calculation |
| `clock.state` | `waiting` (no start yet), `running`, `red_flag`, `finished` |
| `clock.start_ms`, `finish_ms` | the start and the finish race control recorded; null until then |
| `clock.elapsed_ms` | race time **at `server_time_ms`**: since the start, red flags included, frozen at the finish; null before the start. To run a clock, add the time passed since `server_time_ms` (mind your own clock's offset; the answer may be a few seconds old, see [Caching](#caching)) |
| `clock.planned_duration_ms` | how long the race is meant to last. **Always null today**: no prova records it yet. Will be filled in, without a new field, once one does |
| `clock.scoring_start_ms` | the start the results tables use (`prova.tempo`, in ms). Written by the lap counting when it publishes, by the spreadsheet when it does not, so it can be set while `start_ms` is null (as above) |
| `clock.prova_status` | `partial` / `final`, as in `evento.php` |
| `pace` | the field's median lap over the last `window_s` seconds of racing (red flags left out); `median_lap_ms` is null under eight laps, and after race control records a change of the track, until eight laps were done on it |
| `cars` | in standings order. `position` is null for a car with no lap yet |
| `cars[].last_pass_ms`, `last_lap_ms`, `best_lap_ms` | the last official pass, the duration of the last lap, the best lap that counts for best lap |
| `cars[].expected_lap_ms` | what the pace model expects of the car; null while the pace is unknown (also right after a change of the track), before the start, and once the car is `finished`. After the finish it stays as it was at the finish |
| `cars[].status` | `running`, `late`, `stopped`, `in_pit`, `fueling`, `finished`, `out`; see [below](#car-status-through-a-race). `status_since_ms` for all but `running` and `out`, which have none |
| `cars[].pit`, `fueling` | `inside` now and `since_ms`; `stops` completed, `total_ms` inside (a stay under way included), `last_ms` the last completed stay. `fueling` is null when the prova does not log the fueling station |
| `best_lap`, `best_lap_history` | the race's best lap, and the last ten times it was beaten, oldest first |
| `recent_stops` | the last ten entries and exits of the pit lane and fueling station, newest first: `area` (`pit`/`fueling`), `event` (`enter`/`exit`), `number`, `at_ms`; `inferred`, an exit a reviewer marked; `assumed`, an exit nobody logged that the count assumed |
| `official` | where the answer comes from: [the saved result](#the-official-result), or null when it was calculated |

#### Car status through a race

| Phase | `clock.state` | `cars[].status` |
|---|---|---|
| Before the start | `waiting` | `out`, every car |
| Running or red flag | `running`, `red_flag` | `running`, `late`, `stopped`, `in_pit`, `fueling` |
| After the finish, the car has not crossed yet | `finished` | the status it had at the finish. Nobody becomes late or stopped after it |
| After the finish, the car's last pass counted | `finished` | `finished`, since that pass |

`out` means **the race has not started**, never "this car is out of the
race": nothing records a retirement, and a car that broke down is `stopped`,
to the end and after it. Until December 2026 every car also became `out` at
the finish; a consumer that hides `out` cars lost them all there.

In a race set to count nothing after the finish, no other pass is expected:
a car that was `running` is `finished` at the finish itself.

If race control undoes the finish, statuses go back to what they would be
without it, so `finished` is not final while the event is on.

A car can be `in_pit` after the finish while `pit.inside` is false: the stay
is closed at the finish so that its time stops growing.

The field-pace history (`contagem_feed.php?…&ritmo=historico`) is not part
of this API yet.

### GET /resultados/torneio.php

`?evt=` and `?id=` (required): a resultado of type tournament. The bracket,
read the way the public bracket page reads it.

```json
{
  "event_id": "26BR",
  "resultado_id": "26BR_SPR",
  "name": "Chaveamento Super Prime",
  "provas": ["SPR"],
  "spoilers_active": false,
  "rounds": [
    {
      "round": 5,
      "name": "32 avos de Final",
      "matches": [
        {"match_id": 65, "prova_id": "SPR", "best_of": null,
         "slots": [
           {"type": "team", "team": {"number": 6, "short_name": "Imperador", "school_short": "UTFPR"},
            "seed": 1, "wins": null},
           {"type": "bye"}
         ],
         "winner": 6},
        {"match_id": 66, "prova_id": "SPR", "best_of": null,
         "slots": [
           {"type": "team", "team": {"number": 34, "short_name": "ITA", "school_short": "ITA"},
            "seed": 32, "wins": null},
           {"type": "team", "team": {"number": 16, "short_name": "Forja", "school_short": "UFF-VR"},
            "seed": 33, "wins": null}
         ],
         "winner": 16},
        "… 32 matches in all"
      ]
    },
    "… rounds 4 to 1",
    {
      "round": 0,
      "name": "Final",
      "matches": [
        {"match_id": 127, "prova_id": "SPR", "best_of": 3,
         "slots": [
           {"type": "team", "team": {"number": 7, "short_name": "Sinuelo", "school_short": "FAHOR"},
            "seed": 5, "wins": 0},
           {"type": "team", "team": {"number": 5, "short_name": "Poli", "school_short": "Poli"},
            "seed": 2, "wins": 2}
         ],
         "winner": 5}
      ]
    },
    "… round -1, the match for third place"
  ],
  "official": null
}
```

| Field | Meaning |
|---|---|
| `spoilers_active` | spoilers apply to the event right now (as in `evento.php`). While true, every `seed` is null |
| `rounds` | first round first, as the page draws them. `round`: 6 for the round of 128, 5 for 64 … 2 quarterfinals, 1 semifinals, 0 final, -1 the match for third place. `name` is the page's (Portuguese) |
| `slots` | the two sides of a match. `type`: `team`; `bye` (nobody: the other team goes through without racing); `pending` (not decided yet: `from_match` and `takes`, `winner` or `loser` of that match); `unknown` (anything the table holds that is none of these) |
| `slots[].seed` | the team's place in the classification the bracket was made from (1 is the top seed; seeds 1 and 2 can only meet in the final). Null when the prova kept no such list, **and null for every team while `spoilers_active` is true** |
| `best_of` | 3 for a "best of 3" match, null for a single race. `slots[].wins` then counts the races each side has won |
| `winner` | the winner's car number once decided, else null |
| `official` | where the answer comes from: [the saved result](#the-official-result), or null when it was calculated |

Brackets are public as soon as the organisers publish them, during the
event too: the page has never hidden them during spoilers, and neither
does the API. The seeds are the exception. The classification behind them
is usually built from scores (the dynamic events' points, say) that
spoilers may be hiding, and the seed order would give that ranking away.
So while spoilers apply (spoilers on and the event not finished) every
`seed` is null; they appear once spoilers are switched off or the event is
finished. Teams, pairings, winners and wins are shown throughout.

## The official result

`resultado.php`, `corrida.php` and `torneio.php` have the field `official`. It
is **null when the answer was calculated**: the event is running, has no saved
result, or the server still calculates ended events
([`resultado-oficial.md`](resultado-oficial.md#what-the-public-reads)).
Otherwise the answer is the result as it was saved:

```json
"official": {"version": 2, "saved_at_ms": 1807110000000, "corrected_at_ms": 1807110000000}
```

| Field | Meaning |
|---|---|
| `version` | the event's saved result in force: 1, 2, 3… One number for the whole event |
| `saved_at_ms` | when that version was saved. For events of before BAJAAPP-160, when they were loaded |
| `corrected_at_ms` | when **this** table, bracket or race was last corrected; null when it never was. A later version that changes nothing in it does not change the date |

The rest of the answer is the same in both cases. `contagem_feed.php` reads the
saved race too, and does not have this field.

## Spoilers

During an event the organisers can turn spoilers on: the columns that have
a spoiler value (`val_spoilers`) show it instead of their real value, so
the final scores stay a surprise until the awards. Rule R11 of
[`results-rules.md`](results-rules.md) says who sees past them; for the
public page **and this API, nobody does**. There is no key, header or
parameter that changes it: every answer is the public one, because every
answer is cached and served to everybody.

What a consumer sees:

- `evento.php`: `status.spoilers_active` is true while spoilers apply
  (they are on and the event is not finished).
- `resultado.php`: `spoilers_active` is true, hidden cells hold the spoiler
  value in `raw` and `display` (often `"SPOILERS"` or `"?"`, which are text,
  not numbers), and positions follow what is shown, which usually means
  `null`. 25SU's overall table during the event:

  ```json
  {
    "resultado_id": "25SU_GER",
    "spoilers_active": true,
    "ranking": {"by": "Total", "order": "desc"},
    "rows": [
      {"position": null,
       "team": {"number": 1, "name": "Procobaja ", "…": "…"},
       "cells": [
         {"raw": null, "display": "–"}, {"raw": 1, "display": 1},
         {"raw": "Procobaja ", "display": "Procobaja "}, {"raw": -15, "display": -15},
         {"raw": "SPOILERS", "display": "SPOILERS"}, {"raw": "SPOILERS", "display": "SPOILERS"},
         {"raw": 84.71, "display": 84.71}, {"raw": 0, "display": 0},
         {"raw": null, "display": null}, {"raw": "SPOILERS", "display": "SPOILERS"}
       ]},
      "…"
    ]
  }
  ```

  (25SU is over; this is its table shown as running, flags changed in
  memory, as the snapshot tool and the tests do.)

- `torneio.php`: `spoilers_active` is true and every `seed` is null; the
  bracket itself is shown (see [torneio](#get-resultadostorneiophp)).

The live race has no spoilers.

What a table hides is decided by the results builder alone
(`ViewerContext::publicView()`). Today that includes rule R12 of
[`results-rules.md`](results-rules.md): while spoilers apply, a table with
spoiler columns ranks nobody, so every `position` is null. The API follows
whatever the builder decides; a consumer should rely on
`spoilers_active` and on `position` being null, not on which columns show
what. Whether spoilers apply at all is the builder's rule too, and the
seeds of a bracket follow it.

## The queues

`filas.php` gives `{"queues": [...]}` and `fila.php` one queue, whose heading is
an entry of that list. What the states mean: [`filas.md`](filas.md).

| Field | Meaning |
|---|---|
| `event` | `id`, `title`, `finished` |
| `id`, `name` | the queue |
| `open` | right now; `opens_at_ms` and `closes_at_ms` are when it will change by itself, or null |
| `allows_swap`, `allows_multiple`, `calls_while_waiting`, `wait_seconds` | how it is set up |

Only in `filas.php?evt=`, the list of one event:

| Field | Meaning |
|---|---|
| `waiting_count` | how many cars are in line |
| `at_door_count` | how many were called and are awaited at the door |

Only in `fila.php`:

| Field | Meaning |
|---|---|
| `server_time_ms` | when the answer was made. Add the `Age` header to count down |
| `version` | goes up with every change; an answer with a lower one is older |
| `called` | the last number called: `number`, `car`, `team`, `called_at_ms`. Null when none was |
| `at_door` | the numbers awaited at the door, with `until_ms`, null when there is no limit |
| `waiting` | the line, first to last: `number`, `car`, `team`. `team` is null when the car is no longer in the event |

## The permanent teams

The teams that come back year after year, of the program the address is for.
Which teams and cars are there: [`equipes.md`](equipes.md#the-public-pages).

`equipespermanentes.php` gives `{"teams": [...]}`, by name. Each has:

| Field | Meaning |
|---|---|
| `id` | the team; it never changes |
| `name`, `short_name` | as the team is called today. `short_name` may be null |
| `active` | false when it stopped |
| `school`, `school_short`, `school_initials` | the last two may be null |
| `campus` | null when the school has only one |
| `city`, `state`, `country` | `state` is null outside Brazil. `country` has two letters: `BR` |
| `events`, `last_year` | how many it was in, and the year of the last one |

`equipepermanente.php?id=12` gives `{"team": {...}, "events": [...]}`. `team` has
the same fields except the last two, and:

| Field | Meaning |
|---|---|
| `founded`, `text` | the year, and what the team says of itself: plain text, never HTML. Null when nobody said |
| `links` | its own pages: `kind` (`site`, `instagram`, `facebook`, `youtube`, `linkedin`, `tiktok`) and `address`, `http` or `https` |

`events` has the latest first, each with `event` (`id`, `title`, `year`, `type`,
`location`, `dates`, as in `evento.php`) and `cars` (`number`, and the `name` it
had there). A team that isn't on this address is a `404 not_found`.

## Caching

Every successful answer is `Cache-Control: public, max-age=N, s-maxage=N`:
a browser and Cloudflare may reuse it for N seconds. With N = 5 this server
sees one request per URL every five seconds, however many people are
watching. The numbers are in `Baja\Api\Resultados\CachePolicy`:

| Answer | N |
|---|---|
| `corrida.php`, `fila.php` while the event is not finished | 2 |
| everything else while the event is not finished | 5 |
| everything once the event is finished | 300 |
| `equipespermanentes.php`, `equipepermanente.php` | 300 |

"Finished" is `status.finished` of `evento.php` (the event's `finalizado`
flag) and nothing else; `default_event` plays no part.

So polling faster than N gains nothing. The live race can be up to about
4 s old: the feed keeps its own answer 2 s in Redis, then the edge 2 s;
the clock fields carry `server_time_ms` for that reason.

Errors (`400`, `404`, `405`, `500`) are `Cache-Control: no-store`.
Caching one could serve it to people whose request was fine: the cache key
below leaves out unknown parameters, so `?…&junk=1` and the plain URL
share a key. A `429` comes from the rate limiter before the endpoint runs
and has no `Cache-Control` at all, which the cache rule below also treats
as "do not cache".

An answer depends only on its path and documented parameters: no session
(nginx serves these with `SKIP_AUTH`, so no cookie is read or set), no
`Vary: Origin` (the CORS header is the same `*` for everybody).

## Rate limits

Per client and per endpoint, **120 requests a minute** (9000 in `fila.php`,
because a venue's phones share one address; sliding window;
`Baja\Api\RateLimiter::LIMIT_RESULTADOS`, next to the API's other limits):
polling each endpoint once a second, all six at once, fits with room for
retries. Past it, `429`:

```json
{"error":"Too Many Requests","message":"Limite de requisições excedido. Tente novamente em 12 segundos.","retry_after":12}
```

with `Retry-After` in seconds. Answers carry `X-RateLimit-Limit`,
`-Remaining` and `-Reset`; on an answer served from Cloudflare's cache they
describe whoever caused the cache miss, so ignore them unless you get a
`429`.

Only requests that reach the server count, and with the cache rule below
most do not: the limit is a backstop for someone defeating the cache, not
the defence. The client is its IP (`RateLimiter::clientIdentifier()`;
behind Cloudflare nginx restores the real one), so a venue putting many
phones behind one address shares one allowance. There are no API keys yet;
when there are, a key will replace the IP in that one function.

## Cloudflare cache rule (after deploy)

`s-maxage` does nothing by itself: Cloudflare does not cache `.php`
answers by default. After the deploy that brings this API, create a Cache
Rule on the zone:

- **When incoming requests match:** Hostname equals `api.<domain>` **and**
  URI Path starts with `/resultados/`.
- **Cache eligibility:** Eligible for cache.
- **Edge TTL:** "Use cache-control header if present, bypass cache if not".
  The origin's `s-maxage` then decides (2, 5 or 300 s), and the errors'
  `no-store` keeps them out.
- **Browser TTL:** respect origin.
- **Cache key:** keep the host in it. It is there by default, and choosing
  query string parameters below does not take it out. Two programs' APIs on
  two hosts then never share an answer. A new host only needs adding to the
  hostname match above.
- **Cache key → Query string:** include only `evt`, `id`, `p`, `display`.
  Junk parameters then cannot make new cache entries: they do not change
  the key, so such a request is answered from the cached copy of the plain
  URL, or, on a miss, reaches PHP and gets an uncached `400`.

Check it: `curl -sI 'https://api.<domain>/resultados/evento.php?evt=26BR'`
twice; the second must say `cf-cache-status: HIT`. A `BYPASS` or `DYNAMIC`
means the rule does not match. Do the same for `corrida.php` within 2 s.

The app serves the same endpoints at `app.<domain>/api/resultados/`, and has a
rule of its own with these settings: see [`dev-workflow.md`](dev-workflow.md#cloudflare).
So does each other program's results site ([`program-sites.md`](program-sites.md)),
with that program's events only.

The existing rule for `resultados.<domain>/contagem_feed.php` (see
[`contagem.md`](contagem.md), deploy notes) is still needed for overlays
that call the feed directly.

## Stability

This is a contract: within `/resultados/`, fields are **added**, never
renamed, removed or retyped. A consumer must ignore fields it does not
know. Lists of words (`state`, `status`, `type`, slot `type`) may gain
values; a word the lap counting adds later is passed on as the counting
spells it, so handle unknown values rather than fail. An incompatible
change would be a new path.

## Developing and testing

- Endpoints: `baja-php/api/resultados/*.php`, each a few lines over
  `Baja\Api\Resultados\Endpoint::serve()` (CORS, strict query string,
  errors, cache headers). The work is in
  `baja-php/src/Baja/Api/Resultados/*Endpoint.php`; each has a `shape()`
  that turns already-loaded data into the JSON body, with no database.
- nginx: `baja-infra/nginx/templates/baja-app-api.conf.template`, the
  `/resultados/` location (`SKIP_AUTH`).
- Generated docs (`GET /` on the API host): regenerate with
  `docker compose exec --user "$(id -u):$(id -g)" baja-app php -r "require 'vendor/autoload.php'; Baja\Api\GenerateDocs::generate();"`.
  Category text in `Baja\Api\ApiDocsConfig`.

Tests, inside the app container except the last one:

| What | Where | Run |
|---|---|---|
| JSON shaping, query string, errors, cache times, rate-limit buckets (no database) | `baja-php/tests/Unit/Api/` | `vendor/bin/phpunit --testsuite unit` (CI) |
| Against the dev seed, read-only: every 26BR table equals the builder's public one, 25SU during spoilers too; the tournament; the lap-counted prova; 404s | `baja-php/tests/Api/Resultados/Db/` | `vendor/bin/phpunit --testsuite results-api-db` (CI, Results snapshots job) |
| A real counted race | `baja-php/tests/Contagem/Db/PublicResultsApiRaceTest.php` | `BAJA_TEST_DB=1 vendor/bin/phpunit --testsuite db` |
| Over HTTP: routing, headers, no cookie, CORS, methods | `baja-php/tests/Api/results-http-test.sh` | on the host: `baja-php/tests/Api/results-http-test.sh http://api.baja.local` |

Response times on the dev stack, for the largest tables (51 to 69 rows, 23
provas): `26BR_GER` 12 ms in PHP, 16 ms median over HTTP through nginx and
the rate limiter (p95 18 ms); `23BR_GER` 10 ms and 17 ms. With
`display=1` the same.
