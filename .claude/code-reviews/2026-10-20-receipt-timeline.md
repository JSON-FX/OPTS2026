# Receipt timeline actor correction

Scope: the receipt actor display in `resources/js/Components/Procurements/ProcurementWorkspace.tsx`, compared with its preserved pre-fix working copy. Existing unrelated workspace changes are outside this review.

## Stats

- Files modified: 1 application component
- Files added: 0 application files
- Files deleted: 0
- Lines added: 12
- Lines deleted: 5

## Finding and correction

The combined procurement timeline selected `from_user` before `to_user` for every action. A receipt stores the receiving actor in `to_user`, so its label incorrectly showed the sender. The controller already supplies both users correctly. The document activity page already distinguishes receipts from other actions.

The corrected display prefers `to_user` for `receive`, falls back to `from_user`, then `System`. Other action types retain their existing sender-first attribution and receiver/System fallbacks. Dates, routing, persistence, permissions, and processing actions are unchanged.

Code review passed. No technical issues detected in the scoped change.

## Validation

- `npm run build`: passed, including TypeScript checking. Existing browser-data and font-resolution warnings remain.
- `node --test tests/frontend/connect-widget.test.cjs`: 6 passed.
- `node scripts/check-php-amount.cjs`: 12 checks passed.
- `php -d memory_limit=512M vendor/bin/phpunit`: 874 tests, 5,448 assertions, no failures or errors. Four PHP deprecations and 37 PHPUnit deprecations remain. The initial `php artisan test` run exhausted its default 128 MB limit; the complete rerun used 140.50 MB and passed.
- Scoped whitespace check: no diagnostics.
- Computer-controlled Chrome at `https://opts.lgu.lan/procurements/1`: all six existing receipt entries show their receiving users across PR, PO, and Voucher. Existing endorsements retain their sending users. Procurement and all three documents remain Completed.

The browser verification reused the completed presentation records. It did not repeat the full workflow or create new business records. No production deployment occurred.

Evidence: `/Users/jsonse/.codex/visualizations/2026/10/20/01a156aa-061d-7902-8a1d-a3816e4f3198/present-opts-receipt-timeline-fixed.png`.

The presentation skill reference was updated separately to record that the observed defect has been repaired and verified locally.
