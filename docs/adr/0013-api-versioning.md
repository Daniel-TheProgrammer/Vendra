# 0013. API versioning: URL versions, inherited routes, announced sunsets

Date: 2026-11-28
Status: Accepted

## Context

Clients of a public API upgrade on their own schedule, and an integration
written today must keep working while the API changes. We need to say what
counts as a breaking change, how a new version is introduced without copying
the whole API, and how an old endpoint is retired without surprising anyone.

## Decision

**The version is in the URL** (`/api/v1`, `/api/v2`). It is visible in logs,
links, docs and support tickets, cacheable, and needs no custom header to
debug with curl. Media-type versioning was rejected for that reason.

**What needs a new version.** Removing or renaming a field, changing its
type or meaning (a string becoming an object), removing an endpoint,
tightening validation, changing defaults or error types. **What does not:**
adding endpoints, optional request fields, response fields, enum values
clients are told to tolerate, and headers. Clients must ignore unknown fields.
Additive changes ship in every version at once.

**A new version inherits everything.** `config/api.php` lists the versions.
Each module's `Http/routes.php` is served under every one of them, and
`Http/routes.<version>.php` holds only what that version changes: a route
it declares again (same method and URI) replaces the inherited one, name
included (`ModuleServiceProvider`). A version therefore costs as much code
as it changes, and fixes to unchanged endpoints reach every version.
Requests know their version (`ApiVersion`), so the links the API returns
(`Location`, via `VersionedRoute`) stay in the version the client speaks.

v2 proves the mechanism with one change: `GET /tenant` returns `plan` as an
object carrying the plan's rate limits instead of the bare plan code.

**Retiring an endpoint.** A route is deprecated in `api.deprecations` with
the date it was deprecated, its sunset date and its successor. Until the
sunset every response says so:

```http
Deprecation: @1795824000
Sunset: Mon, 31 May 2027 00:00:00 GMT
Link: <https://api.example.com/api/v2/tenant>; rel="successor-version"
```

(RFC 9745, RFC 8594), and each call is logged so the tenants still using
it can be contacted. From the sunset on it answers `410 Gone`, naming its
successor. The sunset is at least six months after the deprecation, and a
whole version stays at least twelve months after its successor ships. v1's
`GET /tenant` is deprecated as of v2 and sunsets on 2027-05-31; the rest of
v1 is fully supported.

## Consequences

- Each version doubles the route table (85 routes per version today). Route
  caching handles that, and is part of the deploy.
- A module's code is shared between versions, so a version-specific change
  has its own controller or resource (`Http/Controllers/V2`,
  `Http/Resources/V2`); Application and Domain code is never versioned.
  Such a class carries the version in its name too (`TenantV2Resource`):
  OpenAPI schemas are named after the class, and two `TenantResource`
  classes would describe both versions with one schema.
- Webhook payloads and e-mailed links do not follow the version of the
  request that caused them. A payload's shape follows the same additive
  rule; a breaking change to it is a new event type, delivered alongside the
  old one until subscribers have moved. Links in e-mails point at v1, which
  outlives them.
