# Upgrading phpBB

How to move the two forums (Baja and Fórmula) to a new phpBB version, one at
a time, with `baja-infra/scripts/upgrade-phpbb.sh`.

- [Why building the image is not enough](#why-building-the-image-is-not-enough)
- [What the script does](#what-the-script-does)
- [Running it](#running-it)
- [When something goes wrong](#when-something-goes-wrong)
- [Preparing the next upgrade](#preparing-the-next-upgrade)
- [Tests](#tests)

## Why building the image is not enough

A forum has two halves, and each is upgraded in its own way.

| Half | Where it lives | What upgrades it |
|---|---|---|
| Code: PHP files, styles, extensions | the volumes `phpbb_baja_html` and `phpbb_formula_html` | copying files from the new image |
| Content: posts, users, settings | MySQL, `phpbb_baja` and `phpbb_formula` | phpBB's `db:migrate` |

Docker fills a volume from the image only when it creates the volume. After
that, a new image changes nothing in the forum.

**Never use `docker compose down -v` for this.** It deletes the volumes:
`config.php`, the smilies, ranks and extensions the admins added, and Redis.

## What the script does

For one forum, in this order:

1. Prints the version of the files, the database and the new image. Stops if
   there is nothing to do, or if it would be a downgrade.
2. Lists what would change and what stays, and asks.
3. Stops the forum and its cron sidecar. The other forum, nginx, MySQL and
   the judge area stay up.
4. Dumps the forum's whole database, then saves the volume's code.
5. Copies the new files in and deletes the ones phpBB dropped.
6. Runs `db:migrate` as `www-data` and purges the cache.
7. Starts both containers, then checks the versions, the extensions and the
   forum's page.

The dump is taken after the stop, so a rollback loses nothing written before
the upgrade. The nightly backup cannot replace it: it leaves out sessions,
"Lembrar-me" keys and the search index.

### What it never touches

`config.php`, `files/`, `images/avatars/upload/` and `store/`.

It deletes a file only if it was part of the previous phpBB (the image
carries that version's file list) or of an extension or language pack our
image brings. Everything else in the volume stays, and is listed. Extensions
and styles that are not ours get a question of their own, because they may
not work with the new version.

If somebody edited a core file by hand, the upgrade replaces it. The script
lists those files first, and the saved code keeps the edited version.

### Where it keeps things

`/srv/baja/phpbb-upgrade/<forum>/<date>/` on the servers,
`baja-infra/backup-local/phpbb-upgrade/` in dev, or `PHPBB_UPGRADE_DIR`:

| File | What it is |
|---|---|
| `dump.sql` | the database before the upgrade. **Personal data** |
| `code.tar.gz` | the code before the upgrade, without `config.php` and uploads |
| `state` | how far the upgrade got |
| `plan.txt`, `migrate.log` | what was going to change; what `db:migrate` said |

Delete the folder once you are sure you will not go back.

## Running it

From `baja-infra/`, on the version you want to install:

```
docker compose build phpbb-baja
scripts/upgrade-phpbb.sh baja --dry-run
scripts/upgrade-phpbb.sh baja
```

The same for `formula`. On a server:

- **Not during an event.** While the Baja forum is down, judges who are
  logged in keep working, but nobody can log in or resume a session.
- Run it inside `tmux`, so that a lost connection does not interrupt it.
- Do staging first, and look around the forum before production.

To go back:

```
scripts/upgrade-phpbb.sh baja --rollback
```

A rollback loses everything written to that forum since the upgrade. Files
uploaded meanwhile stay on the disk, but no post points to them.

## When something goes wrong

**It stopped before copying.** Nothing changed, and it started the forum
again by itself. Fix what it complained about and run it again.

**It stopped later, or the connection dropped.** The forum stays stopped on
purpose: old and new code may be mixed. Run the same command again and it
continues, or run it with `--rollback`.

**"This image upgrades from X, not from Y."** The image has the file list of
another version. Set `PHPBB_PREVIOUS_VERSION` and `PHPBB_PREVIOUS_SHA256` in
that forum's Dockerfile to what the forum runs, and build again.

### Files and database disagree

The script refuses when the two are on different versions and no upgrade is
unfinished. Usually somebody restored an older database into an upgraded
forum. If the **database** is the older one, take a dump, then:

```
docker compose exec phpbb-baja su-exec www-data php bin/phpbbcli.php db:migrate
docker compose restart phpbb-baja
```

If the **files** are the older ones, the volume was replaced. phpBB cannot
take a database back to an older version: restore a dump from that version.

## Preparing the next upgrade

1. Read phpBB's changelog (`docs/CHANGELOG.html` in the package) from our
   version to the new one. Look for changes to sessions, cookies, login,
   routes and `docs/nginx.sample.conf`, because the judge area reads phpBB's
   sessions and users directly (`baja-php/src/Baja/Auth/`).
2. In **both** Dockerfiles, move the current version to
   `PHPBB_PREVIOUS_VERSION` and `PHPBB_PREVIOUS_SHA256`, and set
   `PHPBB_VERSION` and `PHPBB_SHA256`. The SHA-256 is published next to each
   package on `download.phpbb.com`.
3. Check the three pinned extras in the same files for a matching version:
   the pt_br language pack, `vse/abbc3` and `bakasura/xforwardedfor`. If you
   add an extension to the image, add its folder to `bundled_dirs` in
   `baja-infra/docker/phpbb/code-sync.sh`.
4. In `baja-infra/tests/phpbb-upgrade/stack-test.sh`, set `OLD` and `NEW`,
   and move `OLD_REF` (there and in `.github/workflows/ci.yml`) to the last
   commit on the version you are leaving. The test also names a core file
   the new version drops; choose one from the dry run.
5. Update the dev databases, `baja-infra/mysql/init/03-*.sql` and `04-*.sql`:
   load them, run `db:migrate`, and bring over only what it changed. Without
   this, a fresh dev stack has new code on an old database.
6. Run the tests, then staging, then production.

## Tests

`baja-infra/tests/phpbb-upgrade/stack-test.sh` starts real forums on the old
version and upgrades them. It has three parts, which run at the same time and
do not disturb a dev stack; CI runs all three. The top of the file says what
each one covers and how to run one alone.
