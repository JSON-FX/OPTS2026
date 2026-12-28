# Dashboard document activity

## Feature and scope

Office staff and viewers need to see the latest update on a document without opening its full page. Add a latest-action column to the shared document register, including the office queue, and a newest-first recent action log to the selected document overview. Preserve the approved Casebook layout, current filters, permissions, and routing.

The user explicitly requested immediate implementation and a local container rebuild. Existing action records supply the data. No schema, processing, SSO, or general dashboard feed changes are needed. No unanswered product decisions require an interview.

## Context and references

- `app/Services/DashboardService.php:234`: register, selected document, queue and pending payloads share documentQuery/mapDocument.
- `app/Services/DashboardService.php:135`: receipt actor uses toUser with a legacy fromUser fallback. Historical offices include retired offices.
- `app/Models/Transaction.php:208`: latestAction orders by created_at, then id.
- `resources/js/Components/Dashboard/DocumentRegister.tsx`: existing official shadcn table and arrow overview control.
- `resources/js/Components/Dashboard/DocumentDetail.tsx`: shared inline and dialog overview.
- `resources/css/dashboard.css:2518`: fixed table columns and responsive constraints.
- `tests/Feature/DashboardLiveIntegrationTest.php`: guest, document, selected, queue and pending test patterns.
- `projects/opts/DESIGN.md` in the Storybook hub: approved blue ink, Source Sans 3, ruled surfaces and restrained interaction.
- [Laravel constrained eager loading](https://laravel.com/docs/12.x/eloquent-relationships#constraining-eager-loads): load a bounded action set per transaction.
- Official shadcn MCP registry `@shadcn/table`, new-york examples; preserve the installed React 18/Tailwind 3 primitive instead of overwriting its source.

## Design read

Preserve Casebook's operational dashboard. Use a compact latest-action column with the action label and timestamp. Show the actor, full office names, action taken, notes and reasons in a plain ruled log within the overview. Show up to five real actions per document, with a link to its full document history. Empty documents say no actions are recorded. On phones place the latest summary below the document reference rather than forcing a wide table. No added motion or imagery.

## Tasks and validation

1. Extend DashboardService's eager-loaded document actions, ordered by created_at and id descending, limited to five per transaction. Serialize a small explicit read-only action shape and latest_action. Keep histories scoped to their transaction and preserve current filters.
   - Validate: `php -l app/Services/DashboardService.php` and focused dashboard tests.
2. Extend dashboard types and add a shared document activity presentation. Integrate summaries into the register and action log into inline/dialog details. Preserve semantic buttons, times, focus and existing overview navigation.
   - Validate: `npm run build`.
3. Add regression tests for newest ordering, equal timestamps, five-per-document limits, empty histories, receipt actors, historical offices, status actions, queue and independently selected records. Ensure private IP/token fields are excluded.
   - Validate: focused PHPUnit dashboard tests, then `composer test` with the existing temporary PHP memory setting when needed.
4. Source-sync the new activity presentation into the OPTS Storybook catalog with synthetic populated, empty and long-content/mobile states. Run hub type checks and builds; review and publish only task files according to its skill.
   - Validate: `pnpm typecheck`, `pnpm build:all`, Browser desktop/mobile inspection.
5. Complete PIV validation and review. Preserve a rollback image and private local backup; rebuild the full local image and recreate only OPTS. Verify source fingerprints, application counts, health, genuine sign-in and queue/overview activity in Browser at desktop and phone widths.
   - Validate: PHP formatting for changed files; scoped whitespace check; full image build; trusted HTTPS health and Browser checks.

## Acceptance

- Shared register and office queue show each document's latest real action and date.
- Document overview shows up to five recent actions, correct actor and full office names, and optional recorded context.
- Receipt entries identify the receiver. Retired office names remain visible. Documents without actions show an honest empty state.
- Histories are isolated per document, bounded per parent, and stable when timestamps tie. No per-row lazy loading or private audit fields are introduced.
- Existing filters, row selection, overview controls, loading/error states and view-only restrictions continue to work.
- Desktop and phone layouts remain readable without page overflow.
- Required checks and review pass; local container serves the change. Production and existing operational records remain untouched.

## Delivery

Reuse the current feature branch and preserve unrelated dirty files. No OPTS commit or pull request is requested. Record final results in `.claude/reports/dashboard-document-activity-report.md` and scoped review in `.claude/code-reviews/dashboard-document-activity.md`.
