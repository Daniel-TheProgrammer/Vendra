# Search

Full-text search over a tenant's products and orders, served from
Meilisearch and fed from the outbox. Why it is built this way, and how
tenants are kept apart, is in [ADR 0011](adr/0011-search-index.md).

## Endpoints

| Method and path        | Permission     | API key scope |
|------------------------|----------------|---------------|
| `GET /search/products` | `catalog.view` | `catalog:read` |
| `GET /search/orders`   | `orders.view`  | `orders:read`  |

Parameters, all optional:

| Parameter     | Products | Orders | Meaning |
|---------------|:--------:|:------:|---------|
| `q`           | ✓ | ✓ | Text to find, up to 200 characters. Empty lists everything. |
| `status`      | ✓ | ✓ | Comma-separated statuses: `active,draft`. |
| `currency`    | ✓ | ✓ | Comma-separated ISO codes. Products: has a price in it. |
| `placed_from` |   | ✓ | RFC 3339 instant, inclusive. |
| `placed_to`   |   | ✓ | RFC 3339 instant, exclusive. |
| `sort`        | ✓ | ✓ | `name`, `updated_at` / `placed_at`, `number`, `total_minor`; `-` prefix for descending. Default: relevance (orders without `q`: newest first). |
| `page`        | ✓ | ✓ | From 1. |
| `per_page`    | ✓ | ✓ | 1 to 100, default 20. |

What is searched, in ranking order:

- **Products:** name, SKUs, variant names, option values, description.
- **Orders:** number, customer e-mail, customer name, SKUs, line names.

```http
GET /api/v1/search/orders?q=ada@example.com&status=paid,fulfilled
```

```json
{
  "data": [
    {
      "id": "01a2…", "number": 1042, "status": "paid", "currency": "EUR",
      "total": "84.00", "customer_email": "ada@example.com",
      "customer_name": "Ada Lovelace", "skus": ["TEE-L"], "version": 3,
      "placed_at": "2026-11-28T09:12:44Z"
    }
  ],
  "meta": {
    "query": "ada@example.com", "page": 1, "per_page": 20, "total": 1,
    "total_pages": 1, "processing_time_ms": 1,
    "facets": {"status": {"paid": 1}, "currency": {"EUR": 1}}
  }
}
```

`meta.facets` counts the matching results per status and currency, for
filter chips. Results stop at 1,000 matches per query; narrow the query or
filter to see past them.

### How matching works

- Every word of `q` must match. Names tolerate typos: one from five letters,
  two from nine, so `ceramik espreso` finds "Ceramic espresso cup".
- Shorter words match exactly: order `1042` never finds `1043`, and
  `CUP-1200` (the words "cup" and "1200") never finds `CUP-1201`. A number
  of five digits or more can also find one a typo away; the exact match
  ranks first.

### Freshness

Search reads the index, not the database. A change is searchable once the
outbox relay and a queue worker have processed it, normally well under a
second. A hit's `version` tells you which state was indexed; fetch the
resource (`GET /products/{id}`, `GET /orders/{id}`) for the current one.

Errors specific to search: `503 search-unavailable` (with `Retry-After`)
when the engine cannot be reached. Writes are never affected: indexing
catches up when it is back.

## Operating it

| Command | When |
|---------|------|
| `php artisan search:configure` | Every deploy, after `migrate` (`make migrate` does both). Applies new index settings versions. |
| `php artisan search:configure --force` | A new or restored Meilisearch: re-applies every index's settings. |
| `php artisan search:rebuild [--tenant=…] [--index=products] [--wait]` | Nightly at 04:00, and after changing what documents contain or restoring the engine. Search stays up throughout. |

**Changing index settings.** Edit the index's `settings` in
`config/search.php` and bump its `version`. Deploys apply it once.
`search:configure` refuses settings changed without a version bump, and an
engine with a newer version than the code.

**Changing what a document contains** (a new field in `ProductIndexer` or
`OrderIndexer`): deploy, then run `search:rebuild`. If the new field must be
filterable or sortable, add it to the settings with a version bump in the
same change.

**Keys.** The app holds the Meilisearch admin key (`MEILISEARCH_KEY`).
`search:configure` creates a search-only key under
`MEILISEARCH_SEARCH_KEY_UID`; every search runs with a 10-minute tenant
token signed by it. Neither key is ever sent to clients.

## Rebuild timing

Measured on a developer machine (Docker Desktop on Windows; Meilisearch
1.12.8, Postgres 16, PHP 8.3), one tenant with 100,000 products, one variant
and one price each:

| Step | Time |
|------|------|
| Seed 100,000 products (`SearchBenchmarkSeeder`) | 82 s |
| `search:rebuild --index=products --wait` (written and applied by the engine) | 79.7 s |
| The same, without waiting for the engine to apply | 64.0 s |
| of which reading and mapping the products | 44.2 s |

Of the reading, 10 % is SQL; the rest is building Eloquent models in the
development image (bind-mounted code). The first run took 90 s: it found that
no index could serve `variant_prices` by variant (the partial indexes of
price windows cannot), so every batch of prices was a full scan. Migration
`2026_11_28_000001` adds `(tenant_id, variant_id)`; it also took deleting
100,000 variants from over 12 minutes to 18 s.

Typo-tolerant name searches over those 100,000 documents answered in under
10 ms once warm (the first query after the rebuild took 106 ms).

Reproduce it, on staging for the release record:

```sh
BENCHMARK_PRODUCTS=100000 php artisan db:seed --class="App\Modules\Search\Database\Seeders\SearchBenchmarkSeeder"
php artisan search:rebuild --tenant=<id printed by the seeder> --index=products --wait
```

## Tests

- `SearchApiTest`: the API and indexing on the in-process engine (the
  default for the suite, `SEARCH_ENGINE=memory` in `phpunit.xml`).
- `MeilisearchSearchTest`: against a real Meilisearch (Compose locally, a
  service container in CI), each test under its own index prefix and search
  key: tenant isolation with crafted filter values and with the token alone,
  typo rules, facets, settings versioning, and a rebuild sweep.
