# Workflow notifications

The approved prototype was captured in `JSON-FX/storybook-hub` at `81e6287440166deb46fc98171651b514646be478`. The application adaptation uses the **Pages / Notifications** stories in `projects/opts/src/notifications`, including management controls and reduced motion at `3666c7a6bb0151952ecca1dcf19b0a86594a45d8` on `codex/opts-workflow-notifications`. The standalone HTML reviewed by the owner had SHA-256 `57d10a8a6d605da2afec75334a3c26a1ac2380eb84aa941f91004af989421ee1`.

OPTS retains the Casebook shell, existing React 18, Tailwind 3 and local shadcn components. The catalog uses React 19 and Tailwind 4. The app replaces the simulation controls and fixtures with the signed-in user's records. Its document dialog shows the last five workflow actions and links to the current PR, PO or voucher. Existing read, bulk removal, completion, receipt, routing and overdue functionality remains available through the inbox and its options menu.

## Delivery rules

- An endorsement notifies active OPTS accounts that the current SSO directory places at the destination office, before receipt. The existing out-of-workflow escalation remains separate.
- When receipt or workflow creation sets a holder, the holder gets a personal assignment after commit. The holder must still have processing access in the office. Other eligible office users retain the receipt notice.
- The calendar shows active targets at the current office for the next seven calendar days in Philippine time. An unreceived handoff has no new deadline. A substep uses the cumulative target from its parent start, including after a late receipt.
- Each user chooses a lead of one, two or three business days. The default is one. The reminder window opens at 8 AM in Asia/Manila on that day. A short step already in its window is eligible on the next scheduled check. The existing ETA rules skip Saturdays and Sundays.
- The command checks current SSO office membership, including the holder within that office. It excludes pending receipts, expired targets, holds, closed transactions, unavailable offices and targets belonging to another office. It records one delivery per transaction, step, substep, due timestamp and recipient. Reading or deleting a notification never schedules it again.
- When SSO cannot verify recipients, the system withholds alerts and logs the directory failure. Scheduled checks retry eligible deadlines while their window remains open. Immediate endorsement and assignment events use the existing synchronous directory checks and have no automatic replay.
- The private socket carries a refresh signal only. OPTS retrieves protected content through authenticated HTTP requests. The bell also checks on tab return and periodically while visible. Notifications are in-app only.

## Release and verification

Use the normal OPTS release process from the SSO directory integration line. Run the migrations before enabling the new code and build the client with `npm run build`. Confirm the Laravel scheduler runs every minute. `php artisan schedule:list` must include `opts:remind-workflow-deadlines` every five minutes. The separate daily overdue command is unchanged. Keep the existing SSO directory, queue worker and Reverb configuration available for real-time delivery.

Use an isolated test database and `php artisan test tests/Feature/WorkflowNotificationTest.php` and `php artisan test tests/Feature/BroadcastNotificationTest.php` to check routing, access, timing, retries and private broadcast payloads. For a staging check use approved test accounts in two offices. Verify the destination office receives the endorsement, only the holder sees a new assignment, the due date matches the workflow, and repeat runs produce no duplicate reminders. Avoid manually running the reminder command on operational records during verification.

The local review used synthetic records, SQLite, mocked SSO and headless Chromium at widths from 320 to 1440 pixels. The migration was applied, rolled back and applied again in memory. Neither physical Safari nor the live SSO, queue and Reverb services were exercised. The registry index was unreachable in the cloud workspace. All 61 catalog component hashes matched the recorded source and stories.
