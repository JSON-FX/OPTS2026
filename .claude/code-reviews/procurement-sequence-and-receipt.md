# Procurement sequence and pending receipt review

Code review passed. No unresolved findings in this change.

## Scope

Reviewed 18 modified files and three new files against `a7fe00f`. The change adds 328 lines and removes 233. These counts include the README and tests. They exclude the [investigation](../../docs/issues/issue-procurement-sequence-and-receipt.md), this review, local settings and the earlier widget removal.

## Checks

- A completed, live transaction with the correct document and procurement is required. Both controllers check form access and saving. They check again after locking the procurement and before assigning a reference. The hold and duplicate checks remain in force.
- The overview and dashboard share the route display. Pending transfers target the next step or substep. A repeated office does not mark an earlier visit as current. Existing custody, receipt, deadline and completion processing is unchanged.
- The early PO test failed before the fix. The SQLite suite passed 925 tests and skipped four MySQL cases. All four passed separately on disposable MySQL. Six frontend tests, Pint on 15 PHP files, the TypeScript and Vite build and `git diff --check` passed. Existing PHP deprecations and asset warnings remain.
- Existing procurements retain their history. The rules apply to new document creation. No data repair or schema change is included.
