# 0012. Reporting: read models derived from the ledger

Date: 2026-11-28
Status: Accepted

## Context

Tenants need sales over time, their best sellers and a money summary, over
ranges up to years. Aggregating `orders` and `journal_lines` on every request
competes with order placement and grows with the tenant's history. Reports
must also agree with the books: a sales figure that disagrees with the
ledger is worse than none.

## Decision

**The ledger is the source of truth; read models are derived and
disposable.** Two tables, per tenant, per UTC day and currency:

- `daily_sales`: orders booked, revenue credited (`gross`), revenue reversed
  (`cancelled`), refunds, and `net = gross - cancelled - refunds` (a
  database check). Computed from the journal lines of Sales Revenue and
  Refunds, by the entry's `posted_at` day.
- `product_sales_daily`: units and line revenue per variant, by the day the
  order was placed, for orders not cancelled. The ledger has no line detail,
  so this one comes from the order lines, through the Orders module's
  `VariantSales` query.

A refresh recomputes whole days and replaces them (delete and insert in one
transaction). It never adds a delta, so it is idempotent, order-tolerant and
self-correcting: whatever ran before, a refreshed day equals its sources.

**Incremental, then nightly.** Order and payment events that move money
(placed, cancelled, refunded, captured, refund issued) queue a refresh of
every day the event can have changed: from the earlier of the order's
placing and the event, to today. It runs after the relay committed, so the
ledger entries of the same event are there. Rewrites of one tenant take
turns on a transaction-scoped advisory lock, whoever runs them: two would
both delete, then both insert the same days (the 30-worker order placement
race found exactly that). `reports:rebuild` (02:40, after `ledger:reconcile`) recomputes the last
35 days for every tenant, which also picks up what no event announces
(manual ledger entries); `--from` rebuilds history.

`SalesReportingTest` holds the read model to the ledger: for each day,
`gross - cancelled` equals Sales Revenue's net credit and `refunds` equals
Refunds' net debit, read by an independent SQL query; a tampered read model
comes back identical after a rebuild.

**Caching with a per-tenant generation.** Report responses are cached for
five minutes under keys that carry the tenant and the tenant's generation
counter. A refresh increments the counter, so all of the tenant's cached
reports become unreachable at once, with no key scan, and expire on their
own. No key can serve or bust another tenant.

**UTC days.** Periods are UTC calendar days, weeks are ISO weeks (Monday).
Tenants have no time zone yet; when they do, the day boundary moves into the
read model's key and the refresh, not into the queries.

**Exports go to object storage, not the response.** `POST /reports/exports`
records a request and queues a job that writes the CSV to S3 (MinIO
locally) under `report-exports/{tenant}/{id}.csv`. The bucket is private;
files are reached only through pre-signed URLs: 24 hours in the e-mail to
the person who asked (API keys poll instead), 15 minutes from
`GET /reports/exports/{id}`, signed afresh on every read. Files are deleted
after seven days; the record stays, marked expired. Cells that a
spreadsheet would run as formulas are prefixed with an apostrophe.

## Consequences

- Reports trail the books by the time an event takes to be relayed and
  processed (normally under a second); the nightly rebuild bounds any drift
  from a lost refresh or a manual entry to one day.
- Rebuilding is cheap (60 days for the demo tenants in under a second) and
  safe to run at any time, so recovery from a bad read model is a command,
  not a migration.
- Product-level refunds are not reported: refunds are amounts, not lines.
- Exports need S3-compatible storage in every environment. Locally that is
  MinIO from Compose; the Bitnami build is used because MinIO stopped
  publishing community images. The app sees only `AWS_*` variables.
