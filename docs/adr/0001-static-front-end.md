# 1. The app is a static site

December 2026. In force.

## Situation

New screens (volunteers, score entry) need more interaction than our PHP pages
give comfortably: forms that keep what was typed, live updates, good use on a
phone. They will be maintained by volunteers, a few hours at a time, and used
at events where the connection is bad and nobody has time to restart a server.

## Decision

The app in `baja-web/` is written in SvelteKit and TypeScript and built into
plain HTML, CSS and JavaScript files. nginx serves them at `app.<domain>`. No
Node server runs in production.

## Why

- **Less to break.** A file server has no memory to leak and no process to
  hang. During an event only PHP and the database need watching, as before.
- **One place decides who may do what.** With a Node server in the middle,
  permissions would tend to be checked there too, and the two would drift apart.
  Here PHP decides, always.
- **Svelte is short to read.** A screen is one file with HTML, a little logic
  and its styles.

## What it costs

- A page is empty until its data arrives, so every screen has a loading state
  with the final sizes reserved.
- Only addresses known when the app is built exist. What a screen is showing
  goes after the `?` (`/resultados?evt=26BR`).
- Search engines and link previews see the page without its data. Fine for a
  tool behind a login; to be reconsidered before the public site moves here.
- Every change to the app needs a new image, not only a `git pull`.

## Not chosen

- **More PHP pages with JavaScript on top:** what we have. Each page solves
  forms, errors and phones again, in its own way.
- **Growing `baja-js` (Next.js):** it runs a Node server, and holds the public
  landing page, which should not depend on the judges' screens or the reverse.
