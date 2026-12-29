# The official clock

`/relogio`, on Baja's app and on Fórmula's results site, shows Brasília's time
by the server's clock. The old address, `resultados.<domain>/clock.php`, leads
to it (BAJAAPP-148).

## How it is set

The page asks `/api/hora`, which nginx answers by itself with its own time
(`$msec`), without PHP:

```
$ curl -s https://app.bajasaebrasil.net/api/hora
{"server_time_s":1806498600.123}
```

The answer took some time to arrive, and the page cannot know how much of it was
on the way there and how much on the way back. It supposes half and half, so it
may be wrong by at most half of the round trip. That is why it asks more than
once and uses the quickest answer.

From then on it counts with `performance.now()`, which nobody can set. The time
and the time zone of the phone are never shown and never used for the time.

| When | Questions |
|---|---|
| The page opens | 5, one after the other |
| Every 30 minutes, plus up to 1 at random | 3 |
| Back on the screen after more than 5 minutes | 3 |
| The device slept | 3 |
| No answer | again after 10 s, then 20, 40 and so on up to 5 min, with a random part |
| The page is not on the screen | none |

`clockKeeper.ts` decides when, `serverTime.ts` works out the time and
`texts.ts` writes it, all in `baja-web/src/lib/screens/relogio/`.

## What the line under the time says

| Line | Meaning |
|---|---|
| `± 0,1 s` | How wrong it may be at most: half of the round trip, plus 0.05 s for each 1000 s since then (a cheap quartz drifts up to 50 parts in a million) |
| `± 0,2 s. Sem sinal, acertado às 10:32.` | The last question got no answer. It goes on counting |
| `Horário não confirmado. Acertado pela última vez às 10:32.` | The device slept, its count may have stopped, and there is no signal to check. The time is grey |
| `Sem sinal. O relógio ainda não foi acertado.` | Never set. There is no time on the screen, only dashes |

A correction under one second is spread over some seconds: the time runs up to
5% quicker or slower, so no second is shown twice. A larger one is made at once.

The server's own clock is the reference. If it is wrong, so is this page:
`timedatectl` on the server must say `System clock synchronized: yes`.

## Load

300 phones with the page open ask 300 × 3 questions every 30 minutes, about 30
a minute, and 1500 once when all of them open it. The old page asked about 3000
a minute.

## Cloudflare must not keep the answer

nginx sends `no-store`, and none of the cache rules covers this address. After a
deploy, and after any change to the cache rules, run this twice:

```
curl -s -D - https://app.bajasaebrasil.net/api/hora | grep -iE 'cf-cache-status|cache-control|server_time'
```

`cf-cache-status` must be `DYNAMIC` or `BYPASS`, never `HIT`, and the time must
be another one the second time. A kept answer would set every phone to the same
wrong time.

If summer time ever returns to Brazil, change `BRASILIA_MS` in `texts.ts`.

## Tests

| What | Where |
|---|---|
| The time, the margin, sleep, no signal, how many questions, with an invented time | `baja-web/src/lib/screens/relogio/clock.spec.ts` |
| The screen, on a phone, a computer and a TV, on both sites | `baja-web/tests/browser/relogio.spec.ts` |
| `/api/hora` and the old address, in the three listen modes | `baja-infra/tests/app-host/run-tests.sh` |
