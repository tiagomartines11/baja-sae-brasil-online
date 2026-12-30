# Retention pruner (Google Apps Script)

Enforces the retention tiers on the `baja-backups` Shared Drive. Runs
daily, reports to Uptime Kuma, and is version-controlled here rather than
existing only in a browser tab — which is where Apps Script normally goes
to be forgotten.

**This is the most dangerous code in the backup system.** Everything else
can only fail to help; this can actively destroy. Read
[`Code.js`](Code.js)'s header before changing anything in it.

## Rules

1. `daily/<run_id>/` older than **35 days** → trash the whole folder.
2. In `monthly/<run_id>/` older than **6 months** → trash each forum's
   dump and its attachments (`phpbb_*.sql.gz.age`,
   `phpbb_*-files.tar.gz.age`) and their sidecars, leaving
   `baja_resultados-reduced`, the timer sounds, the erasure log and the
   manifest. (Older folders have `baja_resultados` instead. It stays too.)
3. `monthly/<run_id>/` older than **24 months** → trash the whole folder.
4. `yearly/` → **never touched.** Manual review only.

People's rows are in `daily/` alone, so rule 1 is what takes an erased person out
of the backups: a pruner that stops for a month keeps them a month longer.
`baja_resultados-reduced`, the copy without those rows, is what `monthly/` and
`yearly/` have. See
[Two copies of `baja_resultados`](../../../docs/backup-restore.md#two-copies-of-baja_resultados).

`events/` (the archives of finished events' results, BAJAAPP-67) is never
even listed: those are kept for good.

Age comes from the **run id in the folder name**, not from Drive's
created date: the run id is what the artifact means, and Drive's
timestamp resets on a copy or a re-upload.

## Guardrails

| | |
|---|---|
| Trash, never permanent-delete | Drive's 30-day trash is a second net. "Expires at 35 days" really means gone at ~65 |
| Floor per tier | Never below 7 `daily/` runs or 6 `monthly/` runs. Breaching one **aborts the whole run** |
| Limit per run | At most 200 files, about ten backups. With more, it takes the oldest run folders up to the limit, each whole or not at all, and leaves the rest for the next day. See [Many backups at once](#many-backups-at-once) |
| Dry run by default | Real deletion needs `DRY_RUN` set to exactly the string `false` |
| Plan, then execute | Nothing is trashed until the full plan has passed every guardrail |
| Never trash a manifest | Except as part of removing its whole folder — it is the record of what a run contained |
| Log everything | File name, age and rule, to `retention-log/` in the Shared Drive |

An abort is not a retry-next-time condition. It means either the backup
job has stopped producing runs or this script has a bug, and both need a
human before anything else is trashed. The floors are checked against
everything that is old enough to go, before the limit chooses a part of it.
It also aborts if one folder alone has more than 200 files, because that is
not a backup.

### Many backups at once

An ordinary day trashes 19 files, and the busiest day of a month 34. An event has
a backup before and after each scoring session, and all of a day's backups reach
35 days together: 8 of them are 152 files, and go in one run.

What does not fit stays until the next day, or a few days more. The log and the
message to Kuma say how many files that is:

```
left for the next day: 380 file(s), day 2 in a row over the limit of 200
```

**If it is still over the limit on the 7th day in a row, Kuma gets no sign and
alerts.** The pruner goes on taking the oldest ones, but more is arriving than it
takes, or nobody noticed that it had stopped for a long time. Read the log and look
at `daily/`: if the folders are real backups and there are fewer each day, wait. The
sign comes back by itself on the first day that everything fits.

The first of those days is in the script property `OVER_LIMIT_SINCE`. The pruner
writes and deletes it.

## Who it runs as

**A dedicated role account, never a person's.** Apps Script triggers
execute as whoever installed them, so a trigger bound to a student who
graduates is precisely the failure mode this work package exists to
prevent. That account is a **Manager** on the Shared Drive; it is the only
one of the three identities that can trash anything, and it never touches
the VPS.

## Setup

Log in to `clasp` **as the role account**, not as yourself.

```
npm install -g @google/clasp
clasp login

cd baja-infra/gas/retention
cp .clasp.json.example .clasp.json     # then fill in scriptId
clasp push
```

**A change to `Code.js` in this repository does nothing until somebody pushes
it.** Without `clasp`, open the project in the Apps Script editor as the role
account, paste the whole of `Code.js` over the old one, and save. Then run
`previewOnly()`, and read what it would do in the execution log.

`.claspignore` limits the push to `Code.js` and `appsscript.json`.
Without it `clasp push` also uploads `test/prune.test.js`, and Apps Script
loads every file of a project on every run: its `require` fails there, and
so does every run of the pruner.

Script properties (Apps Script editor → Project Settings → Script
Properties):

| Property | Value |
|---|---|
| `SHARED_DRIVE_ID` | ID of the `baja-backups` Shared Drive |
| `KUMA_PUSH_URL_PRUNE` | Uptime Kuma push URL for this job |
| `DRY_RUN` | `true` to start. Only the exact string `false` enables deletion |
| `OVER_LIMIT_SINCE` | Not yours to set: see [Many backups at once](#many-backups-at-once) |

Then add a **daily time-driven trigger** on `pruneBackups`.

## Going live

**Run the first week in dry run, and have a human read the log.** That is
not ceremony: a dry-run log is the only chance to notice a rule doing
something you did not intend before it does it irreversibly.

1. Leave `DRY_RUN` unset (or `true`). Let the daily trigger run for a
   week.
2. Read `retention-log/retention-YYYY-MM.log` in the Shared Drive. Every
   line names the file, its age, and the rule applied. Confirm every
   `WOULD TRASH` is something you actually want gone.
3. Only then set `DRY_RUN` to `false`.

You can preview at any time without changing the property — run
`previewOnly()` from the editor. It forces a dry run and restores the
property afterwards.

With a long backlog, the first live runs take about ten folders a day, the
oldest first. If that lasts a week, Kuma alerts on the 7th day, as above.

## Tests

Apps Script cannot run locally, so the logic is exercised against a fake
Drive. No dependencies, no framework:

```
node baja-infra/gas/retention/test/prune.test.js
```

Covers all four rules, both floors, the limit and what waits for the next
day, the 7th day without a heartbeat, dry-run-by-default, the
"anything but the literal string `false` is a dry run" property, that an
abort sends no heartbeat, that folders which are not run ids are left
strictly alone, that what is in the trash is not counted, that `events/` is
never touched, and that the heaviest ordinary day goes in one run with
today's artifact set. Run it after any change to `Code.js`, and after adding
an artifact to the backup.

## Secondary copies

The pruner is not the last line of defence, because a Manager can empty
the Shared Drive's trash. Any operator may keep an independent copy by
pulling the Shared Drive with the read-only `baja-backup-reader` account
(for example with rclone). Drive has no undeletable storage, so such a
copy should keep its own snapshots or versions — those are the real
retention floor — and be watched by a check that does not run on the same
machine. The artifacts are encrypted, so the copy needs no key. See
"Secondary copies" in [`docs/backup-restore.md`](../../../docs/backup-restore.md#secondary-copies).
