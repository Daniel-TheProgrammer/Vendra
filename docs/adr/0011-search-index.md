# 0011. Search index: Meilisearch behind a port, tenant-scoped twice

Date: 2026-11-28
Status: Accepted

## Context

Tenants need to find products and orders by what they remember: a name with
a typo, part of a SKU, a customer's e-mail address, an order number. Postgres
`ILIKE` over the transactional tables does not rank, does not tolerate typos
and competes with order placement for the same rows. Phase 8 adds a search
index (Meilisearch, already in the Compose stack) that is fed from the outbox
(ADR 0010) and never touched by a write path.

The roadmap names Laravel Scout. Scout indexes Eloquent models from their
model events, through a `Searchable` trait on the model. In this codebase that
would mean:

- the Search module adding a trait to Catalog's and Orders' models, which
  Deptrac forbids (ADR 0001);
- indexing from model events, in the request, beside the outbox rather than
  from it: a rolled-back transaction could still index, and a failed indexing
  call would fail the write (the two failure modes ADR 0010 removed);
- tenant isolation resting on every query remembering a `where('tenant_id')`.

## Decision

**A port, not Scout.** The Search module owns a `SearchEngine` interface
(upsert, delete, sweep, search, configure, wait). `MeilisearchEngine`
implements it with the official `meilisearch/meilisearch-php` client;
`InMemorySearchEngine` implements it in-process for the test suite. Documents
are built by the Search module (`ProductIndexer`, `OrderIndexer`) from
snapshots that Catalog and Orders expose (`ProductSnapshots`,
`OrderSnapshots`), so no module reaches into another's models.

**Indexing follows the outbox.** Product and order events, as published by
the relay, queue `SyncSearchDocument(index, tenant, id)`. The job reads the
current state and writes the whole document, or deletes it if the entity is
gone. It never uses what the event said, so duplicates, late events and any
order are harmless. A per-document lock makes "read, then enqueue the write"
one step, and Meilisearch applies writes in the order they were enqueued, so
two concurrent syncs cannot leave the older state indexed. While the engine
is down the job backs off (5 s to 30 min, six attempts); the nightly
`search:rebuild` writes whatever was still missed. A failing engine never
fails a business change: indexing starts only after the change committed.

**Tenant isolation, twice.**

1. *In the query.* A `SearchRequest` cannot be built without a tenant, and
   every engine puts `tenant_id = <tenant>` first in the filter. Filters are
   values (`Filter::equals('status', $value)`), never strings a caller
   wrote; the engine renders them, checking attribute names against
   `[a-z][a-z0-9_]*` and quoting and escaping every value. Clients pick
   facet values from enums; nothing they send becomes filter syntax.
2. *In the engine.* Searches never use the admin key. Each runs with a
   Meilisearch **tenant token**: a short-lived JWT signed with a search-only
   key, whose search rules make Meilisearch itself add the tenant filter on
   every index we own. Even a query built wrongly here returns only the
   tenant's documents, and the token can neither write nor read anything
   else. This is to search what row-level security is to the database
   (ADR 0004).

`MeilisearchSearchTest` runs against a real Meilisearch in CI and proves
both: crafted filter values (`active" OR tenant_id = "B`, unbalanced
brackets, backslashes) never return another tenant's documents, and a search
holding only tenant A's token, asking for tenant B outright, gets nothing.

**Settings are code, versioned like migrations.** `config/search.php` holds
each index's settings and a version. `search:configure` (run with
migrations) applies a version once and records it in
`search_index_versions`. Settings changed without a version bump, or an
engine newer than the code, fail the command instead of being guessed at.
`--force` re-applies everything, for a new, empty engine.

**Relevance choices.**

- `matchingStrategy: all`. Every query word must match. Meilisearch's
  default drops trailing words when few documents match, so "CUP-1200" would
  also return CUP-1201; that is wrong for a search that finds records.
- Typos: one from five letters, two from nine. Four-digit order numbers and
  short SKU segments therefore match exactly. Longer numbers can match a
  neighbour one typo away (the exact match ranks first). Meilisearch 1.12
  cannot exempt attributes: `typoTolerance.disableOnAttributes` makes the
  listed attributes unsearchable altogether on 1.12.8 (verified by hand), so
  it is not used. Revisit with `disableOnNumbers` when the engine is upgraded.
- Searchable attributes are listed in ranking order: product name before
  SKU before description; order number before customer before lines.

## Consequences

- Search is eventually consistent: a change is searchable after the relay
  and a queue worker have run (well under a second normally). Responses say
  so; clients fetch the resource for its authoritative state.
- `search:rebuild` rewrites documents in place and then sweeps the tenant's
  documents it did not write (`indexed_at` older than the pass), so search
  stays available during a rebuild. A sync racing a rebuild can, in a window
  of milliseconds, be overwritten by the rebuild's slightly older read; the
  next change or rebuild corrects it.
- 100,000 products of one tenant rebuild in 80 s on a developer machine,
  writes applied (docs/search.md has the method). The nightly run is cheap
  for every tenant Vendra serves today; per-tenant `--tenant` runs are the
  tool when one is restored.
- A new engine means `search:configure --force` and `search:rebuild`. The
  index holds nothing that is not rebuilt from the database.
- One more secret: the Meilisearch admin key. The search key is created by
  `search:configure` under a fixed uid and read back with the admin key; it
  never leaves the server.
