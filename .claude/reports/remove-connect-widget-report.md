# OPTS widget removal

Completed locally on `codex/sso-directory-integration`. See the [plan](../plans/remove-connect-widget.md) and [review](../code-reviews/remove-connect-widget.md).

OPTS no longer loads the LGU Connect script or frame. It no longer sends widget configuration or employee identity to the client for chat. The two pilot routes and outbound host calls are gone. Sign-in, office checks and procurement notifications remain in place.

## Changes

- Removed the React startup hook, loader and unread badge. Removed the Laravel host, controller, route registrations, shared property and session hooks.
- Removed the widget rollout guide, configuration, deployment examples and both suites for the discontinued feature. Added a removal check to `tests/Feature/NavigationTest.php`. The authorization test now uses the dashboard.
- Removed the Connect host mapping and five widget settings from each local OPTS environment. Preserved session encryption and mounted the same public certificate through `docker/local-ca.ini`.
- Rebuilt the local app at `https://opts.lgu.lan` as `opts2026:without-widget-20261227`. Updated its local Compose file and relaunch instructions. The build used the existing OPTS title and the public Reverb settings from the local Compose service.
- Kept migration history and the inactive revocation table. No changes to Connect, shared grants, staging or production.

## Validation

| Check | Result |
| --- | --- |
| Removal regression | Failed on the old dashboard property before removal. Passed with the widget removed. |
| Focused PHP tests | 147 passed, including sign-in, denial, logout, notifications and navigation. |
| Full PHP suite | 917 passed on SQLite with 5,578 assertions. All four MySQL-only tests passed separately in a disposable database with 46 assertions. |
| Frontend and formatting | TypeScript and Vite passed. Pint passed for all seven changed PHP files. Compose validation and Git whitespace checks passed. |
| Running app | Healthy with 96 routes. No widget in the route cache, configuration cache, application source or compiled assets. PHP verified the local SSO certificate. |
| Signed-in browser | Dashboard and Procurements loaded in ego lite without widget requests, elements or widget data. The notification bell opened. The old script and both POST endpoints returned 404. |
| Data | Matching row counts and hashes before and after for procurements, transactions, purchase requests, Planning receipts and Planning events. No pending migrations. |

## Issues and deviations

The full suite exceeded the default 128 MB PHP limit. It passed with a temporary 512 MB limit. The same 37 PHPUnit metadata warnings appeared before and after. Docker flagged the public Reverb application key by name. The compiled application contained the public key and neither the Reverb secret nor the SSO client secret.

One direct request initially returned a browser-cached copy of the old script. A fresh request returned 404. Reloading that resource produced 404 on the next ordinary request as well. No browser-wide data was cleared.

The review added a Docker build exclusion for stale assets. A second build with a deliberately stale file produced the same 115 public files as the running container.
