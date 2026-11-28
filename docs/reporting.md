# Reporting

Sales, best sellers and a money summary for a tenant, served from read
models that are derived from the ledger. Why it is built this way is in
[ADR 0012](adr/0012-reporting-read-models.md).

Every endpoint needs `reports.view` (every role) or an API key with the
`reports:read` scope.

## Periods

`from` and `to` are UTC calendar days (`YYYY-MM-DD`), both included, at most
1,096 days apart. Weeks are ISO weeks and start on Monday. Amounts are
decimal strings in the row's currency; currencies are never added together.

## Endpoints

### `GET /reports/sales`

`?from=2026-11-01&to=2026-11-30&group_by=day|week|month&currency=USD`

```json
{
  "data": [
    {"period": "2026-11-02", "currency": "USD", "orders_count": 2, "gross": "116.00",
     "cancelled": "0.00", "refunds": "0.00", "net": "116.00"},
    {"period": "2026-11-03", "currency": "USD", "orders_count": 1, "gross": "49.00",
     "cancelled": "16.00", "refunds": "0.00", "net": "33.00"}
  ],
  "meta": {"from": "2026-11-01", "to": "2026-11-30", "group_by": "day", "currency": null}
}
```

| Field | Meaning (all before tax) |
|---|---|
| `orders_count` | Orders whose sale was booked in the period (free orders book nothing). |
| `gross` | Sales Revenue credited: order subtotals at placing. |
| `cancelled` | Sales Revenue reversed in the period, mostly by cancellations. |
| `refunds` | Refunds booked in the period, net of their tax share. |
| `net` | `gross - cancelled - refunds`. |

A sale and its cancellation or refund land on the days they were booked, so
a period's `net` equals the ledger's movement for it. Periods without sales
are absent.

### `GET /reports/top-products`

`?from=…&to=…&currency=USD&by=revenue|units&limit=10` (`currency` required,
`limit` up to 100). Variants ranked by line revenue or units, from orders that
were not cancelled, by the day they were placed. Refunds are amounts, not
lines, so they are not attributed to products.

### `GET /reports/ledger-summary`

`?from=…&to=…`. Read straight from the ledger, per currency: `revenue`,
`refunds`, `net_revenue`, `tax` (collected less refunded), `fees`, `cash`
received, `receivable` still owed, `customer_credits` held.

## Freshness and caching

Responses are cached per tenant for five minutes. Any money event of the
tenant (an order placed, cancelled or refunded, a payment captured, a refund
issued) refreshes the read models for the days it touched and invalidates
all of the tenant's cached reports at once, so new sales show within a
second or so, not five minutes.

## Exports

```http
POST /api/v1/reports/exports
Idempotency-Key: 6b0c…

{"report": "sales", "from": "2026-01-01", "to": "2026-11-30", "group_by": "month"}
```

| `report` | Parameters | Rows |
|---|---|---|
| `sales` | `group_by`, `currency` | as `GET /reports/sales` |
| `top_products` | `currency` (required), `by`, `limit` up to 1,000 | as `GET /reports/top-products` |
| `product_sales` | `currency` | every variant's daily figures |

`202 Accepted` with the export (`status: "pending"`) and its `Location`. The
CSV is built in the background:

- A **person** who asked is e-mailed a download link valid for 24 hours.
- Anyone polls `GET /reports/exports/{id}`: once `status` is `ready`,
  `download.url` is a link valid for 15 minutes, signed afresh on every read.
- Files are kept seven days (`file_expires_at`); then the export shows
  `expired`. Request it again for a new file.
- `failed` means it could not be built; `error` says so. Request it again.

Files are private: they are only reachable through these signed links. Text
that a spreadsheet would run as a formula (`=…`, `+…`, `-…`, `@…`) is
prefixed with an apostrophe.

## Operating it

| Command | When |
|---|---|
| `php artisan reports:rebuild [--tenant=…] [--from=YYYY-MM-DD \| --days=35]` | Nightly at 02:40 (after `ledger:reconcile`). By hand after a manual ledger correction to an old day, or with `--from` to rebuild history. Safe at any time. |
| `php artisan reports:prune-exports` | Nightly at 03:50: deletes expired export files. |

**Storage.** Exports use the `s3` disk, configured by environment only:
`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`,
`AWS_BUCKET`, and for MinIO `AWS_ENDPOINT` and `AWS_USE_PATH_STYLE_ENDPOINT`.
`AWS_PUBLIC_ENDPOINT` signs links against the address browsers use when it
differs from the app's. On AWS leave both endpoints empty and path style off.

**Locally.** `docker compose up -d minio` starts MinIO with a private
`vendra-exports` bucket. The console is at http://localhost:9001 (the
`AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` of `.env`); e-mails land in
Mailpit at http://localhost:8025.
