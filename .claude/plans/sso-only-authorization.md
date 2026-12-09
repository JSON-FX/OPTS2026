# SSO-only employee authorization

Status: implementation authorized through coordinated SSO work; local verification only.

## Intent and inherited decisions

SSO is the sole authority for employee identity, the OPTS application grant, and
the four shared roles. Existing local IDs, UUID mappings, audit actors, document
records, office scope, workflow rules, state transitions and CSRF remain intact.
The supplied scope settles the capability mapping and failure behavior; no
permission widening is required or assumed.

| Current SSO role | Existing capability |
| --- | --- |
| guest | View authenticated dashboards, procurements and documents |
| standard | Process records with an active SSO office assignment |
| administrator | Administer configuration; process with an active SSO office |
| super_administrator | Same OPTS capabilities as administrator |

Neither administrator role bypasses processing office eligibility. Receive,
endorse and complete retain document office and workflow restrictions. Existing
editing is not universally creator-only; do not add an incidental ownership rule.

## Source and runtime evidence

- Consumer baseline: `bf1b98b` on `codex/sso-directory-integration`, with existing
  uncommitted UI/document/Connect work preserved. Baseline patch and hashes saved
  outside Git under `/tmp/opts-before-sso-authority-20261020-*`.
- Existing consumer follow-up `f31e449` supplies request deduplication and bounded
  failure cooldown behavior; reuse that reviewed implementation where applicable.
- Refreshed SSO backend origin/main: `b1de6b62c2b01c1d2eae69f645a7e5862dbb20f1`.
- Refreshed portal origin/main: `4bc55e074e1fdd43a9e070eb02e00c0ffcb4ce11`.
- Production backend revision/image supplied by coordinating chat, not verified
  by this task: `b1de6b62c2b01c1d2eae69f645a7e5862dbb20f1`,
  `c6a7e59cc00603edf53bf83cf69aee0064865071f98f0eca66c608af6e2e8d42`.
- Local backend/portal images do not advertise revision labels. Compare relevant
  source hashes before claiming the current contract is deployed locally.
- Real Browser/Computer check: signed-in Administrator sees view-only access;
  all four creation forms return 403 requiring active SSO office eligibility.
  Preserve this denial. No real employee office/grant change is authorized.

## Required reading and seams

- `app/Services/SSOService.php`: client/token boundary, authorize, directory reads.
- `app/Services/SSOIdentityService.php`: UUID reconciliation, metadata and office.
- `app/Http/Middleware/EnsureSsoEligibility.php`: current checks before dispatch.
- `app/Models/User.php`: processing capability and existing business relations.
- `routes/web.php`, `bootstrap/app.php`: role route gates and middleware order.
- `app/Services/EndorsementService.php`: office and state checks.
- `app/Services/ConnectPilotHost.php`, `routes/connect.php`: deliberate signed
  service access; avoid a second authorize call on widget launch.
- `resources/js/types/{index.d.ts,models.ts}` and shared auth consumers: UI gates.
- Current backend `SsoController`, `AppRole`, routes and tests; current portal
  `LGU-SSO-INTEGRATION-GUIDE.md`; integrate-sso contract and directory references.

## Implementation sequence

1. Add the four-value SSO role enum. Remove User's Spatie authorization trait.
   Give each User a transient, non-serialized current-request role, set only
   after successful SSO identity verification. Persisted `sso_role` remains
   display/history metadata and never grants access. Clear transient authority
   before each protected request and after its response. A reloaded model or
   background job has no employee authority merely because a role was saved.
2. Remove identity `syncRoles`. Preserve explicit UUID linking, minimum profile
   data, local primary keys and foreign keys. Reject unknown roles/UUID mismatch.
3. Reuse identical authorization once within the same request, scoped to API,
   client credentials and token. No positive cache across requests. Reuse the
   existing bounded failure cooldown and Retry-After parser from f31e449. Denial
   ends local access; upstream failures return temporary-unavailable responses.
4. Replace role middleware and remaining service/FormRequest role checks with
   SSO-derived processing/admin capabilities. Preserve office/state predicates.
5. Remove default role seeding and dead local role-edit artifacts. Keep historical
   Spatie migrations/tables/assignments inert; no destructive data migration.
6. Share the current SSO role and server-derived capabilities with the UI. Remove
   DB roles from user props and all local-role UI gates. The directory remains
   read-only; describe capabilities without implying a second assigned role.
7. Verify callback state lifetime, one-time comparison, exchange expiry shape,
   bounded local session and sanitized no-store callback responses against the
   refreshed contract. Preserve app-local logout and CSRF. Keep bearer/secrets
   exclusively on the server. No positive authorization cache or token copying.
8. Migrate domain fixtures to explicit transient SSO-role test context. Add real
   middleware integration tests proving all four roles, changes/revocation,
   stale local role denial, request counts, office eligibility and unavailable
   upstream behavior. Preserve existing document/workflow tests.

## Validation

- Focused SSO service/authentication and authority tests with isolated SQLite.
- Full PHPUnit, `php -d memory_limit=512M vendor/bin/phpunit --colors=never`.
- `npm run build`, amount formatting checks, frontend tests, scoped Pint, then
  full Pint report (baseline ProfileController concat-space issue is known).
- Fresh technical review of the task delta, using baseline hashes to distinguish
  existing work. No commit/push is requested.
- Browser and Computer: genuine local portal login/callback, role/capability
  display, direct-route enforcement and procurement/PR/PO/voucher creation for
  an already-authorized eligible test identity. Do not bypass office denial or
  alter grants to obtain acceptance. All-four-role and failure cases may use
  isolated fixtures; label mocked checks separately from real SSO acceptance.
- Count actual authorize/directory requests during a bounded local test. No
  production traffic/load, rate-limit changes or widget activation.

## Data and operating boundaries

No ID remapping, role-history deletion, automatic name/email linking, central
cookie sharing, local employee password fallback, staging start or deployment.
Local test services only. Existing local user/SSO office mapping requires review
if the human's actual account remains ineligible. An automated pass is not a
claim of successful real-browser creation acceptance.

## Completion evidence

Report task files/revision, exact source/runtime evidence, mapping and retained
business rules, automated results, actual UI screenshots, request counts, data
implications and pending human/environment gates. Production rollout remains
separately authorized work.
