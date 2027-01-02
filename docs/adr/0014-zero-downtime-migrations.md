# 0014. Zero-downtime migrations: expand, then contract

Date: 2026-11-30
Status: Accepted

## Context

A deploy runs the new release's migrations while the previous release is
still serving (docs/deployment.md): the old code must keep working against
the new schema for the minute it takes to switch colours, and for as long
after as a rollback might put it back. A migration can also take the site
down on its own: PostgreSQL takes an `ACCESS EXCLUSIVE` lock to alter a
table, and every query on that table, reads included, queues behind it.

## Decision

**Every schema change is split into an expand and a contract, shipped in
different releases.**

- **Expand** (any release): add tables, add columns that are nullable or have
  a default, add indexes concurrently, add constraints `NOT VALID` and
  validate them in a later statement. The old code ignores all of it.
- **Migrate the code**: the release that writes the new shape also keeps
  reading the old one, or backfills it in batches from a command or job,
  never inside the migration.
- **Contract** (a later release, once no deployed or rollback-able release
  uses the old shape): drop the column, the table, the old index.

A rename is an expand (new column, written by both) and a contract (old
column dropped) two releases apart. A type change is the same.

**No long locks.**

- Indexes on existing tables: `CREATE INDEX CONCURRENTLY`, as a raw
  statement, in a migration with `public $withinTransaction = false;`
  (concurrent builds cannot run in a transaction). Laravel's `->index()`
  inside `Schema::table()` builds the index while blocking writes.
- Migrations run with `lock_timeout = 5s` (`bin/deploy`): one that cannot get
  its lock fails, and the deploy stops before anything is switched, instead
  of queueing the whole site behind it.
- Data backfills are batched commands, not migrations.

**Rehearsed before production.** The production pipeline runs the pending
migrations on a copy of the live database first (`bin/migration-dry-run`)
and reports how long they took; over 30 s on the copy means locks on the
real thing, and the migration is reworked.

**Enforced.** `tests/Unit/MigrationPolicyTest` reads every migration dated
after the policy's baseline (2026-11-30: the first deploy to a server; the
earlier ones ran against empty databases) and fails on drops, renames,
`->change()`, non-concurrent indexes on existing tables, and columns added
to existing tables without a default or `nullable()`. A contract migration
says so on purpose with a comment, which the reviewer reads:

```php
// zero-downtime: contract — orders.legacy_ref unused since 1.3.0 (#412)
```

## Consequences

- A rollback never needs `migrate:rollback`: the previous release runs on the
  expanded schema. `down()` methods remain for development only.
- Some changes take two or three releases instead of one, and the code
  carries both shapes in between. That is the price of not having
  maintenance windows.
- `NOT NULL` on a new column of a big table is a three-step change: add
  nullable, backfill, then `SET NOT NULL` after a `NOT VALID` check
  constraint has been validated.
- The check is textual: it catches the usual mistakes, not every possible
  one. Reviewers still read migrations with this ADR in mind.
