# Rolling back a release

The release just deployed misbehaves, and fixing forward will take longer
than putting the previous one back.

## Before you roll back

- **Is it the release?** Compare the time the errors started (Grafana →
  *Vendra overview*, the *Server errors* panel) with the deploy in
  `bin/status` (`state/releases.log`). A dependency that went down at the
  same moment looks the same.
- **A failed deploy rolls itself back.** If the new release never became
  healthy, or failed its check through the edge, the deploy switched back
  and exited with an error. There is nothing to roll back; read the
  workflow's log for why.

## Roll back

```sh
ssh deploy@<host> /srv/vendra/bin/status            # what is live, what was before
ssh deploy@<host> /srv/vendra/bin/rollback          # back to the previous release
ssh deploy@<host> /srv/vendra/bin/rollback 1.1.0    # or to a named one
```

From GitHub: *Actions → CD production → Run workflow*, **rollback** checked
(production asks for the same approval as a deploy).

It is a normal blue/green deploy of the older tag, without migrations: the
old release starts on the idle colour, is checked, takes the traffic, and
the bad one is drained. A minute or two; no request is dropped.

## Migrations

A rollback does not reverse migrations, and does not need to: a release's
migrations only add (columns, tables, indexes), and the previous release
ignores what it does not know ([ADR 0014](../adr/0014-zero-downtime-migrations.md)).

If the bad release *did* include a destructive change, the policy was
broken. Do not run `migrate:rollback` in production (it is refused there).
Restore what is needed from the latest backup
([restoring a tenant](restore-tenant.md) works for the whole database too),
then write the incident up.

## Queued jobs

Jobs queued by the bad release run on the previous code after the workers
roll. Jobs are serialised by class and constructor arguments; a job class
that only exists in the bad release fails on the old workers. Look for
`queue.job_failed` after the rollback, and retry them once the fix is
deployed: `php artisan queue:retry all`.

## Afterwards

- The bad tag stays on the server (its images are kept until the next
  deploy), so it can be inspected: `docker image ls`.
- Fix forward with a new tag. Never re-tag a version: tags are immutable.
- Record the rollback and its reason in the incident notes.

## It worked when

`bin/status` shows the previous tag live, `/health` answers 200, and the
*Server errors* panel is back to its baseline.
