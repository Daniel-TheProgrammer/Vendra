# Rotating secrets

How to replace each secret without downtime, and what to do differently when
it leaked. Secrets live in the environment of each host (`.env`), never in
the repository or the image.

**Leaked?** Rotate now, with no overlap where the procedure offers one, then
look for misuse: search the logs for the period of exposure and check
`audit_logs` for the tenants involved.

After any change to `.env`:

```sh
docker compose up -d app worker scheduler outbox-relay   # recreate: new environment
php artisan horizon:terminate                            # workers pick it up
curl -fsS https://<host>/health
```

## Platform secrets

| Secret | Where | Overlap possible |
| --- | --- | --- |
| `APP_KEY` | encrypts webhook and Stripe signing secrets at rest; signs URLs | yes: `APP_PREVIOUS_KEYS` |
| `DB_PASSWORD` (application role) | PostgreSQL | brief: change the role, then the env |
| `DB_ADMIN_PASSWORD` | PostgreSQL, migrations only | not needed |
| `REDIS_PASSWORD` | Redis | no: restart Redis and the app together |
| `MEILISEARCH_KEY` | Meilisearch API key | yes: create the new key first |
| `STRIPE_SECRET` | Stripe platform key | yes: Stripe keeps a rolled key valid for a period you choose |
| `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` | export storage | yes: two access keys can be active |
| `API_DOCS_PASSWORD`, `GRAFANA_ADMIN_PASSWORD` | `/docs`, Grafana | not needed |

### APP_KEY

Data encrypted with the old key must stay readable, so the old key moves to
`APP_PREVIOUS_KEYS` rather than disappearing.

1. `php artisan key:generate --show` prints a new key. Do not let it write
   `.env` on a server.
2. In `.env`: put the current `APP_KEY` first in `APP_PREVIOUS_KEYS`
   (comma-separated) and the new key in `APP_KEY`. Recreate the containers.
3. New writes use the new key; old values decrypt with the previous one.
   Signed links issued before the change stop verifying; they are short-lived
   (email verification, export downloads) and can be requested again.
4. Keep the old key in `APP_PREVIOUS_KEYS` until every encrypted value has
   been written again with the new one. **If the key leaked**, that is not
   enough: the encrypted columns are readable to whoever has it, so rotate
   what they protect too (every tenant's webhook subscription secrets and
   Stripe signing secret, below).

### Database password

1. `ALTER ROLE <DB_USERNAME> PASSWORD '…';` as the administrative role. Existing
   connections stay open.
2. Set `DB_PASSWORD` and recreate the containers. Between the two steps new
   connections fail, so do them back to back, or behind a connection pooler
   that holds the password.

### Meilisearch

1. Create a new API key with the same actions and indexes as the current one.
2. Set `MEILISEARCH_KEY`, recreate the containers, then
   `php artisan search:configure` (it re-creates the key tenant tokens are
   signed with, under `MEILISEARCH_SEARCH_KEY_UID`; tokens already handed out
   stop working and clients fetch new ones).
3. Delete the old key.

### Stripe platform key

Roll the key in the Stripe dashboard (Developers → API keys → Roll), choosing
how long the old one stays valid; set `STRIPE_SECRET`; recreate the
containers; confirm with `php artisan payments:reconcile --since=today`.

## Per-tenant secrets

Tenants rotate these themselves through the API; an operator does it only
after a leak on our side, and tells the tenant.

| Secret | How | Overlap |
| --- | --- | --- |
| Webhook subscription signing secret | `POST /api/v1/webhooks/subscriptions/{id}/rotate-secret` ([webhooks](../webhooks.md)) | 24 h by default; `"previous_valid_hours": 0` for a leak |
| Stripe webhook signing secret | roll in Stripe, then `PUT /api/v1/payments/account/webhook-secret` ([payments](../payments.md)) | as chosen; `0` for a leak |
| API keys | `POST /api/v1/api-keys/{id}/rotate` | the old key stops at once |
| Personal access tokens | `DELETE /api/v1/auth/tokens/{id}`, sign in again | none |

To revoke every session of a user whose device was compromised:

```sql
DELETE FROM personal_access_tokens WHERE tokenable_id = '<user id>';
```

## It worked when

`/health` is 200, a request with the new credential succeeds and the same
request with the old one is refused (after the overlap, if there was one),
and the *Server errors* panel shows no rise.
