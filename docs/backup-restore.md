# Backups and restore

Written for whoever is on call, not for whoever wrote it. If you are
reading this at 2am during an event, start at
[Something is broken right now](#something-is-broken-right-now).

What is backed up: the three databases (`baja_resultados`, `phpbb_baja`,
`phpbb_formula`), each forum's attachments and uploaded avatars, the timer
sounds generated on the server, volunteers' photos, the LGPD erasure log, and, once an event
is finished, a frozen copy of its published results. What is not, and
why, is in [What is not in the backups](#what-is-not-in-the-backups).

The rows about people, the volunteers' area, people's devices and what people
wrote about their certificates are **only in the daily copies**, for 35 days. The
monthly and yearly ones have those tables, empty: [Two copies of `baja_resultados`](#two-copies-of-baja_resultados).

---

## Something is broken right now

**A database is gone or corrupted.** → [Restore a database](#restore-a-database)

**The whole server is gone.** → [Restore onto a fresh server](#restore-onto-a-fresh-server)

**Forum attachments or avatars are gone.** → [Restore files](#restore-files)

**A push monitor says the backup is down.** → [When Kuma alerts](#when-kuma-alerts)

**You are setting the backups up on a server for the first time.** → [Setting up a new server](#setting-up-a-new-server)

**You are about to score a session and want a snapshot first.**

```
cd /srv/baja/baja-sae-brasil-online/baja-infra
docker compose -f docker-compose.yml -f docker-compose.prod.yml --profile tools run --rm backup
```

That is safe to run at any time. It takes a consistent snapshot without
locking writers, so scoring can continue while it runs. Do it before and
after every scoring session — the nightly run gives a 24-hour RPO, which
is the wrong answer on results day.

In production and on staging every `docker compose` command in this
document needs `-f docker-compose.yml -f docker-compose.prod.yml`: the
prod overlay is what mounts the forum uploads from `/srv/baja` into the
backup container. Without it the backup archives the empty mount points
instead. `scripts/backup-run.sh` adds it by itself whenever `ENV` is not
`dev`.

---

## What runs, and when

| Job | When | Where | Alerts via |
|---|---|---|---|
| Backup: databases, files, erasure log | 04:00 America/Sao_Paulo, daily | host cron → `scripts/backup-run.sh` | `KUMA_PUSH_URL_BACKUP` |
| Event archives (BAJAAPP-67) | right after the backup, same script | host cron → `scripts/backup-run.sh` | `KUMA_PUSH_URL_ARCHIVE` |
| Verify | 05:30 Tuesdays | host cron → `scripts/verify-run.sh` | `KUMA_PUSH_URL_VERIFY` |
| Prune | daily | Google Apps Script | `KUMA_PUSH_URL_PRUNE` |
| Notifications leave (not a backup: [notificacoes.md](notificacoes.md#when-the-monitor-alerts)) | about every minute | the `push-worker` container | `KUMA_PUSH_URL_PUSH` |
| Volunteer e-mails leave (not a backup: [voluntarios.md](voluntarios.md#when-something-is-wrong)) | about every minute | the `email-worker` container | `KUMA_PUSH_URL_EMAIL` |
| Secondary copy (optional) | whatever its operator chooses | outside the VPS, read-only account | a check that does not run on the same machine — see [Secondary copies](#secondary-copies) |

Each nightly run produces **one artifact per database (two for
`baja_resultados`), one per file set, one for the erasure log**, a `.sha256`
sidecar for each, and **one manifest** covering all of them:

```
daily/20261025T070000Z/
    baja_resultados.sql.gz.age        baja_resultados.sql.gz.age.sha256
    baja_resultados-reduced.sql.gz.age    baja_resultados-reduced.sql.gz.age.sha256
    phpbb_baja.sql.gz.age             phpbb_baja.sql.gz.age.sha256
    phpbb_formula.sql.gz.age          phpbb_formula.sql.gz.age.sha256
    phpbb_baja-files.tar.gz.age       phpbb_baja-files.tar.gz.age.sha256
    phpbb_formula-files.tar.gz.age    phpbb_formula-files.tar.gz.age.sha256
    baja-app-sons.tar.gz.age          baja-app-sons.tar.gz.age.sha256
    baja-arquivos.tar.gz.age          baja-arquivos.tar.gz.age.sha256
    erasure-log.jsonl.age             erasure-log.jsonl.age.sha256
    manifest.json

secrets/20261020T070000Z/            <- only on nights the .env changed
    env.age   env.age.sha256   env.json
```

`secrets/` holds the stack's `.env`, encrypted to the **escrow key
only**. A new copy is uploaded only when the `.env` changed since the last
one; every night's manifest names the copy that matches that night's
`.env` (`env.folder`, `env.sha256`). See
[Secrets](#secrets-where-they-live-and-how-they-come-back).

| File set | What it holds | Where it lives in production |
|---|---|---|
| `phpbb_baja-files`, `phpbb_formula-files` | `files/` (attachments) and `images/avatars/upload/` (avatars) | `/srv/baja/phpbb-<forum>/files`, `/srv/baja/phpbb-<forum>/avatars` |
| `baja-app-sons` | `gerados/`, the timer sounds made by text to speech | `baja-php/juiz/sons/gerados/` in the checkout |
| `baja-arquivos` | `fotos/`, volunteers' photos. Personal data | `/srv/baja/arquivos/fotos` |

The run id is UTC (`T070000Z` is 04:00 in São Paulo).

**The manifest is uploaded last, and its presence is what marks the run
complete.** A folder without one is a partial upload, not a backup. The
same rule holds for each event archive under `events/`.

### Two copies of `baja_resultados`

| File | What it has | Where it goes |
|---|---|---|
| `baja_resultados.sql.gz.age` | every table | `daily/` only |
| `baja_resultados-reduced.sql.gz.age` | the same tables and triggers. Those on the "only daily" list come **empty** | `daily/`, `monthly/`, `yearly/` |

**Each one is enough by itself.** A restore uses one of them, never both: the
complete one if there is a daily copy, the reduced one if not. The reduced one is
in `daily/` too so that the weekly check restores it.

The "only daily" list, `backup_daily_only_tables` in
[`scripts/backup-tables.sh`](../baja-infra/scripts/backup-tables.sh), has:

- `pessoa*`: a person's record, and what hangs from it;
- `voluntario_*`: the whole volunteers' area, **its settings included**;
- `push_aparelho`, `push_segue` and `push_envio`: the addresses of people's
  devices, and what follows from them;
- `certificado_requerimento`: what people wrote because their certificate was
  wrong, with their CPF, e-mail and telephone.

**A new table must go on one of the lists of that file.** CI fails until it does.
If one reaches production on no list, its rows are only in the complete copy, the
run finishes and uploads, and then fails with the table's name, so the monitor
alerts.

**The long copies never get the complete file.** Without the reduced one, the run
fails before it uploads anything.

> **On the 1st of a month, a run that fails must be repeated the same day.** The
> monthly copy, and in January the yearly one, are made only by a run of that day
> (in UTC: until 21:00 in São Paulo).

Production's push monitors are on Healthchecks.io; the variables keep the
`KUMA_` names they were built with.

Host cron, in root's crontab in production (the deploy user's works too;
see [Setting up a new server](#setting-up-a-new-server)):

```
0 4 * * * /srv/baja/baja-sae-brasil-online/baja-infra/scripts/backup-run.sh >> /var/log/baja-backup.log 2>&1
30 5 * * 2 cd /srv/baja/baja-sae-brasil-online/baja-infra && ./scripts/verify-run.sh >> /var/log/baja-verify.log 2>&1
```

Verify starts at 05:30, after the backup and the archives have finished,
because a verify that overlaps the backup skips the run still uploading
and then fails its 26h freshness limit against the previous night's
(28h old by then), as happened in production on 2026-10-27.

---

## Keys, and who holds what

Three age recipients would be two too many, so there are exactly two, and
they exist for different reasons.

| Key | Private half lives | Used for |
|---|---|---|
| **escrow** | Offline, held by **two maintainers, separately** | The human restore drill, and a real disaster |
| **verifier** | On the VPS, used by the weekly verify stack | The automated Tuesday check |

Every data artifact — dumps, file sets, erasure log, event archives — is
encrypted to **both**, always, by one function (`backup_encrypt` in
`scripts/backup-lib.sh`). That is not redundancy for its own sake: the
escrow private key never touches a server, so if it were not already a
recipient on every artifact, the day you need it you could not add it
retroactively.

The one exception is the copy of the `.env` under `secrets/`: it is
encrypted to the **escrow key alone** (`backup_env_stage`). The verifier
key lives on the server, and the server must never be able to read a copy
of its own secrets from the Drive; nothing on the server ever decrypts it,
and the verify stack checks it without a key (one recipient, checksum).

Only public halves (`age1...`) ever appear in `.env`. The backup refuses
to start if it finds an `AGE-SECRET-KEY` there, or if the two recipients
are the same key.

> **If you hold the escrow key**: it is useless without this document, and
> this document is useless without it. Keep them findable by the other
> holder. The twice-yearly drill exists to prove that both are still true.

Google identities, deliberately three:

| Identity | Role on the Shared Drive | Key lives |
|---|---|---|
| `baja-backup-writer` | **Contributor** — can upload, cannot trash | VPS |
| `baja-backup-reader` | **Viewer** | verify stack, and any [secondary copy](#secondary-copies) |
| dedicated role account (not a person) | **Manager** | owns the Apps Script pruner |

The writer being unable to trash is the property that stops a compromised
VPS from deleting the backups it just wrote. Re-verify it by hand after
any permissions change — see [acceptance tests](#acceptance-tests). It is
not the same as being unable to *damage* them: see
[Known limits](#known-limits).

---

## Secrets: where they live, and how they come back

The production `baja-infra/.env` holds every password and key the stack
runs with. Until this was set up it existed in exactly one place besides
the server: one maintainer's password manager. That is one lost laptop,
or one person leaving, away from a server nobody can rebuild. So it now
lives in three places, chosen so that no single loss, and no single
compromise, decides:

| Where | What | Who can read it |
|---|---|---|
| The Shared Drive, `secrets/<run_id>/env.age` | the whole `.env`, copied whenever it changes | **only the escrow key** — not the server, not the verify stack, not the Drive accounts |
| Each escrow holder's own password manager | the **escrow private key**, and a current copy of the `.env` | that holder |
| Offline, kept by each escrow holder (printed, or on a removable drive in a safe place) | the **escrow private key** | whoever holds the paper or drive |

Two people hold the escrow role. Each keeps their own copies; neither
depends on the other's. The offline copy is the one that survives a lost
password manager account. **Updating the `.env` on the server needs no
extra step:** the next nightly run notices the change and uploads a new
copy. Updating the copies in the holders' password managers is still
worth doing in the same sitting, because the Drive copy is a night behind.

What is in the `.env` and why each matters:

| Secret | Why it cannot be lost |
|---|---|
| `STORAGE_ENCRYPTION_KEY` | `Baja\Util\Encryption` cannot decrypt anything without it, and there is no key versioning. **People's CPFs and the volunteers' sensitive answers are encrypted with it.** Without it a restored database has the CPFs and nobody can read them, and no backup repairs that. The `.env` copy is what protects it |
| the MySQL passwords | the restored databases and the forums' `config.php` (rendered at boot) expect them |
| `CERT_BACKOFF_SECRET`, `STAFF_COOKIE_VALUE`, Turnstile, SMTP, `REMOTE_KEY` | rotatable, but every one of them is a separate chore (`STAFF_COOKIE_VALUE` also lives in the Cloudflare cache rule) |
| `PUSH_VAPID_PRIVATE_KEY` | without production's, every device's notifications stop, and each person has to turn them on again ([notificacoes.md](notificacoes.md)). Staging's can be made again |
| `AGE_RECIPIENT_*`, `GDRIVE_SHARED_DRIVE_ID`, `KUMA_PUSH_URL_*` | public keys and identifiers, needed to make the restored server back itself up again |

Not in the `.env`, and therefore not in the copy:

| Secret | How it comes back |
|---|---|
| the Google service-account JSON keys (`GDRIVE_SA_WRITER_JSON`, `GDRIVE_SA_READER_JSON`) | a Shared Drive Manager issues new keys in the Cloud console for the same two accounts; the roles stay |
| the verifier age **private** key (`AGE_IDENTITY_VERIFIER`) | generate a new pair and put its public half in `.env` as `AGE_RECIPIENT_VERIFIER`. Older artifacts stay readable by the escrow key; the weekly check only ever reads the newest run |
| the Cloudflare API token files (`~/.secrets/cloudflare-*.ini`, see `docs/server-migration.md`) | issue new tokens in the Cloudflare dashboard |
| Let's Encrypt certificates, the Tailscale node key, phpBB `config.php` | made again by `certbot`, `tailscale up` and the forum containers' first boot |

The escrow private key is never on a server and never in the repository.

### Restore a server from nothing

For the day there is no server, no `.env` and no maintainer's laptop:
only **an escrow private key, access to the Shared Drive, and this
public repository**.

1. **Find the newest complete run** and the `.env` copy it names:

   ```
   rclone lsd gdrive:daily | tail -3
   rclone cat gdrive:daily/<newest run>/manifest.json | jq .env
   ```

   `env.folder` is where the matching `.env` copy is (for example
   `secrets/20261020T070000Z`).
2. **Get and decrypt the `.env`**, on your own machine, never on a shared
   one:

   ```
   rclone copy gdrive:secrets/20261020T070000Z ./secrets/
   cd secrets && sha256sum -c env.age.sha256
   age -d -i /path/to/escrow.key env.age > env
   ```

   Check that `sha256sum env` equals the manifest's `env.plaintext_sha256`.
   This file is every production secret in the clear: keep it on an
   encrypted disk and delete it once it is on the new server.
3. **Build the server** per `docs/server-migration.md` ("Configuração
   Sistema", "Deploy do GIT"), cloning this repository, and place the
   decrypted file as `baja-infra/.env` (mode 0600). Set `TAILSCALE_IP` to
   the new server's.
4. **Issue what the `.env` does not hold** (table above): new
   service-account keys, a new verifier key pair (update
   `AGE_RECIPIENT_VERIFIER` and `AGE_IDENTITY_VERIFIER`), new Cloudflare
   tokens, then the TLS certificates.
5. **Restore the data**: [Restore onto a fresh server](#restore-onto-a-fresh-server)
   from step 2, with the same escrow key and the same run.
6. Once the restored server's first nightly run has uploaded, confirm
   its manifest's `env.folder` is the copy you started from (same `.env`,
   so nothing new to upload) — or a new one, if step 4 changed it.

The twice-yearly [drill](#human-restore-drill) should, at least once a
year, start from this section rather than from a running server.

---

## Setting up a new server

Everything the backups need that the repository cannot do for you: an
account, a key, or the server. This is what production was set up with;
order matters roughly top to bottom. Moving a server that already had
backups is [Restore onto a fresh server](#restore-onto-a-fresh-server);
its last steps use the cron and pruner parts of this list.

**Google (Workspace admin, or whoever owns SAE BRASIL's Drive)**
- [ ] Create the `baja-backups` **Shared Drive** (org-owned, not anyone's My Drive). Note its ID.
- [ ] In a Google Cloud project, create the service accounts `baja-backup-writer` and `baja-backup-reader`, and download a JSON key for each.
- [ ] **Enable the Google Drive API in that same Cloud project** (APIs & Services → Library → Google Drive API). It is off by default, and without it every rclone call fails with a 403 that reads like a permissions problem ("Google Drive API has not been used in project ... or it is disabled"), not like a missing switch.
- [ ] Add the writer as **Contributor** and the reader as **Viewer** on the Shared Drive.
- [ ] Create or choose the **role account** (not a person) and make it **Manager**. It owns the pruner.
- [ ] Put both JSON keys on the VPS at the paths `GDRIVE_SA_WRITER_JSON` / `GDRIVE_SA_READER_JSON` name (mode 0600).

**age keys** — see [Keys, and who holds what](#keys-and-who-holds-what)
- [ ] Generate the **escrow** pair offline (`age-keygen`). Each of the two escrow holders keeps the private key in their own password manager **and** in an offline copy (printed, or on a removable drive). Only the `age1...` public key goes into `.env` as `AGE_RECIPIENT_ESCROW`. This key alone can read the `.env` copies.
- [ ] Generate the **verifier** pair. Its private key goes on the VPS at `AGE_IDENTITY_VERIFIER` (0600); its public key goes into `.env` as `AGE_RECIPIENT_VERIFIER`. It cannot read the `.env` copies, by design.

**Push monitors** — Healthchecks.io in production
- [ ] Four checks, on a service that does not run on the VPS. Give each the same cron expression as its crontab line, in the server's time zone (America/Sao_Paulo), rather than a period: backup and event archives `0 4 * * *` with 2h grace, verify `30 5 * * 2` with 3h grace, prune daily (at the hour of its Apps Script trigger) with 3h grace. A new Healthchecks check never alerts before its first ping, so a check that has never been pinged proves nothing: run each job once by hand (below) and see it turn green. Put their ping URLs in `.env` (`KUMA_PUSH_URL_BACKUP`, `_ARCHIVE`, `_VERIFY`) and in the pruner's script properties (`KUMA_PUSH_URL_PRUNE`).
- [ ] The variables keep their `KUMA_` names from when this was built for Uptime Kuma. Any push URL that accepts a GET works: the jobs send a GET with `status`, `msg` and `ping` added to the query string, which Healthchecks.io ignores and Kuma reads.

**Production server**
- [ ] Deploy with the migration: `./propel migration:migrate` creates `evento_arquivamento`. If it is missed, admins can still edit events. They get an orange "archive not queued" warning, the error is logged, and the nightly archive monitor alerts. No finished event is queued until the migration runs.
- [ ] Create the MySQL `backup` user with the per-database grants ([MySQL backup user](#mysql-backup-user)). The init script does not run on an existing server. If an early version of the backups was ever applied by hand with `ON *.*`, revoke that.
- [ ] Create `/srv/baja/erasure/erasure-log.jsonl` as in [Erasure log](#erasure-log) (0700 folder, 0600 file, `chattr +a`). Set `ERASURE_LOG_DIR=/srv/baja/erasure`.
- [ ] Fill in the backup block of `.env`: `MYSQL_BACKUP_PASSWORD`, `MYSQL_VERIFY_ROOT_PASSWORD` (different from root's), `GDRIVE_SHARED_DRIVE_ID`, the recipients and paths above, the push URLs, and `VERIFY_MIN_ROWS_PARTICIPANTES` (production's `participantes` count minus a margin; the default is 20000).
- [ ] Measure: `sudo du -sh /srv/baja/phpbb-*/files /srv/baja/phpbb-*/avatars`. If the attachments are several GB, 35 daily copies plus monthlies may matter for Drive quota.
- [ ] Check whether either forum has ACP-uploaded smilies, ranks or icons outside the stock set. If so, bind-mount those folders and add them to the file sets.

**Cron** — a host crontab, root's or the deploy user's, never a container
- [ ] `backup-run.sh` and `verify-run.sh` drive `docker compose`, so they need the docker socket, and no container in this stack may have it: a container with the socket is root on the host, and the backup container's lack of one is part of what limits a compromise (see [Known limits](#known-limits)).
- [ ] Either crontab works. Production uses **root's** (`sudo crontab -e`), with the logs in `/var/log` as in [What runs, and when](#what-runs-and-when); root can create them, so there is nothing else to do.
- [ ] To use the **deploy user's** instead (the one that owns the checkout and is in the `docker` group), create the logs for it first: it cannot create files in `/var/log`, and if cron's redirect fails the script never starts:

  ```
  sudo install -o "$USER" -g "$USER" -m 640 /dev/null /var/log/baja-backup.log
  sudo install -o "$USER" -g "$USER" -m 640 /dev/null /var/log/baja-verify.log
  crontab -e
  ```
- [ ] Run `scripts/backup-run.sh` by hand once, then the [acceptance tests](#acceptance-tests), especially **#2: the writer cannot trash**.
- [ ] Run `scripts/verify-run.sh` by hand with production up, and note the peak memory it prints.

**Pruner** — [`baja-infra/gas/retention/`](../baja-infra/gas/retention/README.md)
- [ ] As the role account: `clasp push`, script properties, daily trigger. The directory's `.claspignore` restricts the push to `Code.js` and `appsscript.json`; check it is there before pushing, because a pushed test file breaks every run.
- [ ] One week in dry run; a person reads `retention-log/`; then `DRY_RUN=false`. The prune monitor stays silent during the dry run (it only pings on live runs). Pause it or expect the alert.

**Secrets and people**
- [ ] After the first nightly run, confirm `secrets/<run_id>/env.json` exists and the run's manifest names it (`env.folder`). An escrow holder decrypts it once, on their own machine, to prove the key works, then deletes the plaintext.
- [ ] Schedule the first [human restore drill](#human-restore-drill), by a maintainer who did not set this up, on a machine that is not the VPS. At least once a year, start it from [Restore a server from nothing](#restore-a-server-from-nothing).
- [ ] Optional: a [secondary copy](#secondary-copies) with its own snapshots, pulled with the reader account.

---

## Restore a database

This section assumes you have **only** two things: access to the Shared
Drive, and an age private key. No repo checkout, no VPS.

### 1. Get the artifact

**Take a run from `daily/` if there is one that serves.** One from `monthly/` or
`yearly/` brings back the events and results, and **nobody's record**: read
[After restoring a monthly or yearly copy](#after-restoring-a-monthly-or-yearly-copy)
before choosing it.

With `rclone` configured for the Shared Drive (the reader account is
enough):

```
rclone lsd gdrive:daily                       # list runs
rclone copy gdrive:daily/20261025T070000Z ./restore/ --progress
```

Or just download the folder from the Drive web UI.

### 2. Check it arrived intact

```
cd restore
sha256sum -c *.sha256
```

Every line must say `OK`. If one does not, the download is bad or the
artifact is — try again, and if it fails twice use the previous run.

Cross-check against the manifest, which records the same hashes:

```
jq -r '(.artifacts, .file_sets // {}) | to_entries[] | "\(.value.sha256)  \(.value.file)"' manifest.json | sha256sum -c --ignore-missing
```

`--ignore-missing` because the manifest names every file of that night, and a
folder in `monthly/` or `yearly/` has only some of them.

### 3. Decrypt and decompress

```
age -d -i /path/to/escrow.key baja_resultados.sql.gz.age | gunzip -c > baja_resultados.sql
```

In `monthly/` and `yearly/` the file is `baja_resultados-reduced.sql.gz.age`.
(Folders written before the two copies existed have `baja_resultados.sql.gz.age`
there too. They restore as they always did.)

Confirm the dump is complete before you import it — this is the check that
catches truncation, which imports without error:

```
tail -1 baja_resultados.sql        # must be: -- Dump completed on ...
```

### 4. Import

**For `baja_resultados`, first stop the service that sends the volunteers'
e-mails.** It looks at the queue every two seconds, and would at once send again
what was waiting when the backup was made. Step 8 starts it again:

```
docker compose stop email-worker
```

**Importing an artifact DROPS the database it was taken from, then
recreates it from the backup.** Everything in that database when you
import, including whatever was written since the backup, is gone.

Each artifact starts with these three statements, so restoring is one
command and does not depend on you remembering the database name:

```
/*!40000 DROP DATABASE IF EXISTS `baja_resultados`*/;
CREATE DATABASE /*!32312 IF NOT EXISTS*/ `baja_resultados` ...;
USE `baja_resultados`;
```

The first line is **not a comment**. MySQL runs whatever is inside
`/*!NNNNN ... */` (a "conditional comment"), so it drops the database.
That is deliberate: an import over existing data would merge rather than
replace, which is worse than either. It also means you never drop the
database by hand first, not even on a fresh server, where the first boot
of the MySQL container has loaded the dev seed from `mysql/init/`.

**Never edit the names in the file to restore under another name.** If
you change `CREATE DATABASE` and `USE` and miss that first line, the
import drops the live database, then loads the backup somewhere else.
That happened on staging. To look at a backup beside the live database,
see [Restore into a scratch database](#restore-into-a-scratch-database-to-inspect-or-compare).

Into the stack's MySQL, from `baja-infra/`:

```
docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD"' < baja_resultados.sql
```

On the server, `scripts/restore-db.sh baja_resultados.sql --into baja_resultados --replace`
does the same import after checking the trailer and the dump. **Prefer it:** given
a reduced copy, it refuses to empty the live tables about people unless you add
`--accept-empty-tables`, and it names the tables that came back empty. The plain
`mysql` command says nothing.

Old dumps from before the containerised stack may need
`SET FOREIGN_KEY_CHECKS=0;` prepended; see `migrate.sh` for the historical
reason (a reversed-order primary key on `prova`).

If the restored `baja_resultados` is older than the code you deploy, apply
the migrations it is missing (`./propel migration:status` lists them; the
command is in `docs/dev-workflow.md`).

### 5. Replay erasures — **do not skip this**

The artifact predates any LGPD erasure request made since it was taken.
Importing it resurrects data a subject asked to have deleted.

Replay the **newest** erasure log there is, never the one from the run you
restored: the log is append-only, so the newest copy holds every erasure
the older ones do, and the ones made since. That is the live log at
`/srv/baja/erasure/` if the server survived, or else `erasure-log.jsonl.age`
from the newest `daily/` run ([Restore the erasure log](#restore-the-erasure-log)).

```
docker compose --profile tools run --rm erasure-log replay --database baja_resultados
```

That is a dry run. Read what it plans to do, then, with credentials that
can write to the restored database:

```
docker compose --profile tools run --rm -e MYSQL_ADMIN_USER=root -e MYSQL_ADMIN_PASSWORD \
    erasure-log replay --database baja_resultados --confirm
```

If the backup is older than a table the log names (`pessoa` came with
BAJAAPP-119), the replay stops there with MySQL error 1146, and **the entries
after it are not applied**. Run the migrations on the restored database, then
replay again: repeating an erasure does no harm.

For the phpBB databases the entries are marked `manual` and the script
prints what to redo through the ACP rather than issuing SQL. That is
deliberate: deleting a phpBB user touches upwards of twenty tables and
several counters, and hand-written SQL leaves a forum that looks fine and
is quietly wrong.

### 6. Rebuild the phpBB search index — **only for `phpbb_baja` / `phpbb_formula`**

The search index is **excluded from the dumps** because it is regenerable
and large. A restored forum will have working posts and a search box that
returns nothing until you rebuild it:

**ACP → Maintenance → Search index → Create index.**

On a forum of our size this takes minutes. Do it before telling people the
forum is back. Purge the forum cache after any database restore:

```
docker compose exec -T phpbb-baja su-exec www-data php bin/phpbbcli.php cache:purge
```

**`phpbb_baja` only, before the forum opens again: no account's number may be used
twice.** Our users and volunteers are tied to the number of their forum account
([`rbac.md`](rbac.md#whose-row-is-it)). The accounts registered after the backup are
gone, and the forum would give their numbers to the next people who register,
**together with the roles**. Make it go on from above every number we know:

```
docker compose exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -t' <<'SQL'
SELECT GREATEST((SELECT COALESCE(MAX(forum_user_id), 0) FROM baja_resultados.user),
                (SELECT COALESCE(MAX(forum_user_id), 0) FROM baja_resultados.pessoa),
                (SELECT MAX(user_id) FROM phpbb_baja.phpbb_users)) + 1 INTO @next;
SET @change = CONCAT('ALTER TABLE phpbb_baja.phpbb_users AUTO_INCREMENT = ', @next);
PREPARE change_it FROM @change;
EXECUTE change_it;
SELECT @next AS next_account;
SQL
```

Expected: one number, `next_account`. Then list who lost their account:

```
docker compose exec baja-app php scripts/vincular-contas.php
```

They are under "Tied before", with `no longer exists on the forum`. When one of them
has registered again, tie their row to the new account with `--tie`.

If `baja_resultados` was restored too, or alone, run the same command: a backup from
before the numbers has rows to tie, and until then they give no access.

### 7. Sanity-check before declaring victory

```
docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "SELECT COUNT(*) FROM baja_resultados.participantes"'
```

Compare against `manifest.json`:

```
jq '.artifacts.baja_resultados.table_counts' manifest.json
```

Then generate one certificate through the web UI. That exercises the query
the whole system exists for, and it is the check that catches an import
that succeeded and mangled every accented name.

### 8. Volunteers: e-mails and dietary restrictions — **only for `baja_resultados`**

The e-mail service has been stopped since step 4. **Before it starts again**,
stop the e-mails that were waiting when the backup was made. Most have been sent
since then, and would go out a second time:

```sql
UPDATE voluntario_email SET estado = 'incerto', erro = 'restauracao' WHERE estado IN ('pendente', 'enviando');
```

Then start it: `docker compose up -d --no-deps email-worker`.

Who signed up, changed an answer or asked not to be invited after the backup
has to do it again. Do not run the invitation command before telling HR this:
the system no longer knows who was invited since the backup.

What volunteers answered about their diet is **not in the dumps**, on purpose
([why](#what-is-not-in-the-backups)). After a restore, everybody selected for a
coming event shows as "not answered" again, including who had answered.
**Nobody's old answer is lost silently, but the kitchen's list is empty**, so
if an event is near:

1. Tell HR at once. Any list for the kitchen made before the restore is still
   good, and may be the only copy.
2. People whose deadline has not passed get the next reminder by themselves,
   unless the restored database already has that reminder as sent. For the
   others, HR sets a new deadline, which has reminders of its own.

### After restoring a monthly or yearly copy

Its `baja_resultados` is the reduced one. **Complete:** events, provas, results,
teams, queues, lap counts, certificates, and the judge area's logins and roles.
**Empty:** the tables of the
["only daily" list](#two-copies-of-baja_resultados). Nothing that came back points
at a row that did not, so the site works, and new sign-ups work once the settings
are there again. After steps 5 to 8:

1. **Tell HR.** Every volunteer's record, sign-up, allocation and e-mail is gone.
   People have to sign up again, and send their photo again: photos are not in
   these copies either.
2. **Load the volunteers' settings again:** campaigns, forms, texts, e-mails and
   items. They come from the files of
   [Setting up a program](voluntarios.md#setting-up-a-program), **which are not in
   any backup, so keep them**. Whatever was changed on screen has to be changed
   again.
3. **Review the judge area's roles by hand.** The ones given because of an
   allocation are still there, but the system no longer knows that, so it no longer
   offers to take them away when somebody's place changes. This lists every role
   that is in force and ends by itself:

   ```
   docker compose exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -t baja_resultados' <<'SQL'
   SELECT u.username, r.name AS role, g.scope_type, g.scope_id, g.granted_at, g.valid_until
   FROM user_role g JOIN user u USING (user_id) JOIN role r USING (role_id)
   WHERE g.revoked_at IS NULL AND g.valid_until > NOW()
   ORDER BY g.scope_id, u.username;
   SQL
   ```

   Expected: one line for each such role, or nothing when no event is near. Take
   away, in the judge area, the ones that no longer apply. The others end on their
   `valid_until`. A role with `scope_type` `atividade` is on an activity that is
   gone. It gives access to nothing: new activities never get an old number.
4. **Notifications:** people turn them on, and choose their teams, again.
5. **Reports about certificates** that were open are gone, and their status page
   says "Protocolo não encontrado". The e-mails the staff got have only the
   protocol and the event, not who wrote: people have to write again.

The erasure replay (step 5) finds nobody to erase in the empty tables. That is
expected: run it all the same, for the tables that did come back.

### Restore into a scratch database (to inspect or compare)

To look at what a backup holds without replacing anything (what a row
was last week, whether a backup is whole, what changed since), restore it
under **another name**, beside the live database. Use
`scripts/restore-db.sh`. **Never rename the database in the dump with a
hand-written `sed`** or an editor: see step 4 for how that dropped the
live database on staging.

This needs the server (or a dev stack): the helper is in the repository
and imports through the stack's `mysql` container. Steps 1 to 3 above
give you the decrypted `.sql` and the run's `manifest.json`. Then, from
`baja-infra/`:

```
scripts/restore-db.sh restore/baja_resultados.sql --into baja_resultados_20261025 --manifest restore/manifest.json
```

It changes the database name in **every** `DROP DATABASE`,
`CREATE DATABASE` and `USE` statement, the `/*!NNNNN ... */` forms
included, checks the whole file before anything is sent to MySQL, and
imports. It refuses, with nothing imported:

- a dump without the `-- Dump completed` trailer (truncated);
- `--into` a live database (`baja_resultados`, `phpbb_baja`,
  `phpbb_formula`), unless you add `--replace`, which makes it a real
  restore (step 4); and always one live database's dump into a different
  live database;
- a dump in which anything else that MySQL would run still names the
  original database (it prints the line numbers), or that drops, creates
  or switches to any other database;
- a reduced copy with `--replace`, unless you add `--accept-empty-tables`.

At the end it prints each restored table's row count beside the
manifest's and flags any that differ:

```
[restore] restored baja_resultados as baja_resultados_20261025; row counts:
  table                              restored   manifest
  evento                                   17         17
  participantes                         31012      31012
  ...
```

Restoring again into the same scratch name replaces the earlier copy.
Query it like any other database:

```
docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" baja_resultados_20261025 \
    -e "SELECT COUNT(*) FROM participantes"'
```

**Drop it as soon as you are done.** It is decrypted backup data on a
live server, it is not in any backup, and it holds rows that LGPD
erasures since the backup removed from the live database (step 5 does not
apply to it, so do not use it for anything but looking):

```
docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "DROP DATABASE baja_resultados_20261025"'
```

---

## Restore files

Each file set is a tar of paths relative to the forum's (or the sound
folder's) root, with numeric owners kept, so the forum's `www-data` (uid
82) owns the files again after restore.

```
mkdir -p restore/phpbb_baja-files
age -d -i /path/to/escrow.key phpbb_baja-files.tar.gz.age \
    | tar -xzf - -C restore/phpbb_baja-files --numeric-owner
ls restore/phpbb_baja-files      # files/  images/avatars/upload/
```

The archive's layout is the forum's own. In production the two folders are
bind mounts with other names, so copy each one to its place:

```
sudo rsync -a --numeric-ids restore/phpbb_baja-files/files/ /srv/baja/phpbb-baja/files/
sudo rsync -a --numeric-ids restore/phpbb_baja-files/images/avatars/upload/ /srv/baja/phpbb-baja/avatars/
docker compose -f docker-compose.yml -f docker-compose.prod.yml restart phpbb-baja
docker compose -f docker-compose.yml -f docker-compose.prod.yml restart nginx
```

Same for `phpbb_formula-files` into `/srv/baja/phpbb-formula/`. The
`restart nginx` is the one from the `docs/dev-workflow.md` FAQ: skip it
and one forum may serve the other's board. Restore the files and the
database **from the same run**: a forum's posts point at attachments by
the names in that run.

To check what you restored against the manifest without trusting your
eyes, `backup_tree_lines_from_dir` and `backup_tree_summary` in
`scripts/backup-lib.sh` compute the manifest's `file_count`, `total_bytes`
and `tree_sha256` for any folder; the weekly verification does exactly
that.

The timer sounds go back into the checkout:

```
age -d -i /path/to/escrow.key baja-app-sons.tar.gz.age \
    | tar -xzf - -C /srv/baja/baja-sae-brasil-online/baja-php/juiz/sons
```

(`gerados/` must stay writable by php-fpm; the baja-app entrypoint makes it
so on its next start.)

Volunteers' photos belong with `baja_resultados`, whose rows say which file is
whose. Restore the database first, **from the same run**, and replay the
erasures. Photos are only in `daily/`: after a monthly copy there is none to
restore. Then:

```
sudo mkdir -p /srv/baja/arquivos
age -d -i /path/to/escrow.key baja-arquivos.tar.gz.age \
    | sudo tar -xzf - -C /srv/baja/arquivos --numeric-owner
docker compose -f docker-compose.yml -f docker-compose.prod.yml restart baja-app
docker compose -f docker-compose.yml -f docker-compose.prod.yml restart nginx
docker compose exec baja-app php scripts/voluntarios-retencao.php
```

The last command only counts. `fotos_sem_dono` are files that no row points to:
those of the people whose erasure you replayed, and of whoever changed their
photo that night. **Expected: about as many as those.** With `--gravar` they are
deleted, except the ones written in the last 24 hours, which wait for the next
day. If it says `ATENÇÃO`, read
[Photos](voluntarios.md#photos) before anything else.

## Restore the erasure log

```
age -d -i /path/to/escrow.key erasure-log.jsonl.age > erasure-log.jsonl
sudo install -d -m 700 /srv/baja/erasure
sudo install -m 600 erasure-log.jsonl /srv/baja/erasure/erasure-log.jsonl
sudo chattr +a /srv/baja/erasure/erasure-log.jsonl
docker compose --profile tools run --rm erasure-log verify
```

Use the copy from the **newest** run. Then replay it (step 5 above).

## Restore onto a fresh server

The order matters; each step needs the previous one.

1. **The server and the stack**, per `docs/server-migration.md`
   ("Configuração Sistema" and "Deploy do GIT"), with the production
   `.env` from an escrow holder's password manager or from its copy on the
   Drive ([Restore a server from nothing](#restore-a-server-from-nothing)),
   not from `.env.example`. Do not run its "Migração" part: that pulls from a
   live production server, and this one is gone.
2. **Bring the stack up once**, so MySQL initialises its data folder. It
   loads the dev seed and creates the application users with the
   passwords from `.env`.
3. **Every database**: [Restore a database](#restore-a-database), steps
   1–4, from **one** run, the newest of `daily/`. Each artifact drops the seeded
   database it replaces by itself. Of the two copies of `baja_resultados`, use the
   complete one.
4. **The MySQL backup user**: the init script created it with `.env`'s
   password, but check the grants as in [MySQL backup user](#mysql-backup-user).
5. **The files**: [Restore files](#restore-files), from the same run.
6. **The erasure log**, from the **newest** run, then replay it into every
   restored database (step 5 of the database restore).
7. **Migrations, caches, search index**: `propel migration:status`, the
   phpBB `cache:purge` on both forums, then rebuild both search indexes.
8. **The backup itself**: the cron entries in [What runs, and when](#what-runs-and-when)
   (in root's or the deploy user's crontab, see [Cron](#setting-up-a-new-server)),
   the service-account keys and the verifier key at the paths `.env`
   names, then `scripts/backup-run.sh` once by hand. A restored server
   that is not backing itself up is the next incident.
9. **Event archives** need nothing: they stay on the Drive and the restored
   `evento_arquivamento` table still points at them.

---

## When Kuma alerts

The backup monitor alerts on **silence**. Nothing reports its own failure,
because a script that has to succeed at reporting failure can fail at that
too. So an alert means one of: the job failed, the job never started, or
the job could not reach Kuma.

Work through it in this order — cheapest first:

**1. Did it run at all?**

```
systemctl status cron
grep backup /var/log/syslog | tail -20
tail -50 /var/log/baja-backup.log
```

**2. What did it say?** The script logs each phase. Re-run it by hand and
watch:

```
cd /srv/baja/baja-sae-brasil-online/baja-infra
./scripts/backup-run.sh
```

**3. Read the first ERROR line, not the last.** Every failure mode has its
own message:

| Message contains | Means |
|---|---|
| `cannot connect to MySQL` | MySQL is down, or the backup user's password changed |
| `not visible to 'backup'` | The GRANT was lost — see [MySQL backup user](#mysql-backup-user) |
| `cannot list gdrive:` | Service-account key, Drive ID, or the Contributor role |
| `service-account key not readable` | The key file is missing on the host (docker then mounts an empty folder in its place) |
| `insufficient free disk` | The VPS is full. Nothing else will work either |
| `no '-- Dump completed' trailer` | The dump was truncated — MySQL died mid-run |
| `an age SECRET key is configured` | Someone pasted a private key into `.env`. Fix immediately |
| `exceeded BACKUP_DUMP_TIMEOUT` | The dump hung, usually a network partition |
| `is not mounted into the backup container` | A forum folder is missing: run without the prod overlay, or `/srv/baja` moved |
| `erasure log folder ... is not mounted` | `ERASURE_LOG_DIR` in `.env` is wrong, or the folder was never created |
| `another backup-run.sh is still running` | Yesterday's run has not finished. Find out why before killing it |
| `belongs in monthly/, was not made` | The reduced copy of `baja_resultados` is missing. The complete one is never sent in its place. Read the first ERROR above it |
| `the reduced dump has rows of` | It has a table that must be empty there, so nothing was uploaded. A bug in the backup scripts: report it |
| `these tables are on no list` | The backup **was** uploaded. A new table is on no list: see [Two copies of `baja_resultados`](#two-copies-of-baja_resultados) |

**The archive monitor** (`KUMA_PUSH_URL_ARCHIVE`) alerts when a pending
event archive failed. The reason is on the event's page in the judge area,
next to "Finalizado?", and in the `[backup-run] archive ...` lines of the
log. The request stays pending and is retried every night; unmarking the
event cancels it.

**4. If the backup is genuinely broken and an event is imminent**, take a
manual dump to somewhere — anywhere — before debugging:

```
docker compose exec mysql mysqldump -u root -p --single-transaction \
    --routines --triggers --no-tablespaces --databases baja_resultados \
    > /root/emergency-$(date -u +%Y%m%dT%H%M%SZ).sql
```

An unencrypted dump on the VPS is not an acceptable steady state — it is
plaintext CPFs on a production host. Delete it once the real backup works.

---

## Event archives

When an admin marks an event **Finalizado?** in `juiz/evento.php`, its
published results are frozen in the backups, so that what was published
can always be shown later — even after a correction, a code change that
computes differently, or the event being deleted (BAJAAPP-67).

**How it works.** The page does nothing slow. Saving the event adds one
row to `evento_arquivamento` (estado `pendente`) right after the save;
unticking the box before the night cancels it. The page shows the state
next to the checkbox.

**Saving an event never depends on the queue.** If the row cannot be
written — most likely because a deploy went out without its migration —
the event is saved anyway, the error is logged (`docker compose logs
baja-app`, "results archive request could not be recorded"), and the page
tells the admin in orange that the archive was not queued. After the fix,
unticking and ticking **Finalizado?** again queues it. A missing table is
also caught at night: the job cannot read the queue, and the archive
monitor alerts. At night `scripts/backup-run.sh`, after
the backup:

1. runs `php scripts/results-snapshot.php --update --dir <tmp>/snapshots --events <EVT>`
   in the `results-archive` service, as the **read-only** backup MySQL user
   (and the tool makes every session read-only on top);
2. runs `scripts/archive-event.sh` in the backup image, which tars that
   folder, encrypts it to both recipients and uploads
   `events/<EVT>/<YYYYMMDDTHHMMSSZ>/results.tar.gz.age`, its sidecar, and
   then the manifest;
3. marks the row `arquivado` with that folder, or records the failure and
   leaves it pending for the next night.

Unticking and ticking again later makes a new request and a new folder;
old archives are never replaced, and the pruner never looks at `events/`.
A request whose event is no longer finalizado when the job runs is
cancelled rather than archived.

The manifest of an archive:

```json
{
  "kind": "event-archive", "schema_version": 1,
  "event": "26BR", "request_id": 12,
  "requested_utc": "2026-10-20T21:15:00Z",
  "archived_utc": "2026-10-21T07:01:02Z",
  "code_version": "v4-12-gabc1234",
  "snapshot_count": 58,
  "artifact": { "file": "results.tar.gz.age", "sha256": "...", "tree_sha256": "...", ... }
}
```

`code_version` is `git describe --tags` of the deployed checkout, or
`unknown`. The snapshots are what that code computed from the data that
night.

**List the archives.**

```
rclone lsf --dirs-only gdrive:events/              # events that have one
rclone lsf --dirs-only gdrive:events/26BR/         # every archive of 26BR
rclone cat gdrive:events/26BR/20261021T070102Z/manifest.json | jq .
```

Or, for what the database recorded:

```
docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" baja_resultados \
    -e "SELECT arquivamento_id, evento_id, estado, pasta, tentativas, ultimo_erro FROM evento_arquivamento ORDER BY arquivamento_id"'
```

**Compare an archive with the live results.** Decrypt it, put the
snapshots where the baja-app container can read them, and run the
snapshot tool's `--check` against them (it only reads; exit code 0 means
the live results equal what was archived, otherwise it prints every cell
that differs, as in `docs/results-snapshots.md`):

```
rclone copy gdrive:events/26BR/20261021T070102Z ./archive-26BR/
cd archive-26BR && sha256sum -c results.tar.gz.age.sha256
age -d -i /path/to/key results.tar.gz.age | tar -xzf -      # -> snapshots/26BR/*.json
docker cp snapshots baja-app:/tmp/archive-26BR
docker compose exec --user "$(id -u):$(id -g)" baja-app \
    php scripts/results-snapshot.php --check --dir /tmp/archive-26BR --events 26BR
```

Run it with the read-only account as in the "Pre-release check" of
`docs/results-snapshots.md` when it is pointed at production data. The
archived files are published results; treat a decrypted copy like the
data it came from and delete it afterwards.

---

## Weekly verification

An untested backup is a hypothesis. Every Tuesday at 05:30 the newest
`daily/` run is downloaded, decrypted, imported into a throwaway MySQL,
and compared against its own manifest; every file set is extracted and
compared, file by file, with the manifest's description; the erasure log
is decrypted and its chain checked; and every event archive is restored
and compared with its own manifest.

```
cd /srv/baja/baja-sae-brasil-online/baja-infra
./scripts/verify-run.sh
```

`verify-run.sh` runs on the host and owns the lifecycle; `verify-db.sh`
runs inside the verifier container and does the checking. The split is not
arbitrary: **asserting that a docker volume is really gone cannot be done
from inside a container**, and that assertion is the point.

### It shares a box with production

A verification job that takes prod down at 4am is strictly worse than no
verification. The guardrails, all of them deliberate:

- Its own compose project (`baja-verify`), its own bridge network, **no
  route to production MySQL**, no published ports.
- `mem_limit: 768m` plus `--innodb-buffer-pool-size=256M` and
  `--performance-schema=OFF`. The VPS has 4 GB and is already running
  production; a default MySQL alongside it invites the OOM killer, which
  does not pick the process you would have picked.
- **A different root password**, specifically so a misconfigured
  `mysql <` cannot reach production. `verify-db.sh` refuses to start if it
  matches `MYSQL_ROOT_PASSWORD`.
- Before importing anything it asserts the scratch server is **empty** and
  that its hostname is `baja-verify-mysql`. Restoring into the wrong
  instance is plausible and unrecoverable.
- A **read-only** Drive credential — `baja-backup-reader` (Viewer), plus
  rclone's `drive.readonly` scope.

The restored files live in the verifier container's work folder for the
length of one check each and are removed straight after; the container is
`--rm`. Every run prints the peak memory it observed. Measure, do not
assume:

```
[verify-run] peak memory observed across the verify stack: 222.9 MiB (mem_limit is 768 MiB)
```

### Hard versus soft

**Hard** — nothing arrived, a checksum mismatch, a failed import, a row
count that disagrees with the manifest, a mangled charset canary, restored
files that differ, an erasure log whose chain broke in transit, an event
archive that does not restore, or a failed teardown. These suppress the
Kuma heartbeat and the monitor alerts.

**Soft** — schema drift since the previous run, a large swing in total row
count, an erasure log whose chain was already broken at the source, an
event folder without a manifest (an upload that died; the job retried
into a new folder). These are logged under `for review` and do **not**
alert. Noisy checks train people to ignore the alert that matters, so
resist the urge to promote one.

Schema drift is soft on purpose: schema changes have been made directly in
MySQL before, so this is a free drift detector, and failing on it would
page someone for every legitimate migration.

### Reading the results

Results are **per artifact**, so a corrupt `phpbb_formula` never masks a
healthy `baja_resultados`:

```
[verify] ----- results -----
[verify]   baja_resultados: OK (restored in 1s)
[verify]   baja_resultados-reduced: OK (restored in 1s)
[verify]   phpbb_baja: OK (restored in 2s)
[verify]   phpbb_formula: CHECKSUM MISMATCH
[verify]   phpbb_baja-files: OK (1843 files, 412.7 MiB)
[verify]   phpbb_formula-files: OK (95 files, 21.0 MiB)
[verify]   baja-app-sons: OK (6 files, 1.2 MiB)
[verify]   erasure-log: OK (3 entries, chain intact)
[verify]   env: OK (secrets/20261020T070000Z, escrow only, not decrypted)
[verify]   events/26BR/20261021T070102Z: OK (58 snapshots, v4-12-gabc1234)
```

| Result | What to do |
|---|---|
| `OK (restored in Ns)` | Nothing. N is that database's measured RTO |
| `INCOMPLETE RUN, not a backup` | The manifest never uploaded. Check the backup job |
| `CHECKSUM MISMATCH` | The artifact is corrupt. Restore from the previous run |
| `TRUNCATED` | The dump died mid-write. The backup job is failing silently |
| `DECRYPT FAILED` | Wrong verifier key, or a damaged artifact |
| `row counts differ` | Data changed in transit, **or** the backup user lost SELECT |
| `baja_resultados-reduced: ... has N rows and must be empty` | The copy kept for years has rows about people. Do not wait for the next month: find out which run wrote them, and have a Manager of the Drive delete that file from `monthly/` and `yearly/` |
| `CHARSET CANARY MISMATCH` | Accents did not survive. Do **not** restore from this |
| `participantes has N rows, floor is M` | The backup holds far fewer certificates than production has ever had: it is not the database we think it is, or the backup user lost SELECT. `VERIFY_MIN_ROWS_PARTICIPANTES` (default 20000; production has about 31,000) is the one floor that does not trust the manifest. Lower it only on dev and staging |
| `certificate lookup is missing ...` / `query failed` | The restore imports but cannot produce a PDF, or the schema moved away from what the check reads |
| `FILES DIFFER` / `CONTENT DIFFERS` | The file set does not restore to what was archived. Do not trust it; check the previous run |
| `ENTRIES DIFFER` / `CHAIN BROKEN` | The erasure log did not survive the round trip. Keep the live one safe |
| `events/...: CONTENT DIFFERS` | That event's archive is damaged. The next re-mark makes a new one; investigate first |
| `env: WRONG RECIPIENTS (n)` | The `.env` copy is readable by more than the escrow key. Treat every secret in it as exposed to whoever holds the other key; rotate, and find out how it was written |
| `env: ARTIFACT MISSING` / `CHECKSUM MISMATCH` | The manifest names a `.env` copy that is not on the Drive intact. Touch the `.env` (any harmless edit) so the next run uploads a fresh copy |
| `only the databases can be checked` | A manifest from before file sets existed (schema 2). Expected only for old runs |

The certificate lookup is the check that matters. Certificates are
generated on demand, so "the backup restored" means nothing until a
certificate can actually be produced from it. It picks its subject by a
deterministic rule — the first non-annulled certificate by token on a
certificate-issuing event — and never by a hardcoded CPF, because this
repository is public.

### "LEFTOVERS from a previous run were found"

The previous run did not tear itself down, which means a volume holding
**decrypted production data** sat on the production host until this run
destroyed it. The run continues, but this is a compliance incident, not a
warning to scroll past. Find out why the last run died — check
`/var/log/baja-verify.log` around its start time.

### Testing it without Google Drive

`VERIFY_REMOTE=:local:/drive/` and `VERIFY_LOCAL_DRIVE` point the verifier
at a local directory laid out like the Shared Drive — the one a backup
with `BACKUP_REMOTE=:local:/drive/` wrote into `BACKUP_LOCAL_DRIVE`. The run
logs a loud warning and never pings Kuma. `tests/backup/stack-test.sh` does
the whole round trip this way; see [Acceptance tests](#acceptance-tests).

---

## Retention tiers, and reaching an old artifact

| | `daily/` | `monthly/` | `yearly/` |
|---|---|---|---|
| `baja_resultados` (complete, with the rows of the ["only daily" list](#two-copies-of-baja_resultados)) | 35 days | not written | not written |
| `baja_resultados-reduced` (the same without those rows) | 35 days | 24 months | indefinite |
| `phpbb_baja`, `phpbb_formula` and their `-files` | 35 days | 6 months | not written |
| `baja-app-sons`, `erasure-log` | 35 days | 24 months | not written |
| `baja-arquivos` (photos) | 35 days | not written | not written |
| `events/` | — | — | — (kept indefinitely, never pruned) |
| `secrets/` (the `.env` copies) | — | — | — (kept indefinitely, never pruned) |

Deletion is to **Drive's trash**, never permanent, so "expires at 35 days"
really means "recoverable for about 65". Look in the Shared Drive's trash
before concluding something is gone. The trash stays as it is on purpose: it is
what undoes a wrong clean-up.

### How long an erased person stays in the backups

From the day a person is [erased](voluntarios.md#erasing-a-person), or deletes or
changes something of theirs:

| Where | Until |
|---|---|
| `daily/` | 35 days |
| Drive's trash, where only the Drive's managers see it | about **65 days**. This is the longest |
| `monthly/`, `yearly/` | never there |

**A [secondary copy](#secondary-copies) must mirror the Drive and keep its snapshots
for 4 weeks at most** (35 days and 28 more), or this table has to be corrected. A
copy that keeps each file for a time of its own keeps people for that time too.

After days with very many backups, the clean-up can need
[a few days more](../baja-infra/gas/retention/README.md#many-backups-at-once).

A folder of `monthly/` or `yearly/` with `baja_resultados.sql.gz.age` in it is from
before the two copies. It has what people had written about their certificates
until then, for as long as the folder is kept.

All of them are encrypted, and the [erasure log](#erasure-log) repeats every erasure
after a restore.

**What an erasure does not reach today**, neither in the site nor in the backups:

- **certificates** (`participantes`): the name and CPF stay in the database, in
  `monthly/` for 24 months and in `yearly/` for good. The database is the only
  archive of the certificates;
- **the forum account**, its posts and messages: in the forums' dumps, in `monthly/`
  for 6 months;
- **the login of the judge area** (`user`, its roles and what it did): in every tier.

They are looked at by hand, case by case.

### Why these periods

So that nobody lengthens them without a reason: long
retention only ever recovers data that was deleted or modified and *not
noticed at the time*. Forum deletions are rare, and the Tuesday verifier
closes the detection gap to days. Extra copies of near-identical data buy
almost nothing, and because holding personal data past its purpose is an
Art. 15/16 liability rather than mere waste, shortening these is better
compliance as well as less to lose in a breach. That is why people's rows stop at
35 days. The rest of `baja_resultados` keeps
the long tail because a scoring correction discovered years later is a
real scenario, and **certificates are generated on demand — the database
is the certificate archive.** A lost row is a credential a former student
can no longer verify. A forum's attachments go with its posts.

`yearly/` holds `baja_resultados-reduced` alone. The certificate justification
does not extend to forum history. The erasure log needs no yearly copy:
it is append-only, so the newest `daily/` copy always holds everything an
older one does.

`secrets/` is kept for good too: each copy is the only way back to the
secrets the backups of its time were made with (an old dump restored
needs the passwords it was used with only if something else is lost, but
`STORAGE_ENCRYPTION_KEY` has no versioning at all). A new copy appears
only when the `.env` changes, so it stays small.

`events/` is kept for good on purpose: it is the record of what was
published, holds public results only, and grows by a few small archives a
year.

To reach an old artifact:

```
rclone lsd gdrive:monthly
rclone lsd gdrive:yearly
rclone copy gdrive:yearly/20270101T070000Z ./restore/ --progress
```

A manifest in `monthly/` or `yearly/` describes the run **as created**, so
it names artifacts that tier does not hold, such as the complete
`baja_resultados`. That is by design, not corruption. `artifacts.<name>.empty_tables`
lists the tables that a dump brings back empty.

### What enforces this

A Google Apps Script pruner, source in
[`baja-infra/gas/retention/`](../baja-infra/gas/retention/README.md), running daily
under a **dedicated role account** — not a person's, because Apps Script
triggers execute as whoever installed them and a trigger bound to a
student who graduates is exactly the failure this work package exists to
prevent.

It trashes rather than deletes, refuses to take `daily/` below 7 runs or
`monthly/` below 6, is dry-run by default, never lists `events/`, and logs
every action to `retention-log/` in the Shared Drive. If it aborts, do not
just re-run it: an abort means either the backup job has stopped producing
runs or the pruner has a bug.

It takes at most 200 files a day, about ten backups, the oldest first. The
rest [waits for the next day](../baja-infra/gas/retention/README.md#many-backups-at-once).

**Do not substitute a deduplicating backup tool** (restic and similar) to
shorten these tiers further. Dedup operates on the uncompressed stream, so
it would replace both the gzip and `age` layers, make the encryption
symmetric with the repo password sitting on the VPS, and require delete
rights for `prune` — which kills the Contributor-cannot-trash property and
the separate pruner identity with it. It would also turn one corrupt
artifact into damage spanning many snapshots. That trades recovery-path
simplicity for storage that is not scarce. Revisit only if Drive quota
becomes a real constraint — the forum attachments are the part most
likely to make it one; their size is logged by every run's preflight.

### Secondary copies

The pruner is not the last line of defence: a Manager can empty the Shared
Drive's trash, and nothing on Drive is undeletable. Any operator may keep
an independent copy by pulling the Shared Drive with the read-only
`baja-backup-reader` account, for example with rclone:

```
rclone sync gdrive: /path/to/copy --drive-scope drive.readonly
```

Because Drive has no write-once storage, such a copy should keep **its own
snapshots or versions** (filesystem snapshots, object versioning), and
those are the real retention floor: a plain mirror faithfully copies a
deletion. People's data is in the copy too, so it **must mirror the Drive**, also
when a file is deleted there (`rclone sync`, not `rclone copy`), and **keep its
snapshots for 4 weeks at most**. Otherwise correct
[the table](#how-long-an-erased-person-stays-in-the-backups) of how long an erased
person stays.

The copy should be watched by a check that does **not** run on the same machine as
the copy, since a machine cannot report its own absence.
The artifacts are encrypted, so the copy needs no key — and should not
hold one. A secondary copy also doubles as proof that the artifacts are
readable from somewhere that is not the VPS.

---

## MySQL backup user

`mysql/init/02-create-users.sh` creates it, but **init scripts only run on
a database's first boot**. Production was initialised long ago, so the
user has to be created by hand there — once:

```sql
CREATE USER IF NOT EXISTS 'backup'@'%' IDENTIFIED BY '<MYSQL_BACKUP_PASSWORD from .env>';
GRANT SELECT, LOCK TABLES, SHOW VIEW, TRIGGER, EVENT ON baja_resultados.* TO 'backup'@'%';
GRANT SELECT, LOCK TABLES, SHOW VIEW, TRIGGER, EVENT ON phpbb_baja.* TO 'backup'@'%';
GRANT SELECT, LOCK TABLES, SHOW VIEW, TRIGGER, EVENT ON phpbb_formula.* TO 'backup'@'%';
GRANT SHOW_ROUTINE ON *.* TO 'backup'@'%';
FLUSH PRIVILEGES;
```

The same applies to an existing dev database created before this user
existed; `docker compose down -v && docker compose up -d` is the other way.

Each grant earns its place against a `mysqldump` flag: `SELECT` reads the
rows, `SHOW VIEW` dumps view definitions, `TRIGGER` is what `--triggers`
needs, `EVENT` is what `--events` needs, `LOCK TABLES` is historically
required and harmless alongside `--single-transaction` (which takes no
table locks), and the global `SHOW_ROUTINE` (read-only) is what lets
`--routines` read procedures another account defined.

Per database, never `ON *.*`: `SELECT ON *.*` would include the `mysql`
schema and every account's password hash.

There is no `INSERT`, `UPDATE`, `DELETE`, `CREATE` or `DROP`, so a
compromised backup container cannot alter production. `TRIGGER` is the one
grant that is not purely read-only — it also permits `CREATE`/`DROP
TRIGGER` — but it is the minimum MySQL offers for dumping triggers. If a
future change appears to need more, widen it deliberately and write down
why; do not reach for root.

The event archives' snapshot runs as this same user, so the results pages
it executes cannot write either.

Confirm it is read-only:

```
docker compose exec mysql mysql -u backup -p -e \
    "CREATE TABLE baja_resultados.should_fail (i INT);"
# expected: ERROR 1142 (42000): CREATE command denied
```

---

## Configuration

Everything lives in `baja-infra/.env`. See `.env.example` for the
annotated list. Three things about it are load-bearing:

- **Comments go on their own line, never trailing an assignment.** See the
  top of `.env.example`.
- `GDRIVE_SA_WRITER_JSON` is used **two ways**: in `.env` it is the HOST
  path to the service-account key, which compose bind-mounts; inside the
  container the same variable name holds the fixed read-only path the key
  appears at. A missing host file is mounted as an empty folder, which
  preflight reports as "not readable".
- `ERASURE_LOG_DIR` must be `/srv/baja/erasure` in production and on
  staging. Its default in `.env.example` is a gitignored dev folder.

---

## Erasure log

An append-only record of LGPD subject erasure requests, replayed after any
restore. It is the mitigation for the fact that backups make deletion less
final than it looks: historical artifacts are **not** rewritten, so the
restore procedure has to know what must not come back. For how long they last, see
[How long an erased person stays in the backups](#how-long-an-erased-person-stays-in-the-backups).

It **contains personal data** and therefore lives outside this repository —
the repo is public. It is backed up every night like everything else,
encrypted to both recipients; the backup reads it through a read-only
mount, and the `erasure-log` compose service is its only writer.

```
sudo install -d -m 700 /srv/baja/erasure
sudo touch /srv/baja/erasure/erasure-log.jsonl
sudo chmod 600 /srv/baja/erasure/erasure-log.jsonl
sudo chattr +a /srv/baja/erasure/erasure-log.jsonl    # genuinely append-only
```

`chattr +a` means even root must clear the attribute before editing, which
turns a careless edit into a deliberate one. Each line also carries the
SHA-256 of the previous line, so `verify` detects an edit or a deletion in
the middle of the file. That is tamper *evidence*, not prevention. Every
backup run checks the chain and records the result in its manifest.

Recording an erasure (**after** you have erased it in production):

```
docker compose --profile tools run --rm erasure-log \
    record --request REQ-2026-014 \
           --database baja_resultados --table participantes --column cpf \
           --value '<the CPF named in the request>' \
           --note "Art. 18 request, ticket 014"
```

Replaying after a restore is [step 5](#5-replay-erasures--do-not-skip-this)
above. Check the chain periodically:

```
docker compose --profile tools run --rm erasure-log verify
```

---

## What is not in the backups

| State | Why not |
|---|---|
| Service-account keys, age private keys, Cloudflare tokens | Secrets that can be re-issued. See [Secrets](#secrets-where-they-live-and-how-they-come-back). (The `.env` IS backed up, to the escrow key alone, under `secrets/`) |
| The raw MySQL data folder (`/srv/baja/mysql`, `mysql_data`) | A copy of live InnoDB files is not consistent; the logical dumps are |
| Redis (`redis_data`) | Caches, rate-limit counters, phpBB session lookups, lap-count snapshots and notices: all rebuilt or expired by design. The `/buscar` backoff counters are keyed hashes of document numbers and must not outlive their minutes |
| The rest of the `phpbb_*_html` volumes | Code, `ext/`, language packs come from the image; `cache/` regenerates; `config.php` is rendered from `.env` at boot and holds a database password; `store/` is phpBB's own scratch |
| phpBB sessions, login attempts, search index tables | Excluded from the dumps: ephemeral or regenerable (see `backup_excluded_tables`) |
| Volunteers' dietary restrictions (`voluntario_resposta_sigilosa`, what they kept for the next event, `voluntario_sigilosa_guardada`, and the kitchen's names for them, `voluntario_cozinha_nome`) | Health data that is deleted some days after each event; copies kept for years would undo that. The tables come back empty and people are asked again ([step 8](#8-volunteers-e-mails-and-dietary-restrictions--only-for-baja_resultados)) |
| Lap-count snapshot files in the baja-app container's temp folder | A copy of what Redis holds, recomputed from the database |
| Certificates (PDFs) | Generated on demand from `baja_resultados` |
| `/etc/letsencrypt` | Re-issued by certbot on a new server |
| The verify stack's scratch volume | Decrypted production data, destroyed after every run, on purpose |
| Mailpit | Dev only; holds whatever you typed into the forms |

If a feature starts writing files somewhere else, add that folder as a file set
in `scripts/backup-lib.sh` (`BACKUP_FILE_SETS`), mount it read-only into the backup service, and add
it to the pruner's rules if its retention differs.

---

## Human restore drill

**Twice yearly, a maintainer who did not build this performs a restore
from scratch using the escrow key and this document alone.** Bus factor is
the entire point.

Automation verifies the artifact. It cannot verify the *recovery path*,
because an automated verifier encodes exactly the knowledge you are testing
whether a human has.

Rules:

- On a machine that is not the VPS.
- From the Shared Drive and the escrow key only. No repo checkout, no help
  from whoever built this.
- Follow [Restore a database](#restore-a-database) and
  [Restore files](#restore-files) verbatim. Where they are wrong or
  unclear, that is the finding — fix the document, do not fix it in your
  head.
- Record: date, who (a role is enough here), elapsed time, and everything
  the runbook got wrong.

| Date | Who | Duration | What the runbook got wrong |
|---|---|---|---|
| _(pending — first drill due after the backups go live)_ | | | |

---

## Known limits

Read these before concluding something is broken.

**Row counts are taken just before each dump, not inside it.**
`--single-transaction` snapshots at the instant `mysqldump` starts, so the
counts in the manifest are captured immediately before that instant — the
closest a separate connection can get. A row committed in the sub-second
gap is in the artifact but not the count, which the verifier would report
as a mismatch. Each artifact records `counts_taken_utc` so a one-row
discrepancy on a manually-triggered run during an active event can be
recognised for what it is. At 04:00, when the automated run happens,
nothing is writing and the window is empty.

**The artifacts are snapshots seconds apart, not one atomic snapshot.**
`baja_resultados.user` rows correspond to phpBB user IDs, so a
registration landing mid-run can end up on one side of the boundary. The
symptom is the known unprovisioned-user path: the user is bounced to login
and an admin adds the row. The file sets are taken after the dumps, so an
attachment uploaded in between is in the files and not in the posts (an
orphan file, harmless). The two copies of `baja_resultados` are also seconds
apart, which changes nothing: a restore uses one of them. Do **not** "fix" it by dumping all three in one
transaction and splitting the file on `-- Current Database:` markers; that
puts dump-parsing on the critical path of recovery.

**"Cannot trash" is not "cannot damage".** A Contributor cannot trash, but
can upload a new revision of an existing file. A compromised writer could
therefore overwrite old artifacts with garbage. Drive keeps the previous
revision of a binary file for 30 days, a Manager can restore it, and the
weekly verifier would flag the newest run — but older tiers are only
protected by a [secondary copy](#secondary-copies) with its own snapshots.

**The backup container can read the whole `.env`.** It needs it to make the
copy. It already held a database password that can read every row; now it
holds every secret. It still cannot decrypt anything it uploaded, and it
still has no docker socket. Keep it that way.

**Excluded tables achieve no IP minimisation.** phpBB keeps `poster_ip` on
posts, `author_ip` on private messages and `user_ip` on users, and every
one of them is in these dumps. The exclusions are ephemeral session state
and the regenerable search index, nothing more. If IP retention needs
addressing under LGPD it belongs in the application and the live database —
pruning only at dump time satisfies nothing, because the rows stay in
production and the obligation is unmet.

**Audit tables are deliberately included.** `phpbb_log` carries the
moderation and administration trail. It is disputed-decision evidence, and
an attacker with ACP access can prune the live copy — which can leave the
backup as the only surviving record. Do not add it to the exclusion list to
save space.

**Only uploads are backed up from the forum volumes.** Anything an admin
added through the ACP that lands outside `files/` and
`images/avatars/upload/` — custom smilies, rank images, post icons — lives
only in the `phpbb_*_html` volume and is lost on `down -v`. Check whether
production has any (`phpbb_smilies`, `phpbb_ranks` rows pointing at files
the stock package does not ship) before relying on this.

**An event archive is what the code computed that night.** It runs after
the backup on the night following the mark, not at the moment of the
click. A result changed in between, with the event still finalizado, is
archived as changed.

---

## Acceptance tests

Re-run these after changing anything in `scripts/` or `docker/backup/`.

**Automated, no Docker:** `baja-infra/tests/backup/run-tests.sh` (CI runs
it) covers the file set round trip with both keys, a missing forum folder
stopping the run, the verifier noticing restored files that differ, the
manifest's contents and its personal-data guard, the manifest going last in
every tier (tests 1 and 10 below without a database), the erasure log
round trip, the `.env` copy (encrypted to the escrow key alone; not
uploaded again while unchanged, with the manifest still naming a copy that
checks), and the event archives. With a throwaway MySQL (CI provides one;
see the top of the script) it also covers
`scripts/restore-db.sh`: a scratch restore leaving the live database and
its rows untouched, refusing a live name without `--replace`, a truncated
dump, and a dump naming the original elsewhere; the `/*!40000 DROP` line
being rewritten (and, renamed by hand, really dropping the database); and
the verifier's `participantes` floor. `tests/backup/daily-only-tables.sh`, also with
a throwaway MySQL, makes a real dump of each copy with a row in every table,
restores both, and compares every table and trigger: the complete one is the same,
the reduced one has the "only daily" tables empty and no row of theirs anywhere in
the file. The pruner's tests are
`node baja-infra/gas/retention/test/prune.test.js`. The event archive queue
is `vendor/bin/phpunit --testsuite results-archive-db` (BAJA_TEST_DB=1),
including "the queue table is missing: the event is still saved".

**Automated, on a running dev or staging stack:**
`baja-infra/tests/backup/stack-test.sh` runs `backup-run.sh` and
`verify-run.sh` end to end with throwaway keys and a local "Drive" (tests 1,
4–7 below, and an event archive).

By hand:

1. **A run produces the full set.** `scripts/backup-run.sh`, then confirm
   `daily/<run_id>/` holds nine artifacts, nine `.sha256` sidecars and a
   `manifest.json`.

2. **The writer cannot trash a file.** As `baja-backup-writer`:
   `rclone delete gdrive:daily/<run_id>/phpbb_formula.sql.gz.age` — this
   **must fail**. If it succeeds, the service account has the wrong role
   and the Contributor-cannot-trash property is gone.

3. **A run that dies partway leaves nothing behind.** Kill MySQL (or cut
   the backup container off the compose network) mid-run: non-zero exit,
   no folder uploaded, no Kuma ping, no plaintext left in the work
   directory.

4. **A run interrupted before the manifest fails verification.** Upload two
   artifacts and no manifest; the verify stack must call it an incomplete
   run, not a pass.

5. **Verification fails when it should.** Against a good run it passes;
   against each of a stale run, a corrupted byte, a truncated dump, a
   manually altered row count, and one artifact deleted from the folder, it
   fails.

6. **Per-artifact reporting.** A corrupt `phpbb_formula` must not mask a
   healthy `baja_resultados`.

7. **The verify stack leaves nothing.** No volume, no scratch database, no
   plaintext — including after a deliberately killed run.

8. **Verify peak memory stays inside its cap with production running.**
   Measure it; do not assume.

9. **The backup user cannot write.** See
   [MySQL backup user](#mysql-backup-user).

10. **Tier branches.** `BACKUP_RUN_ID=20260101T040000Z` must write
    `daily/`, `monthly/` and `yearly/`, with `yearly/` holding
    `baja_resultados-reduced` only. `BACKUP_RUN_ID=20260201T040000Z` must write
    `daily/` and `monthly/` but not `yearly/`. **`baja_resultados.sql.gz.age` must be
    in neither `monthly/` nor `yearly/`.** (`run-tests.sh` checks the exact files of
    each folder.)

11. **The pruner is correct in dry-run** across all four rules, including
    refusing to breach a floor, and pruning `phpbb_*` dumps and files from
    a six-month-old monthly folder while leaving `baja_resultados-reduced`.

12. **One full manual restore on a different machine**, from the artifacts
    alone — databases and files.

13. **`shellcheck` is clean**, and no secret, dump or real personal data
    appears anywhere in branch history.

14. **An event archive end to end.** Tick "Finalizado?" on a staging
    event, run `scripts/backup-run.sh archives`, and check the event page
    says "Resultados arquivados em ...", then compare the archive with the
    live results as in [Event archives](#event-archives).

### Running tests 1, 3 and 10 without Google Drive

`BACKUP_REMOTE=:local:/drive/` redirects uploads to `BACKUP_LOCAL_DRIVE`
on the host and suppresses the Kuma heartbeat, so a test run cannot mark
the monitor healthy:

```
BACKUP_REMOTE=":local:/drive/" BACKUP_RUN_ID=20260101T040000Z \
    docker compose --profile tools run --rm backup
ls backup-local/drive/daily/
```

It logs a loud warning on every such run. Leave `BACKUP_REMOTE` empty in
production.
