# Rate limits

Every API request draws from one or more token buckets in Redis. A bucket
holds a number of requests (the burst) and refills continuously at the
sustained rate. A request is let through only if every bucket that applies
has a token left; then one token is taken from each. A refused request costs
nothing.

## Which buckets apply

| Bucket | Who shares it | Rate | Burst |
|---|---|---|---|
| `tenant` | every member and API key of the tenant | the plan: Free 60/min, Pro 600/min, Enterprise 3,000/min | one minute of the plan |
| `api_key` | one API key | its own `requests_per_minute`, else half the plan; never more than the plan | the same as its rate |
| `ip` | anonymous requests and requests with rejected credentials from one client IP | 60/min | 30 |

- **Tenants.** Plans are defined in `TenantPlan`; a tenant's plan is the
  `plan` column of `tenants`.
- **API keys.** Set a key's own limit when creating it
  (`"requests_per_minute": 120` on `POST /api-keys`). Rotation keeps it. A
  key's share is there so one runaway integration cannot lock the tenant's
  people out.
- **Anonymous clients.** The per-IP limit applies to requests without an
  `Authorization` header and to every request whose credentials are rejected
  (401). Authenticated requests never use it, so many tenants behind one NAT
  do not share a limit. Login, registration and password reset also keep
  their own, stricter per-endpoint limits.
- **Stripe webhooks** are exempt from the per-IP limit: Stripe sends bursts
  from a handful of addresses, and the signature authenticates them.

## What clients see

Every response limited by a bucket carries the fields of the bucket that
binds, the one with the fewest requests left
([draft-ietf-httpapi-ratelimit-headers](https://datatracker.ietf.org/doc/draft-ietf-httpapi-ratelimit-headers/)):

```http
RateLimit-Limit: 60
RateLimit-Remaining: 12
RateLimit-Reset: 48
```

`RateLimit-Reset` is the number of seconds until that bucket is full again. A refused request
is a `429` problem with `Retry-After` (seconds until one request will pass)
and `limit_scope`, the bucket that refused it:

```json
{
  "type": "urn:problem-type:rate-limited",
  "title": "Too many requests",
  "status": 429,
  "detail": "Too many requests for this tenant. Retry in 1 second.",
  "instance": "/api/v1/products",
  "request_id": "0193…",
  "limit_scope": "tenant"
}
```

Clients should wait `Retry-After` seconds, not retry in a loop: retries are
refused requests too, and while they cost no tokens they keep the client
waiting.

## Operating it

- **Redis down.** Requests are let through and the failure is reported. An
  outage of the limiter must not become an outage of the API.
- **Switching off.** `RATE_LIMITS_ENABLED=false`, for load tests only.
- **Behind a load balancer.** Set `TRUSTED_PROXIES` to its addresses (or
  CIDRs), or every client has the balancer's IP and shares one anonymous
  bucket.
- **Inspecting a bucket.** `HGETALL <redis prefix>rate-limit:tenant:<tenant id>`
  shows `t` (tokens left) and `at` (time of the last refill). Deleting the
  key gives the tenant a full bucket.
- **Correctness.** A bucket is checked and taken from in one Lua script, so
  concurrent requests on any number of app servers cannot overspend it.
  `TokenBucketConcurrencyTest` holds that with 30 forked workers.
