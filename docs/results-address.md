# The old results address

`resultados.<domain>` was the results site. Its pages are in the app now, at
`app.<domain>/resultados`, but years of posts, favourites and notifications
link to the old address. Whoever opens one arrives at the same result in the
app (BAJAAPP-146).

| Old address | Opens in the app |
|---|---|
| `/` | `/resultados` |
| `/26BR`, `/26BR/` | `/resultados?evt=26BR` |
| `/26BR/prova.php?id=26BR_GER`, `/prova.php?id=26BR_GER` | `/resultados?evt=26BR&r=26BR_GER` |
| `/26BR/torneio.php?id=26BR_SPR` | `/resultados?evt=26BR&r=26BR_SPR` |
| `/26BR/prova.php?id=ACE` (no event in front of the code) | `/resultados?evt=26BR` |
| `/prova.php?id=ACE` | `/resultados` |
| `/clock.php`, `/26BR/clock.php` | `/relogio`, the official clock ([`relogio.md`](relogio.md)) |
| any other page, `/26BR/mapa.php` | the event, or `/resultados` |

- **The event comes from the resultado's code** when it has one, else from the
  path. An event or resultado that does not exist is the app's to say.
- **Only codes go on.** The target is always our own domain, and any other
  parameter (`fbclid`) or value is dropped.
- **302 and `no-cache`**: nobody remembers where an address leads, so it can
  lead somewhere else later.

## What still answers there

| Page | Why |
|---|---|
| `overlay.php`, `overlaydata.php`, `contagem_feed.php` | The broadcast uses these addresses. |
| `notificacoes.php`, `OneSignalSDKWorker.js`, `manifest.json` | A phone's subscription belongs to the address it was made on. |
| `prova.php`, `index.php`, `index_juiz.php`, `prova_juiz.php` | Only for a judge who sees past the spoilers; see below. |

The app's menu links to the notifications
(`menuLinks` in `baja-web/src/lib/sites/baja.ts`).

The icon on a phone's Home Screen opens `start_url` of `manifest.json`. It is
`/notificacoes.php` because an iPhone only allows notifications inside the icon,
and `/` leaves for the app, which is another address.

## Judges and the spoilers

The app shows everybody the public's view. A judge who may see past the
spoilers of a resultado (its `authorized_users`, or a developer) still gets the
old page of it, while the event has spoilers on and is not finished. In every
other case judges go to the app too.

```
no staff cookie     nginx answers with the redirect, without PHP
staff cookie        PHP knows who it is: Baja\Site\ResultsInTheApp
                      sees past them, and there are any  ->  the old page
                      anybody else                       ->  the app
```

Everything PHP answers there is `private, no-store`: no page seen past the
spoilers reaches a public cache. The old menu (`/26BR/`, and the judge area's
"Resultados" link, `index_juiz.php`) follows the same rule: it opens for a judge
with at least one such resultado in the event.

The rule for the addresses is written twice, in
`baja-infra/nginx/templates/baja-app-resultados.conf.template` and in
`ResultsInTheApp::address()`. Change both.

## Tests

| What | Where |
|---|---|
| Every kind of old address, strange values, in the three listen modes | `baja-infra/tests/app-host/run-tests.sh` |
| Who gets the old page, and that nobody keeps it | `baja-php/tests/results-caching/http-test.sh` |
| The same two rules, without a server | `baja-php/tests/Unit/Site/ResultsInTheAppTest.php` |
| An old link in a real browser, on a phone and a computer | `baja-web/tests/browser/enderecos-antigos.spec.ts` |
