# Releasing

How a version of the API is cut, deployed to production, and recorded.

`develop` is what staging runs; `main` is what production runs. A release
moves `develop` to `main` through a short-lived `release/vX.Y.Z` branch, and
the tag on `main` is what deploys.

## Versions

`MAJOR.MINOR.PATCH`, for the API as clients see it:

- **PATCH**: fixes, no change to any documented behaviour.
- **MINOR**: additions: endpoints, optional fields, response fields, enum
  values (ADR 0013 lists what is additive).
- **MAJOR**: never for a breaking change to an existing API version; those
  ship as a new URL version (`/api/v2`) inside a minor release. A major bump
  is reserved for retiring a URL version after its sunset.

The version is `config('api.openapi.version')` and `info.version` of
`docs/openapi.yaml`; images and tags carry it too (`1.2.0`, `v1.2.0`).

## Cutting a release

```sh
make release-start VERSION=1.2.0
```

1. Branches `release/v1.2.0` off an up-to-date `develop`.
2. Bumps the version in `config/api.php` and `docs/openapi.yaml`.
3. Writes the release's section at the top of `CHANGELOG.md`, generated from
   the Conventional Commit subjects since the last tag (`scripts/changelog`):
   grouped by type, breaking changes listed first.
4. Commits `chore(release): v1.2.0`.

Read the changelog section and edit its wording on the branch: it is for
clients, not for us. Only release blockers are fixed on a release branch;
everything else waits for the next one.

```sh
make release-finish VERSION=1.2.0
```

1. Merges the branch into `main` (`--no-ff`) and tags it `v1.2.0`.
2. Merges it back into `develop`, so the bump and changelog are there too.
3. Asks before pushing `main`, `develop` and the tag.

## What the tag does

```
push v1.2.0 ─► CI on the tag ─► images 1.2.0 ─► CD production
                                                 ├─ waits for the images
                                                 ├─ approval (production's required reviewers)
                                                 ├─ migration dry run on a copy of the database
                                                 ├─ blue/green deploy, switched back if unhealthy
                                                 └─ read-only checks through the edge
```

CI runs every check on the tag before it publishes the images; if CI fails,
there is nothing to deploy and the production run stops waiting after an
hour. The deploy itself is the same one staging uses ([deployment](deployment.md));
on production it never creates data (no smoke collection), it only checks
that `/health` is `ok` and the API answers.

Merging to `main` also pushes `main`'s CI, and with it a `main` image; only
the version tag deploys.

## If the release is bad

Roll back first, then fix forward:

```sh
make rollback HOST=deploy@<production host>
```

or *Actions → CD production → Run workflow* with **rollback**. Then a fix on
`develop`, and a patch release (`1.2.1`). Tags are never moved or reused.
[Runbook](runbooks/rollback.md).

## Hotfixes

For a fix that cannot wait for `develop`'s next release: branch
`hotfix/vX.Y.Z+1` off the tag, fix, and finish it like a release (merge into
`main`, tag, merge back into `develop`). The changelog section is written by
hand for a single fix.
