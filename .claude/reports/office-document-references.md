# Document reference release

Deployed to local OPTS, the Planning demo and the employee pilot on December 9, 2026. OPTS owns the annual numbering and returns the issued PR number to Planning.

| Document | Verified example |
| --- | --- |
| PR | PR-SEF-MBO-2026-12-001 |
| PO | PO-MBO-2026-12-001 |
| Continuation PO | CONT-PO-MBO-2026-12-002 |
| Voucher | VCH-MBO-2026-12-001 |

The running OPTS service produced all four examples in a read-only check. MySQL confirmed the widened reference column, global unique index, and retired-sequence table. The local development apps were healthy and opened in ego lite.

Isolated tests exercised simultaneous PR creation from Planning and OPTS, retries, competing manual PO and voucher numbers, historical references and unrelated edits. All 107 focused MySQL feature tests passed. SQLite passed the 935 applicable OPTS tests and skipped the four MySQL-specific races. The suite reported 37 PHPUnit deprecation notices. Planning passed its full applicable SQLite suite and all 19 PR-flow tests on MySQL. The OPTS frontend and updated local Storybook built successfully.

The shared development transaction tables and annual counters were identical before and after deployment. OPTS synchronized its 76 existing offices on startup. Comparing the before and after office records showed only updated_at and sso_synced_at changed. No sample transactions were added during deployment.
