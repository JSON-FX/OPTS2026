# Itemized Planning handoff rejected by local OPTS

Observed during the authorized Docker E2E on 2026-10-21. Planning PR 14 passed Purchasing and BAC TWG but registration remained pending. No GitHub issue was supplied.

Severity: high for new itemized registrations. Complexity: low. Confidence: high from caller payload and receiver allowlists.

Planning persists source.itemized and items.*.source_item_key in its handoff. OPTS PlanningLocalController::store accepts strict array key lists excluding both fields. Request validation therefore rejects the request before PlanningLocalImport::create. Planning catches the exception and retains the saved request and reservation. Lookup confirms no receipt for its retry key.

Fix: extend only these allowlists and validate optional itemized boolean and optional nullable UUID source item key. Preserve legacy callers and exact payload hashing. No database schema or authorization changes.

Validation: reproduce with itemized payload feature test; verify persisted metadata, identical retry, changed-source conflict, malformed metadata and unknown key rejection. Run backend tests and scoped Pint. Rebuild the current local OPTS image with this controller only, then retry the same PR through Browser. Verify actual OPTS receipt and item data before the authorized clean-slate reset.

## Result
The new regression test reproduced HTTP 422 before the fix. The optional UUID and boolean fields now pass while unrelated keys remain rejected. All 917 backend tests passed (5,831 assertions), with existing PHP/PHPUnit deprecation warnings. Scoped Pint passed. Review found no additional issue in the two allowed fields, legacy compatibility, persisted snapshot, or idempotency behavior.

The current local OPTS image was rebuilt from its previous runtime with only PlanningLocalController changed. The same saved Planning PR 14 registered successfully as PR-MAO-MISS-2026-10-018, procurement 19, OPTS PR 15. Browser verified the OPTS procurement and document pages, Planning item table, print preview and PDF. OPTS retained both exact item rows and source IDs in its immutable receipt. Its current document screen displays summary data rather than an item table.

After verification, the user-authorized clean slate removed Planning workflow records and linked local OPTS procurements 18 and 19. Backups are in /Users/jsonse/.local/share/procurement-planning/rehearsals/2026-10-21-1408-verified-reset/. Unrelated OPTS records, directory settings and reference sequences were preserved.
