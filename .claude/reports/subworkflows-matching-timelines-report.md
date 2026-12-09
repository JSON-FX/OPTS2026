# Implementation Report — OPTS subworkflows with matching timelines

**Plan**: `.claude/plans/subworkflows-matching-timelines.md`  
**Branch**: `codex/sso-directory-integration`  
**Status**: COMPLETE

## Summary

Main workflow steps can contain ordered office substeps with required business days and optional default actions. Child days must total exactly the parent budget. The first child uses the parent office. Receipt advances the child cursor; handoffs, holds, and deviations preserve the parent's fixed start and cumulative deadlines.

A parent split into two and three business days remains due at day five. The final child moves directly to the next parent. Completion is available only at the last executable step. Used definitions, including those referenced by soft-deleted documents, retain their routes and historical links.

## Tasks completed

- Added an additive schema migration, child model, transaction cursor, and historical parent-start snapshots.
- Extended configuration validation and editing, including visible allocation errors, child ordering, and protection of used routes.
- Reused EndorsementService for the shared next-target calculation, source-cursor audit history, receipt progression, final-child checks, and serialized actions.
- Serialized definition edits, deletion, and first assignment on the workflow row. Default preview and assignment use the same ordering when creation timestamps tie.
- Added fixed cumulative deadlines and nested historical timelines. Cancelled documents retain actual completed work without marking unfinished children complete.
- Extended admin views, document creation previews, document details, dashboard details, handoff screens, and TypeScript interfaces.
- Included child targets in workload and performance reporting without counting parent targets twice. Alerts use the active child's target and the actual holding or receiving office.

## Tests added

`tests/Feature/WorkflowSubworkflowTest.php` contains 23 scenarios, including category providers:

- Full PR, PO, and Voucher routes through the final child.
- Late receipts, weekend boundaries, fixed parent and child dates, and holds.
- Deviations, returns to the source office, stale duplicate receipts, and bulk receipt.
- Repeated office visits and mixed flat/nested routes with distinct historical references.
- Invalid allocation totals, zero/fractional days, incorrect first office, inactive offices, deeper nesting, and nonsequential array keys.
- Unused definition editing, immutable used definitions, metadata edits with retired offices, and soft-deleted document references.
- Child targets in reporting, actual office names in notifications, deterministic default selection, and additive migration rollback/reapplication without changing existing record values.

Three existing workflow-management expectations were updated to assert the approved immutability policy.

## Validation results

| Check | Result |
| --- | --- |
| Full backend suite | PASS — 910 tests, 5,675 assertions |
| New subworkflow scenarios | PASS — 23 tests, 117 assertions |
| TypeScript and production frontend build | PASS — `npm run build` |
| Existing frontend tests | PASS — 6 tests |
| PHP formatting | PASS — 26 changed PHP files |
| Scoped whitespace check | PASS |
| React/accessibility review | PASS |
| Browser configuration and validation | PASS — rejected 6-of-5 allocation, preserved inputs, corrected and saved 2+3 allocation |
| Browser routes | PASS — PR, PO, and Voucher each traversed both parents and all children through completion |
| Browser timing and restrictions | PASS — late receipt preserved original day-five deadline, early completion stayed hidden, used-route fields stayed disabled, guest controls stayed hidden, direct guest processing returned 403 |
| Browser presentation | PASS — nested route preview, dashboard child progress, document history, and expanded office subworkflows |
| MySQL concurrency probe | PASS — six races of eight workers; each accepted one call and rejected seven duplicates, with one audit action and no parent clock reset |

The concurrency probe used 18 uniquely prefixed, isolated tables containing synthetic rows. It verified both endorsement and receipt across all three categories. It also checked fresh locked policy state and invalid/stale scans. All probe tables were removed.

## Review and environment notes

Review compared this task's changes against a snapshot of the already dirty workspace. Existing unrelated changes were preserved. No new dependency, public endpoint, or authentication change was introduced.

Browser tests used a temporary SQLite database, synthetic users/documents, and a test-only SSO transport substitute outside the repository. Application routes, policies, forms, receipt logic, scans, and persistence were exercised through Browser. Live SSO transport was not retested by these browser checks.

The local PHP 8.5 runtime reports pre-existing deprecations. The first full suite exceeded PHP's default 128 MB limit; the passing run used a temporary 768 MB setting through `PHP_INI_SCAN_DIR`. No global PHP setting was changed.

Implementation evidence: `assets/subworkflows-completed.png`. PIV review: `.claude/code-reviews/2026-10-21-subworkflows-matching-timelines.md`.

## Deviations from the plan

None. The existing feature branch was reused, as required by the implementation workflow. No commit or deployment was requested. The migration was tested in isolated environments; the normal local application and production were not migrated or redeployed.

## Follow-up: local container refresh, 21 October 2026

The user subsequently requested updating the local Docker container. The full current checkout was built with `docker compose -f compose.yaml build opts`, replacing the older selective planning overlay. The container was recreated with the base Compose configuration. Its environment, storage volume, planning integration routes, and existing application records were preserved.

The `2026_10_21_000000_add_workflow_substeps` migration completed successfully in batch 6. The new table and transaction/action columns are present. All nine existing transactions retain null substep references. Application counts remained unchanged: 25 users, 9 procurements, 9 transactions, 43 actions, 6 workflows, 23 main steps, and 0 planning receipts.

Before replacement, a private database dump and storage archive were verified under `.local-backups/before-container-refresh-20261021-101838/`. The prior image remains tagged `opts2026:before-refresh-20261021-101838`. The backup used the native MySQL client after the older application image's MariaDB dump client could not load MySQL's authentication plugin.

The Docker build context now excludes local backups, environment variants, authentication files, generated PHP caches, SQLite databases, development markers, storage keys, and local tool artifacts. These packaging exclusions are the only application-repository configuration change in this follow-up.

Runtime verification passed:

- Full Docker image build, including TypeScript checking and Vite production assets.
- Exact content match for 337 application, configuration, route, migration, and frontend source files.
- Healthy container; web, PHP, queue, scheduler, and Reverb processes running.
- Local and trusted HTTPS `/up` endpoints returning HTTP 200.
- Secure Reverb WebSocket handshake returning HTTP 101, with no startup errors.
- Genuine existing SSO session renewed through the normal sign-in flow and the authenticated dashboard rendered in Browser, without an authentication substitute.
- No browser console errors. Screenshot: `assets/opts-container-refreshed.png`.

No procurement or workflow was created or edited during these checks. Production was untouched. Earlier feature test results remain applicable because application source was unchanged during this container refresh.
