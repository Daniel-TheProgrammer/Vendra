# Observability

How to find out what the system is doing: logs, traces, the dashboard, and
the ids that tie them together.

## Correlation

Every request has an id. A client may send its own in `X-Request-Id`
(8 to 64 characters of `A-Z a-z 0-9 . _ -`); otherwise one is generated. It
is returned in the `X-Request-Id` response header and in every problem body
(`request_id`), written on every log line, carried into every job the
request queues, and sent on every HTTP call the API makes (Stripe, webhook
receivers, Meilisearch). Given the id a customer quotes, one query finds
everything that happened because of their request:

```logql
{service_name=~".+"} | json | request_id="01938f4e-7a5c-7f00-8a11-5b2d9e0c7a42"
```

Domain events wait in the outbox before their listeners run (ADR 0010),
possibly in another process and much later. The recorder stores what caused
each event with it (`outbox_messages.context`: request id, user or API key,
W3C trace context) and the relay resumes it while publishing (`Causation`),
so a webhook delivery or a search sync logs the request id of the API call
that caused it and appears in its trace.

## Logs

The `json` channel (`LOG_STACK=json`, the default) writes one JSON object
per line to stderr:

```json
{"timestamp":"2026-11-30T09:15:02.123456Z","level":"info","message":"http.request","channel":"production","request_id":"…","tenant_id":"…","user_id":"…","route":"api.v1.orders.store","trace_id":"…","span_id":"…","context":{"method":"POST","status":201,"duration_ms":48.2}}
```

| Field | Present when | Comes from |
| --- | --- | --- |
| `request_id` | always in a request, and in the jobs it queued | `AssignRequestId` |
| `tenant_id` | a tenant is resolved | `TenantContext` |
| `user_id` / `api_key_id` | the request is authenticated | the guards (Identity) |
| `route` | a route matched | the current request (`AddRoute`) |
| `job` / `command` | inside a queued job / an Artisan command | queue and console events |
| `trace_id`, `span_id` | tracing is on | the active span (`AddTraceIds`) |

Timestamps are UTC with microseconds. Whatever a caller passes with the
message is under `context`; an exception is under `exception` (class,
message, file, the first 30 frames). Request paths and bodies are never
logged: they carry ids, tokens and personal data.

Lines the dashboards are built from (do not rename them without changing
the dashboard and the alert rules):

| Message | Written | Context |
| --- | --- | --- |
| `http.request` | once per request, when answered (not for `/up`, `/health`) | `method`, `status`, `duration_ms` |
| `ops.snapshot` | every minute by the scheduler (`php artisan ops:snapshot`) | `queue_depth_<queue>`, `failed_jobs`, `outbox_pending`, `outbox_lag_seconds`, `outbox_dead` |
| `queue.job_failed` | a job failed for good | `queue`, `connection`, `reason` |
| `webhook.delivery` | every delivery attempt | `status`, `attempt`, `response_code`, `response_ms`, ids |
| `Ledger balance drift` | `ledger:reconcile` found one (critical) | the account and both balances |

## Traces

The image has the OpenTelemetry extension, and the SDK instruments Laravel
(requests, queue jobs, cache, Redis commands, log records), PDO (every
query) and Guzzle (every outbound call) without code in the application.
The trace context travels in the job payload and in the `traceparent`
header, so one trace shows the request, its queries, the job it queued and
the webhook delivery that job made, as linked spans. The outbox is the one
hop the instrumentation cannot see; the relay opens an
`outbox.publish <event type>` span in the recording request's trace.

The Laravel instrumentation registers itself through the `tbachert/spi`
Composer plugin, which is why it is listed under `allow-plugins`: without it
the SDK still runs, but spans have no request or job to hang from.
Tracing is off unless `OTEL_SDK_DISABLED=false`. Sampling is
`OTEL_TRACES_SAMPLER` / `OTEL_TRACES_SAMPLER_ARG` (parent-based ratio; 1.0
locally, lower in production). Spans are sent to the collector over
OTLP/HTTP when the request has been handled, with a 2 s timeout: a collector
that is down costs a request nothing but its trace.

The SDK reads `OTEL_*` when Composer's autoloader loads, before Laravel or
PHPUnit exist, so the switch has to be in the process environment
(`compose.yaml` passes `.env` through). Run the tests with tracing off: with
it on every query in the suite is traced and exported.
## The stack

```sh
docker compose --profile observability up -d
# then, in .env: OTEL_SDK_DISABLED=false, and recreate app and worker
```

| Service | Role |
| --- | --- |
| `otel-collector` | receives traces from the app; reads every Vendra container's output from Docker's log files |
| `tempo` | stores traces (3 days) |
| `loki` | stores logs (7 days) |
| `grafana` | dashboard, Explore, alert rules; `http://localhost:3030` locally (`GRAFANA_ADMIN_USER` / `GRAFANA_ADMIN_PASSWORD`) |

The app does not talk to Loki. It writes to stderr, Docker keeps the lines,
and the collector ships them, so logging cannot slow or fail a request.
The collector needs Docker's log directory (`/var/lib/docker/containers`,
mounted read-only) and recognises our containers by the Compose labels the
`json-file` log driver is told to record (`compose.yaml`).

There is no metrics store. Rates and percentiles are computed by Loki from
the access log; levels (queue depth, outbox lag) come from the
`ops.snapshot` line. That is one fewer service to run and keeps a single
source of truth; the price is that a panel's history is as long as the log
retention, and that very high request volumes would call for recording
rules or a metrics store.

Everything in Grafana is provisioned from `docker/observability/grafana`:
the data sources, and the dashboard **Vendra overview** (requests per
second, 5xx share, p95 by route, queue depth, failed jobs, outbox lag and
backlog, webhook success rate and dead letters, ledger drift, recent
errors). Edit the JSON in the repository; the UI is read-only on purpose.
A log line's `trace_id` links to its trace, and a span links back to its
log lines.
