# 2. The app has its own API, on its own host

December 2026. In force. The rules themselves are in
[app-api.md](../app-api.md); this page is about why they are so.

## Situation

The app is plain files ([decision 1](0001-static-front-end.md)), so everything
it knows comes from an API. People log in with the forum's accounts, and that
does not change. The judge area's PHP answers with pages and redirects, which
an app cannot use.

## Decision

`/api/app/`, in PHP, on the same host as the pages, using the forum's session.

- **Same host as the pages.** The browser sees one site: no CORS, and a request
  that saves something can be required to come from our own pages.
- **The forum's session, no token of our own.** One login for the forum, the
  judge area and the app. Logging out of one logs out of all.
- **One endpoint per screen, not one per table.** On a bad connection each trip
  to the server is slow. A screen that needs five answers in a row takes five
  times as long, and can fail halfway.
- **Every endpoint says who may call it.** There is no default, so forgetting is
  a failing test and not an open door. The checks are made in one place, before
  the endpoint's own code.
- **Errors in one shape, always JSON,** also when PHP crashes or is down. The
  app can then always say something useful.
- **Limits per person, not per address.** At an event dozens of judges share one
  internet address.
- **A contract written by hand** (`app-api.yaml`). The PHP tests compare every
  answer with it, and the app's types are generated from it, so neither side can
  change alone.

## What it costs

- An endpoint serves one screen. Two screens that need the same thing share a
  PHP class, not an address.
- Each new endpoint is written twice: the code and the contract.
- The app only works on a host under our domain, because the forum's cookies
  are only sent there.

## Not chosen

- **Adding a login to the public results API:** its answers are cached for
  everybody at Cloudflare. One mistake there would show one person's data to
  the next. Kept apart, `/api/app/` is never cached at all.
- **An address that runs several calls at once:** permissions and errors get
  harder to follow, for what one endpoint per screen already gives.
- **Tokens (JWT):** a second login system, with its own expiry and its own way
  to be stolen.
