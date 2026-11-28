# API conventions

What every endpoint has in common. Endpoint details are in the OpenAPI
document; rate limits have [their own page](rate-limits.md).

## Versions

The version is the first path segment: `/api/v1`, `/api/v2`. v2 is v1 with
`GET /tenant` returning the plan as an object with its rate limits; every
other endpoint is the same in both. What changes need a new version, and how
endpoints are retired, is [ADR 0013](adr/0013-api-versioning.md).

A deprecated endpoint carries `Deprecation` (when it was deprecated),
`Sunset` (when it goes) and `Link: <…>; rel="successor-version"`; after the
sunset it answers `410 Gone`. Deprecated today:

| Endpoint | Sunset | Successor |
|---|---|---|
| `GET /api/v1/tenant` | 2027-05-31 | `GET /api/v2/tenant` |

## Requests

- **Base URL.** `/api/v2` (or `/api/v1`). Bodies are JSON (`Content-Type: application/json`),
  except the product import (multipart, field `file`).
- **Authentication.** `Authorization: Bearer <token>` with a personal access
  token or an API key (`vendra_sk_…`). The tenant is the token's; it is never
  named in a URL.
- **Idempotency.** Every `POST` needs an `Idempotency-Key`
  ([ADR 0007](adr/0007-idempotency-keys.md)). A replayed response carries
  `Idempotent-Replayed: true`.
- **Optimistic concurrency.** Versioned resources (products, orders, payment
  intents, refunds, webhook subscriptions) return `ETag: "<version>"`. Send it
  back in `If-Match` on writes; a stale version is a `412`.
- **Size.** Bodies are limited to 1 MB (`413` beyond it); the product import
  takes files up to `catalog.imports.max_kilobytes` (5 MB).
- **Content negotiation.** Endpoints produce JSON; the ledger export produces
  `text/csv`. A request whose `Accept` excludes what the endpoint produces is
  a `406`. No `Accept`, `*/*` and `application/*` are always fine.

## Lists

Collections that grow (products, orders, ledger entries, refunds, stock
movements, webhook subscriptions, deliveries and events) are paginated by
cursor:

```json
{
  "data": [ … ],
  "links": {"first": null, "last": null, "prev": null, "next": "https://…?cursor=eyJ…"},
  "meta": {"path": "https://…/api/v1/orders", "per_page": 25, "next_cursor": "eyJ…", "prev_cursor": null}
}
```

- **Paging.** `per_page` (default 25, at most 100) and `cursor`, taken from
  `meta.next_cursor` or `links.next`. A cursor stays valid while rows are
  added; it belongs to the sort it was issued for, and a cursor from another
  sort is a `400` (`invalid-cursor`).
- **Sorting.** `sort` lists fields separated by commas, `-` for descending:
  `sort=-placed_at,number`. Each list names the fields it sorts by (below);
  anything else is a `422` on `sort`. The default is `-created_at`, newest
  first, and every order ends in the id, so ties never shuffle between pages.
- **Filtering.** Flat query parameters named after the field
  (`status=paid`, `customer_id=…`). Time ranges are `<field>_from`
  (inclusive) and `<field>_to` (exclusive) in RFC 3339; incremental sync uses
  `updated_since`.

| List | `sort` fields |
|---|---|
| `GET /products` | `created_at`, `updated_at`, `name` |
| `GET /orders` | `created_at`, `placed_at`, `number` |
| `GET /ledger/entries` | `created_at`, `posted_at` |
| `GET /events` | `created_at`, `occurred_at` |
| `GET /refunds`, `/variants/{id}/stock-movements`, `/webhooks/subscriptions`, `/webhooks/deliveries` | `created_at` |

Small, bounded collections (members, invitations, roles, API keys, tokens,
ledger accounts, an order's events, webhook event types) are a plain
`{"data": [ … ]}`. Search has its own paging and sorting
([search.md](search.md)).

## Caching

Successful `GET`s carry an `ETag`. Unversioned responses get a weak one
derived from the body (`W/"…"`); send it in `If-None-Match` and an unchanged
response is a `304` with no body. Version ETags (`"<version>"`) are for
`If-Match` on writes and never produce a `304`, because parts of those
representations (a product's stock) change without a new version. Responses
are `Cache-Control: no-cache, private`: shared caches never store tenant data.
Responses holding secrets or signed links are `no-store` and have no ETag.

## Errors

Every error is an RFC 9457 problem (`application/problem+json`) with
`type` (`urn:problem-type:<name>`), `title`, `status`, `detail`, `instance`
and `request_id`; validation errors add `errors` keyed by field. Quote the
`request_id` (also the `X-Request-Id` header) when reporting a problem.

## Browsers and transport

- **CORS.** Off unless `CORS_ALLOWED_ORIGINS` lists exact origins
  (`https://app.example.com`); never `*`, never credentials (tokens are
  headers). The rate limit, `ETag`, `Location`, `Idempotent-Replayed`,
  `Deprecation`/`Sunset` and `X-Request-Id` headers are exposed to scripts.
- **Security headers.** Every response has `X-Content-Type-Options: nosniff`,
  `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`,
  `Content-Security-Policy: default-src 'none'; frame-ancestors 'none'` and,
  over HTTPS, `Strict-Transport-Security: max-age=31536000; includeSubDomains`
  (`API_HSTS_MAX_AGE`). There is no `X-Powered-By`, and nginx names no version.
- **Outbound calls.** Every call the API makes has a timeout: Stripe 10 s,
  webhook deliveries 5 s, Meilisearch 5 s, the password breach check 5 s,
  SMTP 10 s, S3 120 s (5 s to connect), and 30 s for any other HTTP client
  call.
