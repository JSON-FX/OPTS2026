# Code Review — OPTS subworkflows

**Result:** PASS. No unresolved technical findings.

## Review scope

The review covered the subworkflow delta against `/tmp/opts-subworkflows-baseline`, preserving all earlier local changes. Application and test source statistics exclude reports and screenshots:

- Files modified: 37
- Files added: 4
- Files deleted: 0
- Lines added: 1,060
- Lines deleted: 486

## Checks

- Exact allocation validation, positive whole days, office availability, first-office equality, allowed keys, and single-level nesting.
- Source parent/child audit context and parent-start snapshots across endorsement, receipt, completion, holds, and cancellation.
- Next-target resolution across nested and ordinary steps, repeated offices, deviations, and return to custody.
- Receipt-only advancement and final-child authorization, preserving scans and fresh state under transaction locks.
- Fixed cumulative deadlines, pending-receipt time, parent totals, cancellation history, and no duplicate time allocations.
- Used-route protection, including soft-deleted references and serialization against assignment/deletion.
- Child targets in reporting, actual office labels, default preview consistency, and eager loading for dashboard data.
- React controlled inputs, labels, keyboard-accessible controls, disabled configuration, native disclosures, and additive types.
- Additive migration and rollback behavior; no operational backfill.

## Findings corrected during review

- Kept parent delay severity separate from active-child alert severity so existing parent fields remain consistent.
- Replaced a misleading parent-office "current office" label while another child office holds the document.
- Added an ID tie-breaker so default workflow preview and assignment choose the same definition.
- Serialized deletion with assignment and expanded fresh action locking for stable historical cursor snapshots.
- Updated older mutable-route tests to enforce the approved used-route policy.

## Evidence

The full backend suite passes with 910 tests and 5,675 assertions. The build, six frontend tests, changed-file PHP formatting, and scoped whitespace checks pass. Browser completed PR, PO, and Voucher workflows and checked validation, fixed dates, previews, dashboard presentation, immutable definitions, and guest restrictions. An isolated MySQL probe passed 48 concurrent calls across six handoff races and removed all 18 temporary tables.

Browser SSO transport was substituted only in the temporary test harness. Live SSO authorization remains covered by the existing backend suite; no new live-provider browser acceptance is claimed. The normal local application and production were not redeployed.
