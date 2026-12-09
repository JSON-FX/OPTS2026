# Dashboard document activity

**Plan:** `.claude/plans/dashboard-document-activity.md`  
**Branch:** `codex/sso-directory-integration`  
**Status:** COMPLETE — integrated and running in the local OPTS container.

## Summary

The shared document register and office document queue now show each document's latest action and timestamp. The inline and dialog document overviews show the five most recent recorded actions, newest first, with the actor, full office names, timestamp and recorded action/notes/reason. Documents without audit actions show an explicit empty state.

The implementation preserves the approved Casebook design and existing official shadcn table. Phone layouts move the latest summary beneath the document reference. No new schema, dependencies, audit events, processing controls or authentication changes were introduced.

## Implementation

- `app/Models/Transaction.php`: bounded `recentActions` relationship, stable timestamp/ID ordering and historical related labels.
- `app/Services/DashboardService.php`: explicit action payload and latest-action field shared by register, queue, selected and pending documents.
- `app/Services/ProcurementPresentationService.php`: eager-loads the same relationship for its existing shared mapper caller.
- `resources/js/types/dashboard.ts`: action interface and additive document fields.
- `resources/js/Components/Dashboard/DocumentActivity.tsx`: shared latest summary and recent-action list.
- Existing Dashboard register, details and dialog: integrated presentation and updated overview description.
- `resources/css/dashboard.css`: column allocation, activity typography, ruled log and responsive summary placement.
- `tests/Feature/DashboardLiveIntegrationTest.php`: five meaningful regression scenarios.

## Validation

| Check | Result |
| --- | --- |
| Backend suite | PASS — 915 tests, 5,814 assertions |
| New regression scenarios | PASS — 5 tests, 139 assertions |
| Existing frontend checks | PASS — 6 tests |
| TypeScript and Vite | PASS — `npm run build` |
| PHP formatting | PASS — 4 changed PHP files |
| Scoped whitespace and review | PASS |
| Browser desktop | PASS — latest column, empty/populated overview, receiver/office labels and recorded notes |
| Browser phone, 390×844 | PASS — queue summary, five-entry overview, no horizontal overflow and keyboard focus restoration |
| Storybook | PASS — typecheck, six catalog builds, populated/empty/long-content/phone visual checks |
| Docker image build | PASS — full checkout including fresh frontend assets |
| Runtime source verification | PASS — 338 file hashes match |
| Container and trusted HTTPS | PASS — healthy; `/up` HTTP 200 |
| Existing records | PASS — all application counts unchanged |

The backend run used the existing approach of a temporary 768 MB PHP setting through `PHP_INI_SCAN_DIR`; no global PHP setting was changed. Existing PHP 8.5 deprecation notices remain. Browser checks used genuine local SSO and current records. They did not create, route, edit or delete documents.

## Local container

The full application was built with `docker compose -f compose.yaml build opts` and recreated with `docker compose -f compose.yaml up -d --no-deps --no-build opts`.

Active image: `sha256:c78695eb7a447e30ed67da2de9a6456dbed00767c3bdf0726e498bb6ed132cb4`.

Private database/storage backup: `.local-backups/before-document-activity-20261021-103341/`. Rollback image: `opts2026:before-document-activity-20261021-103341`.

Preserved counts: 25 users, 9 procurements, 9 transactions, 43 actions, 6 workflows, 23 main steps and 0 substeps. No migration was added for this feature. Production was untouched. All earlier uncommitted application work was preserved; no OPTS commit or pull request was created.

## Catalog source sync

Published [Storybook commit 10a6a5a1](https://github.com/JSON-FX/storybook-hub/commit/10a6a5a1bec78d8f3d56fe4b2f76fcfcd8a29141) on `codex/opts-document-activity`; remote SHA verified. The four stories use synthetic data and preserve the existing Dashboard prototype. Source sync is recorded in `projects/opts/docs/document-activity-source-sync.md` in the hub.

The built catalog was inspected through a temporary loopback preview, which was stopped afterward. The existing Storybook Docker service was not rebuilt; the requested application container was rebuilt and verified independently.

## Evidence and review

- `assets/document-activity-desktop.png`
- `assets/document-activity-mobile.png`
- `assets/document-activity-queue-mobile.png`
- `.claude/code-reviews/dashboard-document-activity.md`

## Deviations

The existing procurement presentation caller also needed the bounded relationship to avoid per-document lazy loading. This follows the shared mapper's ownership and adds no new product behavior beyond the requested activity presentation. No other deviations.
