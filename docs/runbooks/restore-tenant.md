# Restoring a tenant from backup

One tenant's data has to go back to an earlier state (a destructive import,
a mistaken bulk change, a deleted tenant) while every other tenant carries
on untouched.

All tenants share one database (ADR 0002), so this is never "restore the
database". It is: restore a copy of the database somewhere else, then move
one tenant's rows from the copy into production.

**This changes money and history for a customer. Two people: one runs it,
one reads along. Get the tenant owner's written agreement on the point in
time, because everything they did after it is lost.**

## Before you start

- The tenant id (`php artisan tenant:list`) and the instant to restore to,
  in UTC.
- The nightly backup from before that instant
  ([backups](../deployment.md#backups)): `s3://$BACKUP_BUCKET/postgres/production/`.
  Restore it into a database production does not serve from, on the same
  host:

  ```sh
  docker compose exec -T postgres createdb -U postgres -O vendra vendra_restore
  aws s3 cp s3://$BACKUP_BUCKET/postgres/production/<timestamp>.dump - \
    | docker compose exec -T postgres pg_restore -U postgres -d vendra_restore --no-owner --role=vendra
  ```

  The host has no AWS CLI: use the container `bin/backup` uses
  (`docker run --rm -i amazon/aws-cli:2.22.35`, with the credentials and
  `--endpoint-url` from `.env`). `bin/restore-drill` does the same restore
  into a throwaway container every month,
  so this is known to work and how long it takes is in `state/releases.log`.
- Decide the scope with the tenant: **everything** (the usual answer) or
  specific tables (catalog only, after a bad import). Partial restores must
  respect foreign keys: products without their variants, or orders without
  their ledger entries, are corruption.

## What can and cannot be restored

| Data | Restore? |
| --- | --- |
| Catalog, customers, orders, stock, reports | yes |
| Ledger (`journal_entries`, `journal_lines`, `account_balances`) | only as part of "everything", and never by editing: the journal is append-only and enforced by triggers. A correction after the fact is a reversing entry, not a restore. |
| Payments (`payment_intents`, `refunds`, `payment_events`) | Stripe is the source of truth. After any restore, `payments:reconcile` decides what is missing and Stripe's events are resent ([Stripe webhook outage](stripe-webhook-outage.md), *Catching up*). |
| API keys, tokens, webhook secrets | restored as they were: anything rotated since is un-rotated. Rotate again afterwards. |
| Search index, report read models, caches | never restored: rebuilt from the database. |
| Export files in object storage | not in the database backup; expired links stay expired. |

## Procedure

1. **Stop writes for the tenant.** Suspend it so its requests are refused
   while rows are being replaced:

   ```sql
   UPDATE tenants SET status = 'suspended' WHERE id = '<tenant>';
   ```

   Then wait for its queued jobs to drain (`php artisan ops:snapshot`).

2. **Take a safety copy of the tenant as it is now**, from production, with
   the script below pointed at production. If the restore goes wrong, this is
   the way back.

3. **List the tenant's tables in dependency order.** Every tenant-owned table
   has a `tenant_id` column:

   ```sql
   SELECT table_name FROM information_schema.columns
   WHERE table_schema = 'public' AND column_name = 'tenant_id'
   ORDER BY table_name;
   ```

4. **Export the tenant from the restored copy**, one file per table, as the
   administrative role (the application role is subject to row-level
   security and sees nothing without a tenant set):

   ```sh
   TENANT=01938f4e-…
   for t in $(psql "$RESTORE_URL" -Atc "SELECT table_name FROM information_schema.columns WHERE table_schema='public' AND column_name='tenant_id'"); do
     psql "$RESTORE_URL" -c "\copy (SELECT * FROM $t WHERE tenant_id = '$TENANT') TO 'restore/$t.csv' WITH (FORMAT csv, HEADER)"
   done
   psql "$RESTORE_URL" -c "\copy (SELECT * FROM tenants WHERE id = '$TENANT') TO 'restore/tenants.csv' WITH (FORMAT csv, HEADER)"
   ```

   Check the row counts against what the tenant expects before going on.

5. **Replace the tenant's rows in production, in one transaction**, as the
   administrative role. Deferring constraints lets the tables load in any
   order; the append-only triggers on the journal have to be disabled for the
   transaction, which is the reason this needs two people:

   ```sql
   BEGIN;
   SET CONSTRAINTS ALL DEFERRED;
   ALTER TABLE journal_entries DISABLE TRIGGER journal_entries_append_only;
   ALTER TABLE journal_lines   DISABLE TRIGGER journal_lines_append_only;

   -- for each table from step 3:
   DELETE FROM <table> WHERE tenant_id = '<tenant>';
   \copy <table> FROM 'restore/<table>.csv' WITH (FORMAT csv, HEADER)

   ALTER TABLE journal_entries ENABLE TRIGGER journal_entries_append_only;
   ALTER TABLE journal_lines   ENABLE TRIGGER journal_lines_append_only;
   COMMIT;
   ```

   If anything fails, the transaction rolls back and production is as it was.
   Do not restore `outbox_messages` rows as unpublished: published events
   must not be published again. Set `published_at` on any that are restored
   without one, or leave that table out.

6. **Rebuild what is derived**, as the tenant:

   ```sh
   php artisan tenant:run <tenant> search:rebuild
   php artisan tenant:run <tenant> reports:rebuild
   php artisan cache:clear
   ```

7. **Verify the money.**

   ```sh
   php artisan ledger:reconcile                       # balances equal their journal lines
   php artisan payments:reconcile --since=<instant>   # what Stripe has that we now lack
   ```

   Resend from Stripe the events `payments:reconcile` reports missing: charges
   made after the restore point are real and must be booked again.

8. **Resume the tenant** (`status = 'active'`; the restored row may already
   say so), rotate the credentials that were un-rotated
   ([rotating secrets](rotating-secrets.md)), and tell the tenant what was
   restored, to which instant, and what they have to redo.

9. **Destroy the restored copy and the CSV files.** They hold every tenant's
   data and one tenant's secrets.

## A tenant that was deleted

The same procedure, with nothing to delete in step 5: load `tenants.csv`
first, then the other tables.

## It worked when

Both reconcile commands exit 0, the tenant can sign in and sees the expected
data, search returns it, and no other tenant's row counts changed (compare
`SELECT tenant_id, count(*) FROM orders GROUP BY 1` before and after).
