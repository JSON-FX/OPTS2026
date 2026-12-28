# SSO directory and OPTS access

SSO is the source of operational offices, employee identity, office assignment, designation, and OPTS application grants. OPTS keeps local records to preserve procurement foreign keys and historical actor attribution. Local user/office editing and seeded operational accounts are no longer supported.

## Roles

| SSO role for OPTS | Capabilities |
| --- | --- |
| guest | Dashboard, procurement/transaction details, timelines, and activity. No procurement mutations, endorsement, receipt, completion, or administration. |
| standard | Viewing plus procurement/document management. An active SSO office is required. Endorse, receive, and complete only when the transaction is at that office. |
| administrator | Configuration and reference administration. Business processing still requires an active assigned office; office handoffs require the matching office. |
| super_administrator | Same OPTS capabilities as administrator. Central SSO administration is not exposed through OPTS. |

Job title never determines permission. Grants and office assignments are changed in SSO. Unknown roles, inactive/deleted employees, unfinished password setup, missing grants, and revoked sessions cannot establish access. Each protected request obtains current application authorization before checking business capabilities, including broadcast authorization. Logout remains available during an SSO outage.

There is no second assigned OPTS role. `SsoRole` contains only the four upstream roles. A User receives transient authority only after the current request verifies its own app-scoped token and UUID. Saved `sso_role` is profile/history metadata; reading it from the database grants nothing. Authority is cleared before and after protected requests. Identical authorize calls are reused only within one request for the same API, client credentials and token. Reloaded/serialized user models have no trusted role.

Spatie assignments and historical permission tables remain intact for audit history. The User trait, route middleware, active role assignment calls, role-edit artifacts and default role seeding are retired. Existing local primary keys, document ownership rules, office/workflow scope, state transitions and audit actor foreign keys are preserved. No role-history deletion or user reconciliation migration is required.

## Information displayed

Administrators can search the live application-scoped directory. It contains UUID, full name, initials, current SSO role, a capability description, office abbreviation/name, and designation. SSO does not provide other users' email, username, private profile, or other applications' grants. Ordinary users see their own profile and the actor names needed for business history. The directory is never used as a cached permission list.

Office dropdowns display abbreviations. Transaction timelines retain full office names. Historical records retain their local office/user keys; name labels reflect the synchronized reference record. Missing or inactive offices remain available in history and the admin mapping view but cannot be selected for new assignments.

## Office synchronization

`php artisan opts:sync-sso-offices` reads all active office pages and resolves already-mapped inactive references. A successful complete read is applied transactionally. Incomplete/failed reads leave the prior snapshot untouched. `sso_id` is the stable external identifier; local numeric IDs are never replaced with SSO numeric IDs.

On the first sync, a unique exact abbreviation or name match can attach an existing local row to an SSO identity. Conflicting matches fail without merging records. Later updates use the external ID. Unmatched legacy offices are marked inactive and retain their history. Numeric SSO IDs must never be copied between independent environments.

Office metadata is refreshed on authenticated reads after at most one minute, and immediately before business mutations and workflow assignments. Preference updates, notification actions, and socket subscriptions use the same one-minute metadata interval as reads. Laravel's scheduler also runs the sync every minute; the local Docker image runs `schedule:work`. Existing deployments must run their normal Laravel scheduler. An unavailable SSO service blocks protected operations rather than granting access from stale user eligibility.

MMO-PO and MMO-PSMD were absent from the current SSO list during implementation. They are not aliased to similarly named offices. Add the intended records in SSO; synchronization then makes them available. Existing workflows with missing/inactive offices are unavailable for new assignments. The repeat MVP uses separately labeled demo workflows containing active SSO offices.

## Endpoint contract

- `POST /api/v1/sso/exchange`: exchange the login code.
- `POST /api/v1/sso/authorize`: current session/application access and identity.
- `GET /api/v1/sso/directory` and `/{uuid}`: current eligible people and role/office/designation.
- `GET /api/v1/sso/offices` and `/{id}`: active choices and historical references.
- `POST /api/v1/auth/logout`: terminate the SSO session.

Directory requests use client credentials only on the OPTS server. The server fixes `roles[]` to the four supported roles; browser parameters cannot widen application scope. Position details already arrive with each user, so separate position selectors are not required.

## Deployment configuration

The prior local acceptance run recorded a 100-request/minute consumer limit. This is historical evidence, not authorization to change a current limit. Inspect the target registration during separately authorized release preparation. No rate-limit, registration or grant changes are part of this implementation.

The limit is shared by all users of this consumer. Fresh session and directory eligibility checks remain mandatory; throttling fails closed and does not enable a cached permission fallback. Capacity should be checked during the pilot.

Login state has a ten-minute lifetime and is consumed once. The server validates the exchange's bearer type and positive or explicit-null expiry. Local access expires absolutely after the shorter of that expiry, the configured session lifetime, and eight hours. Existing sessions without this bounded-expiry marker must sign in again after cutover; no token is resurrected. Cookie configuration must remain private to the consumer's host. Callbacks are not cached, do not send a referrer, and accept only safe local return paths.

401/403 authorization denial ends local access. Timeout, network, rate-limit and server failures withhold protected content and provide a bounded manual retry. Failure cooldowns store no positive permission. A retry of a failed mutation returns to a safe GET page rather than replaying the write.

## Testing

Domain test fixtures use synthetic SSO IDs and explicit transient SSO-role context while isolating the transport middleware. `SSOAuthenticationTest` and `SsoOnlyAuthorizationTest` enable real middleware with isolated HTTP fixtures. Directory/client/sync tests cover privacy, pagination, conflicting mappings, failed reads, inactive offices, role changes, revocation, request budgets and upstream failures. Real Browser/Computer acceptance is reported separately and requires an existing OPTS grant and eligible office. Connect membership alone grants no OPTS access.
