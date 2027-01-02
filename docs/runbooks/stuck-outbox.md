# Stuck outbox

Domain events are recorded but not published, so nothing that reacts to them
happens: no webhook deliveries, no search updates, no report refreshes, no
ledger entries for new payments (ADR 0010).

## How you find out

- The **Outbox lag** alert: the oldest due event has waited more than five
  minutes (*Outbox lag* and *Outbox backlog* panels).
- A critical log line `An event could not be published and was given up on.`
  (one event is dead; the rest may be flowing).
- `GET /api/v1/events` shows a tenant's recent events but their webhooks
  never arrive.

## Confirm

```sh
php artisan ops:snapshot
#  outbox_pending       due and unpublished
#  outbox_lag_seconds   age of the oldest of those
#  outbox_dead          given up on
```

```sql
-- What is waiting, and why.
SELECT event_type, count(*), min(recorded_at) AS oldest, max(attempts) AS attempts,
       max(left(last_error, 120)) AS last_error
FROM outbox_messages
WHERE published_at IS NULL AND dead_at IS NULL
GROUP BY event_type ORDER BY oldest;
```

Two different problems look alike:

1. **Nothing is published** (pending grows, `attempts` stay 0): the relay is
   not running.
2. **Some events fail** (`attempts` > 0, `last_error` set): a listener throws
   for those events. The others keep flowing; a failing event does not block
   the ones behind it.

## Fix

**1. The relay is not running.** Two things publish: the `PublishOutbox` job
queued after each commit (queue `critical`), and the `outbox-relay` process
that polls for whatever the job missed.

```sh
docker compose ps outbox-relay worker
docker compose logs --tail 100 outbox-relay
docker compose up -d outbox-relay          # start it
php artisan outbox:relay --once            # or drain by hand, now
```

If the `critical` queue is behind as well, see [queue backlog](queue-backlog.md).
Any number of relays may run at once: each message is taken by exactly one.

**2. A listener fails.** `last_error` names the exception. The log has the
full line, with the request that recorded the event:

```logql
{service_name=~".+"} | json | message=~"An event.*" | context_event_type="orders.order_paid"
```

Fix the cause (a dependency that is down, a bug in the listener). Failing
events retry on the backoff in `config/outbox.php` without help.

**Dead events.** One that exhausted its retries has `dead_at` set and is
never retried on its own. Once the cause is fixed, bring them back:

```sql
UPDATE outbox_messages
SET dead_at = NULL, attempts = 0, available_at = now(), last_error = NULL
WHERE dead_at IS NOT NULL AND event_type = 'orders.order_paid';
```

then `php artisan outbox:relay --once`. Listeners are idempotent, so
publishing an event a second time is safe; publishing it late is not always
harmless to a receiver that expects order, so tell affected tenants if the
delay was long.

## Do not

- Delete unpublished rows. An event that is not published never happened as
  far as the ledger, the search index and every subscriber are concerned.
- Mark rows published by hand to clear the alert.

## It worked when

`outbox_pending` returns to zero within a minute, `outbox_dead` is zero, and
the *Outbox lag* panel is flat.
