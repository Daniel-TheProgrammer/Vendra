# Runbooks

What to do when an alert fires or an operation has to be done by hand. Each
runbook says how you find out, how to confirm, what to do, and how to know it
worked. Commands run in the app container (`docker compose exec app …`, or
`make sh`).

| Runbook | Reach for it when |
| --- | --- |
| [Queue backlog](queue-backlog.md) | `/health` reports `queue` failed; the *Queue lag* alert; jobs are slow to run |
| [Stuck outbox](stuck-outbox.md) | the *Outbox lag* alert; events, webhooks or search updates stop arriving |
| [Stripe webhook outage](stripe-webhook-outage.md) | payments stay `processing`; Stripe reports failed deliveries; `payments:reconcile` fails |
| [Restoring a tenant from backup](restore-tenant.md) | one tenant's data must be brought back without touching the others |
| [Rotating secrets](rotating-secrets.md) | a secret leaked or is due for rotation |
| [Rolling back a release](rollback.md) | the release just deployed misbehaves |

First steps, whatever the symptom:

1. `curl -s https://<host>/health | jq` — which component is failing
   ([observability](../observability.md)).
2. Grafana → **Vendra overview** — what changed, and when.
3. If a customer reported it, ask for the `request_id` from the error body or
   the `X-Request-Id` header and search the logs for it:
   `{service_name=~".+"} | json | request_id="…"`.

Write down what you did and when. Anything that changes money (a manual
ledger entry, a replayed payment event) goes in the incident notes with its
reason.
