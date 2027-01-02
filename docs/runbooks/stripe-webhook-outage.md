# Stripe webhook outage

Stripe's events are not reaching us, or reach us and are not processed.
Customers have paid; their orders do not say so.

Background: [payments](../payments.md), sections *Inbound webhooks* and
*Reconciliation*.

## How you find out

- Orders stay `pending_payment` and intents `processing` after customers
  paid; support tickets say "I was charged but the order is unpaid".
- The Stripe dashboard (Developers → Webhooks → the endpoint) shows failed
  deliveries, or Stripe emails that the endpoint is failing.
- `payments:reconcile` (daily, 02:45) fails with `unsettled_charge`: Stripe
  has charges we have not booked.

## Which outage

| What Stripe's dashboard shows | Meaning | Go to |
| --- | --- | --- |
| Deliveries time out or get 5xx | the API is down or unreachable | A |
| Deliveries get `400 webhook-rejected` | the signature does not verify | B |
| Deliveries get 200, orders still unpaid | events are stored but not processed | C |
| No delivery attempts at all | Stripe's side, or the endpoint was disabled | D |

**A. The API is unreachable.** This is a general outage: `/health`, the
*Server errors* panel, the load balancer. Fix that first. Nothing is lost:
Stripe retries each event with backoff for up to three days.

**B. Signatures are rejected.** The tenant's stored signing secret does not
match the endpoint's. Usually the secret was rolled in Stripe and not here.
Store the current one, keeping the old one valid for the overlap:

```http
PUT /api/v1/payments/account/webhook-secret
{"secret": "whsec_…", "previous_valid_hours": 24}
```

A clock more than five minutes off also fails verification: check NTP on the
hosts.

**C. Stored, not processed.** Receiving only verifies, stores and queues
(`ProcessPaymentEvent`, queue `critical`). If that queue is behind or its jobs
fail, see [queue backlog](queue-backlog.md). An event whose processing fails
keeps its `last_error` and retries for about three hours, then is logged as
critical.

**D. Stripe is not sending.** Check <https://status.stripe.com>. If the
endpoint was disabled after days of failures, re-enable it in the dashboard.

## Catching up

Once events flow again, Stripe redelivers what failed in the last three days
on its own, and a redelivered event that was already stored answers
`"duplicate": true` and is not applied twice. To hurry it, or for events older
than Stripe's retry window:

1. **Resend from Stripe**: dashboard → the event → *Resend*, or
   `stripe events resend evt_…`.
2. **Replay a stored event** that was received but not applied, from
   `php artisan tinker`:

   ```php
   App\Modules\Payments\Infrastructure\Jobs\ProcessPaymentEvent::dispatch($eventId, $tenantId);
   ```

3. **Find what is still missing**:

   ```sh
   php artisan payments:reconcile --since=2026-11-28
   ```

   It lists every charge Stripe has that we have not settled
   (`unsettled_charge`) and never changes anything itself. Resend those events
   from Stripe. Run it again until it passes.

Events may arrive out of order during a catch-up; an older event can never
move an intent backwards.

## Do not

- Mark orders paid by hand. The ledger entries, the stock and the `OrderPaid`
  event come from processing the Stripe event; a hand-edited order has none
  of them.
- Turn off signature verification "for now".

## It worked when

The Stripe dashboard shows 200s, `payments:reconcile --since=<start of the
outage>` exits 0, and `ledger:reconcile` is clean.
