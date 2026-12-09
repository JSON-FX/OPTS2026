# OPTS subworkflows with matching timelines

Approved in chat on 2026-10-21. Implement with the existing Laravel/Inertia services and preserve existing local changes.

## Contract

Optional, sequential substeps belong to a main workflow step. Each has an active SSO office, positive integer business days, and optional default action. The first child uses the parent office. Child days total exactly the parent days. One nesting level only. Empty children retain flat behavior.

Parent entry starts a fixed clock. Child deadlines use cumulative child days from that clock. A five-day parent split 2 + 3 stays due at day 2 and day 5. Endorsement leaves source cursors in place; valid receipt advances them. Handoff waiting, holds, and deviations do not extend deadlines. The final child goes directly to the next main step. Completion requires the final main step's final child.

Used workflow definitions are immutable, including category, order, offices, days, and default actions. Name, description, and activation remain editable. Administrators create a new workflow for route changes. Existing documents retain flat routes without backfill.

## Tasks

1. Add workflow_substeps, transaction child cursor and parent clock, and action child links/clock snapshots. Validate through migration tests and PHP syntax checks.
2. Extend workflow validation, storage, assignment locks, and SSO office availability. Validate through workflow configuration feature tests.
3. Centralize next-target resolution in EndorsementService; retain QR scans, office authorization, row locks, and source receipt history. Validate mixed/repeated-office routes, final completion, bulk receipt, deviations, stale calls, and concurrent calls.
4. Compute fixed parent and cumulative child deadlines; show nested history without duplicated days or fabricated cancellation completion. Validate timing, holds, pending receipt, dashboard, and notifications.
5. Add child allocation editing and expandable child details to admin pages, previews, documents, dashboard, and handoffs. Validate with TypeScript/build and Browser across PR/PO/VCH.
6. Complete PIV validation and review; write implementation and review reports. Run composer test, npm run build, changed-file PHP formatting checks, and the existing frontend checks.

No new dependencies, parallel branches, recursive nesting, holiday calendars, migration of ongoing documents, or production deployment.
