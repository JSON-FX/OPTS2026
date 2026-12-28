# SSO-only authorization implementation report

Plan: `.claude/plans/sso-only-authorization.md`.
Branch: `codex/sso-directory-integration`; HEAD remains `bf1b98b`.
Status: implemented locally; real Browser/Computer creation acceptance passed.
No commit, push, image release, MIS deployment or staging start performed.

## Result

Employee authority now comes only from a current successful application-scoped
SSO response. A transient four-value SSO role supplies business capabilities.
Saved role metadata and historical Spatie assignments cannot grant access.
Local user IDs, UUID links, actor foreign keys, history, office eligibility,
workflow scope, document prerequisites/state rules and CSRF remain intact.

| SSO role | OPTS capability |
| --- | --- |
| guest | View records |
| standard | Process records with an active assigned SSO office |
| administrator | Administer OPTS; processing still requires an active office |
| super_administrator | Same OPTS capabilities as administrator |

No local role assignment or local role-edit route is required. No historical
roles/assignments were deleted. No schema migration or ID reconciliation was
introduced. Existing sessions without the new absolute-expiry marker must sign
in again after a separately authorized cutover.

## Implementation

- Added `app/Enums/SsoRole.php`. Removed the User Spatie trait and local-role
  capability checks. Trusted role is cleared before and after protected requests.
  Reloaded and serialized user models carry no employee authority.
- Removed identity `syncRoles`; retained verified UUID linking and SSO metadata.
- Replaced local-role route gates and remaining service/request role checks with
  current processing/admin capabilities. Active office and workflow/state checks
  remain distinct. Administration without processing eligibility is preserved.
- Shared only current role/label and server capabilities with React. Removed DB
  role relations from UI types/gates and the dead local user-edit artifacts.
- Retired role seeding. Docker's first-boot reference-data check now uses fund
  types rather than the retired roles table. Permission tables and dependency
  remain for historical migration/storage compatibility, without user authority.
- Reused request deduplication and bounded failure cooldown from the already
  reviewed consumer follow-up `f31e449`. Reuse binds API, client credentials and
  token to one request; no positive authorization cache spans requests.
- Added strict exchange expiry/type validation, ten-minute one-use login state,
  safe local returns, no-store/no-referrer callback responses, bounded absolute
  local expiry and expiry checks on Connect's signed host introspection.
- Added temporary-unavailable UI with bounded manual GET retry. Protected content
  is withheld; retries do not replay mutations. Denial ends local access.

Task file inventory: `/tmp/opts-sso-authority-task-files.json` (79 paths including
tests/docs/deletions). Pre-task patch/hashes remain outside Git under
`/tmp/opts-before-sso-authority-20261020-*`; unrelated dirty work was preserved.

## Refreshed contract and runtime evidence

| Source | Current default-branch revision |
| --- | --- |
| SSO backend | `b1de6b62c2b01c1d2eae69f645a7e5862dbb20f1` |
| SSO Portal | `4bc55e074e1fdd43a9e070eb02e00c0ffcb4ce11` |

Both remotes/default branches were refreshed read-only. Authorize returns
`authorized`, current `role`, and `employee` UUID/name/email; it does not return
office eligibility. The existing scoped directory provides fresh assignment
information, and office reference endpoints preserve current office status.
No batch endpoint or central role-management endpoint is used.

The local backend image is older:
`60fa8598474897f8dc0fd1dedcb95cfd0da84445344c8479226d85fd294298c9`.
It lacks current session/batch authorization classes but preserves the needed
core four-role authorize/directory/office contract. Exact full source revision
is unproven. Local Portal image:
`cfee13673a3dd3e803056128406ed5fd62f3ac4cb5b8f824a3bf493149b5ea2e`;
build ID `wO42buOQguxC5Wl_lR7Qe`, exact source revision unproven.

The coordinating chat supplied production backend revision
`b1de6b62c2b01c1d2eae69f645a7e5862dbb20f1` and image
`c6a7e59cc00603edf53bf83cf69aee0064865071f98f0eca66c608af6e2e8d42`.
This task did not contact production or independently verify that release.

## Automated validation

- Full PHPUnit: **874 tests, 5,448 assertions, zero failures/errors**. Four existing
  PHP 8.5 deprecations and 37 PHPUnit annotation deprecations remain.
- TypeScript/Vite production asset build: passed. Final standalone TypeScript
  check: passed. No frontend dependency added.
- Amount formatting: 12 checks passed. Existing widget frontend tests: 6 passed.
- Scoped PHP formatting: passed; full formatting still reports the pre-existing
  `ProfileController.php` concat-space issue. Shell syntax and whitespace passed.
- Fresh read-only security review: no verified privilege-widening findings.
  React capability/retry controls were checked for hooks, accessible state,
  duplicate submission and retry behavior.

Real-middleware fixtures cover all four roles; next-request downgrade; stale DB
role/assignment denial; preservation of historical assignments; serialization;
office eligibility even for administrators; grant/token denial; expired or
missing local expiry; CSRF; bounded rate-limit recovery; request/client/token
deduplication; callback state and safe return paths; malformed exchange payloads;
and one full Procurement/PR/PO/Voucher chain without local role assignments.
Existing workflow, handoff, ownership/scope and document-state tests remain.

Logs: `/tmp/opts-sso-authority-full.log`, `opts-sso-authority-build.log`,
`opts-sso-authority-pint-scoped.log`, and `opts-sso-authority-pint-full.log`.

## Actual Browser and Computer acceptance

A disposable local source instance uses isolated SQLite/reference fixtures,
separate encrypted server sessions and a distinct host-only test cookie. It
reuses the verified existing local OPTS client and exact HTTPS callback without
altering registration/grants. A temporary local proxy routes `opts.lgu.lan` to
that instance during acceptance; the operational local container/image/database
are untouched. This is a local test service, not an image/MIS/staging release.

The first host-PHP attempt could not complete the upstream connection. The test
runner was configured with the same existing public local CA trusted by Docker;
TLS verification was not disabled. A fresh genuine Portal/code/callback login
then succeeded against changed source and displayed the current
`super_administrator` role. Protected admin workflow configuration opened.

The actual human's local office, SSO ID 37, is inactive. Procurement creation
correctly returns 403. That restriction was preserved; no office/grant/role was
changed to force acceptance. Screenshot:
`/tmp/opts-sso-e2e-20261020/real-office-denial.png`.

Read-only local inventory verified existing eligible test accounts including
`mvp.admin` (super_administrator, MMO) and `mvp.mbo` (standard, MBO). Both have an
explicit OPTS grant, active employee, completed setup and active office. Other
existing standard MVP accounts cover the remaining offices. After the human
explicitly requested agent login, the existing local `mvp.admin` credential was
reused privately from this account's prior test-login record. No password was
reset or displayed, and no account, grant, office or role was changed.

Browser verified the real Portal login. Computer completed a fresh Chrome
Incognito login, callback and all four submissions against the changed source.
The private window isolated the test cookie from the existing app's cookies.
An earlier normal-profile logout returned 419 because that profile had cookies
from both local instances; no cookie or CSRF protection was weakened. Logout
passed in the clean private context, and reopening the protected procurement
redirected to the sign-in page.

| Real UI check | Saved result |
| --- | --- |
| Procurement creation | Procurement #1, MMO, Office Supplies, PHP 1,000.00 |
| PR creation | `PR-GF-2026-10-001`, General Fund |
| PO creation | `PO-2026-10-001`, fixture supplier, PHP 1,000.00 |
| Voucher creation | `VCH-2026-10-001`, explicit test-only payee |
| Linked records | Procurement shows all three documents created; each detail page opens |
| Local logout | Success; protected route redirects to login |

The UI enforced document prerequisites: PO was unavailable before PR existed,
and Voucher was unavailable before PO existed. Read-only SQLite verification
confirmed exactly one procurement, three transactions and one record of each
document type, all linked to that procurement. `model_has_roles` stayed empty.

This disposable database deliberately had no configured workflows. Creation
without a route displayed its warning and succeeded. Document pages show
unassigned current offices and unavailable processing. Real browser receipt,
endorsement and completion across offices were therefore not accepted by this
run. Automated workflow/scope/state tests passed; they do not replace that
remaining browser coverage. Other shared roles and revocation/failure cases
were tested through real-middleware fixtures, not by changing real grants.

The complete bounded source run logged 65 real upstream responses: 2 exchanges,
22 authorizations, 22 employee-directory reads, 10 office-detail reads, 8
office-list reads and 1 logout. All returned 200; no 429 occurred. Source tracing
retained endpoint/status only, without bearer, credentials or employee UUIDs.
Request deduplication is independently asserted by the automated tests. Capacity
and production acceptance are not established.

Sanitized evidence and counts: `/tmp/opts-sso-e2e-20261020/acceptance-summary.json`
and `http-counts.jsonl`. Screenshot copies are under
`/Users/jsonse/.codex/visualizations/2026/10/20/01a156aa-061d-7902-8a1d-a3816e4f3198/`:
`opts-mvp-chain-created.png`, `opts-voucher-saved.png`,
`opts-logout-protected.png` and `opts-real-office-denial.png`.

## Remaining gates and operating state

1. Creation acceptance is complete. Browser office-to-office workflow handoffs
   remain outside the accepted coverage described above.
2. The disposable proxy and source server were stopped. Its private browser
   window and test tabs were closed. Credential copies, isolated session/cache
   storage and database were removed after recording sanitized results.
   The operational local container remains healthy on its original image;
   no operational procurement records were created.
3. Any release, session cutover or production reconciliation needs separate
   authorization. Staging must stay stopped. No production grants/settings,
   rate limits, Connect widget activation or load testing were changed.

Changes remain uncommitted for review. The current user's inactive-office
restriction remains an account eligibility issue and was not bypassed.
