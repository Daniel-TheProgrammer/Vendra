# Queue backlog

Jobs are waiting longer than they should.

## How you find out

- `GET /health` answers 503 with `checks.queue.status: "failed"` and the
  queue that is behind (limit: `HEALTH_QUEUE_LAG_SECONDS`, 300 s).
- The **Queue lag** alert; the *Queue depth* panel climbing instead of
  sawing.
- Symptoms: payment intents stay `processing`, webhooks arrive late, report
  exports stay `pending`.

## The queues

| Queue | Carries | If it is behind |
| --- | --- | --- |
| `critical` | Stripe events, outbox publishing | orders are not marked paid; nothing downstream happens |
| `default` | search indexing, product imports, mail | search results are stale |
| `webhooks` | deliveries to tenants' endpoints | integrations lag; receivers are slow or down |
| `reports` | report refreshes and exports | exports are late |

Each has its own Horizon supervisor (`config/horizon.php`), so a flood on one
cannot starve another. `critical` is never the place to save workers.

## Confirm

```sh
php artisan horizon:status              # running / paused / inactive
php artisan ops:snapshot                # depth per queue, failed jobs, outbox
php artisan queue:failed | head -20     # what is failing, if anything
```

Horizon's dashboard (`/horizon`, operators only) shows wait time and
throughput per queue and the failing jobs with their exceptions.

Then decide which of three situations this is:

1. **Nothing is being processed** (depth grows, throughput zero): the workers
   are down or paused.
2. **Jobs are processed and fail** (`queue.job_failed` lines, failed jobs
   growing): a dependency is down or a deploy broke a job.
3. **Jobs are processed, just not fast enough** (throughput normal, depth
   still growing): more work than workers.

## Fix

**1. Workers down.** `docker compose ps worker`, then
`docker compose logs --tail 100 worker`. If Horizon is paused,
`php artisan horizon:continue`. If the container is restarting, the log says
why (usually Redis unreachable or a boot error after a deploy); fix that, or
roll the deploy back. `docker compose up -d worker` starts it again.

**2. Jobs failing.** Read one failure: `php artisan queue:failed`, then the
exception in Horizon or in the logs
(`{service_name="worker"} | json | level="error"`). If a dependency is down
(Stripe, Meilisearch, a receiver), jobs retry on their own; wait for it,
do not purge. If the code is wrong, roll back or fix forward, then retry what
failed:

```sh
php artisan queue:retry all             # or one id, or --queue=webhooks
```

Every job is idempotent (ADR 0007, ADR 0010): retrying is safe.

**3. Not enough workers.** Raise `maxProcesses` for that supervisor in
`config/horizon.php` (or the matching `HORIZON_*_MAX_PROCESSES` variable) and
`php artisan horizon:terminate`; the container restarts Horizon with the new
configuration. Watch database connections and memory: each process holds a
PostgreSQL connection.

If one tenant caused it (a bulk import, a webhook receiver that hangs), the
tenant id is on every log line. A receiver that keeps failing pauses its own
subscription after `WEBHOOKS_PAUSE_AFTER_FAILURES` failures.

## Do not

- `queue:clear` or `horizon:clear` on `critical`: those jobs are payments.
- `queue:flush` (deletes the failed jobs) before someone has read why they
  failed.

## It worked when

`/health` is 200, the *Queue depth* panel is falling, and
`php artisan ops:snapshot` shows depths near zero.
