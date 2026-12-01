# Security checklist

The [OWASP API Security Top 10 (2023)](https://owasp.org/API-Security/editions/2023/en/0x11-t10/),
walked item by item for Vendra, then the platform controls the release
requires. An item is ticked only with evidence: a test that fails if the
control breaks, or the configuration that enforces it. Re-walk this list for
every minor release; a new endpoint, model or integration answers to it.

Last reviewed: 2026-11-30, before 1.0.

## OWASP API Top 10

### API1 · Broken object level authorization

- [x] **Every tenant-owned row is invisible to other tenants, in the database.**
  Row-level security on every table with a `tenant_id`, forced for the owner
  role, which cannot bypass it ([ADR 0002](adr/0002-single-database-rls-tenancy.md),
  [ADR 0004](adr/0004-row-level-security-as-defence-in-depth.md)).
  `tests/Feature/Shared/Tenancy/RowLevelSecurityTest`:
  `every_table_with_a_tenant_id_column_is_protected`,
  `the_application_role_cannot_bypass_row_level_security`,
  `writing_a_row_for_another_tenant_is_rejected`,
  `updates_cannot_move_a_row_to_another_tenant`.
- [x] **The tenant comes from the credential, never from the request.**
  `app/Modules/Identity/Tests/Feature/LoginTest::a_tenant_the_user_does_not_belong_to_is_denied_without_revealing_it_exists`,
  `TokenManagementTest::a_token_can_be_revoked_but_not_one_from_another_tenant`,
  `tests/Feature/Idempotency/IdempotencyKeyTest::keys_are_scoped_to_the_tenant`.
- [x] **Every authenticated route acts inside a tenant or on the caller only.**
  `tests/Feature/Http/RouteSecurityTest::every_authenticated_route_works_only_inside_a_tenant_or_on_the_caller`.
- [x] **Search cannot cross tenants** (Meilisearch is outside RLS: tenant
  tokens with a fixed filter, [ADR 0011](adr/0011-search-index.md)).
  `app/Modules/Search/Tests/Feature/SearchApiTest::another_tenant_finds_nothing_and_permissions_follow_what_is_searched`.

### API2 · Broken authentication

- [x] **Passwords**: Argon2id, breach-checked against Have I Been Pwned in
  production. `RegistrationTest::the_password_is_stored_as_an_argon2id_hash`.
- [x] **Login does not reveal accounts**: the same answer for an unknown
  address and a wrong password. `LoginTest::wrong_password_and_unknown_email_get_the_same_answer`.
- [x] **Brute force**: 5 attempts a minute per address and IP, and an
  account lockout of 15 minutes after 20 attempts from anywhere.
  `LoginTest::login_is_throttled_per_email_and_ip`,
  `LoginTest::an_account_guessed_at_from_many_addresses_is_locked_for_a_while`.
  The lockout is temporary by design: an attacker can delay a user, not shut
  them out.
- [x] **Token entropy**: tokens and API keys carry at least 238 random bits
  from a CSPRNG, are unique, and only their SHA-256 is stored.
  `app/Modules/Identity/Tests/Feature/CredentialStrengthTest`.
- [x] **Tokens expire and can be revoked**: `TokenManagementTest::lifetimes_beyond_the_maximum_are_rejected`,
  `ApiKeyAuthenticationTest::revoked_and_expired_keys_are_rejected`,
  `MemberManagementTest::removing_a_member_cuts_off_their_tokens_for_this_tenant_only`.
- [x] **API keys**: a valid prefix with a wrong secret is refused, keys are
  scoped and cannot reach people-only endpoints.
  `ApiKeyAuthenticationTest::a_wrong_secret_with_a_valid_prefix_is_rejected`,
  `ApiKeyAuthenticationTest::keys_cannot_reach_user_only_endpoints`.

### API3 · Broken object property level authorization

- [x] **No mass assignment**: request data is validated into a command and
  actions write named fields ([ADR 0003](adr/0003-action-dto-application-layer.md));
  no model opens every attribute to input.
  `tests/Unit/MassAssignmentTest`.
- [x] **Responses are explicit resources**, never serialised models; secrets
  are shown once or only by their own endpoint.
  `SubscriptionApiTest::a_subscription_is_created_and_its_secret_is_only_shown_by_its_own_endpoint`,
  `TokenManagementTest::listing_shows_this_tenants_tokens_without_secrets_and_marks_the_current_one`,
  `PaymentIntentApiTest::the_account_is_people_only_and_stored_encrypted`.
- [x] **Every response matches its documented schema** (no field leaks
  undocumented). `tests/Feature/Http/ApiContractTest::every_documented_operation_answers_as_documented`.

### API4 · Unrestricted resource consumption

- [x] **Rate limits** per tenant plan, per API key, and per IP for anonymous
  callers ([rate limits](rate-limits.md)). `tests/Feature/Http/RateLimitTest`.
- [x] **Request bodies** over 1 MB are refused before they are read.
  `ApiConventionsTest::a_body_over_the_limit_is_refused_before_anything_reads_it`.
- [x] **Page sizes** are capped at 100 on every list.
  `tests/Unit/Http/PageSizeLimitTest`.
- [x] **Bounded work per tenant**: webhook subscriptions per tenant,
  outbound calls with timeouts, exports and imports on their own queues.
  `SubscriptionApiTest::a_tenant_has_a_bounded_number_of_subscriptions`;
  `Http::globalOptions` in `AppServiceProvider`; `config/horizon.php`.
- [ ] **Rate limits hold under load** on staging (k6). Pending: needs
  staging (`tests/load`, Phase 12 performance work).

### API5 · Broken function level authorization

- [x] **Every route is authenticated or public on purpose**, with what
  protects the public ones written down.
  `RouteSecurityTest::every_route_is_authenticated_unless_it_is_public_on_purpose`,
  `RouteSecurityTest::without_credentials_every_protected_route_answers_401_and_nothing_else`.
- [x] **Every tenant route checks a permission**, unless it concerns only the
  caller. `RouteSecurityTest::every_tenant_route_checks_a_permission_unless_it_concerns_only_the_caller`.
- [x] **The role matrix is the documented one** and roles are nested.
  `app/Modules/Identity/Tests/Unit/PermissionMatrixTest`; per module,
  e.g. `MemberManagementTest::staff_and_read_only_cannot_manage_members`,
  `OrderApiTest::access_follows_permissions_scopes_and_tenants`.
- [x] **Operator pages** (`/docs`, `/horizon`) need their own credentials
  outside development and are absent without them. `ApiDocsTest`, `HorizonAccessTest`.

### API6 · Unrestricted access to sensitive business flows

- [x] **Retries never double a payment, order or refund**: idempotency keys
  on every create ([ADR 0007](adr/0007-idempotency-keys.md)).
  `IdempotencyKeyTest::a_retry_replays_the_original_response_without_running_again`,
  `IdempotencyKeyTest::reusing_a_key_for_a_different_request_is_rejected`.
- [x] **Money cannot be invented**: double-entry with database-enforced
  balance ([ADR 0008](adr/0008-double-entry-ledger.md)), no refund beyond what
  was paid. `LedgerPostingTest::the_database_refuses_an_unbalanced_entry_even_when_the_application_is_bypassed`,
  `RefundFlowTest::no_more_can_be_refunded_than_was_paid_and_only_once_it_was_paid`.
- [x] **Stock cannot be oversold** under concurrency.
  `StockReservationConcurrencyTest`, `OrderPlacementConcurrencyTest`,
  `OrderApiTest::an_order_for_more_than_is_available_changes_nothing`.

### API7 · Server-side request forgery

- [x] **Webhook URLs** must be HTTPS and resolve to public addresses, checked
  at subscription and again at every delivery (DNS rebinding).
  `DestinationGuardTest::non_public_addresses_are_refused`,
  `SubscriptionApiTest::urls_that_are_not_https_or_reach_internal_networks_are_refused`,
  `WebhookDeliveryTest::a_host_re_pointed_at_an_internal_address_is_not_contacted`.

### API8 · Security misconfiguration

- [x] **Headers**: HSTS, no sniffing, no framing, a deny-all CSP, no server
  banner. `ApiConventionsTest::every_response_carries_the_security_headers_and_no_banner`.
- [x] **CORS** allows only configured origins, none by default.
  `ApiConventionsTest::only_the_configured_origins_may_call_the_api_from_a_browser`,
  `ApiConventionsTest::by_default_no_browser_origin_is_allowed`.
- [x] **Errors hide internals** outside debugging; servers run
  `APP_DEBUG=false` (`deploy/env.template`).
  `ProblemDetailsTest::unexpected_errors_hide_internals_unless_debugging`.
- [x] **Test helpers never exist in production.**
  `TestHelpersTest::it_never_exists_in_production`.
- [x] **Hosts**: key-only SSH, no root login, firewall, fail2ban, automatic
  security updates (`infra/ansible`, linted with `ansible-lint` on its
  production profile).

### API9 · Improper inventory management

- [x] **Every endpoint is documented and the document matches the code**
  (CI "OpenAPI document" job: drift check, Spectral lint), and every
  documented operation is exercised. `ApiContractTest`.
- [x] **Every route is accounted for** (`RouteSecurityTest`), including the
  test helpers, which are outside the API and its document.
- [x] **Old versions retire visibly**: `Deprecation` and `Sunset` headers,
  then 410. `ApiVersioningTest::after_its_sunset_a_retired_route_is_gone_and_names_its_successor`
  ([ADR 0013](adr/0013-api-versioning.md)).

### API10 · Unsafe consumption of APIs

- [x] **Stripe webhooks** are verified (signature, timestamp, tenant secret
  with rotation), deduplicated, and cannot move a payment backwards.
  `StripeWebhookTest::an_invalid_signature_is_refused_and_nothing_is_stored`,
  `StripeWebhookTest::a_redelivered_event_answers_200_and_is_processed_once`,
  `StripeWebhookTest::an_event_older_than_what_the_intent_knows_cannot_move_it_back`,
  `StripeWebhookTest::malformed_platform_and_live_mode_events_are_refused`.
- [x] **Stripe's answers are read defensively** and live keys are refused.
  `StripeGatewayContractTest`.
- [x] **A dependency that fails does not fail what does not need it**:
  search down answers 503 without losing the change; a mail outage does not
  fail a signup. `SearchApiTest::an_unreachable_engine_answers_503_and_does_not_fail_the_change_that_was_indexed`,
  `RegistrationTest::a_mail_outage_does_not_fail_the_signup`.

## Platform controls

- [x] **Secrets are never committed**: gitleaks scans the full history in CI
  (job "Secrets", `.gitleaks.toml` lists the synthetic values it allows and why).
- [x] **Dependencies**: `composer audit` in CI (job "Static analysis"), and
  the image is scanned with Trivy for fixable critical and high
  vulnerabilities before it is pushed (job "Docker image").
- [x] **Credentials encrypted at rest**: Stripe account ids and webhook
  signing secrets, tenants' webhook secrets (`encrypted` casts, key rotation
  with `APP_PREVIOUS_KEYS`). `PaymentIntentApiTest::the_account_is_people_only_and_stored_encrypted`,
  `SubscriptionApiTest::a_subscription_is_created_and_its_secret_is_only_shown_by_its_own_endpoint`.
- [x] **Webhook signatures** on what we send, with rotation overlap.
  `WebhookDeliveryTest::an_event_reaches_the_receiver_signed_with_the_subscriptions_secret`,
  `WebhookDeliveryTest::during_a_secret_rotation_deliveries_verify_under_either_secret`.
- [x] **The audit log is immutable**: the database refuses UPDATE and DELETE
  on `audit_logs`, even with the application's credentials.
  `tests/Feature/Shared/AuditTrailTest`.
- [x] **Account lockout** and **token entropy**: see API2.
- [x] **Secrets in production** come from GitHub Environments, rendered into
  a mode-600 `.env` on the server; never in images or the repository
  ([deployment](deployment.md)); rotation per [runbook](runbooks/rotating-secrets.md).
- [x] **Backups are tested**: monthly restore drill with integrity checks
  (`deploy/bin/restore-drill`).
- [ ] **Rate limits verified under load on staging** (see API4). Pending.

## Known limits

- The audit log and the ledger's journal can still be truncated by the role
  that owns them. The application never issues TRUNCATE; backups cover the
  rest. Moving table ownership to a separate migration role would close it.
- The breach check on passwords calls a third party (k-anonymity: only a
  5-character hash prefix leaves). It is on only in production.
