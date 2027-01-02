# Deployment

How a commit becomes a running release, on staging and in production, and
how to put the previous one back.

```
push to develop ─► CI (tests, image develop-<sha>) ─► cd-staging ─► staging ─► smoke tests
tag v1.2.0      ─► CI (image 1.2.0)                ─► cd-production ─► approval ─► production
```

Nothing is built on a server. CI builds two images per commit and pushes
them to GHCR with the same tag: `ghcr.io/<owner>/vendra` (php-fpm, Horizon,
the scheduler, the outbox relay) and `ghcr.io/<owner>/vendra-web` (nginx and
the public assets). A deploy pulls a tag and switches to it.

## The servers

One small VPS per environment (2 vCPU, 4 GB RAM is enough), prepared by the
Ansible playbook in [`infra/`](../infra/README.md): an operator and a
deploy account with key-only SSH, a firewall that lets in SSH, 80 and 443,
fail2ban, unattended security updates, swap, and Docker.

Everything else arrives with each deploy, in `/srv/vendra`:

| Path | What |
| --- | --- |
| `compose.yaml` | the stack (`deploy/compose.yaml`) |
| `Caddyfile` | the edge: TLS from Let's Encrypt, the switch between colours |
| `.env` | rendered from the GitHub Environment on every deploy; never edited on the server |
| `bin/` | `deploy`, `rollback`, `status`, `migration-dry-run` |
| `state/release.env` | which tag each colour and the workers run, which colour is live |
| `state/releases.log` | one line per deploy, rollback and dry run |

```
           ┌─► web-blue  ─► app-blue     the live colour
caddy ─────┤
 :443      └─► web-green ─► app-green    the next release, started, checked, switched to

worker (Horizon) · scheduler · outbox-relay · postgres · redis · meilisearch
```

## A deploy, step by step (`bin/deploy <tag>`)

1. **Pull** the tag's two images into the idle colour.
2. **Migrate**, in a one-off container of the new image, with a 5 s lock
   timeout. Migrations only expand the schema ([ADR 0014](adr/0014-zero-downtime-migrations.md)),
   so the live colour keeps working against it. Then `search:configure`.
3. **Start** the idle colour and wait for its `/health` (database, Redis,
   queue lag, migrations, Meilisearch).
4. **Switch**: Caddy's upstream is rewritten and reloaded. Requests in
   flight finish on the old colour; new ones go to the new one. `/health`
   is then checked through the edge, over HTTPS. **If it fails, Caddy is
   switched back** and the new colour removed: the old one never stopped.
5. **Roll the workers**: `horizon:terminate --wait` lets Horizon finish its
   jobs, then worker, scheduler and relay restart on the new tag.
6. **Drain** the old colour (15 s), stop it gracefully (php-fpm on SIGQUIT
   finishes its requests), remove it.

A failure at any step before 4 leaves the live colour serving and the
release state unchanged. The deploy holds a lock: two deploys never overlap.

## Staging (`cd-staging.yml`)

Runs by itself when CI passes on a push to `develop`:

1. deploys `develop-<sha>` ([`deploy.yml`](../.github/workflows/deploy.yml));
2. runs the smoke collection ([`tests/smoke`](../tests/smoke/vendra.postman_collection.json))
   with Newman against staging: register, product, order, pay with the
   fake gateway, ledger balances, webhook delivered to the test receiver;
3. sets a `staging` status on the commit, so the pull request shows whether
   its merge reached staging and works there.

*Run workflow* redeploys any tag; with **verify zero downtime** it deploys
while k6 sends 20 requests a second through the edge
([`tests/load/zero-downtime.js`](../tests/load/zero-downtime.js)) and fails if
a single one fails.

Staging runs the fake payment gateway with the test helpers on
(`PAYMENTS_TEST_HELPERS=true`), and Caddy answers 200 on
`WEBHOOK_SINK_DOMAIN`, the receiver the smoke tests subscribe.

## Production (`cd-production.yml`)

A version tag (`v1.2.0`) starts it; [releasing](releasing.md) is how tags
are made. It waits until CI on the tag has published the `1.2.0` images
(no images means a failed check, and nothing deploys), then deploys through
the `production` GitHub Environment, whose **required reviewers** approve the
job before it runs. Production adds a migration dry run on a copy of the
live database before anything changes ([ADR 0014](adr/0014-zero-downtime-migrations.md)),
and after the switch only reads: `/health` is `ok`, `/up` answers, an
unauthenticated call is refused. No smoke collection: production data is
customers' data.

## Rolling back

```sh
ssh deploy@<host> /srv/vendra/bin/rollback          # to the previous release
ssh deploy@<host> /srv/vendra/bin/rollback 1.1.0    # to a given one
```

or *Actions → CD production → Run workflow* with **rollback**, behind the same
approval. Same blue/green switch, without migrations. [Runbook](runbooks/rollback.md).

## Backups

Nightly at 01:30 UTC, `bin/backup` streams `pg_dump` (custom format) straight
into object storage, `s3://$BACKUP_BUCKET/postgres/<environment>/<timestamp>.dump`,
and deletes dumps older than 30 days. Put a lifecycle rule with the same
retention on the bucket as well; give the backup credentials no delete
permission on any other bucket.

On the first of every month at 03:00 UTC, `bin/restore-drill` takes the
newest dump, restores it into a throwaway PostgreSQL on the same host, and
checks it: the schema is there, tenants are there, every journal entry
balances and every account balance agrees with its journal. It times each
step, so the answer to "how long would a restore take" is in
`state/releases.log`. By hand: `ssh deploy@<host> /srv/vendra/bin/restore-drill`.

Both run from systemd timers the playbook installs (`infra/`), not from the
stack: they keep working when the application does not. A failure is posted
to `ALERT_SLACK_WEBHOOK_URL` (`bin/notify-failure`). Restoring for real, one
tenant or all: [runbook](runbooks/restore-tenant.md).

## Setting up an environment

1. **A server**: provision it with the playbook ([`infra/`](../infra/README.md)).
   Point the environment's DNS (`APP_DOMAIN`, and on staging
   `WEBHOOK_SINK_DOMAIN`) at it.
2. **A GitHub Environment** named `staging` or `production`, with:

   | Variables | |
   | --- | --- |
   | `DEPLOY_HOST`, `DEPLOY_USER` (deploy), `DEPLOY_PORT` (22) | where to SSH |
   | `APP_DOMAIN`, `ACME_EMAIL` | the edge and its certificate |
   | `FRONTEND_URL`, `CORS_ALLOWED_ORIGINS` | the client |
   | `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_FROM_ADDRESS`, `MAIL_SCHEME` | outgoing mail |
   | `AWS_ACCESS_KEY_ID`, `AWS_ENDPOINT`, `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_USE_PATH_STYLE_ENDPOINT` | object storage (exports) |
   | `BACKUP_BUCKET` | object storage (database backups) |
   | `MEILISEARCH_SEARCH_KEY_UID` | a UUID, fixed per environment |
   | `API_DOCS_USERNAME`, `HORIZON_USERNAME`, `ALERT_EMAIL` | operators |
   | `PAYMENTS_GATEWAY`, `PAYMENTS_TEST_HELPERS`, `WEBHOOK_SINK_DOMAIN` | staging: `fake`, `true`, a host |
   | `OTEL_SDK_DISABLED`, `OTEL_TRACES_SAMPLER_ARG`, `FEATURE_API_V2` | tracing and flags |

   | Secrets | |
   | --- | --- |
   | `DEPLOY_SSH_KEY`, `DEPLOY_KNOWN_HOSTS` | a key only this environment's deploy user accepts; `ssh-keyscan <host>` |
   | `APP_KEY` (`php artisan key:generate --show`), `APP_PREVIOUS_KEYS` | encryption |
   | `DB_PASSWORD`, `DB_ADMIN_PASSWORD`, `REDIS_PASSWORD`, `MEILISEARCH_KEY` | the data services |
   | `STRIPE_SECRET`, `MAIL_PASSWORD`, `AWS_SECRET_ACCESS_KEY` | providers |
   | `API_DOCS_PASSWORD`, `HORIZON_PASSWORD`, `GRAFANA_ADMIN_PASSWORD`, `ALERT_SLACK_WEBHOOK_URL` | operators |

   Secret values must not contain a single quote (the rendered `.env` quotes
   them). For production, add **required reviewers** and restrict the
   environment's deployment branches and tags to `v*`.
3. **Run** *CD staging → Run workflow* (or push a tag for production). The
   first deploy creates the databases, runs every migration and requests the
   certificate.
4. **Switch on automatic staging deploys**: set the repository variable
   `STAGING_DEPLOYS` to `enabled`. From then on every green `develop` is
   deployed; before it, `cd-staging` only runs by hand.

## Looking at a server

```sh
ssh deploy@<host> /srv/vendra/bin/status        # colours, tags, last releases
ssh -L 3000:127.0.0.1:3000 ops@<host>           # then http://localhost:3000 (Grafana)
```

The observability stack ([observability](observability.md)) is the
`observability` profile of the same Compose file:
`docker compose --profile observability up -d` in `/srv/vendra`.

## Rehearsing a deploy locally

The deploy kit can be exercised without a server, in a Docker-in-Docker
container standing in for one; this is how the switch was proven before it
first ran on staging. Build both images with a tag, `docker save` them into
the container, copy `deploy/` to `/srv/vendra`, write a `.env` with
`APP_DOMAIN=localhost`, `DEPLOY_EDGE_INSECURE=true` and `DEPLOY_PULL=false`,
then run `bin/deploy` twice while `tests/load/zero-downtime.js` runs against
the container with `INSECURE=true`.
