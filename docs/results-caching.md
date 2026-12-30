# Results caching

What `resultados.<domain>` answers and who may keep a copy, and how a judge
gets past the spoilers there (BAJAAPP-23).

The results tables are in the app since BAJAAPP-146, and their old addresses
only lead there ([`results-address.md`](results-address.md)). So no page of
this address is kept by a cache any more, with one exception:

| Answer | `Cache-Control` |
|---|---|
| `contagem_feed.php`, the race for the broadcast | its own, see [`contagem.md`](contagem.md); it has its own rule at Cloudflare |
| an address that leads to the app, sent by nginx | `no-cache` |
| anything made with a forum session (judges, below) | `private, no-store` |

What the app shows comes from the public API, whose cache times are in
[`results-api.md`](results-api.md).

## Answers made with a forum session

`src/bootstrap.php` sends `Cache-Control: private, no-store` for every request
that is given the forum session, on every address: the judge area, the old
results pages, the certificates. It does so before the session is read, so a
page that refuses, redirects or stops with an error says the same. A page
does not send the header itself. One that needs another (a file to download, for example)
sends its own after `bootstrap.php`, and that one counts.

Both headers are written in one class, `baja-php/src/Baja/Site/CachePolicy.php`.
Its `send()` is for the old results pages: public without a session, private
with one. "With a session" is either check saying so: `SKIP_AUTH`, read as
`bootstrap.php` reads it, or `$user` being set (the session shim was loaded).

## How a request is served

```
visitor ──► Cloudflare ──► nginx (resultados vhost) ──► baja-app (PHP)

1. nginx: is the baja_staff cookie EXACTLY <value>?
     no  → a redirect to the app, without PHP
     yes → SKIP_AUTH=0: PHP reads the forum session

2. PHP: is the user in the resultado's authorized_users (or a developer),
        while spoilers apply?
     no  → a redirect to the app
     yes → the old page, past the spoilers
```

The map is at the top of
`baja-infra/nginx/templates/baja-app-resultados.conf.template`.

## The staff cookie

`baja_staff=<value>`, where `<value>` is `STAFF_COOKIE_VALUE` in
`baja-infra/.env`. The code is `baja-php/src/Baja/Auth/StaffCookie.php`.

- **Who gets it:** users with judge permissions, meaning a user row in the
  results database holding `index` (the judge area) or `admin`. Team
  members also log in to the forum, and some have a row for the queue
  (fila), but never `index`; they do not get it.
- **When:** on every page that loads the forum session (`src/bootstrap.php`
  calls `StaffCookie::sync()`), except on the API vhost. A login on the
  forum lands the judge on `juiz/index.php` (or the fila), so that page
  load sets it. Because every such page checks it, a new value in `.env`
  reaches judges on their next page in the judge area, without logging in
  again. The phpBB extension did not change; no forum rebuild is needed.
- **Cleared:** on logout (`Baja\Session::endSession`), and on any page with
  a session whose user is not a judge, or with no user at all.
- **Attributes:** domain `.<BAJA_DOMAIN>` (so the resultados host sees it),
  `Path=/`, `HttpOnly`, `SameSite=Lax`, `Secure` when the site runs on
  https (`LISTEN_MODE=listen-tls`, or `listen-proxied` on staging behind
  Caddy; the dev stack is plain http, where a Secure cookie would be
  dropped). It lasts 30 days, so that phpBB's
  "remember me" judges keep it across browser restarts.
- **The value:** letters and digits, at least 32. Generate it with
  `openssl rand -hex 24`. Anything else counts as unset, and then nobody
  gets the cookie.

### Why a faked cookie is harmless

The cookie is not a credential. Its only effect is that the server looks at
the session. Who sees past spoilers is decided from the real forum session, every
time.

| Request | What happens |
|---|---|
| No cookie, or a wrong value | nginx sends the redirect to the app. Same as everybody. |
| The right value, no judge session | nginx loads the session, PHP finds no authorized user: the redirect to the app, with `private, no-store`. Only costs the server one request to PHP. |
| The right value and a session in that resultado's `authorized_users` | While spoilers apply, the old page, past them, `private, no-store`. This needs the judge's own forum login. |

Keep the value out of chats and screenshots all the same, and rotate it if it
leaks: whoever has it makes the server do more work per request.

## The rule at Cloudflare that is not needed

An older version of this page asked for a cache rule called `Public results
pages`. Every address it names now answers `no-cache`, `private, no-store` or
404, so it keeps nothing and can be deleted (dashboard → the zone → **Caching →
Cache Rules**). The rule of `contagem_feed.php` stays.

## Setting the value

1. Generate it: `openssl rand -hex 24`.
2. Put it in the production `baja-infra/.env` as `STAFF_COOKIE_VALUE=...`.
   Without it `docker compose` refuses to run at all, with a message naming
   the variable.
3. Recreate both containers, baja-app first, then restart nginx so that it
   resolves baja-app's new address (see dev-workflow.md, the 502 FAQ):

   ```
   cd baja-infra
   docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d baja-app nginx
   docker compose restart nginx
   ```

4. Judges get the cookie on their next page in the judge area.

To change the value, do the same, outside event hours: until a judge opens the
judge area again, the old results pages send them to the app.

## Tests

Each has a comment saying what it checks and why.

- **Unit, no database** (part of `--testsuite unit`, run in CI):
  `baja-php/tests/Unit/Site/CachePolicyTest.php` (the headers) and
  `baja-php/tests/Unit/Auth/StaffCookieTest.php` (who gets the cookie).

- **Over HTTP, in CI:** `baja-php/tests/Contagem/Db/HttpJudgeSiteTest.php`:
  the pages of the judge site send `private, no-store`, once.

- **Against the dev stack:** `baja-php/tests/results-caching/http-test.sh`.
  It needs nginx and PHP both in the path, so it is not in CI. It loads a
  made-up event, 29NE, with spoilers on (`fixture.sql` next to it), four
  test users and their forum sessions, through `docker exec` into the app
  container, and removes them at the end. It checks who is sent to the app and
  who gets the old page (no cookie, a wrong cookie, the right cookie with no
  session, with an authorized session and with other sessions; spoilers on and
  off; event over), and that the cookie is set for judges only and cleared on
  logout. Run it from the host:

  ```
  baja-php/tests/results-caching/http-test.sh http://resultados.baja.local http://juiz.baja.local
  ```

  Without hosts-file entries, add
  `CURL_EXTRA="--resolve resultados.baja.local:80:127.0.0.1 --resolve juiz.baja.local:80:127.0.0.1"`.
  Set `APP_CONTAINER` if your app container is not called `baja-app`. It
  refuses to run unless that container has `ENV=dev`.

- **Results snapshots** still run the public path, unchanged
  ([`results-snapshots.md`](results-snapshots.md)).

## Known limits

- Logging out from the forum's own pages (not the judge area's Logout)
  leaves the cookie until the judge's next page with a session. Harmless:
  without the session it shows nothing.
- The legacy Apache `.htaccess` in `resultados/` still marks only
  `prova.php`; nginx is what runs everywhere.
