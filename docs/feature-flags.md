# Feature flags

A flag turns a piece of the product on or off **per tenant**, without a
deploy. Flags exist to roll something out gradually and to switch it off
quickly if it misbehaves; a flag that every tenant has had for a release is
deleted, code and all.

Built on Laravel Pennant, with one rule on top: the scope is always a
tenant, never the signed-in user, so everyone in a tenant sees the same
product. `TenantFeatures` is the only door to Pennant.

## The flags

| Flag | Default | Off means |
| --- | --- | --- |
| `api_v2` | on (`FEATURE_API_V2`) | the tenant's `/api/v2/…` requests answer `404`, as if v2 had not shipped ([ADR 0013](adr/0013-api-versioning.md)) |
| `reporting_cache` | on (`FEATURE_REPORTING_CACHE`) | every report is computed when asked for instead of being served from the cache ([reporting](reporting.md)) |

They are declared in `App\Shared\Infrastructure\Features\Feature`.

## What a client sees

```http
GET /api/v1/me/features
```

```json
{"data": {"api_v2": true, "reporting_cache": true}}
```

Every flag is listed, on or off, for any member of the tenant, so a client
can decide what to offer without probing for 404s.

## Changing a tenant's flags

```sh
php artisan tenant:feature acme                    # list
php artisan tenant:feature acme api_v2 off         # off for this tenant
php artisan tenant:feature acme api_v2 on
php artisan tenant:feature acme api_v2 default     # forget; decided again by the default
```

The change applies to the next request.

## Defaults, and how a rollout works

A tenant's value is stored (table `features`, scope `tenant:<id>`) the first
time it is asked for, and stays until someone changes it. So:

- Changing a default (`FEATURE_*`) reaches the tenants that have **not** been
  asked about yet: new tenants, and existing ones that never touched the
  feature. Tenants already decided keep what they have.
- To change everyone, change the default and forget the stored values:
  `php artisan pennant:purge api_v2`.
- To switch a feature off for everyone at once during an incident:
  set the default off, deploy the environment change, then
  `php artisan pennant:purge <flag>`.

## Adding a flag

1. Add a case to `Feature` with its description, and its default to
   `config/pennant.php` (`defaults`) and `.env.example`.
2. Ask `TenantFeatures::active($tenantId, Feature::…)` where the behaviour
   branches. Keep the branch in one place.
3. Add it to the table above, and to `ShowFeaturesController`'s documented
   response so the OpenAPI document lists it (`php artisan openapi:generate`).
4. Write the test for both states.
5. Put a removal date in the pull request. Flags are temporary.
